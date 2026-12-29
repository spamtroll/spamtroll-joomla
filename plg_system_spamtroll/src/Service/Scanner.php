<?php

declare(strict_types=1);

namespace Joomla\Plugin\System\Spamtroll\Service;

use Joomla\CMS\Log\Log;
use Spamtroll\Sdk\Exception\SpamtrollException;
use Spamtroll\Sdk\Request\CheckSpamRequest;
use Throwable;

/**
 * Scanner orchestrates a single Spamtroll API call and maps the response into
 * a {@see Decision}.
 *
 * Fail-open contract: every code path that does not return an explicit
 * {@see Decision::BLOCK} verdict — including missing API key, unconfigured
 * thresholds, network errors, malformed responses or unhandled exceptions —
 * MUST produce {@see Decision::allow()}. The Spamtroll integration policy
 * forbids blocking legitimate traffic when the API is unavailable.
 *
 * By default the API `status` decides (`blocked` / `suspicious` / `safe`).
 * The local `spam_threshold` / `suspicious_threshold` cut-offs are only used
 * when the `override_thresholds` option is enabled. A response without a
 * verdict (for example a 200 carrying HTML or JSON with no `status`) is a
 * skipped scan: fail-open, no audit row and no success recorded for the
 * circuit breaker.
 */
final class Scanner
{
    public const SOURCE_REGISTRATION = CheckSpamRequest::SOURCE_REGISTRATION;
    public const SOURCE_COMMENT = CheckSpamRequest::SOURCE_COMMENT;
    public const SOURCE_GENERIC = CheckSpamRequest::SOURCE_GENERIC;

    /**
     * Consecutive failed scans before the circuit opens and the synchronous
     * path stops paying for an outage it already knows about. A single
     * timeout is ordinary internet weather; three in a row is an outage.
     */
    private const CIRCUIT_FAILURE_THRESHOLD = 3;

    /**
     * How long an open circuit short-circuits scans, in seconds.
     */
    private const CIRCUIT_COOLDOWN_SECONDS = 300;

    private ClientFactory $clientFactory;

    private Logger $logger;

    /** @var array<string, mixed> */
    private array $config;

    private int $consecutiveFailures = 0;

    private ?int $circuitOpenUntil = null;

    /**
     * @param array<string, mixed> $config
     */
    public function __construct(ClientFactory $clientFactory, Logger $logger, array $config)
    {
        $this->clientFactory = $clientFactory;
        $this->logger = $logger;
        $this->config = $config;
    }

    public function checkUserRegistration(string $username, string $email, ?string $ip): Decision
    {
        if ((int) ($this->config['enable_user_check'] ?? 1) !== 1) {
            return Decision::allow();
        }

        $content = trim($username . "\n" . $email);
        if ($content === '') {
            return Decision::allow();
        }

        return $this->scan($content, self::SOURCE_REGISTRATION, $ip, $username !== '' ? $username : null, $email !== '' ? $email : null);
    }

    /**
     * Scan generic content (article, comment, contact submission).
     *
     * `$context` is the Joomla context string (e.g. `com_content.article`)
     * and is currently used only for the source mapping.
     */
    public function checkContent(string $content, string $context, ?string $ip, ?string $username = null, ?string $email = null): Decision
    {
        if ((int) ($this->config['enable_content_check'] ?? 1) !== 1) {
            return Decision::allow();
        }

        $content = trim($content);
        if ($content === '') {
            return Decision::allow();
        }

        $source = $this->mapContextToSource($context);

        return $this->scan($content, $source, $ip, $username, $email);
    }

