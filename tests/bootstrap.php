<?php
declare(strict_types=1);

$repoRoot = dirname(__DIR__);

if (!defined('PHPWG_ROOT_PATH')) {
    define('PHPWG_ROOT_PATH', $repoRoot . '/');
}
if (!defined('PHPWG_PLUGINS_PATH')) {
    define('PHPWG_PLUGINS_PATH', dirname($repoRoot) . '/');
}
if (!defined('VIDEOJS_PATH')) {
    define('VIDEOJS_PATH', $repoRoot . '/');
}

require_once $repoRoot . '/vendor/autoload.php';
require_once $repoRoot . '/include/autoload.php';
require_once __DIR__ . '/stubs/piwigo.php';

foreach ([
    'VjsProcessRunner.php',
    'VjsSyncOptions.php',
    'VjsMetadataCodec.php',
    'VjsStrmValidator.php',
    'VjsCssSanitizer.php',
] as $primitiveFile) {
    $path = $repoRoot . '/include/' . $primitiveFile;
    if (is_file($path)) {
        require_once $path;
    }
}
