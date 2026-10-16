<?php

declare(strict_types=1);

namespace Joomla\Plugin\System\Spamtroll\Service;

use Spamtroll\Sdk\Client;
use Spamtroll\Sdk\ClientConfig;
use Spamtroll\Sdk\Http\HttpClientInterface;

/**
 * Builds a configured Spamtroll SDK {@see Client}.
 *
 * The plugin re-creates a client per scan so it can pick up configuration
 * changes without requiring a server restart, but the underlying HTTP
 * adapter is always the shared {@see JoomlaHttpClient} instance registered
 * with the DI container.
 */
final class ClientFactory
{
    /**
     * Attempts for one synchronous save-path scan. Always 1: the scan runs
     * inside `onBeforeSave`, where the fallback is "let the save through"
     * anyway, so a second attempt cannot change the outcome — it only keeps
     * the visitor (and the database transaction) waiting.
     */
    public const SAVE_PATH_MAX_RETRIES = 1;

    /**
     * Backoff between save-path attempts. Always 0 ms (see above).
     */
    public const SAVE_PATH_RETRY_BASE_DELAY_MS = 0;

    private HttpClientInterface $http;

    public function __construct(HttpClientInterface $http)
    {
        $this->http = $http;
    }

    public function create(string $apiKey, string $baseUrl, int $timeout): Client
    {
        // Single attempt, no backoff. The SDK defaults (3 attempts with a
        // 500 ms escalating sleep) turn one slow backend into ~91 s of
        // synchronous `onBeforeSave` latency at the maximum 30 s timeout
        // (30 + 0.5 + 30 + 1.0 + 30) before the fail-open path is reached.
        // Retrying is a batch-job strategy; on a path a human is waiting on,
        // the scan budget is one timeout, then fail open fast.
        $config = new ClientConfig(
            $baseUrl !== '' ? $baseUrl : ClientConfig::DEFAULT_BASE_URL,
            $timeout,
            self::SAVE_PATH_MAX_RETRIES,
            self::SAVE_PATH_RETRY_BASE_DELAY_MS,
            'spamtroll-joomla/0.1.1',
            ClientConfig::DEFAULT_SCORE_DENOMINATOR,
        );

        return new Client($apiKey, $config, $this->http);
    }
}
