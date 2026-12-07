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

// Define the path to our plugin.
if (!defined('VIDEOJS_PATH'))
{
	define('VIDEOJS_PATH', PHPWG_PLUGINS_PATH . basename(dirname(__FILE__)) . '/');
}

require_once dirname(__FILE__) . '/include/VjsMetadataCodec.php';
require_once dirname(__FILE__) . '/include/VjsStrmValidator.php';
require_once dirname(__FILE__) . '/include/VjsCssSanitizer.php';

// Setup plugin language
add_event_handler('loading_lang', 'videojs_load_lang');
function videojs_load_lang()
{
	load_language('plugin.lang', VIDEOJS_PATH);
}

global $conf;

// Prepare configuration safely via VjsMetadataCodec (JSON / safe legacy deserialization)
$vjs_default_conf = array(
	'skin'       => 'vjs-default-skin',
	'max_height' => '720',
	'preload'    => 'auto',
	'controls'   => true,
	'autoplay'   => false,
	'loop'       => false,
	'volume'     => '1',
	'language'   => 'en',
	'upscale'    => false,
	'plugins'    => array(
		'zoomrotate' => false,
		'thumbnails' => false,
		'watermark'  => false,
		'resolution' => false,
	),
	'player'     => 'html5-player.tpl',
	'metadata'   => true,
);
if (!isset($conf) || !is_array($conf))
{
	$conf = array();
}
$conf['vjs_conf'] = VjsMetadataCodec::decodeConfig($conf['vjs_conf'] ?? null, $vjs_default_conf);
$conf['vjs_conf']['player'] = vjs_resolve_player_template($conf['vjs_conf']['player'] ?? 'html5-player.tpl');
$conf['vjs_sync'] = VjsMetadataCodec::decode($conf['vjs_sync'] ?? null);

// Register the allowed extensions to the global conf in order
// to sync them with other contents
$vjs_extensions = array(
	'ogg',
	'ogv',
	'mp4',
	'm4v',
	'webm',
	'webmv',
	'strm',
);
$existing_ext = (isset($conf['file_ext']) && is_array($conf['file_ext'])) ? $conf['file_ext'] : array();
$conf['file_ext'] = array_values(
	array_unique(
		array_merge($existing_ext, $vjs_extensions, array_map('strtoupper', $vjs_extensions))
	)
);

// Hook on to an event to display videos as standard images
add_event_handler('render_element_content', 'vjs_render_media', EVENT_HANDLER_PRIORITY_NEUTRAL);

// Hook to display a fallback thumbnail if not defined
add_event_handler('get_mimetype_location', 'vjs_get_mimetype_icon', EVENT_HANDLER_PRIORITY_NEUTRAL);

// Hook to sync metadata on upload or sync
add_event_handler('format_exif_data', 'vjs_format_exif_data', EVENT_HANDLER_PRIORITY_NEUTRAL);

// Hook to display metadata on picture page
add_event_handler('get_element_metadata_available', 'vjs_metadata_available');
add_event_handler('loc_end_picture', 'vjs_loc_end_picture');

// Shared helpers and delete hook registered unconditionally so Web API (ws.php) deletions
// also clean up thumbnails, subtitles, extra sources, and image_videojs rows (PS-008 / BUG-CORE-040)
include_once dirname(__FILE__) . '/include/function_common.php';
add_event_handler('begin_delete_elements', 'vjs_begin_delete_elements');

// Refresh metadata, poster and thumbnails when a video is uploaded or replaced
include_once dirname(__FILE__) . '/include/function_upload.php';

// If admin do the init
if (defined('IN_ADMIN'))
{
	include_once dirname(__FILE__) . '/admin/admin_boot.php';
}

/**
 * Resolves configured player template against the strict allowlist and migrates
 * purged legacy Video.js v4/v5/v6 templates to vjs-7-player.tpl in memory.
 */
function vjs_resolve_player_template($configured_player): string
{
	$player_map = array(
		'html5-player.tpl' => 'html5-player.tpl',
		'vjs-7-player.tpl' => 'vjs-7-player.tpl',
		'vjs-6-player.tpl' => 'vjs-7-player.tpl',
		'vjs-5-player.tpl' => 'vjs-7-player.tpl',
		'vjs-4-player.tpl' => 'vjs-7-player.tpl',
	);
	if (is_string($configured_player) && isset($player_map[$configured_player]))
	{
		return $player_map[$configured_player];
	}
	return 'html5-player.tpl';
}

/**
 * Escapes glob() metacharacters ([ ] * ?) portably across POSIX and Windows.
 * Fixes BUG-CORE-002 & BUG-ADMIN-005.
 */
