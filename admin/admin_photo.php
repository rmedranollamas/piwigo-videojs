<?php
/***********************************************
* File      :   admin_photo.php
* Project   :   piwigo-videojs
* Descr     :   Thin delegating video edit admin panel entrypoint
*
* Created   :   10.07.2013
*
* Copyright 2012-2025 <xbgmsharp@gmail.com>
*
*
* This program is free software: you can redistribute it and/or modify
* it under the terms of the GNU General Public License as published by
* the Free Software Foundation, either version 3 of the License, or
* (at your option) any later version.
*
* This program is distributed in the hope that it will be useful,
* but WITHOUT ANY WARRANTY; without even the implied warranty of
* MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
* GNU General Public License for more details.
*
* You should have received a copy of the GNU General Public License
* along with this program.  If not, see <http://www.gnu.org/licenses/>.
*
************************************************/

if (!defined('PHPWG_ROOT_PATH')) {
    die('Hacking attempt!');
}

check_status(ACCESS_ADMINISTRATOR);
check_input_parameter('image_id', $_GET, false, PATTERN_ID, true);

require_once dirname(__DIR__) . '/include/autoload.php';
require_once dirname(__DIR__) . '/include/function_common.php';
require_once __DIR__ . '/admin_batchmanager.php';

use PiwigoVideoJs\Admin\BatchManagerController;
use PiwigoVideoJs\Admin\PhotoEditController;
use PiwigoVideoJs\Config\SyncOptions;

$image_id = PhotoEditController::parseImageId($_GET);
if ($image_id === null) {
    access_denied();
    return;
}

$plugin_dir = basename(dirname(__DIR__));
$self_url = get_root_url() . 'admin.php?page=plugin&section='
    . rawurlencode($plugin_dir . '/admin/admin_photo.php')
    . '&image_id=' . $image_id;

global $template, $page, $conf, $prefixeTable;

if (is_file(PHPWG_ROOT_PATH . 'admin/include/functions.php')) {
    include_once PHPWG_ROOT_PATH . 'admin/include/functions.php';
}
if (!class_exists('pwg_image') && is_file(PHPWG_ROOT_PATH . 'admin/include/image.class.php')) {
    include_once PHPWG_ROOT_PATH . 'admin/include/image.class.php';
}
if (!class_exists('tabsheet') && is_file(PHPWG_ROOT_PATH . 'admin/include/tabsheet.class.php')) {
    include_once PHPWG_ROOT_PATH . 'admin/include/tabsheet.class.php';
}

$tabsheet = new tabsheet();
$tabsheet->set_id('photo');
$tabsheet->select('videojs');
$tabsheet->assign();

$template->set_filenames([
    'plugin_admin_content' => __DIR__ . '/admin_photo.tpl',
]);

$videoLookupSql = 'SELECT * FROM ' . IMAGES_TABLE . ' WHERE ' . SQL_VIDEOS . ' AND id = ' . $image_id . ';';
$picture = pwg_db_fetch_assoc(pwg_query($videoLookupSql));
if (!is_array($picture) || !isset($picture['path'])) {
    access_denied();
    return;
}

// POST-only extra artifact deletion with mandatory CSRF check
if (isset($_POST['vjs_delete_extra'])) {
    check_pwg_token();
    vjs_begin_delete_elements([(int) $picture['id']]);
    if (!isset($page['infos']) || !is_array($page['infos'])) {
        $page['infos'] = [];
    }
    $page['infos'][] = 'Thumbnails and Subtitle and extra videos source deleted';
    if (isset($_SESSION) && is_array($_SESSION)) {
        $_SESSION['page_infos'][] = 'Thumbnails and Subtitle and extra videos source deleted';
    }
    redirect($self_url);
    return;
}

