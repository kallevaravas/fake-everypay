<?php

declare(strict_types=1);

// PHP's built-in server serves the stylesheet as a file; every other path goes to the fake
if (PHP_SAPI === 'cli-server') {
    $path = (string)parse_url((string)($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH);
    if (str_starts_with($path, '/assets/') && is_file(__DIR__ . $path)) {
        return false;
    }
}

require __DIR__ . '/../src/autoload.php';

FakeEveryPay\App::fromEnvironment()->handle(FakeEveryPay\Request::fromGlobals())->send();