if (!function_exists('vjs_escape_glob_pattern'))
{
	function vjs_escape_glob_pattern(string $pattern): string
	{
		return strtr($pattern, array(
			'[' => '[[]',
			']' => '[]]',
			'*' => '[*]',
			'?' => '[?]',
		));
	}
}

/**
 * Discovers and numerically sorts VideoJS storyboard thumbnails (`<base>-th_<sec>.(jpg|jpeg|png)`)
 * using glob metacharacter escaping, basename regex parsing, and usort() (never throws PHP 8 ValueError).
 * Fixes BUG-CORE-002 & BUG-ADMIN-005.
 *
 * @return list<array{second: int|float, source: string, rotate?: int}>
 */
if (!function_exists('vjs_find_video_thumbnails'))
{
	function vjs_find_video_thumbnails(string $repDir, string $fileBase, string $urlPrefix = '', ?int $rotate = null): array
	{
		if ($fileBase === '' || !is_dir($repDir))
		{
			return array();
		}

		$normalizedDir = rtrim($repDir, '/\\');
		$globPattern = vjs_escape_glob_pattern($normalizedDir . '/' . $fileBase) . '-th_*';
		$matches = glob($globPattern);
		if (!is_array($matches) || $matches === array())
		{
			return array();
		}

		$regex = '/^' . preg_quote($fileBase, '/') . '-th_(\d+(?:\.\d+)?)\.(?:jpe?g|png)$/i';
		$thumbnails = array();
		foreach ($matches as $filename)
		{
			if (!is_file($filename))
			{
				continue;
			}
			$baseName = basename($filename);
			if (preg_match($regex, $baseName, $m) !== 1)
			{
				continue;
			}
			$sec = (strpos($m[1], '.') !== false) ? (float) $m[1] : (int) $m[1];
			$entry = array(
				'second' => $sec,
				'source' => embellish_url($urlPrefix . $filename),
			);
			if ($rotate !== null)
			{
				$entry['rotate'] = $rotate;
			}
			$thumbnails[] = $entry;
		}

		usort($thumbnails, static function (array $a, array $b): int {
			$cmp = ((float) $a['second']) <=> ((float) $b['second']);
			return $cmp !== 0 ? $cmp : strcmp((string) $a['source'], (string) $b['source']);
		});

		return $thumbnails;
	}
}

/**
 * Converts a Piwigo DB CCW rotation code (0..3) into a CSS clockwise degree angle (0, 90, 180, 270).
 * Fixes BUG-MISSED-003.
 */
if (!function_exists('vjs_piwigo_code_to_css_cw'))
{
	function vjs_piwigo_code_to_css_cw(int $code): int
	{
		if (!class_exists('pwg_image') && is_file(PHPWG_ROOT_PATH . 'admin/include/image.class.php'))
		{
			include_once PHPWG_ROOT_PATH . 'admin/include/image.class.php';
		}
		if (class_exists('pwg_image') && method_exists('pwg_image', 'get_rotation_angle_from_code'))
		{
			$ccw = (int) pwg_image::get_rotation_angle_from_code($code);
		}
		else
		{
			$normalizedCode = (($code % 4) + 4) % 4;
			$ccw = $normalizedCode * 90;
		}
		return (360 - ((($ccw % 360) + 360) % 360)) % 360;
	}
}

/**
 * Pure sizing & ZoomRotate calculator with strict PHP 8 DivisionByZeroError and TypeError guards.
 * Fixes BUG-CORE-001, BUG-CORE-004, BUG-CORE-014, BUG-CORE-016, BUG-MISSED-003, PS-014.
 *
 * @return array{
 *   width: int,
 *   height: int,
 *   aspect_ratio: float,
 *   padding_top_percent: float,
 *   deriv_max_height: int,
 *   deriv_max_width: int,
 *   zoomrotate: array<string, int|float>
 * }
 */
