<?php
declare(strict_types=1);

if (!defined('PHPWG_ROOT_PATH')) {
    die('Hacking attempt!');
}

require_once __DIR__ . '/autoload.php';

if (!class_exists('VjsProcessResult', false)) {
    class_alias(\PiwigoVideoJs\Security\ProcessResult::class, 'VjsProcessResult');
}
if (!class_exists('VjsProcessRunner', false)) {
    class_alias(\PiwigoVideoJs\Security\ProcessRunner::class, 'VjsProcessRunner');
}