    private function scan(string $content, string $source, ?string $ip, ?string $username, ?string $email): Decision
    {
        $apiKey = (string) ($this->config['api_key'] ?? '');
        if ($apiKey === '') {
            // No API key configured → fail-open, but don't even hit the network.
            return Decision::allow();
        }

        $apiUrl = (string) ($this->config['api_url'] ?? '');
        $timeout = (int) ($this->config['timeout'] ?? 5);

        // A short circuit costs nothing and saves the visitor the full
        // budget. While the backend is down every request gets the same
        // fail-open answer, so repeating the round trip only slows the
        // submission down. Process-local: it bounds repeated failure cost
        // within this request/worker, not across requests.
        if ($this->isCircuitOpen()) {
            Log::add('Circuit open — scan skipped, allowing content through', Log::WARNING, 'spamtroll');
            return Decision::allow();
        }

        try {
            $client = $this->clientFactory->create($apiKey, $apiUrl, $timeout);
            $request = new CheckSpamRequest(
                $content,
                $source,
                $ip !== null && $ip !== '' ? $ip : null,
                $username !== null && $username !== '' ? $username : null,
                $email !== null && $email !== '' ? $email : null,
            );
            $response = $client->checkSpam($request);

            // Quota exhausted — record locally for the admin panel and
            // let the message through. The user's plan ran out, the
            // content itself wasn't judged. A billing response is not a
            // successful scan and must not reset the circuit breaker.
            if ($response->httpCode === 402) {
                self::recordQuotaSkipped($response);
                $this->safePrune();
                return Decision::allow();
            }

            if (!$response->success) {
                Log::add(
                    'API returned error: ' . ($response->error ?? 'unknown'),
                    Log::WARNING,
                    'spamtroll'
                );
                return Decision::allow();
            }

            // A 200 without a verdict (HTML from a proxy, an empty body, a
            // payload with no `status`) is not a scan at all: fail open
            // without auditing it as `safe` and without resetting the
            // breaker. The SDK's getStatus() falls back to `safe` in that
            // case, so the raw payload is checked first.
            $status = $this->verdictStatus($response);
            if ($status === null) {
                Log::add(
                    'API returned HTTP ' . $response->httpCode . ' without a scan verdict — allowing content through',
                    Log::WARNING,
                    'spamtroll'
                );
                return Decision::allow();
            }

            $score = $response->getSpamScore();

            if ($this->usesThresholdOverride()) {
                $action = $this->determineAction($score);
                $status = $this->determineStatus($score);
            } else {
                $action = $this->actionForStatus($status);
            }

            $symbols = $response->getSymbols();

            $decision = new Decision($action, $status, $score, $symbols);

            // Only a response that actually classified the content counts
            // as a success for the circuit breaker.
            $this->recordSuccess();
        } catch (SpamtrollException $e) {
            $this->recordFailure();
            Log::add('SDK exception during scan: ' . $e->getMessage(), Log::WARNING, 'spamtroll');
            return Decision::allow();
        } catch (Throwable $e) {
            $this->recordFailure();
            Log::add('Unexpected error during scan: ' . $e->getMessage(), Log::WARNING, 'spamtroll');
            return Decision::allow();
        }

        // Outside the verdict try on purpose: audit logging must never be
        // able to flip a BLOCK into an allow. Logger::record() already
        // swallows internally; safeLog() makes the guarantee structural so
        // a future logger cannot turn bookkeeping into a lost veto.
        $this->safeLog(
            $source,
            $decision->status,
            $decision->score,
            hash('sha256', $content),
            $ip,
            $email,
            $username,
            $decision->symbols,
        );
        $this->safePrune();

        return $decision;
    }

    /**
     * Writes one audit row, never letting a storage failure reach the
     * caller or disturb the verdict computed above.
     *
     * @param array<int, string> $symbols
     */
    private function safeLog(
        string $source,
        string $status,
        float $score,
        string $contentHash,
        ?string $ip,
        ?string $email,
        ?string $username,
        array $symbols,
    ): void {
        try {
            $this->logger->record(
                $source,
                $status,
                $score,
                $contentHash,
                $ip,
                $email,
                $username,
                $symbols,
            );
        } catch (Throwable $e) {
            Log::add('Failed to record scan log entry: ' . $e->getMessage(), Log::WARNING, 'spamtroll');
        }
    }

    /**
     * Applies `log_retention_days` (default 30, 0 keeps everything) after a
     * log write. Like {@see self::safeLog()}, it can never reach the caller.
     */
    private function safePrune(): void
    {
        try {
            $days = $this->config['log_retention_days'] ?? 30;
            $this->logger->pruneIfDue(is_numeric($days) ? (int) $days : 30);
        } catch (Throwable $e) {
            Log::add('Failed to prune the scan log: ' . $e->getMessage(), Log::WARNING, 'spamtroll');
        }
    }

    private function isCircuitOpen(): bool
    {
        return $this->circuitOpenUntil !== null && $this->circuitOpenUntil > time();
    }

    private function recordSuccess(): void
    {
        $this->consecutiveFailures = 0;
        $this->circuitOpenUntil = null;
    }

