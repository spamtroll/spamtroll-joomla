<?php

declare(strict_types=1);

namespace Spamtroll\Joomla\Tests\Unit;

use Joomla\Database\DatabaseInterface;
use Joomla\Plugin\System\Spamtroll\Service\ClientFactory;
use Joomla\Plugin\System\Spamtroll\Service\Decision;
use Joomla\Plugin\System\Spamtroll\Service\Logger;
use Joomla\Plugin\System\Spamtroll\Service\Scanner;
use PHPUnit\Framework\TestCase;
use Spamtroll\Joomla\Tests\Support\InMemoryDatabase;
use Spamtroll\Joomla\Tests\Support\StubHttpClient;
use Spamtroll\Sdk\Exception\ConnectionException;
use Spamtroll\Sdk\Http\HttpClientInterface;
use Spamtroll\Sdk\Http\HttpResponse;

final class ScannerTest extends TestCase
{
    public function testReturnsAllowWhenApiKeyMissing(): void
    {
        $scanner = $this->buildScanner(new StubHttpClient([]), [
            'api_key' => '',
            'enable_user_check' => 1,
            'enable_content_check' => 1,
        ]);

        $decision = $scanner->checkUserRegistration('alice', 'alice@example.com', '203.0.113.1');

        self::assertSame(Decision::ALLOW, $decision->action);
        self::assertSame(Decision::STATUS_SAFE, $decision->status);
    }

    public function testReturnsAllowWhenChecksDisabled(): void
    {
        $http = new StubHttpClient([]);
        $scanner = $this->buildScanner($http, [
            'api_key' => 'k_demo',
            'enable_user_check' => 0,
            'enable_content_check' => 0,
        ]);

        self::assertSame(Decision::ALLOW, $scanner->checkUserRegistration('a', 'a@b.c', null)->action);
        self::assertSame(Decision::ALLOW, $scanner->checkContent('hello', 'com_content.article', null)->action);
        self::assertSame(0, $http->callCount, 'no HTTP request should be made when checks are disabled');
    }

    public function testFailsOpenOnConnectionError(): void
    {
        $http = new StubHttpClient([
            new ConnectionException('connection refused', 0),
        ]);
        $scanner = $this->buildScanner($http, [
            'api_key' => 'k_demo',
            'enable_user_check' => 1,
        ]);

        $decision = $scanner->checkUserRegistration('alice', 'alice@example.com', '203.0.113.1');

        self::assertSame(Decision::ALLOW, $decision->action);
    }

    public function testBlocksWhenScoreAboveSpamThreshold(): void
    {
        $http = new StubHttpClient([
            new HttpResponse(200, json_encode([
                'success' => true,
                'data' => [
                    'status' => 'blocked',
                    'spam_score' => 30.0, // raw / 30 = 1.0 normalised
                    'symbols' => ['BAYES_SPAM', 'KEYWORDS_HEAVY'],
                ],
            ]) ?: '{}'),
        ]);
        $scanner = $this->buildScanner($http, [
            'api_key' => 'k_demo',
            'spam_threshold' => 0.70,
            'suspicious_threshold' => 0.40,
            'enable_content_check' => 1,
            'action_blocked' => 'block',
        ]);

        $decision = $scanner->checkContent('buy cheap pills', 'com_content.article', '203.0.113.1');

        self::assertSame(Decision::BLOCK, $decision->action);
        self::assertSame(Decision::STATUS_BLOCKED, $decision->status);
        self::assertEqualsWithDelta(1.0, $decision->score, 0.0001);
        self::assertContains('BAYES_SPAM', $decision->symbols);
    }

