<?php
/*
Plugin Name: VideoJS
Version: auto
Description: videojs integration for piwigo
Plugin URI: http://piwigo.org/ext/extension_view.php?eid=610
Author: xbmgsharp
Author URI: https://github.com/xbgmsharp/piwigo-videojs
Has Settings: true
*/

// Check whether we are indeed included by Piwigo.
if (!defined('PHPWG_ROOT_PATH')) die('Hacking attempt!');
if (!defined('VIDEOJS_PATH')) {
    define('VIDEOJS_PATH', PHPWG_PLUGINS_PATH . basename(__DIR__) . '/');
}

require_once __DIR__ . '/include/autoload.php';

use PiwigoVideoJs\Config\MediaTypeRegistry;
use PiwigoVideoJs\Config\PluginConfig;
use PiwigoVideoJs\Metadata\MetadataFormatter;
use PiwigoVideoJs\Player\PlayerViewModelBuilder;
use PiwigoVideoJs\Player\PublicMetadataInjector;
use PiwigoVideoJs\Security\MetadataCodec;
use PiwigoVideoJs\Security\StrmUrlValidator;

add_event_handler('loading_lang', 'videojs_load_lang');
function videojs_load_lang(): void
{
    load_language('plugin.lang', VIDEOJS_PATH);
}

global $conf;
if (!isset($conf) || !is_array($conf)) {
    $conf = [];
}
$conf['vjs_conf'] = PluginConfig::fromRaw($conf['vjs_conf'] ?? null)->toArray();
$conf['vjs_sync'] = MetadataCodec::decode($conf['vjs_sync'] ?? null);
$existingExt = (isset($conf['file_ext']) && is_array($conf['file_ext'])) ? $conf['file_ext'] : [];
$conf['file_ext'] = array_values(array_unique(array_merge($existingExt, MediaTypeRegistry::allCaseExtensions())));

add_event_handler('render_element_content', 'vjs_render_media', EVENT_HANDLER_PRIORITY_NEUTRAL);
add_event_handler('get_mimetype_location', 'vjs_get_mimetype_icon', EVENT_HANDLER_PRIORITY_NEUTRAL);
add_event_handler('format_exif_data', 'vjs_format_exif_data', EVENT_HANDLER_PRIORITY_NEUTRAL);
add_event_handler('get_element_metadata_available', 'vjs_metadata_available');
add_event_handler('loc_end_picture', 'vjs_loc_end_picture');

// Shared helpers and ArtifactCleaner delete hook registered unconditionally so Web API (ws.php) deletions clean up
include_once __DIR__ . '/include/function_common.php';
add_event_handler('begin_delete_elements', 'vjs_begin_delete_elements');
include_once __DIR__ . '/include/function_upload.php';

if (defined('IN_ADMIN')) {
    include_once __DIR__ . '/admin/admin_boot.php';
}

function vjs_resolve_player_template($configured_player): string
{
    return PluginConfig::resolvePlayerTemplate($configured_player);
}

if (!function_exists('vjs_escape_glob_pattern')) {
    function vjs_escape_glob_pattern(string $pattern): string
    {
        return PlayerViewModelBuilder::escapeGlobPattern($pattern);
    }
}

if (!function_exists('vjs_find_video_thumbnails')) {
    function vjs_find_video_thumbnails(string $repDir, string $fileBase, string $urlPrefix = '', ?int $rotate = null): array
    {
        return PlayerViewModelBuilder::findThumbnails($repDir, $fileBase, $urlPrefix, $rotate);
    }
}

if (!function_exists('vjs_piwigo_code_to_css_cw')) {
    function vjs_piwigo_code_to_css_cw(int $code): int
    {
        return MetadataFormatter::piwigoCodeToCssCw($code);
    }
}

if (!function_exists('vjs_compute_player_dimensions')) {
    function vjs_compute_player_dimensions($rawWidth, $rawHeight, $confMaxHeight = 720, $userMaxHeight = null, $userMaxWidth = null, bool $upscale = false, bool $zoomrotateEnabled = false, $rotationCode = null): array
    {
        return PlayerViewModelBuilder::computeDimensions($rawWidth, $rawHeight, $confMaxHeight, $userMaxHeight, $userMaxWidth, $upscale, $zoomrotateEnabled, $rotationCode);
    }
}

