<?php
/***********************************************
* File      :   admin_photo.php
* Project   :   piwigo-videojs
* Descr     :   Video edit in admin photo panel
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

// Check whether we are indeed included by Piwigo.
if (!defined('PHPWG_ROOT_PATH')) die('Hacking attempt!');

// Check access and exit when user status is not ok
check_status(ACCESS_ADMINISTRATOR);

// Mandatory strict PATTERN_ID validation (fixes SEC-MISSED-005)
check_input_parameter('image_id', $_GET, false, PATTERN_ID, true);
$image_id = (int) $_GET['image_id'];

require_once dirname(__DIR__) . '/include/VjsMetadataCodec.php';
require_once dirname(__DIR__) . '/include/VjsSyncOptions.php';
require_once dirname(__DIR__) . '/include/function_common.php';
require_once __DIR__ . '/admin_batchmanager.php';

$plugin_dir = basename(dirname(__DIR__));
$admin_photo_base_url = get_root_url() . 'admin.php?page=photo-' . $image_id;
$self_url = get_root_url() . 'admin.php?page=plugin&section='
    . rawurlencode($plugin_dir . '/admin/admin_photo.php')
    . '&image_id=' . $image_id;

global $template, $page, $conf, $prefixeTable;

if (is_file(PHPWG_ROOT_PATH . 'admin/include/functions.php'))
{
    include_once(PHPWG_ROOT_PATH . 'admin/include/functions.php');
}
if (!class_exists('pwg_image') && is_file(PHPWG_ROOT_PATH . 'admin/include/image.class.php'))
{
    include_once(PHPWG_ROOT_PATH . 'admin/include/image.class.php');
}
if (!class_exists('tabsheet') && is_file(PHPWG_ROOT_PATH . 'admin/include/tabsheet.class.php'))
{
    include_once(PHPWG_ROOT_PATH . 'admin/include/tabsheet.class.php');
}

$tabsheet = new tabsheet();
$tabsheet->set_id('photo');
$tabsheet->select('videojs');
$tabsheet->assign();

$template->set_filenames(
    array(
        'plugin_admin_content' => dirname(__FILE__) . '/admin_photo.tpl'
    )
);

// Get image details if video type
$query = 'SELECT * FROM ' . IMAGES_TABLE . ' WHERE ' . SQL_VIDEOS . ' AND id = ' . $image_id . ';';
$picture = pwg_db_fetch_assoc(pwg_query($query));

// Ensure we have an image path
if (!is_array($picture) || !isset($picture['path']))
{
    access_denied();
    return;
}

// Delete the extra data — strictly POST-only with CSRF check (fixes SEC-EXEC-017)
if (isset($_POST['vjs_delete_extra']))
{
    check_pwg_token();
    vjs_begin_delete_elements(array((int) $picture['id']));
    if (!isset($page['infos']) || !is_array($page['infos']))
    {
        $page['infos'] = array();
    }
    $page['infos'][] = 'Thumbnails and Subtitle and extra videos source deleted';
    if (isset($_SESSION) && is_array($_SESSION))
    {
        $_SESSION['page_infos'][] = 'Thumbnails and Subtitle and extra videos source deleted';
    }
    redirect($self_url);
    return;
}

// Set the video orientation (database only, no action done on the video)
if (isset($_POST['videojs_rotate']) && isset($_POST['angle']))
{
    check_pwg_token();

    if (!is_scalar($_POST['angle']) || !is_numeric($_POST['angle']))
    {
        access_denied();
        return;
    }

    $rotation_code = (int) pwg_image::get_rotation_code_from_angle($_POST['angle']);
    $picture_id = (int) $picture['id'];
    $query = 'UPDATE ' . IMAGES_TABLE . " SET rotation='" . $rotation_code . "', `date_metadata_update`=CURDATE() WHERE `id`=" . $picture_id . ';';
    pwg_query($query);

    // Delete previous derivatives
    delete_element_derivatives($picture);

    if (!isset($page['infos']) || !is_array($page['infos']))
    {
        $page['infos'] = array();
    }
    $page['infos'][] = l10n('The photo was updated');

    // Reload the picture with its new orientation
    $query = 'SELECT * FROM ' . IMAGES_TABLE . ' WHERE ' . SQL_VIDEOS . ' AND id = ' . $image_id . ';';
    $picture = pwg_db_fetch_assoc(pwg_query($query));
}

// Get user's sync options safely
$syncOptsObj = VjsSyncOptions::fromConfig($conf['vjs_sync'] ?? array());
$sync_options = $syncOptsObj->toRuntimeArray();

// Sync metadata, posters and thumbnails as requested, share code
if (isset($_POST['vjs_sync']))
{
    check_pwg_token();

    $parseWarnings = array();
    $sync_options = vjs_sync_options_from_post($syncOptsObj, $parseWarnings);
    $sync_options['subcats_included'] = false;

    $query = 'SELECT * FROM ' . IMAGES_TABLE . ' WHERE ' . SQL_VIDEOS . ' AND id = ' . $image_id . ';';
    if (!function_exists('vjs_run_sync'))
    {
        $savedQuery = $query;
        unset($query);
        require_once dirname(__DIR__) . '/include/function_sync.php';
        $query = $savedQuery;
    }
    $syncResult = vjs_run_sync($query, $sync_options, $parseWarnings);
    $escapeMsg = static function ($m): string {
        return htmlspecialchars((string) $m, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    };
    $page['errors'] = array_map($escapeMsg, $syncResult['errors']);
    $page['warnings'] = array_map($escapeMsg, $syncResult['warnings']);
    $page['infos'] = array_map($escapeMsg, $syncResult['infos']);

    // Reload the picture, its poster may have changed
    $query = 'SELECT * FROM ' . IMAGES_TABLE . ' WHERE ' . SQL_VIDEOS . ' AND id = ' . $image_id . ';';
    $picture = pwg_db_fetch_assoc(pwg_query($query));
}

// Fetch metadata from db using VjsMetadataCodec::decode() (safe JSON/legacy codec)
$exif = array();
$query = 'SELECT * FROM ' . $prefixeTable . 'image_videojs WHERE `id`=' . $image_id . ';';
$result = pwg_query($query);
$videojs_metadata = pwg_db_fetch_assoc($result);
if (is_array($videojs_metadata) && isset($videojs_metadata['metadata']))
{
    $video_metadata = VjsMetadataCodec::decode($videojs_metadata['metadata']);
    foreach ($video_metadata as $metaKey => $metaVal)
    {
        if (is_array($metaVal))
        {
            $exif[$metaKey] = VjsMetadataCodec::encode($metaVal);
        }
        elseif (is_scalar($metaVal) || $metaVal === null)
        {
            $exif[$metaKey] = (string) $metaVal;
        }
    }
    // Add some value by human readable string
    if (isset($exif['width']) && isset($exif['height']))
    {
        $exif['Resolution'] = $exif['width'] . 'x' . $exif['height'];
    }
    if (isset($exif['rotation']))
    {
        $exif['rotation'] = pwg_image::get_rotation_angle_from_code($exif['rotation']) . '°';
    }
    ksort($exif);
}

// Try to find multiple video sources
$infos = array();
$videossrc = array();
$output_dir = dirname($picture['path']) . '/pwg_representative/';
$parts = pathinfo($picture['path']);
$filename_base = isset($parts['filename']) ? $parts['filename'] : '';
$vjs_extensions = array('ogg', 'ogv', 'mp4', 'm4v', 'webm', 'webmv');
$files_ext = array_merge(array(), $vjs_extensions, array_map('strtoupper', $vjs_extensions));

// Add the current file in array
$videossrc[] = embellish_url($picture['path']);
foreach ($files_ext as $file_ext)
{
    $file = $output_dir . $filename_base . '.' . $file_ext;
    if (file_exists($file))
    {
        $videossrc[] = embellish_url($output_dir . $filename_base . '.' . $file_ext);
    }
}
$infos['videoCount'] = count($videossrc);
$infos['videos'] = $videossrc;

/* Try to guess the poster extension */
$poster = '';
$representative_ext = isset($picture['representative_ext']) ? (string) $picture['representative_ext'] : '';
$extensions = array('jpg', 'jpeg', 'png', 'gif');
foreach ($extensions as $extension)
{
    /* Extension in lowercase */
    $ilcfile = $output_dir . $filename_base . '.' . strtolower($extension);
    if (is_file($ilcfile))
    {
        $poster = $ilcfile;
        break;
    }

    /* Extension in uppercase */
    $iucfile = $output_dir . $filename_base . '.' . strtoupper($extension);
    if (is_file($iucfile) && $representative_ext !== $extension)
    {
        $poster = $iucfile;
        break;
    }
}

