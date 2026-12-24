<?php

declare(strict_types=1);

define('DS', DIRECTORY_SEPARATOR);
define('ROOT', dirname(__DIR__, 2) . DS);

require_once ROOT . 'Core' . DS . 'Boot.php';

$_SERVER['REQUEST_METHOD'] = 'GET';
$_SERVER['REQUEST_URI'] = '/missing';
$_SERVER['HTTP_ACCEPT'] = 'text/markdown';
http_response_code(404);

(new \Core\Middleware\MarkdownNegotiationMiddleware())->process(static function (): never {
    echo '<html><body><main><h1>Not Found</h1></main></body></html>';
    exit;
});
