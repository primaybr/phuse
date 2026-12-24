<?php

declare(strict_types=1);

namespace Tests\Core\Http;

use Core\Http\Session;
use PHPUnit\Framework\TestCase;

final class SessionIntegrityTest extends TestCase
{
    protected function setUp(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_destroy();
        }
        $_SESSION = [];
        \Core\Http\Client::clearIpCache();
        $_SERVER['HTTP_USER_AGENT'] = 'ExampleClient/1.0 (Linux)';
        $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
    }

    protected function tearDown(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_destroy();
        }
        $_SESSION = [];
        \Core\Http\Client::clearIpCache();
    }

    public function testChangedUserAgentResetsTheSession(): void
    {
        // 1. Existing active session
        $_SESSION['user_agent'] = 'ExampleClient/1.0 (Linux)';
        $_SESSION['ip_address'] = '127.0.0.1';
        $_SESSION['site_user_id'] = 'user-uuid-123';

        // 2. Different client (e.g. desktop Chrome or curl) presents the cookie
        $_SERVER['HTTP_USER_AGENT'] = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 Chrome/128.0';
        $session = new Session();

        // Instead of throwing a fatal 500 RuntimeException, session self-heals by resetting auth data
        $userId = $session->get('site_user_id');
        $this->assertNull($userId);
        $this->assertSame('Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 Chrome/128.0', $_SESSION['user_agent']);
    }

    public function testIpAddressChangeUpdatesSessionIpInPlace(): void
    {
        $_SESSION['user_agent'] = 'ExampleClient/1.0 (Linux)';
        $_SESSION['ip_address'] = '198.51.100.1';
        $_SESSION['site_user_id'] = 'user-uuid-123';

        // Client switches to a new IP
        $_SERVER['HTTP_USER_AGENT'] = 'ExampleClient/1.0 (Linux)';
        $_SERVER['REMOTE_ADDR'] = '203.0.113.5';

        $session = new Session();

        $this->assertSame('user-uuid-123', $session->get('site_user_id'));
        $this->assertSame('203.0.113.5', $_SESSION['ip_address']);
    }

    public function testSetWorksWhenTheSessionSuperglobalIsMissing(): void
    {
        unset($_SESSION);

        $session = new Session();

        $this->assertTrue($session->set('key', 'value'));
        $this->assertSame('value', $_SESSION['key']);
    }
}
