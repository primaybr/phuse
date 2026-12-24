<?php

declare(strict_types=1);

namespace Tests\Core\Http;

use Core\Http\SessionConfiguration;
use PHPUnit\Framework\TestCase;

final class SessionConfigurationTest extends TestCase
{
    public function testConfiguredLifetimeKeepsAuthenticatedSessionsForThirtyDays(): void
    {
        $this->assertSame(2592000, SessionConfiguration::lifetimeSeconds('2592000'));
    }

    public function testInvalidLifetimeFallsBackToTheThirtyDayDefault(): void
    {
        $this->assertSame(2592000, SessionConfiguration::lifetimeSeconds('not-a-number'));
        $this->assertSame(2592000, SessionConfiguration::lifetimeSeconds('0'));
    }

    public function testOnlyFileSessionsNeedAFilesystemSavePath(): void
    {
        $this->assertTrue(SessionConfiguration::usesFilesystemHandler('files'));
        $this->assertFalse(SessionConfiguration::usesFilesystemHandler('redis'));
        $this->assertFalse(SessionConfiguration::usesFilesystemHandler('user'));
    }

    public function testDatabaseSessionsAreRecognizedAsADurableProductionDriver(): void
    {
        $this->assertSame('database', SessionConfiguration::driver('database'));
        $this->assertTrue(SessionConfiguration::isDurableDriver('database'));
        $this->assertFalse(SessionConfiguration::isDurableDriver('files'));
    }

    public function testOnlyProductionRequiresADurableSessionStore(): void
    {
        $this->assertTrue(SessionConfiguration::requiresDurableStore('production'));
        $this->assertFalse(SessionConfiguration::requiresDurableStore('testing'));
    }
}
