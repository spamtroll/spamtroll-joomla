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
use Spamtroll\Sdk\Http\HttpResponse;

/**
 * The `log_retention_days` promise: expired rows leave `#__spamtroll_log`
 * after a scan, without a DELETE per request and without ever touching the
 * verdict.
 */
final class LogRetentionTest extends TestCase
{
    private const DAY = 86400;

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

    public function testExpiredRowsDisappearAfterAScanUsingTheDefaultWindow(): void
    {
        $this->seed('expired', 31 * self::DAY);
        $this->seed('fresh', 29 * self::DAY);

        $this->scan($this->verdict(), []);

        self::assertSame(['fresh', 'generic'], array_column($this->db->logRows, 'source'));
    }

    public function testConfiguredWindowIsHonoured(): void
    {
        $this->seed('expired', 8 * self::DAY);
        $this->seed('fresh', 6 * self::DAY);

        $this->scan($this->verdict(), ['log_retention_days' => '7']);

        self::assertSame(['fresh', 'generic'], array_column($this->db->logRows, 'source'));
    }

    public function testExpiredRowsDisappearAfterAQuotaSkippedScan(): void
    {
        $this->seed('expired', 31 * self::DAY);

        $this->scan(new HttpResponse(402, '{"success":false,"error":{"code":"QUOTA_EXCEEDED"}}'), []);

        self::assertSame(['quota'], array_column($this->db->logRows, 'source'));
    }

    public function testZeroDisablesPruning(): void
    {
        $this->seed('ancient', 4000 * self::DAY);

        $this->scan($this->verdict(), ['log_retention_days' => 0]);

        self::assertSame(['ancient', 'generic'], array_column($this->db->logRows, 'source'));
        self::assertSame([], $this->deletes());
    }

    public function testNoDeleteWhileNothingHasExpired(): void
    {
        $this->seed('fresh', 29 * self::DAY);

        for ($i = 0; $i < 5; $i++) {
            $this->scan($this->verdict(), []);
        }

        self::assertSame([], $this->deletes());
    }

    public function testBacklogCostsASingleDeleteAcrossManyScans(): void
    {
        $this->seed('expired', 31 * self::DAY);
        // Expires moments later: must wait for the next batch, not trigger one.
        $this->seed('just-expired', 30 * self::DAY + 60);

        for ($i = 0; $i < 5; $i++) {
            $this->scan($this->verdict(), []);
        }

        self::assertCount(1, $this->deletes());
    }

    public function testPruningFailureKeepsTheVerdict(): void
    {
        $this->seed('expired', 31 * self::DAY);
        $this->db->failRetention = true;

        $decision = $this->scan($this->verdict(), []);

        self::assertSame(Decision::BLOCK, $decision->action);
        self::assertSame(['expired', 'generic'], array_column($this->db->logRows, 'source'));
    }

    private function seed(string $source, int $age): void
    {
        $this->db->logRows[] = ['created' => gmdate('Y-m-d H:i:s', time() - $age), 'source' => $source];
    }

    private function verdict(): HttpResponse
    {
        return new HttpResponse(200, '{"success":true,"data":{"status":"blocked","spam_score":30,"symbols":[]}}');
    }

    /**
     * @param array<string, mixed> $config
     */
    private function scan(HttpResponse $response, array $config): Decision
    {
        $scanner = new Scanner(
            new ClientFactory(new StubHttpClient([$response])),
            new Logger($this->db),
            $config + ['api_key' => 'k_demo'],
        );

        return $scanner->checkContent('hello', 'com_content.article', null);
    }

    /**
     * @return array<int, string>
     */
    private function deletes(): array
    {
        return array_values(array_filter(
            $this->db->statements,
            static fn (string $sql): bool => str_starts_with($sql, 'DELETE')
        ));
    }
}
