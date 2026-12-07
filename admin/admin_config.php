<?php
/***********************************************
* File      :   admin_config.php
* Project   :   piwigo-videojs
* Descr     :   Generate the admin config panel
*
* Created   :   24.06.2012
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

// Defense-in-depth administrator access check
check_status(ACCESS_ADMINISTRATOR);

require_once dirname(__DIR__) . '/include/VjsCssSanitizer.php';
require_once dirname(__DIR__) . '/include/VjsMetadataCodec.php';
require_once dirname(__DIR__) . '/include/function_common.php';

global $template, $conf, $page;

// Available skins (only skins backed by existing CSS assets)
$available_skins = array(
	'vjs-default-skin' => 'default',
);

// Available players (legacy v4/v5/v6 templates purged)
$available_players = array(
	'html5-player.tpl' => 'Native Browser',
	'vjs-7-player.tpl' => 'Video.js v7',
);

// Available preload values
$available_preload = array(
	'auto' => 'Auto',
	'none' => 'None',
);

// Available language values keyed by stable ISO codes from video-js-7/lang/
$available_languages = array('en' => 'en');
$lang_dir = dirname(__DIR__) . '/video-js-7/lang';
if (is_dir($lang_dir) && ($handle = opendir($lang_dir)) !== false)
{
	while (false !== ($entry = readdir($handle)))
	{
		if (substr($entry, -3) !== '.js')
		{
			continue;
		}
		$code = substr($entry, 0, -3);
		if (preg_match('/^[a-z]{2}(?:-[A-Za-z]{2,4})?$/', $code) === 1)
		{
			$available_languages[$code] = $code;
		}
	}
	closedir($handle);
}
ksort($available_languages);

// Available height values
// http://en.wikipedia.org/wiki/Display_resolution
$available_height = array(
	'480' => 'EDTV: (720x480) ie: 480p',
	'576' => 'EDTV: (720×576) ie: 576p',
	'720' => 'HDReady: (1280x720) ie: 720p',
	'1080' => 'FullHD: (1920x1080) ie: 1080p',
	'2160' => '4k UHDTV: (3840×2160) ie: 2160p',
	'4320' => '8k UHDTV: (7680×4320) ie: 4320p',
);

// Load configuration safely with defaults
$vjs_conf_defaults = array(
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
$conf['vjs_conf'] = VjsMetadataCodec::decodeConfig($conf['vjs_conf'] ?? null, $vjs_conf_defaults);
if (in_array($conf['vjs_conf']['player'], array('vjs-4-player.tpl', 'vjs-5-player.tpl', 'vjs-6-player.tpl'), true))
{
	$conf['vjs_conf']['player'] = 'vjs-7-player.tpl';
}
elseif (!isset($available_players[$conf['vjs_conf']['player']]))
{
	$conf['vjs_conf']['player'] = 'html5-player.tpl';
}
if (!isset($available_skins[$conf['vjs_conf']['skin']]))
{
	$conf['vjs_conf']['skin'] = 'vjs-default-skin';
}
if (!isset($available_languages[$conf['vjs_conf']['language']]))
{
	$conf['vjs_conf']['language'] = 'en';
}

$customcss = (isset($conf['vjs_customcss']) && is_string($conf['vjs_customcss'])) ? $conf['vjs_customcss'] : '';

// Update conf if submitted in admin site
if (isset($_POST['submit']) && !empty($_POST['vjs_skin']))
{
	check_pwg_token();

	$quoteKeys = static function (array $map): string {
		return '/^(' . implode('|', array_map(
			static function ($k): string {
				return preg_quote((string) $k, '/');
			},
			array_keys($map)
		)) . ')$/';
	};

	check_input_parameter('vjs_skin',       $_POST, false, $quoteKeys($available_skins),     true);
	check_input_parameter('vjs_max_height', $_POST, false, $quoteKeys($available_height),    true);
	check_input_parameter('vjs_preload',    $_POST, false, $quoteKeys($available_preload),   true);
	check_input_parameter('vjs_volume',     $_POST, false, '/^(?:0(?:\.\d)?|1(?:\.0)?)$/',   true);
	check_input_parameter('vjs_language',   $_POST, false, $quoteKeys($available_languages), true);
	check_input_parameter('vjs_player',     $_POST, false, $quoteKeys($available_players),   true);

	$boolean_fields = array(
		'vjs_controls',
		'vjs_autoplay',
		'vjs_loop',
		'vjs_upscale',
		'vjs_zoomrotate',
		'vjs_thumbnails',
		'vjs_watermark',
		'vjs_resolution',
		'vjs_metadata',
	);

	foreach ($boolean_fields as $boolean_field)
	{
		check_input_parameter($boolean_field, $_POST, false, '/^(?:true|false)$/', true);
	}

	// Keep the value in the admin form
	$conf['vjs_conf'] = array(
		'skin'       => (string) $_POST['vjs_skin'],
		'max_height' => (string) $_POST['vjs_max_height'],
		'preload'    => (string) $_POST['vjs_preload'],
		'controls'   => get_boolean($_POST['vjs_controls']),
		'autoplay'   => get_boolean($_POST['vjs_autoplay']),
		'loop'       => get_boolean($_POST['vjs_loop']),
		'volume'     => (string) $_POST['vjs_volume'],
		'language'   => (string) $_POST['vjs_language'],
		'upscale'    => get_boolean($_POST['vjs_upscale']),
		'plugins'    => array(
			'zoomrotate' => get_boolean($_POST['vjs_zoomrotate']),
			'thumbnails' => get_boolean($_POST['vjs_thumbnails']),
			'watermark'  => get_boolean($_POST['vjs_watermark']),
			'resolution' => get_boolean($_POST['vjs_resolution']),
		),
		'player'     => (string) $_POST['vjs_player'],
		'metadata'   => get_boolean($_POST['vjs_metadata']),
	);

	// Undo Piwigo addslashes(), sanitize CSS strictly, and keep in-memory state fresh
	$raw_customcss = (isset($_POST['vjs_customcss']) && is_string($_POST['vjs_customcss']))
		? stripslashes($_POST['vjs_customcss'])
		: '';
	$customcss = VjsCssSanitizer::sanitize($raw_customcss);

	// Update config to DB (native array for vjs_conf, escaped string for vjs_customcss)
	conf_update_param('vjs_conf', $conf['vjs_conf'], true);
	conf_update_param('vjs_customcss', pwg_db_real_escape_string($customcss), false);
	$conf['vjs_customcss'] = $customcss;

	// The prefilter changes, we must delete compiled templates
	if (is_object($template) && method_exists($template, 'delete_compiled_templates'))
	{
		$template->delete_compiled_templates();
	}

	if (!isset($page['infos']) || !is_array($page['infos']))
	{
		$page['infos'] = array();
	}
	$page['infos'][] = l10n('Your configuration settings are saved');
}

/* Get statistics */
// All videos with supported extensions by VideoJS
$query = 'SELECT COUNT(*) FROM '.IMAGES_TABLE.' WHERE '.SQL_VIDEOS.';';
$row = pwg_db_fetch_row(pwg_query($query));
$nb_videos = (is_array($row) && isset($row[0])) ? (int) $row[0] : 0;

