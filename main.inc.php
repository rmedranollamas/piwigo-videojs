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
add_event_handler('render_element_content', 'vjs_render_media', EVENT_HANDLER_PRIORITY_NEUTRAL, 2);

// Hook to display a fallback thumbnail if not defined
add_event_handler('get_mimetype_location', 'vjs_get_mimetype_icon', EVENT_HANDLER_PRIORITY_NEUTRAL, 2);

// Hook to sync metadata on upload or sync
add_event_handler('format_exif_data', 'vjs_format_exif_data', EVENT_HANDLER_PRIORITY_NEUTRAL, 3);

// Hook to display metadata on picture page
add_event_handler('get_element_metadata_available', 'vjs_metadata_available');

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

function vjs_format_exif_data($exif, $filename, $map)
{
	global $conf, $picture, $prefixeTable;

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

	$query = 'SELECT * FROM ' . $prefixeTable . 'image_videojs WHERE `id`=' . $image_id . ';';
	$result = pwg_query($query);
	$videojs_metadata = pwg_db_fetch_assoc($result);
	if (is_array($exif) && is_array($videojs_metadata) && isset($videojs_metadata['metadata']))
	{
		$video_metadata = VjsMetadataCodec::decode($videojs_metadata['metadata']);
		$exif = array_merge($exif, $video_metadata);
		// Add human readable strings
		if (isset($exif['width']) && isset($exif['height']))
		{
			$exif['resolution'] = $exif['width'] . 'x' . $exif['height'];
		}
		if (!class_exists('pwg_image') && is_file(PHPWG_ROOT_PATH . 'admin/include/image.class.php'))
		{
			include_once(PHPWG_ROOT_PATH . 'admin/include/image.class.php');
		}
		if (isset($exif['rotation']) && class_exists('pwg_image'))
		{
			$exif['rotation'] = pwg_image::get_rotation_angle_from_code($exif['rotation']) . '°';
		}
		ksort($exif);
	}

	return $exif;
}

function vjs_metadata_available($show_metadata, $element_path)
{
	return 1;
}

