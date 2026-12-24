<?php

declare(strict_types=1);

namespace Tests\Core\Database;

use Core\Database\Drivers\PgSQL;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PgSQLStatementTimeoutTest extends TestCase
{
    #[DataProvider('cases')]
    public function testTimeoutOnlyAppliesToConfiguredPublicWebRequests(
        string $sapi,
        string $uri,
        string|false $configured,
        ?string $expected
    ): void {
        $this->assertSame($expected, PgSQL::webStatementTimeout($sapi, $uri, $configured));
    }

    public static function cases(): array
    {
        return [
            'not configured'       => ['fpm-fcgi', '/blog', false, null],
            'seconds'              => ['fpm-fcgi', '/blog', '10s', '10s'],
            'bare milliseconds'    => ['fpm-fcgi', '/blog?page=2', '2500', '2500'],
            'cli'                  => ['cli', '/blog', '10s', null],
            'admin'                => ['fpm-fcgi', '/admin', '10s', null],
            'admin in a subfolder' => ['fpm-fcgi', '/site/admin/posts', '10s', null],
            'admin only as prefix' => ['fpm-fcgi', '/administration-tips', '10s', '10s'],
            'SQL in the value'     => ['fpm-fcgi', '/blog', "10s'; DROP TABLE x", null],
            'trailing newline'     => ['fpm-fcgi', '/blog', "10s\n", null],
        ];
    }
}
