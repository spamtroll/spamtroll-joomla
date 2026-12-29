<?php

declare(strict_types=1);

namespace Spamtroll\Joomla\Tests\Unit;

use Joomla\Plugin\System\Spamtroll\Service\ClientFactory;
use PHPUnit\Framework\TestCase;

final class ClientFactoryTest extends TestCase
{
    public function testUserAgentCarriesTheManifestVersion(): void
    {
        $manifest = simplexml_load_file(__DIR__ . '/../../plg_system_spamtroll/spamtroll.xml');
        self::assertNotFalse($manifest);

        $source = file_get_contents(__DIR__ . '/../../plg_system_spamtroll/src/Service/ClientFactory.php');
        self::assertIsString($source);

        self::assertStringContainsString("'spamtroll-joomla/" . $manifest->version . "'", $source);
    }
}
