<?php
declare(strict_types=1);

if (!defined('PHPWG_ROOT_PATH')) {
    die('Hacking attempt!');
}

require_once __DIR__ . '/autoload.php';
require_once __DIR__ . '/VjsMetadataCodec.php';

if (!class_exists('VjsSyncOptions', false)) {
    class_alias(\PiwigoVideoJs\Config\SyncOptions::class, 'VjsSyncOptions');
}
