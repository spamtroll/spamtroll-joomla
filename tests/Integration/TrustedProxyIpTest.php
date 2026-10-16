<?php

declare(strict_types=1);

namespace Spamtroll\Joomla\Tests\Integration;

use Joomla\CMS\Application\CMSApplicationInterface;
use Joomla\CMS\Event\User\BeforeSaveEvent as UserBeforeSaveEvent;
use Joomla\CMS\Factory;
use Joomla\Event\Dispatcher;
use Joomla\Plugin\System\Spamtroll\Extension\Spamtroll;
use Joomla\Plugin\System\Spamtroll\Service\ClientFactory;
use Joomla\Plugin\System\Spamtroll\Service\Logger;
use Joomla\Plugin\System\Spamtroll\Service\Scanner;
use PHPUnit\Framework\TestCase;
use Spamtroll\Joomla\Tests\Support\InMemoryDatabase;
use Spamtroll\Sdk\Http\HttpClientInterface;
use Spamtroll\Sdk\Http\HttpResponse;

/**
 * Drives the plugin through the real dispatcher and captures the IP address
 * the scanner actually sends to the API.
 *
 * Forwarded headers (`X-Forwarded-For`, `X-Real-IP`, `CF-Connecting-IP`) are
 * only honoured when Joomla's own Global Configuration flag
 * `behind_loadbalancer` says the site sits behind a trusted proxy — anyone
 * can send those headers, so reading them unconditionally would let a
 * spammer pick their own IP. Everything else falls back to `REMOTE_ADDR`.
 */
final class TrustedProxyIpTest extends TestCase
{
    /** @var array<string, string> */
    private array $serverBackup = [];

    protected function tearDown(): void
    {
        foreach (['REMOTE_ADDR', 'HTTP_X_FORWARDED_FOR', 'HTTP_X_REAL_IP', 'HTTP_CF_CONNECTING_IP'] as $name) {
            unset($_SERVER[$name]);

            if (isset($this->serverBackup[$name])) {
                $_SERVER[$name] = $this->serverBackup[$name];
            }
        }
        $this->serverBackup = [];

        Factory::$application = null;
    }

    public function testRemoteAddrIsUsedWhenNotBehindProxy(): void
    {
        $http = $this->capturingClient();
        $this->dispatchRegistration($http, false, [
            'REMOTE_ADDR' => '192.0.2.10',
            'HTTP_X_FORWARDED_FOR' => '203.0.113.7',
        ]);

        self::assertSame('192.0.2.10', $this->sentIp($http));
    }

    public function testForwardedChainIsResolvedBehindTrustedProxy(): void
    {
        $http = $this->capturingClient();
        $this->dispatchRegistration($http, true, [
            'REMOTE_ADDR' => '10.0.0.1',
            'HTTP_X_FORWARDED_FOR' => '203.0.113.7, 10.0.0.1',
        ]);

        self::assertSame('203.0.113.7', $this->sentIp($http));
    }

    public function testConnectingIpWinsOverForwardedChain(): void
    {
        $http = $this->capturingClient();
        $this->dispatchRegistration($http, true, [
            'REMOTE_ADDR' => '10.0.0.1',
            'HTTP_CF_CONNECTING_IP' => '198.51.100.9',
            'HTTP_X_FORWARDED_FOR' => '203.0.113.7, 10.0.0.1',
        ]);

        self::assertSame('198.51.100.9', $this->sentIp($http));
    }

    public function testInvalidForwardedIpFallsBackToRemoteAddr(): void
    {
        $http = $this->capturingClient();
        $this->dispatchRegistration($http, true, [
            'REMOTE_ADDR' => '192.0.2.10',
            'HTTP_X_FORWARDED_FOR' => 'not-an-ip',
        ]);

        self::assertSame('192.0.2.10', $this->sentIp($http));
    }

    /**
     * @param array<string, string> $server
     */
    private function dispatchRegistration(CapturingHttpClient $http, bool $behindProxy, array $server): void
    {
        foreach (['REMOTE_ADDR', 'HTTP_X_FORWARDED_FOR', 'HTTP_X_REAL_IP', 'HTTP_CF_CONNECTING_IP'] as $name) {
            if (isset($_SERVER[$name]) && !isset($this->serverBackup[$name])) {
                $this->serverBackup[$name] = (string) $_SERVER[$name];
            }
            unset($_SERVER[$name]);
        }
        foreach ($server as $name => $value) {
            $_SERVER[$name] = $value;
        }

        $app = new ProxyAwareApplication();
        $app->config['behind_loadbalancer'] = $behindProxy ? '1' : '0';
        Factory::$application = $app;

        $scanner = new Scanner(new ClientFactory($http), new Logger(new InMemoryDatabase()), [
            'api_key' => 'k_demo',
            'spam_threshold' => 0.70,
            'suspicious_threshold' => 0.40,
            'action_blocked' => 'block',
            'enable_user_check' => 1,
            'enable_content_check' => 1,
        ]);

        $plugin = new Spamtroll(null, ['params' => '{}']);
        $plugin->setScanner($scanner);

        $dispatcher = new Dispatcher();
        $dispatcher->addSubscriber($plugin);
        $dispatcher->dispatch('onUserBeforeSave', new UserBeforeSaveEvent('onUserBeforeSave', [
            'subject' => [],
            'isNew' => true,
            'data' => ['username' => 'alice', 'email' => 'alice@example.com'],
        ]));
    }

    private function capturingClient(): CapturingHttpClient
    {
        return new CapturingHttpClient();
    }

    private function sentIp(CapturingHttpClient $http): ?string
    {
        self::assertNotSame([], $http->bodies, 'the scan must have reached the API');

        $data = json_decode($http->bodies[0], true);

        return is_array($data) && isset($data['ip_address']) && is_string($data['ip_address'])
            ? $data['ip_address']
            : null;
    }
}

/**
 * Records request bodies while answering every scan as safe.
 */
final class CapturingHttpClient implements HttpClientInterface
{
    /** @var array<int, string> */
    public array $bodies = [];

    public function send(string $method, string $url, array $headers, ?string $body, int $timeout): HttpResponse
    {
        unset($method, $url, $headers, $timeout);
        $this->bodies[] = (string) $body;

        return new HttpResponse(200, json_encode([
            'success' => true,
            'data' => [
                'status' => 'safe',
                'spam_score' => 1.0,
                'symbols' => [],
            ],
        ]) ?: '{}');
    }
}

/**
 * Application double that, unlike the recording one, also exposes Joomla
 * Global Configuration through `get()` — including `behind_loadbalancer`.
 */
final class ProxyAwareApplication implements CMSApplicationInterface
{
    /** @var array<string, mixed> */
    public array $config = [];

    /** @var array<int, array{0: string, 1: string}> */
    public array $messages = [];

    /**
     * @param mixed $default
     *
     * @return mixed
     */
    public function get(string $key, $default = null)
    {
        return $this->config[$key] ?? $default;
    }

    public function enqueueMessage(string $msg, string $type = 'info'): void
    {
        $this->messages[] = [$msg, $type];
    }
}
