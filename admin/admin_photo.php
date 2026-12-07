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

    if (
        !is_scalar($_POST['angle'])
        || preg_match('/^(?:0|90|180|270)$/', trim((string) $_POST['angle'])) !== 1
    )
    {
        access_denied();
        return;
    }

    $angleInt = (int) trim((string) $_POST['angle']);
    $rotation_code = (int) pwg_image::get_rotation_code_from_angle($angleInt);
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
    // Do not overwrite gallery-wide vjs_sync defaults on a single-photo override (BUG-ADMIN-011)
    $sync_options = vjs_sync_options_from_post($syncOptsObj, $parseWarnings, false);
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
    // Merge into Piwigo's $page queues instead of overwriting prior notices (BUG-ADMIN-009)
    foreach (array('errors', 'warnings', 'infos') as $channel)
    {
        if (!isset($page[$channel]) || !is_array($page[$channel]))
        {
            $page[$channel] = array();
        }
        $page[$channel] = array_merge($page[$channel], array_map($escapeMsg, $syncResult[$channel]));
    }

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
    // Add human-readable Resolution consistently (BUG-MISSED-004)
    if (
        isset($exif['width'], $exif['height'])
        && is_numeric($exif['width'])
        && is_numeric($exif['height'])
        && (int) $exif['width'] > 0
        && (int) $exif['height'] > 0
    )
    {
        $exif['Resolution'] = $exif['width'] . 'x' . $exif['height'];
        unset($exif['resolution']);
    }
    elseif (isset($exif['resolution']) && !isset($exif['Resolution']))
    {
        $exif['Resolution'] = $exif['resolution'];
        unset($exif['resolution']);
    }
    if (isset($exif['rotation']) && is_numeric($exif['rotation']))
    {
        $rotCode = (int) $exif['rotation'];
        $rotAngle = ($rotCode >= 0 && $rotCode <= 3)
            ? (int) (pwg_image::get_rotation_angle_from_code($rotCode) ?? 0)
            : 0;
        $exif['rotation'] = $rotAngle . '°';
    }
    ksort($exif);
}

// Dedicated media summary array — never reuses/collides with sync $infos (BUG-ADMIN-009)
$media_infos = array();
$videossrc = array();
$seenSources = array();
$output_dir = dirname($picture['path']) . '/pwg_representative/';
$parts = pathinfo($picture['path']);
$filename_base = isset($parts['filename']) ? $parts['filename'] : '';
$vjs_extensions = array('ogg', 'ogv', 'mp4', 'm4v', 'webm', 'webmv');

// Add the primary video file and deduplicate extra sources across case-insensitive filesystems & symlinks (BUG-MISSED-007)
$primaryReal = @realpath($picture['path']);
$primaryKey = strtolower($primaryReal !== false ? $primaryReal : $picture['path']);
$seenSources[$primaryKey] = true;
$videossrc[] = embellish_url($picture['path']);

if ($filename_base !== '' && is_dir($output_dir))
{
    $extraMatches = array();
    foreach (new DirectoryIterator($output_dir) as $entry)
    {
        if (!$entry->isFile())
        {
            continue;
        }
        $extLc = strtolower($entry->getExtension());
        $base = $entry->getBasename('.' . $entry->getExtension());
        if ($base === $filename_base && in_array($extLc, $vjs_extensions, true))
        {
            $extraMatches[] = $entry->getFilename();
        }
    }
    sort($extraMatches, SORT_STRING);
    foreach ($extraMatches as $extraFile)
    {
        $fullPath = $output_dir . $extraFile;
        $real = @realpath($fullPath);
        $dedupKey = strtolower($real !== false ? $real : $fullPath);
        if (!isset($seenSources[$dedupKey]))
        {
            $seenSources[$dedupKey] = true;
            $videossrc[] = embellish_url($fullPath);
        }
    }
}
$media_infos['videoCount'] = count($videossrc);
$media_infos['videos'] = $videossrc;