if (!function_exists('vjs_compute_player_dimensions'))
{
	function vjs_compute_player_dimensions(
		$rawWidth,
		$rawHeight,
		$confMaxHeight = 720,
		$userMaxHeight = null,
		$userMaxWidth = null,
		bool $upscale = false,
		bool $zoomrotateEnabled = false,
		$rotationCode = null
	): array {
		$maxHeight = (is_numeric($confMaxHeight) && (int) $confMaxHeight > 0)
			? (int) $confMaxHeight
			: 720;
		if (is_numeric($userMaxHeight) && (int) $userMaxHeight > 0)
		{
			$maxHeight = (int) $userMaxHeight;
		}
		$maxWidth = (is_numeric($userMaxWidth) && (int) $userMaxWidth > 0)
			? (int) $userMaxWidth
			: 0;

		$width = is_numeric($rawWidth) ? (int) $rawWidth : 0;
		$height = is_numeric($rawHeight) ? (int) $rawHeight : 0;
		if ($width <= 0 || $height <= 0)
		{
			$height = 480;
			$width = (int) round(16 * 480 / 9, 0);
		}

		$aspectRatio = $width / $height;

		if ($height > $maxHeight)
		{
			$height = $maxHeight;
			$width = max(1, (int) round($aspectRatio * $maxHeight, 0));
		}

		if ($upscale && $height < $maxHeight)
		{
			$height = $maxHeight;
			$width = max(1, (int) round($aspectRatio * $maxHeight, 0));
		}

		if ($maxWidth > 0 && $width > $maxWidth)
		{
			$width = $maxWidth;
			$height = max(1, (int) round($maxWidth / $aspectRatio, 0));
		}

		// ZoomRotate: convert Piwigo CCW DB code to CSS CW angle; swap W/H ONLY for 90°/270°
		$zoomrotate = array();
		if ($zoomrotateEnabled && $rotationCode !== null && $rotationCode !== '' && is_numeric($rotationCode))
		{
			$cssRotateCw = vjs_piwigo_code_to_css_cw((int) $rotationCode);
			if ($cssRotateCw !== 0)
			{
				$isQuarterTurn = ($cssRotateCw === 90 || $cssRotateCw === 270);
				$zoom = $isQuarterTurn
					? round(max($width, $height) / max(1, min($width, $height)), 2)
					: 1.0;
				$zoomrotate = array(
					'rotate' => $cssRotateCw,
					'zoom'   => $zoom,
				);
				if ($isQuarterTurn)
				{
					list($width, $height) = array($height, $width);
					$aspectRatio = $width / max(1, $height);
					if ($height > $maxHeight)
					{
						$height = $maxHeight;
						$width = max(1, (int) round($aspectRatio * $maxHeight, 0));
					}
					if ($maxWidth > 0 && $width > $maxWidth)
					{
						$width = $maxWidth;
						$height = max(1, (int) round($maxWidth / $aspectRatio, 0));
					}
				}
			}
		}

		$aspectRatio = $width / max(1, $height);
		$paddingTopPercent = round(($height / max(1, $width)) * 100.0, 2);
		$derivMaxHeight = 480;
		$derivMaxWidth = max(1, (int) round($aspectRatio * $derivMaxHeight, 0));

		return array(
			'width'               => $width,
			'height'              => $height,
			'aspect_ratio'        => $aspectRatio,
			'padding_top_percent' => $paddingTopPercent,
			'deriv_max_height'    => $derivMaxHeight,
			'deriv_max_width'     => $derivMaxWidth,
			'zoomrotate'          => $zoomrotate,
		);
	}
}

/**
 * Loads and normalizes VideoJS metadata from `{prefix}image_videojs` for display.
 *
 * @return array<string, mixed>
 */
function vjs_load_video_metadata(int $imageId, bool $stringifyValues = false): array
{
	global $prefixeTable;

	if ($imageId <= 0)
	{
		return array();
	}

	$tablePrefix = isset($prefixeTable) && is_string($prefixeTable) ? $prefixeTable : '';
	$query = 'SELECT * FROM ' . $tablePrefix . 'image_videojs WHERE `id`=' . $imageId . ';';
	$result = pwg_query($query);
	$videojs_metadata = pwg_db_fetch_assoc($result);
	if (!is_array($videojs_metadata) || !isset($videojs_metadata['metadata']))
	{
		return array();
	}

	$decoded = VjsMetadataCodec::decode($videojs_metadata['metadata']);
	if ($decoded === array())
	{
		return array();
	}

	$meta = array();
	foreach ($decoded as $k => $v)
	{
		if ($stringifyValues)
		{
			if (is_array($v))
			{
				$meta[(string) $k] = VjsMetadataCodec::encode($v);
			}
			elseif (is_scalar($v) || $v === null)
			{
				$meta[(string) $k] = (string) $v;
			}
		}
		else
		{
			$meta[(string) $k] = $v;
		}
	}

	// Normalize Resolution casing consistently across public and admin views (BUG-MISSED-004)
	if (
		isset($meta['width'], $meta['height'])
		&& is_numeric($meta['width'])
		&& is_numeric($meta['height'])
		&& (int) $meta['width'] > 0
		&& (int) $meta['height'] > 0
	)
	{
		$meta['Resolution'] = $meta['width'] . 'x' . $meta['height'];
		unset($meta['resolution']);
	}
	elseif (isset($meta['resolution']) && !isset($meta['Resolution']))
	{
		$meta['Resolution'] = $meta['resolution'];
		unset($meta['resolution']);
	}

	if (!class_exists('pwg_image') && is_file(PHPWG_ROOT_PATH . 'admin/include/image.class.php'))
	{
		include_once PHPWG_ROOT_PATH . 'admin/include/image.class.php';
	}
	if (isset($meta['rotation']) && is_numeric($meta['rotation']) && class_exists('pwg_image'))
	{
		$rotCode = (int) $meta['rotation'];
		$rotAngle = ($rotCode >= 0 && $rotCode <= 3)
			? (int) (pwg_image::get_rotation_angle_from_code($rotCode) ?? 0)
			: 0;
		$meta['rotation'] = $rotAngle . '°';
	}

	ksort($meta);
	return $meta;
}