    public function testBlockedConfigCanBeMappedToModeration(): void
    {
        $http = new StubHttpClient([
            new HttpResponse(200, json_encode([
                'success' => true,
                'data' => [
                    'status' => 'blocked',
                    'spam_score' => 30.0,
                    'symbols' => [],
                ],
            ]) ?: '{}'),
        ]);
        $scanner = $this->buildScanner($http, [
            'api_key' => 'k_demo',
            'spam_threshold' => 0.70,
            'suspicious_threshold' => 0.40,
            'enable_content_check' => 1,
            'action_blocked' => 'queue',
        ]);

        $decision = $scanner->checkContent('hello', 'com_content.article', null);

        self::assertSame(Decision::MODERATE, $decision->action);
        self::assertSame(Decision::STATUS_BLOCKED, $decision->status);
    }

    public function testModeratesWhenScoreInSuspiciousZone(): void
    {
        $http = new StubHttpClient([
            new HttpResponse(200, json_encode([
                'success' => true,
                'data' => [
                    'status' => 'suspicious',
                    'spam_score' => 15.0, // 0.5 normalised
                    'symbols' => [],
                ],
            ]) ?: '{}'),
        ]);
        $scanner = $this->buildScanner($http, [
            'api_key' => 'k_demo',
            'spam_threshold' => 0.70,
            'suspicious_threshold' => 0.40,
            'enable_content_check' => 1,
        ]);

        $decision = $scanner->checkContent('borderline content', 'com_content.article', null);

        self::assertSame(Decision::MODERATE, $decision->action);
        self::assertSame(Decision::STATUS_SUSPICIOUS, $decision->status);
    }

    public function testAllowsWhenScoreBelowSuspiciousThreshold(): void
    {
        $http = new StubHttpClient([
            new HttpResponse(200, json_encode([
                'success' => true,
                'data' => [
                    'status' => 'safe',
                    'spam_score' => 3.0, // 0.1 normalised
                    'symbols' => [],
                ],
            ]) ?: '{}'),
        ]);
        $scanner = $this->buildScanner($http, [
            'api_key' => 'k_demo',
            'spam_threshold' => 0.70,
            'suspicious_threshold' => 0.40,
            'enable_content_check' => 1,
        ]);

        $decision = $scanner->checkContent('totally fine content', 'com_content.article', null);

        self::assertSame(Decision::ALLOW, $decision->action);
        self::assertSame(Decision::STATUS_SAFE, $decision->status);
    }

    public function testFailsOpenOnHttp500(): void
    {
        $http = new StubHttpClient([
            new HttpResponse(500, '{"error":"upstream"}'),
            new HttpResponse(500, '{"error":"upstream"}'),
            new HttpResponse(500, '{"error":"upstream"}'),
        ]);
        $scanner = $this->buildScanner($http, [
            'api_key' => 'k_demo',
            'enable_content_check' => 1,
        ]);

        $decision = $scanner->checkContent('foo', 'com_content.article', null);

        self::assertSame(Decision::ALLOW, $decision->action);
    }

    public function testClientUsesSingleAttemptSavePathBudget(): void
    {
        $client = (new ClientFactory(new StubHttpClient([])))->create('k_demo', '', 5);

        self::assertSame(1, $client->getConfig()->maxRetries, 'save path must not retry');
        self::assertSame(0, $client->getConfig()->retryBaseDelayMs, 'save path must not back off');
    }

    /**
     * A slow backend must fail open fast: one timeout, no retries, no
     * backoff. The stub sleeps 1 s per call — with the old SDK defaults
     * (3 attempts + 0.5 s / 1.0 s backoff) this scan would take ~4.5 s.
     */
    public function testSlowBackendFailsOpenWithinOneAttempt(): void
    {
        $http = new class () implements HttpClientInterface {
            public int $callCount = 0;

            public function send(string $method, string $url, array $headers, ?string $body, int $timeout): HttpResponse
            {
                unset($method, $url, $headers, $body, $timeout);
                $this->callCount++;
                sleep(1);

                return new HttpResponse(500, '{"error":"slow"}');
            }
        };
        $scanner = $this->buildScanner($http, [
            'api_key' => 'k_demo',
            'timeout' => 5,
            'enable_content_check' => 1,
        ]);

        $start = microtime(true);
        $decision = $scanner->checkContent('hello', 'com_content.article', null);
        $elapsed = microtime(true) - $start;

        self::assertSame(Decision::ALLOW, $decision->action);
        self::assertSame(1, $http->callCount, 'a slow backend must be hit exactly once');
        self::assertLessThan(3.0, $elapsed, 'scan must fail open after one attempt, not retry through the outage');
    }

