<?php

declare(strict_types=1);

namespace Tests\Core\Http;

use Core\Http\MarkdownNegotiation;
use PHPUnit\Framework\TestCase;

class MarkdownNegotiationTest extends TestCase
{
    public function testPublicGetExplicitlyAcceptingMarkdownIsSelected(): void
    {
        $acceptHeaders = [
            'text/markdown',
            'TEXT/MARKDOWN',
            'text/html, text/markdown',
            'text/html;q=0.9, text/markdown; charset=utf-8; q=0.7',
            'application/json;q=1, text/markdown;q=0.001',
        ];

        foreach ($acceptHeaders as $accept) {
            self::assertTrue(MarkdownNegotiation::isRequested([
                'REQUEST_METHOD' => 'GET',
                'REQUEST_URI' => '/products/example?sort=price',
                'HTTP_ACCEPT' => $accept,
            ]), $accept);
        }
    }

    public function testImplicitOrDisabledMarkdownFallsBackToHtml(): void
    {
        $acceptHeaders = [
            null,
            '',
            '*/*',
            'text/*',
            'text/html, application/xhtml+xml',
            'text/markdown;q=0',
            'text/markdown;q=0.000',
            'text/markdown;q=invalid',
            'text/markdown;q=1.1',
        ];

        foreach ($acceptHeaders as $accept) {
            $server = [
                'REQUEST_METHOD' => 'GET',
                'REQUEST_URI' => '/products/example',
            ];
            if ($accept !== null) {
                $server['HTTP_ACCEPT'] = $accept;
            }

            self::assertFalse(MarkdownNegotiation::isRequested($server), (string) $accept);
        }
    }

    public function testPrivateAndOperationalPathsAreExcluded(): void
    {
        foreach ([
            '/admin', '/admin/login', '/api', '/api/v1/posts', '/setup', '/setup/back', '/health', '/id/admin/login',
            '/sitemap.xml', '/robots.txt', '/llms.txt', '/blog/feed.rss', '/blog/feed.rst',
        ] as $uri) {
            self::assertFalse(MarkdownNegotiation::isRequested([
                'REQUEST_METHOD' => 'GET',
                'REQUEST_URI' => $uri . '?probe=1',
                'HTTP_ACCEPT' => 'text/markdown',
            ]), $uri);
        }
    }

    public function testExclusionUsesPathBoundaries(): void
    {
        self::assertTrue(MarkdownNegotiation::isRequested([
            'REQUEST_METHOD' => 'GET',
            'REQUEST_URI' => '/administrator-guide',
            'HTTP_ACCEPT' => 'text/markdown',
        ]));
    }

    public function testNonGetRequestsAreExcluded(): void
    {
        foreach (['POST', 'PUT', 'PATCH', 'DELETE', 'HEAD'] as $method) {
            self::assertFalse(MarkdownNegotiation::isRequested([
                'REQUEST_METHOD' => $method,
                'REQUEST_URI' => '/products/example',
                'HTTP_ACCEPT' => 'text/markdown',
            ]), $method);
        }
    }
}
