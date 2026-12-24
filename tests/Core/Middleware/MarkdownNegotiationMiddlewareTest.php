<?php

declare(strict_types=1);

namespace Tests\Core\Middleware;

use Core\Http\MarkdownResponseTransformer;
use Core\Middleware\MarkdownNegotiationMiddleware;
use Core\Utilities\Text\MarkdownConverter;
use PHPUnit\Framework\TestCase;

class MarkdownNegotiationMiddlewareTest extends TestCase
{
    /** @var array<string, mixed> */
    private array $server;

    protected function setUp(): void
    {
        $this->server = $_SERVER;
        http_response_code(200);
    }

    protected function tearDown(): void
    {
        $_SERVER = $this->server;
        http_response_code(200);
    }

    public function testConvertsSelectedPublicHtmlAndPreservesHandlerResult(): void
    {
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_SERVER['REQUEST_URI'] = '/products/example';
        $_SERVER['HTTP_ACCEPT'] = 'text/markdown';

        ob_start();
        $result = (new MarkdownNegotiationMiddleware())->process(static function (): string {
            echo '<html><body><main><h1>Product</h1></main></body></html>';
            return 'handled';
        });
        $output = (string) ob_get_clean();

        self::assertSame('handled', $result);
        self::assertSame("# Product\n", $output);
    }

    public function testBrowserAndAdminRequestsPassThroughOriginalHtml(): void
    {
        $html = '<html><body><h1>Original</h1></body></html>';

        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_SERVER['REQUEST_URI'] = '/products/example';
        $_SERVER['HTTP_ACCEPT'] = 'text/html';
        ob_start();
        (new MarkdownNegotiationMiddleware())->process(static function () use ($html): void {
            echo $html;
        });
        self::assertSame($html, ob_get_clean());

        $_SERVER['REQUEST_URI'] = '/admin/login';
        $_SERVER['HTTP_ACCEPT'] = 'text/markdown';
        ob_start();
        (new MarkdownNegotiationMiddleware())->process(static function () use ($html): void {
            echo $html;
        });
        self::assertSame($html, ob_get_clean());
    }

    public function testConversionFailureFallsBackToOriginalHtml(): void
    {
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_SERVER['REQUEST_URI'] = '/products/example';
        $_SERVER['HTTP_ACCEPT'] = 'text/markdown';

        $converter = new class extends MarkdownConverter {
            public function convert(string $html): string
            {
                throw new \RuntimeException('Conversion failed');
            }
        };
        $middleware = new MarkdownNegotiationMiddleware(new MarkdownResponseTransformer($converter));
        $html = '<html><body><main><h1>Original</h1></main></body></html>';

        ob_start();
        $middleware->process(static function () use ($html): void {
            echo $html;
        });
        $output = (string) ob_get_clean();

        self::assertSame($html, $output);
    }

    public function testDownstreamExceptionIsRethrownWithoutLeakingItsBuffer(): void
    {
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_SERVER['REQUEST_URI'] = '/products/example';
        $_SERVER['HTTP_ACCEPT'] = 'text/markdown';
        $level = ob_get_level();

        try {
            (new MarkdownNegotiationMiddleware())->process(static function (): void {
                echo '<html><body>Partial';
                throw new \RuntimeException('Downstream failed');
            });
            self::fail('Expected the downstream exception.');
        } catch (\RuntimeException $exception) {
            self::assertSame('Downstream failed', $exception->getMessage());
            self::assertSame($level, ob_get_level());
        }
    }

    public function testConvertsHtmlWhenDownstreamExits(): void
    {
        $pipes = [];
        $process = proc_open(
            [PHP_BINARY, ROOT . 'tests' . DS . 'fixtures' . DS . 'markdown-exit-response.php'],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            ROOT
        );
        self::assertIsResource($process);

        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exitCode = proc_close($process);

        self::assertSame('', $stderr);
        self::assertSame(0, $exitCode);
        self::assertSame("# Not Found\n", $stdout);
    }
}