    public function testCircuitOpensAfterConsecutiveFailures(): void
    {
        $http = new StubHttpClient([
            new ConnectionException('down 1', 0),
            new ConnectionException('down 2', 0),
            new ConnectionException('down 3', 0),
        ]);
        $scanner = $this->buildScanner($http, [
            'api_key' => 'k_demo',
            'enable_content_check' => 1,
        ]);

        for ($i = 0; $i < 3; $i++) {
            self::assertSame(
                Decision::ALLOW,
                $scanner->checkContent('hello', 'com_content.article', null)->action
            );
        }
        self::assertSame(3, $http->callCount);

        self::assertSame(
            Decision::ALLOW,
            $scanner->checkContent('hello', 'com_content.article', null)->action,
            'an open circuit must fail open without touching the network'
        );
        self::assertSame(3, $http->callCount, 'open circuit must not reach the network');
    }

    public function testCircuitResetsAfterSuccess(): void
    {
        $http = new StubHttpClient([
            new ConnectionException('down 1', 0),
            new ConnectionException('down 2', 0),
            $this->scanResponse('safe', 1.0),
            new ConnectionException('down 3', 0),
            new ConnectionException('down 4', 0),
            new ConnectionException('down 5', 0),
        ]);
        $scanner = $this->buildScanner($http, [
            'api_key' => 'k_demo',
            'enable_content_check' => 1,
        ]);

        // Two failures, then a success that must clear the count, then three
        // fresh failures that reopen the circuit.
        for ($i = 0; $i < 6; $i++) {
            $scanner->checkContent('hello', 'com_content.article', null);
        }
        self::assertSame(6, $http->callCount);

        $scanner->checkContent('hello', 'com_content.article', null);
        self::assertSame(6, $http->callCount, 'circuit must be open again after three fresh failures');
    }

    /**
     * Audit logging must never flip a BLOCK into an allow: even when the
     * storage layer throws, the verdict computed above still stands.
     */
    public function testThrowingLoggerCannotFlipBlockToAllow(): void
    {
        $http = new StubHttpClient([$this->scanResponse('blocked', 30.0)]);
        $db = new class () implements DatabaseInterface {
            public function getQuery(bool $new = false): mixed
            {
                throw new \RuntimeException('database is down');
            }

            public function quote(string $value): string
            {
                throw new \RuntimeException('database is down');
            }

            public function quoteName(string $name): string
            {
                throw new \RuntimeException('database is down');
            }

            public function setQuery(mixed $query): mixed
            {
                throw new \RuntimeException('database is down');
            }

            public function execute(): bool
            {
                throw new \RuntimeException('database is down');
            }

            public function loadResult(): mixed
            {
                throw new \RuntimeException('database is down');
            }

            public function getAffectedRows(): int
            {
                throw new \RuntimeException('database is down');
            }
        };
        $scanner = new Scanner(new ClientFactory($http), new Logger($db), [
            'api_key' => 'k_demo',
            'spam_threshold' => 0.70,
            'suspicious_threshold' => 0.40,
            'action_blocked' => 'block',
            'enable_content_check' => 1,
        ]);

        $decision = $scanner->checkContent('buy cheap pills', 'com_content.article', '203.0.113.1');

        self::assertSame(Decision::BLOCK, $decision->action);
        self::assertSame(Decision::STATUS_BLOCKED, $decision->status);
    }

    private function scanResponse(string $status, float $rawScore): HttpResponse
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
    private function buildScanner(HttpClientInterface $http, array $config): Scanner
    {
        $factory = new ClientFactory($http);
        $logger = new Logger(new InMemoryDatabase());
        return new Scanner($factory, $logger, $config);
    }
}
