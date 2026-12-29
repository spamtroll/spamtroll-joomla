<?php

declare(strict_types=1);

namespace Spamtroll\Joomla\Tests\Unit;

use Joomla\CMS\Factory;
use Joomla\Database\DatabaseInterface;
use Joomla\DI\Container;
use Joomla\Plugin\System\Spamtroll\Service\ClientFactory;
use Joomla\Plugin\System\Spamtroll\Service\Decision;
use Joomla\Plugin\System\Spamtroll\Service\Logger;
use Joomla\Plugin\System\Spamtroll\Service\Scanner;
use PHPUnit\Framework\TestCase;
use Spamtroll\Joomla\Tests\Support\QuotaLogMemoryDatabase;
use Spamtroll\Joomla\Tests\Support\StubHttpClient;
use Spamtroll\Sdk\Exception\ConnectionException;
use Spamtroll\Sdk\Http\HttpClientInterface;
use Spamtroll\Sdk\Http\HttpResponse;

/**
 * Regression contract for the server verdict path:
 *
 * - by default the API `status` decides; local score thresholds only apply
 *   when `override_thresholds` is enabled (missing option = off, so existing
 *   installations get the default after an upgrade);
 * - a 200 response without a verdict (HTML, empty JSON, missing status) is a
 *   skipped scan: fail-open, no audit row, and it does not reset the circuit
 *   breaker;
 * - 402 and 429 responses do not reset the circuit breaker either.
 */
final class ScannerVerdictTest extends TestCase
{
    private QuotaLogMemoryDatabase $db;

    protected function setUp(): void
    {
        parent::setUp();
        $this->db = new QuotaLogMemoryDatabase();
        $container = new Container();
        $container->set(DatabaseInterface::class, $this->db);
        Factory::$container = $container;
    }

    protected function tearDown(): void
    {
        Factory::$container = null;
        parent::tearDown();
    }

    public function testServerVerdictDecidesByDefault(): void
    {
        $cases = [
            ['blocked', 3.0, Decision::BLOCK, Decision::STATUS_BLOCKED],
            ['suspicious', 3.0, Decision::MODERATE, Decision::STATUS_SUSPICIOUS],
            ['safe', 30.0, Decision::ALLOW, Decision::STATUS_SAFE],
        ];

        foreach ($cases as [$status, $rawScore, $expectedAction, $expectedStatus]) {
            $this->db->logRows = [];
            $http = new StubHttpClient([$this->verdict($status, $rawScore)]);
            // No override_thresholds key: an existing installation after an
            // upgrade must follow the server verdict.
            $scanner = $this->scanner($http, [
                'spam_threshold' => 0.70,
                'suspicious_threshold' => 0.40,
                'action_blocked' => 'block',
                'enable_content_check' => 1,
            ]);

            $decision = $scanner->checkContent('content', 'com_content.article', null);

            self::assertSame($expectedAction, $decision->action, "action for server status {$status}");
            self::assertSame($expectedStatus, $decision->status, "status for server status {$status}");
            self::assertCount(1, $this->db->logRows, 'a real verdict must still be audited');
            self::assertSame($expectedStatus, $this->db->logRows[0]['status'] ?? null);
        }
    }

    public function testOverrideThresholdsRestoresScoreBasedDecision(): void
    {
        $cases = [
            // Server says blocked, local score says safe.
            ['blocked', 3.0, Decision::ALLOW, Decision::STATUS_SAFE],
            // Server says safe, local score says spam.
            ['safe', 30.0, Decision::BLOCK, Decision::STATUS_BLOCKED],
            // Server says safe, local score says suspicious.
            ['suspicious', 15.0, Decision::MODERATE, Decision::STATUS_SUSPICIOUS],
        ];

        foreach ($cases as [$status, $rawScore, $expectedAction, $expectedStatus]) {
            $this->db->logRows = [];
            $http = new StubHttpClient([$this->verdict($status, $rawScore)]);
            $scanner = $this->scanner($http, [
                'override_thresholds' => 1,
                'spam_threshold' => 0.70,
                'suspicious_threshold' => 0.40,
                'action_blocked' => 'block',
                'enable_content_check' => 1,
            ]);

            $decision = $scanner->checkContent('content', 'com_content.article', null);

            self::assertSame($expectedAction, $decision->action, "override action for server status {$status}");
            self::assertSame($expectedStatus, $decision->status, "override status for server status {$status}");
            self::assertCount(1, $this->db->logRows);
            self::assertSame($expectedStatus, $this->db->logRows[0]['status'] ?? null);
        }
    }