// Database-only video rotation update with strict [0, 90, 180, 270] validation
if (isset($_POST['videojs_rotate']) && isset($_POST['angle'])) {
    check_pwg_token();

    $angleInt = PhotoEditController::normalizeRotationChoice($_POST['angle']);
    if ($angleInt === null) {
        access_denied();
        return;
    }

    $rotation_code = (int) pwg_image::get_rotation_code_from_angle($angleInt);
    $picture_id = (int) $picture['id'];
    pwg_query('UPDATE ' . IMAGES_TABLE . " SET rotation='" . $rotation_code . "', `date_metadata_update`=CURDATE() WHERE `id`=" . $picture_id . ';');
    delete_element_derivatives($picture);

    if (!isset($page['infos']) || !is_array($page['infos'])) {
        $page['infos'] = [];
    }
    $page['infos'][] = l10n('The photo was updated');

    $picture = pwg_db_fetch_assoc(pwg_query($videoLookupSql));
    if (!is_array($picture) || !isset($picture['path'])) {
        access_denied();
        return;
    }
}

$syncOptsObj = SyncOptions::fromConfig($conf['vjs_sync'] ?? []);
$sync_options = $syncOptsObj->toRuntimeArray();

// Single-video synchronization (never overwrites gallery-wide vjs_sync defaults)
if (isset($_POST['vjs_sync'])) {
    check_pwg_token();

    $parsed = BatchManagerController::parsePostedOptions($_POST, $syncOptsObj, false);
    $sync_options = $parsed['runtime'];
    $sync_options['subcats_included'] = false;

    if (!function_exists('vjs_run_sync')) {
        (static function (): void {
            require_once dirname(__DIR__) . '/include/function_sync.php';
        })();
    }

    $syncResult = vjs_run_sync($videoLookupSql, $sync_options, $parsed['warnings']);
    if (!isset($page) || !is_array($page)) {
        $page = [];
    }
    BatchManagerController::mergePageMessages($page, [
        'errors'   => PhotoEditController::escapePageMessages(is_array($syncResult['errors'] ?? null) ? $syncResult['errors'] : []),
        'warnings' => PhotoEditController::escapePageMessages(is_array($syncResult['warnings'] ?? null) ? $syncResult['warnings'] : []),
        'infos'    => PhotoEditController::escapePageMessages(is_array($syncResult['infos'] ?? null) ? $syncResult['infos'] : []),
    ]);

    $picture = pwg_db_fetch_assoc(pwg_query($videoLookupSql));
    if (!is_array($picture) || !isset($picture['path'])) {
        access_denied();
        return;
    }
}

$metaRow = pwg_db_fetch_assoc(pwg_query('SELECT * FROM ' . $prefixeTable . 'image_videojs WHERE `id`=' . $image_id . ';'));
$exif = PhotoEditController::buildMetadataRows(is_array($metaRow) ? ($metaRow['metadata'] ?? null) : null);
$media_infos = PhotoEditController::buildMediaSummary((string) $picture['path'], get_root_url());

$tn_src = method_exists('DerivativeImage', 'thumb_url')
    ? DerivativeImage::thumb_url($picture)
    : DerivativeImage::url('thumb', $picture);
$title = function_exists('render_element_name')
    ? render_element_name($picture)
    : (string) ($picture['name'] ?? $picture['file'] ?? '');

$template->assign($sync_options);
$template->assign([
    'IMAGE_ID'            => $image_id,
    'PWG_TOKEN'           => get_pwg_token(),
    'F_ACTION'            => $self_url,
    'VIDEOJS_PATH'        => VIDEOJS_PATH,
    'VJS_SYNC_FIELDS_TPL' => __DIR__ . '/partials/sync_options_fields.tpl',
    'SYNC_OPTIONS'        => vjs_sync_options_html($sync_options, false, true),
    'angles'              => PhotoEditController::rotationAnglesCatalog(),
    'angle_selected'      => PhotoEditController::rotationCodeToAngle($picture['rotation'] ?? 0),
    'TN_SRC'              => $tn_src,
    'TITLE'               => $title,
    'EXIF'                => $exif,
    'INFOS'               => $media_infos,
]);

$template->assign_var_from_handle('ADMIN_CONTENT', 'plugin_admin_content');
