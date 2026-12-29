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
use Spamtroll\Joomla\Tests\Support\InMemoryDatabase;
use Spamtroll\Joomla\Tests\Support\QuotaLogMemoryDatabase;
use Spamtroll\Joomla\Tests\Support\StubHttpClient;
use Spamtroll\Sdk\Http\HttpResponse;
use Spamtroll\Sdk\Response\CheckSpamResponse;

/**
 * Concurrency contract for the quota accounting in {@see Scanner}: every
 * increment must be a single atomic INSERT into the plugin's own log
 * table — never a read-modify-write of the shared `#__extensions`
 * params row — so concurrent increments cannot lose each other and a
 * concurrent admin config save is neither wiped nor wipes.
 */
final class ScannerQuotaTest extends TestCase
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

    public function testConcurrentIncrementAndAdminSaveLoseNothing(): void
    {
        $this->db->extensionParamsJson = json_encode(['api_key' => 'k_before', 'timeout' => 5]);

        // Worst-case interleaving: a second request's increment plus an
        // admin config save land after this request computed its write
        // but before that write lands.
        $db = $this->db;
        $this->db->onBeforeInsert = static function () use ($db): void {
            Scanner::recordQuotaSkipped(self::quotaResponse(['current' => 199, 'limit' => 200]));
            $db->extensionParamsJson = json_encode(['api_key' => 'k_admin', 'timeout' => 9]);
        };

        Scanner::recordQuotaSkipped(self::quotaResponse(['current' => 200, 'limit' => 200]));

        self::assertCount(2, $db->logRows, 'both increments must land: no lost update');
        self::assertSame(
            json_encode(['api_key' => 'k_admin', 'timeout' => 9]),
            $db->extensionParamsJson,
            'the quota path must not overwrite the concurrent admin save'
        );

        for ($i = 0; $i < 50; $i++) {
            Scanner::recordQuotaSkipped(self::quotaResponse([]));
        }

        foreach ($db->statements as $statement) {
            self::assertStringStartsWith('INSERT INTO', $statement, 'every quota write must be a lone INSERT');
            self::assertStringNotContainsStringIgnoringCase(
                'extensions',
                $statement,
                'the quota path must never touch the shared params row'
            );
        }

        $stats = Scanner::getQuotaSkippedStats(7);

        self::assertSame(52, $stats['total'], 'all 52 increments must be counted');
        self::assertSame(52, $stats['today']);
        self::assertSame(['current' => 200, 'limit' => 200], $stats['last_usage']);
        self::assertGreaterThan(0, $stats['last_at']);
    }

    public function testStatsAggregateWindowAndIgnoreUnrelatedRows(): void
    {
        $now = time();
        $this->db->logRows = [
            self::quotaRow($now - 100, ['current' => 10, 'limit' => 200], $now - 100),
            self::quotaRow($now - 50, ['current' => 11, 'limit' => 200], $now - 50),
            // Same-second tie: the later row must win.
            self::quotaRow($now - 50, ['current' => 12, 'limit' => 200], $now - 50),
            self::quotaRow($now - 2 * 86400, [], $now - 2 * 86400),
            self::quotaRow($now - 10 * 86400, ['current' => 1, 'limit' => 200], $now - 10 * 86400),
            [
                'created' => gmdate('Y-m-d H:i:s', $now - 60),
                'source' => 'generic',
                'status' => 'blocked',
                'score' => '1',
                'content_hash' => 'abc',
                'ip' => '',
                'email' => '',
                'username' => '',
                'symbols' => '[]',
            ],
            [
                'created' => gmdate('Y-m-d H:i:s', $now - 70),
                'source' => 'quota',
                'status' => 'skipped',
                'score' => '0',
                'content_hash' => '',
                'ip' => '',
                'email' => '',
                'username' => '',
                'symbols' => 'not-json{{{',
            ],
        ];

        $stats = Scanner::getQuotaSkippedStats(7);

        $expectedDays = [];
        foreach ([$now - 100, $now - 50, $now - 50, $now - 2 * 86400, $now - 70] as $timestamp) {
            $day = gmdate('Y-m-d', $timestamp);
            $expectedDays[$day] = ($expectedDays[$day] ?? 0) + 1;
        }
        ksort($expectedDays);

        self::assertSame(array_sum($expectedDays), $stats['total'], 'only in-window quota rows count');
        self::assertSame($expectedDays, $stats['days']);
        self::assertSame($expectedDays[gmdate('Y-m-d')] ?? 0, $stats['today']);
        self::assertSame(['current' => 12, 'limit' => 200], $stats['last_usage'], 'newest usage block wins');
        self::assertSame($now - 50, $stats['last_at']);

        $wide = Scanner::getQuotaSkippedStats(30);
        self::assertSame($stats['total'] + 1, $wide['total'], 'a wider window picks up the older row');
    }

    public function testQuotaExceededScanFailsOpenAndRecords(): void
    {
        $http = new StubHttpClient([
            new HttpResponse(402, json_encode([
                'success' => false,
                'error' => [
                    'code' => 'QUOTA_EXCEEDED',
                    'usage' => ['current' => 200, 'limit' => 200, 'plan' => 'free'],
                ],
            ]) ?: '{}'),
        ]);
        $scanner = new Scanner(new ClientFactory($http), new Logger(new InMemoryDatabase()), [
            'api_key' => 'k_demo',
            'enable_content_check' => 1,
        ]);

        $decision = $scanner->checkContent('hello', 'com_content.article', null);

        self::assertSame(Decision::ALLOW, $decision->action, 'quota exhaustion must fail open');
        self::assertCount(1, $this->db->logRows, 'the 402 scan must record one quota row');

        $stats = Scanner::getQuotaSkippedStats(7);
        self::assertSame(1, $stats['total']);
        self::assertSame(['current' => 200, 'limit' => 200, 'plan' => 'free'], $stats['last_usage']);
    }

    public function testStorageFailureStaysFailOpen(): void
    {
        $container = new Container();
        $container->set(DatabaseInterface::class, new class () implements DatabaseInterface {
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
        });
        Factory::$container = $container;

        Scanner::recordQuotaSkipped(self::quotaResponse(['current' => 1]));

        self::assertSame(
            ['total' => 0, 'today' => 0, 'days' => [], 'last_usage' => [], 'last_at' => 0],
            Scanner::getQuotaSkippedStats(7),
            'a dead database must yield the canonical empty shape, never an exception'
        );
    }

    /**
     * @param array<string, mixed> $usage
     */
    private static function quotaResponse(array $usage): CheckSpamResponse
    {
        return new CheckSpamResponse(false, 402, [
            'error' => ['code' => 'QUOTA_EXCEEDED', 'usage' => $usage],
        ]);
    }

    /**
     * @param array<string, mixed> $usage
     *
     * @return array<string, string>
     */
    private static function quotaRow(int $createdAt, array $usage, int $recordedAt): array
    {
        return [
            'created' => gmdate('Y-m-d H:i:s', $createdAt),
            'source' => 'quota',
            'status' => 'skipped',
            'score' => '0',
            'content_hash' => '',
            'ip' => '',
            'email' => '',
            'username' => '',
            'symbols' => json_encode(['at' => $recordedAt, 'usage' => $usage]) ?: '{}',
        ];
    }
}