function vjs_format_exif_data($exif, $filename, $map)
{
	global $conf, $picture;

	$vjsConf = VjsMetadataCodec::decodeConfig($conf['vjs_conf'] ?? null, array('metadata' => true));
	if (empty($vjsConf['metadata']))
	{
		return $exif;
	}

	// Do nothing if the current picture is actually an image
	if (!isset($picture['current']) || !is_array($picture['current']) || !isset($picture['current']['path']))
	{
		return $exif;
	}

	if (
		isset($picture['current']['src_image'])
		&& is_object($picture['current']['src_image'])
		&& method_exists($picture['current']['src_image'], 'is_original')
		&& $picture['current']['src_image']->is_original()
	)
	{
		return $exif;
	}

	// In case it is not an image but not a supported video file by the plugin
	if (vjs_valid_extension(get_extension((string) $picture['current']['path'])) === false)
	{
		return $exif;
	}

	// If video, fetch SQL metadata safely via VjsMetadataCodec::decode()
	$image_id = isset($picture['current']['id']) ? (int) $picture['current']['id'] : 0;
	if ($image_id <= 0)
	{
		return $exif;
	}

	$video_metadata = vjs_load_video_metadata($image_id, false);
	if ($video_metadata !== array())
	{
		// Handle $exif === null / false on PNG, GIF, or posterless videos (BUG-CORE-006)
		if (!is_array($exif))
		{
			$exif = array();
		}
		$exif = array_merge($exif, $video_metadata);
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
		if (isset($exif['rotation']) && is_numeric($exif['rotation']) && class_exists('pwg_image'))
		{
			$rotCode = (int) $exif['rotation'];
			$rotAngle = ($rotCode >= 0 && $rotCode <= 3)
				? (int) (pwg_image::get_rotation_angle_from_code($rotCode) ?? 0)
				: 0;
			$exif['rotation'] = $rotAngle . '°';
		}
		ksort($exif);
	}

	return $exif;
}

/**
 * Checks whether VideoJS metadata is enabled and available for a video item;
 * never overrides Piwigo's default setting for regular photos or other non-video items.
 * Fixes BUG-CORE-007.
 */
function vjs_metadata_available($show_metadata, $element_info = null)
{
	global $conf, $prefixeTable;

	$path = '';
	$imageId = 0;
	if (is_array($element_info))
	{
		if (
			isset($element_info['src_image'])
			&& is_object($element_info['src_image'])
			&& method_exists($element_info['src_image'], 'is_original')
			&& $element_info['src_image']->is_original()
		)
		{
			return $show_metadata;
		}
		$path = isset($element_info['path']) ? (string) $element_info['path'] : '';
		$imageId = isset($element_info['id']) && is_numeric($element_info['id']) ? (int) $element_info['id'] : 0;
	}
	elseif (is_string($element_info))
	{
		$path = $element_info;
		if (isset($GLOBALS['picture']['current']['id']) && is_numeric($GLOBALS['picture']['current']['id']))
		{
			$imageId = (int) $GLOBALS['picture']['current']['id'];
		}
	}
	else
	{
		return $show_metadata;
	}

	if ($path === '' || !vjs_valid_extension(get_extension($path)))
	{
		return $show_metadata;
	}

	$vjsConf = VjsMetadataCodec::decodeConfig($conf['vjs_conf'] ?? null, array('metadata' => true));
	if (empty($vjsConf['metadata']))
	{
		return false;
	}

	if (is_array($conf) && array_key_exists('show_exif', $conf) && empty($conf['show_exif']))
	{
		return false;
	}

	if ($imageId <= 0)
	{
		return false;
	}

	$tablePrefix = isset($prefixeTable) && is_string($prefixeTable) ? $prefixeTable : '';
	$query = 'SELECT `id` FROM ' . $tablePrefix . "image_videojs WHERE `id`=" . $imageId
		. " AND `metadata` IS NOT NULL AND `metadata` != '' LIMIT 1;";
	$result = pwg_query($query);
	return pwg_db_num_rows($result) > 0;
}

