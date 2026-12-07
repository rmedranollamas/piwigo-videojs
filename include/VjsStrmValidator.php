<?php
declare(strict_types=1);

if (!defined('PHPWG_ROOT_PATH')) {
    die('Hacking attempt!');
}

require_once __DIR__ . '/autoload.php';

if (!class_exists('VjsStrmValidator', false)) {
    class_alias(\PiwigoVideoJs\Security\StrmUrlValidator::class, 'VjsStrmValidator');
}