// All videos with supported extensions by VideoJS and thumb
$query = 'SELECT COUNT(*) FROM '.IMAGES_TABLE.' WHERE `representative_ext` IS NOT NULL AND '.SQL_VIDEOS.';';
$row = pwg_db_fetch_row(pwg_query($query));
$nb_videos_thumb = (is_array($row) && isset($row[0])) ? (int) $row[0] : 0;

// All videos with supported extensions by VideoJS and with GPS data
$query = 'SELECT COUNT(*) FROM '.IMAGES_TABLE.' WHERE `latitude` IS NOT NULL AND `longitude` IS NOT NULL AND '.SQL_VIDEOS.';';
$row = pwg_db_fetch_row(pwg_query($query));
$nb_videos_geotagged = (is_array($row) && isset($row[0])) ? (int) $row[0] : 0;

// Send user options result to template
$template->assign($conf['vjs_conf']);

// Send value to template (CUSTOM_CSS is escaped in admin_config.tpl via |escape:'html')
$template->assign(
	array(
		'PWG_TOKEN'           => get_pwg_token(),
		'AVAILABLE_PLAYERS'   => $available_players,
		'AVAILABLE_SKINS'     => $available_skins,
		'AVAILABLE_PRELOAD'   => $available_preload,
		'AVAILABLE_LANGUAGES' => $available_languages,
		'AVAILABLE_HEIGHT'    => $available_height,
		'CUSTOM_CSS'          => $customcss,
		'NB_VIDEOS'           => $nb_videos,
		'NB_VIDEOS_THUMB'     => $nb_videos_thumb,
		'NB_VIDEOS_GEOTAGGED' => $nb_videos_geotagged,
	)
);

?>