/**
 * Injects full VideoJS metadata into the public picture page on `?metadata`,
 * independent of Piwigo's narrow `$conf['show_exif_fields']` whitelist and PHP's `exif` extension.
 * Escapes all keys & values for Piwigo's raw `$meta.LINES` template rendering and omits internal warning/error keys.
 * Fixes BUG-MISSED-004.
 */
function vjs_loc_end_picture(): void
{
	global $conf, $picture, $template;

	if (!isset($_GET['metadata']))
	{
		return;
	}

	$vjsConf = VjsMetadataCodec::decodeConfig($conf['vjs_conf'] ?? null, array('metadata' => true));
	if (empty($vjsConf['metadata']))
	{
		return;
	}

	if (is_array($conf) && array_key_exists('show_exif', $conf) && empty($conf['show_exif']))
	{
		return;
	}

	if (!isset($picture['current']) || !is_array($picture['current']) || !isset($picture['current']['path']))
	{
		return;
	}

	if (
		isset($picture['current']['src_image'])
		&& is_object($picture['current']['src_image'])
		&& method_exists($picture['current']['src_image'], 'is_original')
		&& $picture['current']['src_image']->is_original()
	)
	{
		return;
	}

	if (!vjs_valid_extension(get_extension((string) $picture['current']['path'])))
	{
		return;
	}

	$imageId = isset($picture['current']['id']) && is_numeric($picture['current']['id'])
		? (int) $picture['current']['id']
		: 0;
	if ($imageId <= 0)
	{
		return;
	}

	$rawLines = vjs_load_video_metadata($imageId, true);
	$escapedLines = array();
	foreach ($rawLines as $metaKey => $metaVal)
	{
		$keyStr = (string) $metaKey;
		if (in_array(strtolower($keyStr), array('warning', 'error'), true))
		{
			continue;
		}
		$safeKey = htmlspecialchars($keyStr, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
		$safeVal = htmlspecialchars((string) $metaVal, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
		$escapedLines[$safeKey] = $safeVal;
	}
	if ($escapedLines !== array() && isset($template) && is_object($template) && method_exists($template, 'append'))
	{
		$template->append(
			'metadata',
			array(
				'TITLE' => l10n('VideoJS Metadata'),
				'LINES' => $escapedLines,
			)
		);
	}
}

function vjs_render_media($content, $element_info = null)
{
	global $template, $page, $conf, $user, $refresh;

	if (!empty($content))
	{
		return $content;
	}

	// Never shadow $element_info with global $picture (BUG-CORE-005);
	// only fall back to $GLOBALS['picture']['current'] when $element_info was not passed.
	$current = null;
	if (is_array($element_info) && isset($element_info['path']))
	{
		$current = $element_info;
	}
	elseif (is_array($element_info) && isset($element_info['current']) && is_array($element_info['current']))
	{
		$current = $element_info['current'];
	}
	elseif (
		$element_info === null
		&& isset($GLOBALS['picture'])
		&& is_array($GLOBALS['picture'])
		&& isset($GLOBALS['picture']['current'])
		&& is_array($GLOBALS['picture']['current'])
	)
	{
		$current = $GLOBALS['picture']['current'];
	}

	if ($current === null || !isset($current['path']))
	{
		return $content;
	}

	// Do nothing if the current picture is actually an image
	if (
		isset($current['src_image'])
		&& is_object($current['src_image'])
		&& method_exists($current['src_image'], 'is_original')
		&& $current['src_image']->is_original()
	)
	{
		return $content;
	}

	// In case it is not an image but not a supported video file by the plugin
	$currentPath = (string) $current['path'];
	$rawExt = get_extension($currentPath);
	if (vjs_valid_extension($rawExt) === false)
	{
		return $content;
	}

	$vjsConf = isset($conf['vjs_conf']) ? VjsMetadataCodec::decode($conf['vjs_conf']) : array();
	$extension = vjs_get_mimetype_from_ext($rawExt);
	$upscale = isset($vjsConf['upscale']) ? strbool($vjsConf['upscale']) : false;
	$zoomrotate_plugin = isset($vjsConf['plugins']['zoomrotate']) ? strbool($vjsConf['plugins']['zoomrotate']) : false;

	$dims = vjs_compute_player_dimensions(
		$current['width'] ?? 0,
		$current['height'] ?? 0,
		$vjsConf['max_height'] ?? 720,
		$user['maxheight'] ?? null,
		$user['maxwidth'] ?? null,
		$upscale,
		$zoomrotate_plugin,
		$current['rotation'] ?? null
	);
	$width = $dims['width'];
	$height = $dims['height'];
	$ratioPct = $dims['padding_top_percent'];
	$zoomrotate = $dims['zoomrotate'];

	// Load parameters, fallback to strict safe defaults if unset or invalid
	$available_skins = array(
		'vjs-default-skin' => 'video-js.min.css',
	);
	$skin = (isset($vjsConf['skin']) && is_string($vjsConf['skin']) && isset($available_skins[$vjsConf['skin']]))
		? $vjsConf['skin']
		: 'vjs-default-skin';
	$skincss = $available_skins[$skin];

	$rawCustomCss = (isset($conf['vjs_customcss']) && is_string($conf['vjs_customcss'])) ? $conf['vjs_customcss'] : '';
	$customcss = VjsCssSanitizer::sanitize($rawCustomCss);

	$preloadRaw = (isset($vjsConf['preload']) && is_string($vjsConf['preload'])) ? strtolower($vjsConf['preload']) : 'none';
	$preload = in_array($preloadRaw, array('auto', 'none', 'metadata'), true) ? $preloadRaw : 'none';

	$loop = isset($vjsConf['loop']) ? strbool($vjsConf['loop']) : false;
	$controls = isset($vjsConf['controls']) ? strbool($vjsConf['controls']) : false;
	$volume = (isset($vjsConf['volume']) && is_numeric($vjsConf['volume']))
		? max(0.0, min(1.0, (float) $vjsConf['volume']))
		: 1.0;
	$languageRaw = (isset($vjsConf['language']) && is_string($vjsConf['language'])) ? $vjsConf['language'] : 'en';
	$language = (preg_match('/^[a-z]{2}(?:-[A-Za-z]{2,4})?$/', $languageRaw) === 1) ? $languageRaw : 'en';
	$languageExists = ($language !== 'en' && is_file(dirname(__FILE__) . '/video-js-7/lang/' . $language . '.js'));
	$player = vjs_resolve_player_template($vjsConf['player'] ?? 'html5-player.tpl');

	// Slideshow: launch video automatically
	$autoplay = isset($vjsConf['autoplay']) ? strbool($vjsConf['autoplay']) : false;
	if (!empty($page['slideshow']))
	{
		$refresh = 20;
		$autoplay = true;
		$loop = false;
	}

	$isProtected = !empty($conf['original_url_protection']);
	$rootUrl = get_root_url(); // Relative root URL — immune to Host-header poisoning (SEC-WEB-009)
	$imageId = isset($current['id']) ? (int) $current['id'] : 0;

	$file_wo_ext = pathinfo($currentPath);
	$file_base = isset($file_wo_ext['filename']) ? $file_wo_ext['filename'] : '';
	$file_dir = dirname($currentPath);

	// Poster URL: respect original_url_protection via Piwigo DerivativeImage
	$posterTarget = (isset($current['src_image']) && is_object($current['src_image']))
		? $current['src_image']
		: $current;
	$posterUrl = DerivativeImage::url(IMG_MEDIUM, $posterTarget);

	// Primary video source: strict .strm validation + original_url_protection enforcement (SEC-WEB-001, SEC-MISSED-003)
	$videos = array();
	if (strtolower($rawExt) === 'strm')
	{
		$strmUrl = VjsStrmValidator::readStrmFile($currentPath);
		if ($strmUrl !== null)
		{
			$videos[] = array(
				'src'        => $strmUrl,
				'ext'        => $extension,
				'resolution' => 'SD',
			);
		}
	}
	else
	{
		if ($isProtected)
		{
			// Inline action.php stream (part=e, download=false) — respects original_url_protection
			$primarySrc = get_action_url($imageId, 'e', false);
		}
		else
		{
			$primarySrc = embellish_url((string) ($current['element_url'] ?? ($rootUrl . $currentPath)));
		}
		$videos[] = array(
			'src'        => $primarySrc,
			'ext'        => $extension,
			'resolution' => 'SD',
		);
	}

	// Alternative representative streams: ONLY emit direct pwg_representative URLs when original_url_protection is OFF
	if (!$isProtected && !url_is_remote($currentPath))
	{
		$seenReal = array();
		$repDir = $file_dir . '/pwg_representative';
		if (is_dir($repDir))
		{
			foreach (new DirectoryIterator($repDir) as $entry)
			{
				if (!$entry->isFile())
				{
					continue;
				}
				$extLc = strtolower($entry->getExtension());
				$base = $entry->getBasename('.' . $entry->getExtension());
				if ($base === $file_base && in_array($extLc, array('ogg', 'ogv', 'mp4', 'm4v', 'webm', 'webmv'), true))
				{
					$real = $entry->getRealPath();
					if ($real !== false && !isset($seenReal[$real]))
					{
						$seenReal[$real] = true;
						$videos[] = array(
							'src'        => embellish_url($rootUrl . $file_dir . '/pwg_representative/' . $entry->getFilename()),
							'ext'        => vjs_get_mimetype_from_ext($extLc),
							'resolution' => 'SD',
						);
					}
				}
			}
		}
	}

	// HD video format: enforce BOTH $conf['enable_formats'] AND $user['enabled_high'] (fixes SEC-MISSED-003)
	$userEnabledHigh = isset($user['enabled_high'])
		&& ($user['enabled_high'] === true || $user['enabled_high'] === 'true' || $user['enabled_high'] === 1 || $user['enabled_high'] === '1');
	if (
		defined('IMAGE_FORMAT_TABLE')
		&& !empty($conf['enable_formats'])
		&& $userEnabledHigh
		&& $imageId > 0
	)
	{
		$sd_video_ext = strtolower($rawExt);
		$hd_video_ext_esc = pwg_db_real_escape_string('hd.' . $sd_video_ext);
		$query = 'SELECT format_id, ext FROM ' . IMAGE_FORMAT_TABLE
			. " WHERE image_id = {$imageId} AND LOWER(ext) = '{$hd_video_ext_esc}' LIMIT 1;";
		$formats = query2array($query);

		if (count($formats) === 1 && isset($formats[0]['ext']))
		{
			$formatId = isset($formats[0]['format_id']) ? (int) $formats[0]['format_id'] : null;
			$hdSrc = $isProtected
				? get_action_url($imageId, 'e', false, $formatId)
				: embellish_url(original_to_format(get_element_path($current), (string) $formats[0]['ext']));
			$videos[] = array(
				'src'        => $hdSrc,
				'ext'        => $extension,
				'resolution' => 'HD',
			);
		}
	}

	// Deterministic MP4-first sorting by MIME priority (BUG-CORE-017)
	if (count($videos) > 1)
	{
		$mimeRank = static function (string $mime): int {
			return match ($mime) {
				'application/x-mpegURL' => 0,
				'video/mp4'             => 1,
				'video/webm'            => 2,
				'video/ogg'             => 3,
				default                 => 4,
			};
		};
		usort($videos, static function (array $a, array $b) use ($mimeRank): int {
			return $mimeRank((string) $a['ext']) <=> $mimeRank((string) $b['ext']);
		});
	}

	/* Try to find WebVTT (only emit direct path when original_url_protection is OFF; supports .vtt and .VTT) */
	$subtitles = null;
	if (!$isProtected && !url_is_remote($currentPath))
	{
		foreach (array('vtt', 'VTT') as $vttExt)
		{
			$vttFile = $file_dir . '/pwg_representative/' . $file_base . '.' . $vttExt;
			if (is_file($vttFile))
			{
				$subtitles = array(
					'src'     => embellish_url($rootUrl . $vttFile),
					'srclang' => $language,
					'label'   => strtoupper($language),
				);
				break;
			}
		}
	}

	/* Thumbnail videojs plugin (glob-escaped + regex-parsed + usort; fixes BUG-CORE-002) */
	$thumbnails_plugin = isset($vjsConf['plugins']['thumbnails']) ? strbool($vjsConf['plugins']['thumbnails']) : false;
	$thumbnails = array();
	if ($thumbnails_plugin && !$isProtected && !url_is_remote($currentPath))
	{
		$thumbRotate = isset($current['rotation']) && is_numeric($current['rotation'])
			? vjs_piwigo_code_to_css_cw((int) $current['rotation'])
			: 0;
		$thumbnails = vjs_find_video_thumbnails(
			$file_dir . '/pwg_representative',
			$file_base,
			$rootUrl,
			$thumbRotate
		);
	}

	/* Watermark videojs plugin — uses Piwigo typed ImageStdParams::get_watermark() */
	$watermark_plugin = isset($vjsConf['plugins']['watermark']) ? strbool($vjsConf['plugins']['watermark']) : false;
	$watermark = array();
	if ($watermark_plugin && class_exists('ImageStdParams') && method_exists('ImageStdParams', 'get_watermark'))
	{
		$wm = ImageStdParams::get_watermark();
		if ($wm !== null && !empty($wm->file))
		{
			$watermark = array(
				'file'    => embellish_url($rootUrl . $wm->file),
				'xpos'    => (int) ($wm->xpos ?? 0),
				'ypos'    => (int) ($wm->ypos ?? 0),
				'xrepeat' => (int) ($wm->xrepeat ?? 0),
				'opacity' => max(0.0, min(1.0, ((float) ($wm->opacity ?? 100)) / 100.0)),
			);
		}
	}

	// Build strictly allowlisted HTML5 attribute string for backward compatibility
	$option_parts = array();
	if ($controls)
	{
		$option_parts[] = 'controls';
	}
	if ($autoplay)
	{
		$option_parts[] = 'autoplay';
	}
	if ($loop)
	{
		$option_parts[] = 'loop';
	}
	$option_parts[] = 'preload="' . $preload . '"';
	$options = implode(' ', $option_parts);

	// Select the template
	$template->set_filenames(
		array('vjs_content' => dirname(__FILE__) . '/template/' . $player)
	);

	// Get max-height and max-width from the picture derivative settings of the current session
	$deriv_max_height = $dims['deriv_max_height'];
	$deriv_max_width = $dims['deriv_max_width'];
	if (
		function_exists('pwg_get_session_var')
		&& class_exists('ImageStdParams')
		&& method_exists('ImageStdParams', 'get_defined_type_map')
	)
	{
		$deriv_type = pwg_get_session_var('picture_deriv', $conf['derivative_default_size'] ?? IMG_MEDIUM);
		$type_map = ImageStdParams::get_defined_type_map();
		if (is_array($type_map) && array_key_exists($deriv_type, $type_map))
		{
			$deriv_max_height = (int) $type_map[$deriv_type]->max_height();
			$deriv_max_width  = (int) $type_map[$deriv_type]->max_width();
		}
	}

	// Assign the template variables using get_root_url() . VIDEOJS_PATH (fixes SEC-WEB-009)
	$template->assign(
		array(
			'VIDEOJS_POSTER_URL'  => $posterUrl,
			'VIDEOJS_PATH'        => embellish_url($rootUrl . VIDEOJS_PATH),
			'VIDEOJS_LANG'        => $language,
			'VIDEOJS_LANG_EXISTS' => $languageExists,
			'WIDTH'               => (int) $width,
			'HEIGHT'              => (int) $height,
			'RATIO'               => (float) $ratioPct,
			'OPTIONS'             => $options,
			'VJS_CONTROLS'        => $controls,
			'VJS_AUTOPLAY'        => $autoplay,
			'VJS_LOOP'            => $loop,
			'VJS_PRELOAD'         => $preload,
			'VIDEOJS_SKIN'        => $skin,
			'VIDEOJS_SKINCSS'     => $skincss,
			'VIDEOJS_CUSTOMCSS'   => $customcss,
			'volume'              => (float) $volume,
			'subtitles'           => $subtitles,
			'subtitle_track'      => $subtitles,
			'thumbnails'          => $thumbnails,
			'zoomrotate'          => $zoomrotate,
			'watermark'           => $watermark,
			'videos'              => $videos,
			'DERIV_MAX_HEIGHT'    => (int) $deriv_max_height,
			'DERIV_MAX_WIDTH'     => (int) $deriv_max_width,
		)
	);

	// Return the rendered HTML
	$vjs_content = $template->parse('vjs_content', true);
	return $vjs_content;
}

function vjs_get_mimetype_icon($location, $element_info)
{
	$ext = is_scalar($element_info) ? strtolower((string) $element_info) : '';
	if (in_array($ext, array('ogg', 'ogv', 'mp4', 'm4v', 'webm', 'webmv', 'strm'), true))
	{
		$location = 'plugins/'
			. basename(dirname(__FILE__))
			. '/mimetypes/' . $ext . '.png';
	}
	return $location;
}

function strbool($value)
{
	return $value ? true : false;
}

function vjs_get_poster_file($file_list)
{
	foreach ($file_list as $file => $url)
	{
		if (file_exists($file))
		{
			return $url;
		}
	}
	return '';
}

function vjs_get_mimetype_from_ext($file_ext)
{
	$vjs_types = array(
		'ogg'   => 'video/ogg',
		'ogv'   => 'video/ogg',
		'mp4'   => 'video/mp4',
		'm4v'   => 'video/mp4',
		'webm'  => 'video/webm',
		'webmv' => 'video/webm',
		'strm'  => 'application/x-mpegURL',
	);
	return $vjs_types[strtolower((string) $file_ext)] ?? 'application/octet-stream';
}

function vjs_valid_extension($file_ext)
{
	$vjs_types = array(
		'ogg'   => 'video/ogg',
		'ogv'   => 'video/ogg',
		'mp4'   => 'video/mp4',
		'm4v'   => 'video/mp4',
		'webm'  => 'video/webm',
		'webmv' => 'video/webm',
		'strm'  => 'video/live',
	);
	return array_key_exists(strtolower((string) $file_ext), $vjs_types);
}

function vjs_read_strm($image, $block_private_ips = true, $allowed_root = null)
{
	$url = VjsStrmValidator::readStrmFile((string) $image, (bool) $block_private_ips, $allowed_root);
	return $url !== null ? $url : false;
}
?>