// If none found, will display a question mark icon
if (strlen($poster) > 0)
{
    $poster = embellish_url($poster);
}
$infos['poster'] = $poster;

/* Thumbnail videojs plugin */
$filematch = $output_dir . $filename_base . '-th_*';
$matches = glob($filematch);
$thumbnails = array();
$sort = array();
if (is_array($matches) && !empty($matches))
{
    foreach ($matches as $filename)
    {
        $ext = explode('-th_', $filename);
        if (!isset($ext[1]))
        {
            continue;
        }
        $second = explode('.', $ext[1]);
        $secVal = (int) $second[0];
        $thumbnails[] = array(
            'second' => $secVal,
            'source' => embellish_url($filename)
        );
        $sort['second'][] = $secVal;
    }
}
// Sort thumbnails by second
if (!empty($sort['second']))
{
    array_multisort($sort['second'], SORT_ASC, $thumbnails);
}
$infos['thumbnailCount'] = count($thumbnails);
$infos['thumbnails'] = $thumbnails;

/* Try to find WebVTT */
$file = $output_dir . $filename_base . '.vtt';
$subtitle = file_exists($file) ? embellish_url(get_root_url() . $file) : null;
if (isset($subtitle))
{
    $infos['subtitle'] = $subtitle;
}

$tn_src = method_exists('DerivativeImage', 'thumb_url')
    ? DerivativeImage::thumb_url($picture)
    : DerivativeImage::url('thumb', $picture);
$title = function_exists('render_element_name')
    ? render_element_name($picture)
    : (string) ($picture['name'] ?? $picture['file'] ?? '');

$template->assign(array(
    'IMAGE_ID'       => $image_id,
    'PWG_TOKEN'      => get_pwg_token(),
    'F_ACTION'       => $self_url,
    'SYNC_OPTIONS'   => vjs_sync_options_html($sync_options, false, true),
    'angles'         => array(
        array('value' =>   0, 'name' => l10n('0°')),
        array('value' =>  90, 'name' => l10n('90° right')),
        array('value' => 270, 'name' => l10n('90° left')),
        array('value' => 180, 'name' => l10n('180°')),
    ),
    'angle_selected' => pwg_image::get_rotation_angle_from_code($picture['rotation'] ?? 0),
    'TN_SRC'         => $tn_src,
    'TITLE'          => $title,
    'EXIF'           => $exif,
    'INFOS'          => $infos,
));

$template->assign_var_from_handle('ADMIN_CONTENT', 'plugin_admin_content');
