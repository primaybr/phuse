<?php

declare(strict_types=1);

namespace Tests\Core\Http;

use Core\Http\MarkdownResponseTransformer;
use PHPUnit\Framework\TestCase;

class MarkdownResponseTransformerTest extends TestCase
{
    public function testTransformsDeclaredHtmlAndBuildsRepresentationHeaders(): void
    {
        $result = (new MarkdownResponseTransformer())->transform(
            '<html><body><main><h1>Product</h1></main></body></html>',
            200,
            [
                'Content-Type: text/html; charset=utf-8',
                'Vary: Accept-Encoding',
                'Content-Length: 59',
                'ETag: "page-1"',
            ]
        );

        self::assertSame([
            'body' => "# Product\n",
            'headers' => [
                'Content-Type' => 'text/markdown; charset=utf-8',
                'Vary' => 'Accept-Encoding, Accept',
                'X-Markdown-Tokens' => '3',
            ],
            'remove' => [
                'Content-Length',
                'Content-Encoding',
                'Content-Range',
                'Transfer-Encoding',
                'ETag',
                'Last-Modified',
            ],
        ], $result);
    }

    public function testInfersHtmlOnlyWhenContentTypeIsAbsent(): void
    {
        $transformer = new MarkdownResponseTransformer();

        self::assertSame("# Product\n", $transformer->transform(
            '<!doctype html><html><body><main><h1>Product</h1></main></body></html>',
            404,
            []
        )['body'] ?? null);

        self::assertNull($transformer->transform(
            '<html><body><h1>Not JSON</h1></body></html>',
            200,
            ['Content-Type: application/json']
        ));
    }

    public function testMergesVaryWithoutDuplicatingAccept(): void
    {
        $transformer = new MarkdownResponseTransformer();
        $html = '<main><h1>Product</h1></main>';

        self::assertSame('Origin, ACCEPT', $transformer->transform(
            $html,
            200,
            ['Vary: Origin, ACCEPT']
        )['headers']['Vary'] ?? null);

        self::assertSame('*', $transformer->transform(
            $html,
            200,
            ['Vary: *']
        )['headers']['Vary'] ?? null);
    }

    public function testSkipsBodiesThatMustRemainUnchanged(): void
    {
        $transformer = new MarkdownResponseTransformer();

        $cases = [
            ['', 200, ['Content-Type: text/html']],
            ['{"ok":true}', 200, ['Content-Type: application/json']],
            ['<html><body>Redirecting</body></html>', 302, ['Content-Type: text/html']],
            ['<html><body>None</body></html>', 204, ['Content-Type: text/html']],
            ['<html><body>Cached</body></html>', 304, ['Content-Type: text/html']],
        ];

        foreach ($cases as [$body, $status, $headers]) {
            self::assertNull($transformer->transform($body, $status, $headers), (string) $status);
        }
    }
}