function vjs_load_video_metadata(int $imageId, bool $stringifyValues = false): array
{
    global $prefixeTable;
    return (new PublicMetadataInjector())->loadVideoMetadata($imageId, is_string($prefixeTable ?? null) ? $prefixeTable : '', $stringifyValues);
}

function vjs_format_exif_data($exif, $filename, $map)
{
    global $conf, $picture, $prefixeTable;
    return (new PublicMetadataInjector())->formatExifData(
        $exif,
        is_array($picture ?? null) ? $picture : [],
        is_array($conf ?? null) ? $conf : [],
        is_string($prefixeTable ?? null) ? $prefixeTable : ''
    );
}

function vjs_metadata_available($show_metadata, $element_info = null)
{
    global $conf, $picture, $prefixeTable;
    return (new PublicMetadataInjector())->isMetadataAvailable(
        $show_metadata,
        $element_info,
        is_array($conf ?? null) ? $conf : [],
        is_array($picture ?? null) ? $picture : [],
        is_string($prefixeTable ?? null) ? $prefixeTable : ''
    );
}

function vjs_loc_end_picture(): void
{
    global $conf, $picture, $template, $prefixeTable;
    $section = (new PublicMetadataInjector())->buildPublicMetadataSection(
        $_GET,
        is_array($conf ?? null) ? $conf : [],
        is_array($picture ?? null) ? $picture : [],
        is_string($prefixeTable ?? null) ? $prefixeTable : ''
    );
    if ($section !== null && is_object($template ?? null) && method_exists($template, 'append')) {
        $template->append('metadata', $section);
    }
}

function vjs_render_media($content, $element_info = null)
{
    global $template, $page, $conf, $user, $refresh;
    if (!empty($content)) {
        return $content;
    }

    $current = PlayerViewModelBuilder::resolveRenderTarget($element_info, $GLOBALS['picture'] ?? null);
    if ($current === null) {
        return $content;
    }

    $confArray = is_array($conf ?? null) ? $conf : [];
    $pageArray = is_array($page ?? null) ? $page : [];
    if (!empty($pageArray['slideshow'])) {
        $refresh = 20;
    }

    $derivLimits = null;
    if (function_exists('pwg_get_session_var') && class_exists('ImageStdParams') && method_exists('ImageStdParams', 'get_defined_type_map')) {
        $derivType = pwg_get_session_var('picture_deriv', $confArray['derivative_default_size'] ?? IMG_MEDIUM);
        $typeMap = ImageStdParams::get_defined_type_map();
        if (is_array($typeMap) && array_key_exists($derivType, $typeMap)) {
            $derivLimits = ['max_height' => (int) $typeMap[$derivType]->max_height(), 'max_width' => (int) $typeMap[$derivType]->max_width()];
        }
    }

    $viewModel = (new PlayerViewModelBuilder())->build(
        $current,
        $confArray,
        is_array($user ?? null) ? $user : [],
        $pageArray,
        __DIR__,
        VIDEOJS_PATH,
        $derivLimits
    );

    $template->set_filenames(['vjs_content' => __DIR__ . '/template/' . PlayerViewModelBuilder::UNIFIED_TEMPLATE]);
    $template->assign($viewModel);

    return $template->parse('vjs_content', true);
}

function vjs_get_mimetype_icon($location, $element_info)
{
    $icon = MediaTypeRegistry::mimetypeIconFilename(is_scalar($element_info) ? (string) $element_info : '');
    return $icon !== null ? 'plugins/' . basename(__DIR__) . '/mimetypes/' . $icon : $location;
}

function vjs_get_mimetype_from_ext($file_ext): string
{
    return MediaTypeRegistry::mimeTypeForExtension((string) $file_ext) ?? 'application/octet-stream';
}

function vjs_valid_extension($file_ext): bool
{
    return MediaTypeRegistry::isSupportedExtension((string) $file_ext);
}

function vjs_read_strm($image, $block_private_ips = true, $allowed_root = null)
{
    $url = StrmUrlValidator::readStrmFile((string) $image, (bool) $block_private_ips, $allowed_root);
    return $url !== null ? $url : false;
}