    private function recordFailure(): void
    {
        $this->consecutiveFailures++;

        if ($this->consecutiveFailures >= self::CIRCUIT_FAILURE_THRESHOLD) {
            $this->circuitOpenUntil = time() + self::CIRCUIT_COOLDOWN_SECONDS;
        }
    }

    private function usesThresholdOverride(): bool
    {
        return filter_var($this->config['override_thresholds'] ?? false, FILTER_VALIDATE_BOOLEAN);
    }

    /**
     * The server verdict, or null when the response carried none.
     *
     * The SDK's getStatus() returns `safe` for any payload without a
     * `status`, which is the right fail-open default but indistinguishable
     * from a real safe verdict. Validate the raw payload first so a 200
     * without a classification can be treated as a skipped scan instead.
     */
    private function verdictStatus(\Spamtroll\Sdk\Response\CheckSpamResponse $response): ?string
    {
        $data = $response->data;
        $payload = $data;

        if (($data['success'] ?? null) === true && isset($data['data']) && is_array($data['data'])) {
            $payload = $data['data'];
        } elseif (isset($data['data']) && is_array($data['data'])) {
            $payload = $data['data'];
        }

        $rawStatus = $payload['status'] ?? null;
        if (!is_string($rawStatus) || !$this->isKnownStatus($rawStatus)) {
            return null;
        }

        $status = $response->getStatus();

        return $this->isKnownStatus($status) ? $status : null;
    }

    private function isKnownStatus(string $status): bool
    {
        return in_array($status, [
            Decision::STATUS_BLOCKED,
            Decision::STATUS_SUSPICIOUS,
            Decision::STATUS_SAFE,
        ], true);
    }

    private function actionForStatus(string $status): string
    {
        if ($status === Decision::STATUS_BLOCKED) {
            $action = (string) ($this->config['action_blocked'] ?? Decision::BLOCK);
            return $action === 'queue' ? Decision::MODERATE : Decision::BLOCK;
        }

        if ($status === Decision::STATUS_SUSPICIOUS) {
            return Decision::MODERATE;
        }

        return Decision::ALLOW;
    }

    private function determineAction(float $score): string
    {
        $spamThreshold = (float) ($this->config['spam_threshold'] ?? 0.70);
        $suspiciousThreshold = (float) ($this->config['suspicious_threshold'] ?? 0.40);

        if ($score >= $spamThreshold) {
            $action = (string) ($this->config['action_blocked'] ?? Decision::BLOCK);
            return $action === 'queue' ? Decision::MODERATE : Decision::BLOCK;
        }

        if ($score >= $suspiciousThreshold) {
            return Decision::MODERATE;
        }

        return Decision::ALLOW;
    }

    private function determineStatus(float $score): string
    {
        $spamThreshold = (float) ($this->config['spam_threshold'] ?? 0.70);
        $suspiciousThreshold = (float) ($this->config['suspicious_threshold'] ?? 0.40);

        if ($score >= $spamThreshold) {
            return Decision::STATUS_BLOCKED;
        }

        if ($score >= $suspiciousThreshold) {
            return Decision::STATUS_SUSPICIOUS;
        }

        return Decision::STATUS_SAFE;
    }

    private function mapContextToSource(string $context): string
    {
        if ($context === '' || str_starts_with($context, 'com_content')) {
            return self::SOURCE_GENERIC;
        }
        if (str_contains($context, 'comment') || str_contains($context, 'jcomments')) {
            return self::SOURCE_COMMENT;
        }
        if (str_contains($context, 'contact')) {
            return self::SOURCE_GENERIC;
        }
        return self::SOURCE_GENERIC;
    }

    private const QUOTA_TABLE = '#__spamtroll_log';

    private const QUOTA_SOURCE = 'quota';

    private const QUOTA_STATUS_SKIPPED = 'skipped';

