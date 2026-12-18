<?php

declare(strict_types=1);

// Loads the FakeEveryPay classes without Composer, so the Docker image needs no vendor folder
spl_autoload_register(static function (string $class): void {
    $prefix = 'FakeEveryPay\\';
    if (!str_starts_with($class, $prefix)) {
        return;
    }
    $file = __DIR__ . '/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
    if (is_file($file)) {
        require $file;
    }
});
