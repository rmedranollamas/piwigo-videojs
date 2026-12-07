<?php
declare(strict_types=1);

if (!defined('PHPWG_ROOT_PATH')) {
    die('Hacking attempt!');
}

if (!defined('VIDEOJS_AUTOLOADER_REGISTERED')) {
    define('VIDEOJS_AUTOLOADER_REGISTERED', true);

    spl_autoload_register(static function (string $class): void {
        $prefix = 'PiwigoVideoJs\\';
        if (!str_starts_with($class, $prefix)) {
            return;
        }

        $relative = substr($class, strlen($prefix));
        if ($relative === '' || str_contains($relative, "\0") || str_contains($relative, '..')) {
            return;
        }

        $file = dirname(__DIR__) . '/src/' . str_replace('\\', '/', $relative) . '.php';
        if (is_file($file)) {
            require_once $file;
        }
    });
}