    /**
     * Records one quota-exhausted scan as a single INSERT into the
     * plugin's own `#__spamtroll_log` table (source `quota`, status
     * `skipped`) so the plugin admin form can show "X messages skipped
     * because you hit your daily quota — upgrade your plan".
     *
     * A lone INSERT is atomic: concurrent requests serialize inside the
     * database, so increments are never lost and no lock is needed. The
     * shared `#__extensions` params row is neither read nor written
     * here, so a concurrent admin config save can neither wipe a quota
     * increment nor be wiped by one. Old rows age out through the
     * regular log-retention cleanup, which prunes by `created`
     * regardless of status.
     */
    public static function recordQuotaSkipped(\Spamtroll\Sdk\Response\CheckSpamResponse $response): void
    {
        try {
            $db = \Joomla\CMS\Factory::getContainer()->get(\Joomla\Database\DatabaseInterface::class);
            $usage = method_exists($response, 'getQuotaUsage') ? $response->getQuotaUsage() : [];
            $payload = json_encode(['at' => time(), 'usage' => is_array($usage) ? $usage : []]);
            if (!is_string($payload)) {
                $payload = '{"at":0,"usage":[]}';
            }

            $columns = ['created', 'source', 'status', 'score', 'content_hash', 'ip', 'email', 'username', 'symbols'];
            $values = [
                $db->quote(gmdate('Y-m-d H:i:s')),
                $db->quote(self::QUOTA_SOURCE),
                $db->quote(self::QUOTA_STATUS_SKIPPED),
                '0',
                $db->quote(''),
                $db->quote(''),
                $db->quote(''),
                $db->quote(''),
                $db->quote($payload),
            ];

            $query = $db->getQuery(true)
                ->insert($db->quoteName(self::QUOTA_TABLE))
                ->columns(array_map(static function (string $column) use ($db): string {
                    return $db->quoteName($column);
                }, $columns))
                ->values(implode(',', $values));

            $db->setQuery($query)->execute();
        } catch (Throwable $e) {
            // Never let logging break the scan path.
        }
    }

    /**
     * Snapshot of the quota log windowed to the last $days days plus
     * the latest usage block. Always returns the canonical shape so
     * the admin form template can render without null-checks.
     *
     * @return array{total: int, today: int, days: array<string,int>, last_usage: array<string,mixed>, last_at: int}
     */
    public static function getQuotaSkippedStats(int $days = 7): array
    {
        try {
            $db = \Joomla\CMS\Factory::getContainer()->get(\Joomla\Database\DatabaseInterface::class);
            $cutoff = gmdate('Y-m-d H:i:s', time() - max(1, $days) * 86400);
            $query = $db->getQuery(true)
                ->select([$db->quoteName('created'), $db->quoteName('symbols')])
                ->from($db->quoteName(self::QUOTA_TABLE))
                ->where($db->quoteName('status') . ' = ' . $db->quote(self::QUOTA_STATUS_SKIPPED))
                ->where($db->quoteName('created') . ' >= ' . $db->quote($cutoff))
                ->order($db->quoteName('created') . ' ASC, ' . $db->quoteName('id') . ' ASC');
            $rows = $db->setQuery($query)->loadAssocList();
        } catch (Throwable $e) {
            return self::emptyQuotaStats();
        }

        if (!is_array($rows)) {
            return self::emptyQuotaStats();
        }

        /** @var array<string, int> $byDay */
        $byDay = [];
        $lastAt = 0;
        /** @var array<string, mixed> $lastUsage */
        $lastUsage = [];
        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $created = isset($row['created']) && is_string($row['created']) ? $row['created'] : '';
            if ($created === '') {
                continue;
            }
            $day = substr($created, 0, 10);
            $byDay[$day] = ($byDay[$day] ?? 0) + 1;

            // Rows are read oldest-first, so the newest row carrying a
            // usage block wins (a `>=` keeps the later row on same-second
            // ties). Rows without a usage block still count toward the
            // totals but never clear the last-known usage.
            $symbols = isset($row['symbols']) && is_string($row['symbols']) ? json_decode($row['symbols'], true) : null;
            if (!is_array($symbols)) {
                continue;
            }
            $usage = $symbols['usage'] ?? [];
            if (!is_array($usage) || $usage === []) {
                continue;
            }
            $at = isset($symbols['at']) && is_int($symbols['at']) ? $symbols['at'] : 0;
            if ($at >= $lastAt) {
                $lastAt = $at;
                $lastUsage = $usage;
            }
        }

        $today = gmdate('Y-m-d');

        return [
            'total' => (int) array_sum($byDay),
            'today' => $byDay[$today] ?? 0,
            'days' => $byDay,
            'last_usage' => $lastUsage,
            'last_at' => $lastAt,
        ];
    }

    /**
     * @return array{total: int, today: int, days: array<string,int>, last_usage: array<string,mixed>, last_at: int}
     */
    private static function emptyQuotaStats(): array
    {
        return [
            'total' => 0,
            'today' => 0,
            'days' => [],
            'last_usage' => [],
            'last_at' => 0,
        ];
    }
}
