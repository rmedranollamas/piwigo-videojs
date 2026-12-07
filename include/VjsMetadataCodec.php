<?php
declare(strict_types=1);

if (!defined('PHPWG_ROOT_PATH')) {
    die('Hacking attempt!');
}

require_once __DIR__ . '/autoload.php';

if (!class_exists('VjsMetadataCodec', false)) {
    class_alias(\PiwigoVideoJs\Security\MetadataCodec::class, 'VjsMetadataCodec');
}