function vjs_render_media($content, $element_info = null)
{
	global $template, $picture, $page, $conf, $user, $refresh;

	$current = null;
	if (isset($picture) && is_array($picture) && isset($picture['current']) && is_array($picture['current']))
	{
		$current = $picture['current'];
	}
	elseif (is_array($element_info) && isset($element_info['current']) && is_array($element_info['current']))
	{
		$current = $element_info['current'];
	}
	elseif (is_array($element_info) && isset($element_info['path']))
	{
		$current = $element_info;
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

	// In case we handle a large video, define MAX_HEIGHT to limit the display size
	$MAX_HEIGHT = (isset($vjsConf['max_height']) && is_numeric($vjsConf['max_height']) && (int) $vjsConf['max_height'] > 0)
		? (int) $vjsConf['max_height']
		: 480;
	if (isset($user['maxheight']) && $user['maxheight'] !== '' && is_numeric($user['maxheight']) && (int) $user['maxheight'] > 0)
	{
		$MAX_HEIGHT = (int) $user['maxheight'];
	}

	$extension = vjs_get_mimetype_from_ext($rawExt);

	// Video file -- Guess resolution based on height
	$width = isset($current['width']) ? (int) $current['width'] : 0;
	$height = isset($current['height']) ? (int) $current['height'] : 0;
	if ($width <= 0 || $height <= 0)
	{
		// Fallback to default 16/9 resolution
		$height = 480;
		$width  = (int) round(16 * 480 / 9, 0);
	}

	// Resize if video is too high
	$ratio = $width / $height;
	if ($height > $MAX_HEIGHT)
	{
		$height = $MAX_HEIGHT;
		$width  = (int) round($ratio * $MAX_HEIGHT, 0);
	}

	// Upscale if video is too small
	$upscale = isset($vjsConf['upscale']) ? strbool($vjsConf['upscale']) : false;
	if ($upscale && $height < $MAX_HEIGHT)
	{
		$height = $MAX_HEIGHT;
		$width  = (int) round($ratio * $MAX_HEIGHT, 0);
	}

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

	// Deterministic MP4-first sorting by MIME priority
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

	/* Try to find WebVTT (only emit direct path when original_url_protection is OFF) */
	$subtitles = null;
	$subtitle_track = null;
	if (!$isProtected && !url_is_remote($currentPath))
	{
		$vttFile = $file_dir . '/pwg_representative/' . $file_base . '.vtt';
		if (file_exists($vttFile))
		{
			$vttUrl = embellish_url($rootUrl . $vttFile);
			$subtitle_track = array(
				'src'     => $vttUrl,
				'srclang' => $language,
				'label'   => 'English',
			);
			$subtitles = '<track kind="subtitles" src="'
				. htmlspecialchars($vttUrl, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')
				. '" srclang="'
				. htmlspecialchars($language, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')
				. '" label="English"></track>';
		}
	}

	/* Thumbnail videojs plugin */
	$thumbnails_plugin = isset($vjsConf['plugins']['thumbnails']) ? strbool($vjsConf['plugins']['thumbnails']) : false;
	$thumbnails = array();
	if ($thumbnails_plugin && !$isProtected && !url_is_remote($currentPath))
	{
		$filematch = $file_dir . '/pwg_representative/' . $file_base . '-th_*';
		$matches = glob($filematch);

		if (is_array($matches) && !empty($matches))
		{
			if (!class_exists('pwg_image') && is_file(PHPWG_ROOT_PATH . 'admin/include/image.class.php'))
			{
				include_once(PHPWG_ROOT_PATH . 'admin/include/image.class.php');
			}
			$rotate = class_exists('pwg_image')
				? pwg_image::get_rotation_angle_from_code($current['rotation'] ?? 0)
				: 0;
			$sort = array();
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
					'source' => embellish_url($rootUrl . $filename),
					'rotate' => (int) $rotate,
				);
				$sort['second'][] = $secVal;
			}
			if (!empty($sort['second']))
			{
				array_multisort($sort['second'], SORT_ASC, $thumbnails);
			}
		}
	}

	/* ZoomRotate videojs plugin */
	$zoomrotate_plugin = isset($vjsConf['plugins']['zoomrotate']) ? strbool($vjsConf['plugins']['zoomrotate']) : false;
	$zoomrotate = array();
	if ($zoomrotate_plugin && isset($current['rotation']) && $current['rotation'] !== null)
	{
		if (!class_exists('pwg_image') && is_file(PHPWG_ROOT_PATH . 'admin/include/image.class.php'))
		{
			include_once(PHPWG_ROOT_PATH . 'admin/include/image.class.php');
		}
		$rotate = class_exists('pwg_image')
			? (int) pwg_image::get_rotation_angle_from_code($current['rotation'])
			: 0;
		$zoomrotate = array(
			'rotate' => $rotate,
			'zoom'   => round($width / $height, 1, PHP_ROUND_HALF_DOWN),
		);
		$tmp_width = $width;
		$width = $height;
		$height = $tmp_width;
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

	// Compute aspect ratio percentage
	$ratioPct = ($width > 0) ? round($height / $width * 100, 2) : 56.25;

	// Get max-height and max-width from the picture derivative settings of the current session
	$deriv_max_height = 480;
	$deriv_max_width  = (int) round($ratio * 480, 0);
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
			'VIDEOJS_POSTER_URL' => $posterUrl,
			'VIDEOJS_PATH'       => embellish_url($rootUrl . VIDEOJS_PATH),
			'WIDTH'              => (int) $width,
			'HEIGHT'             => (int) $height,
			'RATIO'              => (float) $ratioPct,
			'OPTIONS'            => $options,
			'VJS_CONTROLS'       => $controls,
			'VJS_AUTOPLAY'       => $autoplay,
			'VJS_LOOP'           => $loop,
			'VJS_PRELOAD'        => $preload,
			'VIDEOJS_SKIN'       => $skin,
			'VIDEOJS_SKINCSS'    => $skincss,
			'VIDEOJS_CUSTOMCSS'  => $customcss,
			'volume'             => (float) $volume,
			'subtitles'          => $subtitles,
			'subtitle_track'     => $subtitle_track,
			'thumbnails'         => $thumbnails,
			'zoomrotate'         => $zoomrotate,
			'watermark'          => $watermark,
			'videos'             => $videos,
			'DERIV_MAX_HEIGHT'   => (int) $deriv_max_height,
			'DERIV_MAX_WIDTH'    => (int) $deriv_max_width,
		)
	);

	// Return the rendered HTML
	$vjs_content = $template->parse('vjs_content', true);
	return $vjs_content;
}

function vjs_get_mimetype_icon($location, $element_info)
{
	if (in_array($element_info, array('ogg', 'ogv', 'mp4', 'm4v', 'webm', 'webmv', 'strm'), true))
	{
		$location = 'plugins/'
			. basename(dirname(__FILE__))
			. '/mimetypes/' . $element_info . '.png';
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