/* Detect existing poster (both lowercase and uppercase extensions; fixes BUG-ADMIN-008) */
$poster = '';
$extensions = array('jpg', 'jpeg', 'png', 'gif');
foreach ($extensions as $extension)
{
    $ilcfile = $output_dir . $filename_base . '.' . strtolower($extension);
    if (is_file($ilcfile))
    {
        $poster = $ilcfile;
        break;
    }

    $iucfile = $output_dir . $filename_base . '.' . strtoupper($extension);
    if (is_file($iucfile))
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
$media_infos['poster'] = $poster;

/* Thumbnail discovery via glob-escaped regex + usort() (fixes PHP 8 ValueError BUG-ADMIN-005) */
if (function_exists('vjs_find_video_thumbnails'))
{
    $thumbnails = vjs_find_video_thumbnails($output_dir, $filename_base, '');
}
else
{
    $thumbnails = array();
    if ($filename_base !== '' && is_dir($output_dir))
    {
        $regex = '/^' . preg_quote($filename_base, '/') . '-th_(\d+(?:\.\d+)?)\.(?:jpe?g|png)$/i';
        foreach (new DirectoryIterator($output_dir) as $entry)
        {
            if ($entry->isFile() && preg_match($regex, $entry->getFilename(), $m) === 1)
            {
                $sec = (strpos($m[1], '.') !== false) ? (float) $m[1] : (int) $m[1];
                $thumbnails[] = array(
                    'second' => $sec,
                    'source' => embellish_url(rtrim($output_dir, '/\\') . '/' . $entry->getFilename()),
                );
            }
        }
        usort($thumbnails, static function (array $a, array $b): int {
            $cmp = ((float) $a['second']) <=> ((float) $b['second']);
            return $cmp !== 0 ? $cmp : strcmp((string) $a['source'], (string) $b['source']);
        });
    }
}
$media_infos['thumbnailCount'] = count($thumbnails);
$media_infos['thumbnails'] = $thumbnails;

/* Try to find WebVTT (supports both .vtt and .VTT) */
$subtitle = null;
foreach (array('vtt', 'VTT') as $vttExt)
{
    $vttFile = $output_dir . $filename_base . '.' . $vttExt;
    if (is_file($vttFile))
    {
        $subtitle = embellish_url(get_root_url() . $vttFile);
        break;
    }
}
if ($subtitle !== null)
{
    $media_infos['subtitle'] = $subtitle;
}

$tn_src = method_exists('DerivativeImage', 'thumb_url')
    ? DerivativeImage::thumb_url($picture)
    : DerivativeImage::url('thumb', $picture);
$title = function_exists('render_element_name')
    ? render_element_name($picture)
    : (string) ($picture['name'] ?? $picture['file'] ?? '');

$selectedRotCode = (isset($picture['rotation']) && is_numeric($picture['rotation'])) ? (int) $picture['rotation'] : 0;
$selectedAngle = ($selectedRotCode >= 0 && $selectedRotCode <= 3)
    ? (int) (pwg_image::get_rotation_angle_from_code($selectedRotCode) ?? 0)
    : 0;

$template->assign(array(
    'IMAGE_ID'       => $image_id,
    'PWG_TOKEN'      => get_pwg_token(),
    'F_ACTION'       => $self_url,
    'SYNC_OPTIONS'   => vjs_sync_options_html($sync_options, false, true),
    // Unified Piwigo CCW convention (BUG-MISSED-003): 270° CCW = 90° right, 90° CCW = 90° left
    'angles'         => array(
        array('value' =>   0, 'name' => l10n('0°')),
        array('value' => 270, 'name' => l10n('90° right')),
        array('value' =>  90, 'name' => l10n('90° left')),
        array('value' => 180, 'name' => l10n('180°')),
    ),
    'angle_selected' => $selectedAngle,
    'TN_SRC'         => $tn_src,
    'TITLE'          => $title,
    'EXIF'           => $exif,
    'INFOS'          => $media_infos,
));

$template->assign_var_from_handle('ADMIN_CONTENT', 'plugin_admin_content');
