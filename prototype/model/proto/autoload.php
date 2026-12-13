<?php

declare(strict_types=1);

require_once '/home/alen/najam-stanova/vendor/autoload.php';
spl_autoload_register(static function (string $class): void {
    foreach (['App\\Later\\' => __DIR__.'/later/', 'App\\' => __DIR__.'/src/'] as $prefix => $dir) {
        if (str_starts_with($class, $prefix) && is_file($file = $dir.strtr(substr($class, strlen($prefix)), '\\', '/').'.php')) {
            require $file;

            return;
        }
    }
});