    public function testHttp200WithoutVerdictIsASkippedScan(): void
    {
        $bodies = [
            'html' => '<html><body>Proxy error</body></html>',
            'empty body' => '',
            'empty json' => '{}',
            'missing status' => '{"success":true,"data":{"spam_score":30,"symbols":[]}}',
            'non-string status' => '{"success":true,"data":{"status":42,"spam_score":30}}',
            'unknown status' => '{"success":true,"data":{"status":"review","spam_score":30}}',
        ];

        foreach ($bodies as $label => $body) {
            $this->db->logRows = [];
            $http = new StubHttpClient([new HttpResponse(200, $body)]);
            $scanner = $this->scanner($http, [
                'spam_threshold' => 0.70,
                'suspicious_threshold' => 0.40,
                'enable_content_check' => 1,
            ]);

            $decision = $scanner->checkContent('content', 'com_content.article', null);

            self::assertSame(Decision::ALLOW, $decision->action, "fail-open for {$label}");
            self::assertSame(1, $http->callCount, "request sent for {$label}");
            self::assertSame(
                [],
                $this->db->logRows,
                "a 200 without a verdict ({$label}) must not write a safe audit row"
            );
        }
    }

    public function testHttp200WithoutVerdictDoesNotResetCircuitBreaker(): void
    {
        $http = new StubHttpClient([
            new ConnectionException('down 1', 0),
            new ConnectionException('down 2', 0),
            new HttpResponse(200, '<html>not json</html>'),
            new ConnectionException('down 3', 0),
        ]);
        $scanner = $this->scanner($http, [
            'enable_content_check' => 1,
        ]);

        for ($i = 0; $i < 4; $i++) {
            self::assertSame(Decision::ALLOW, $scanner->checkContent('content', 'com_content.article', null)->action);
        }
        self::assertSame(4, $http->callCount);

        self::assertSame(
            Decision::ALLOW,
            $scanner->checkContent('content', 'com_content.article', null)->action,
            'three real failures must open the breaker despite the skipped 200'
        );
        self::assertSame(4, $http->callCount, 'an open breaker must not reach the network');
    }

    public function testHttp402DoesNotResetCircuitBreaker(): void
    {
        $http = new StubHttpClient([
            new ConnectionException('down 1', 0),
            new ConnectionException('down 2', 0),
            new HttpResponse(402, json_encode([
                'success' => false,
                'error' => [
                    'code' => 'QUOTA_EXCEEDED',
                    'usage' => ['current' => 200, 'limit' => 200, 'plan' => 'free'],
                ],
            ]) ?: '{}'),
            new ConnectionException('down 3', 0),
        ]);
        $scanner = $this->scanner($http, [
            'enable_content_check' => 1,
        ]);

        for ($i = 0; $i < 4; $i++) {
            self::assertSame(Decision::ALLOW, $scanner->checkContent('content', 'com_content.article', null)->action);
        }
        self::assertSame(4, $http->callCount);
        self::assertCount(1, $this->db->logRows, 'the 402 scan records one quota row');
        self::assertSame('quota', $this->db->logRows[0]['source'] ?? null);

        $scanner->checkContent('content', 'com_content.article', null);
        self::assertSame(4, $http->callCount, '402 must not reset the failure count');
    }

    public function testHttp429DoesNotResetCircuitBreaker(): void
    {
        $http = new StubHttpClient([
            new ConnectionException('down 1', 0),
            new ConnectionException('down 2', 0),
            new HttpResponse(429, '{"success":false,"error":{"code":"RATE_LIMITED"}}'),
            new ConnectionException('down 3', 0),
        ]);
        $scanner = $this->scanner($http, [
            'enable_content_check' => 1,
        ]);

        for ($i = 0; $i < 4; $i++) {
            self::assertSame(Decision::ALLOW, $scanner->checkContent('content', 'com_content.article', null)->action);
        }
        self::assertSame(4, $http->callCount);
        self::assertSame([], $this->db->logRows, '429 must not be logged as a scanned verdict');

        $scanner->checkContent('content', 'com_content.article', null);
        self::assertSame(4, $http->callCount, '429 must not reset the failure count');
    }

    private function verdict(string $status, float $rawScore): HttpResponse
    {
        return new HttpResponse(200, json_encode([
            'success' => true,
            'data' => [
                'status' => $status,
                'spam_score' => $rawScore,
                'symbols' => [],
            ],
        ]) ?: '{}');
    }

    /**
     * @param array<string, mixed> $config
     */
    private function scanner(HttpClientInterface $http, array $config): Scanner
    {
        return new Scanner(
            new ClientFactory($http),
            new Logger($this->db),
            $config + ['api_key' => 'k_demo']
        );
    }
}
