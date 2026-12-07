<?php
/***********************************************
* File      :   admin_config.php
* Project   :   piwigo-videojs
* Descr     :   Thin delegating admin configuration entrypoint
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

if (!defined('PHPWG_ROOT_PATH')) {
    die('Hacking attempt!');
}

check_status(ACCESS_ADMINISTRATOR);

require_once dirname(__DIR__) . '/include/autoload.php';
require_once dirname(__DIR__) . '/include/function_common.php';

use PiwigoVideoJs\Admin\ConfigController;

global $template, $conf, $page;

$plugin_root = dirname(__DIR__);
$options = ConfigController::availableOptions($plugin_root);
$conf['vjs_conf'] = ConfigController::loadCurrentConfig($conf['vjs_conf'] ?? null, $plugin_root);
$customcss = (isset($conf['vjs_customcss']) && is_string($conf['vjs_customcss'])) ? $conf['vjs_customcss'] : '';

if (isset($_POST['submit']) && !empty($_POST['vjs_skin'])) {
    check_pwg_token();

    $result = ConfigController::handlePost($_POST, $conf['vjs_conf'], $plugin_root);
    if ($result['errors'] === []) {
        $conf['vjs_conf'] = $result['conf'];
        $customcss = $result['customcss'];

        conf_update_param('vjs_conf', $conf['vjs_conf'], true);
        conf_update_param('vjs_customcss', pwg_db_real_escape_string($customcss), false);
        $conf['vjs_customcss'] = $customcss;

        if (is_object($template) && method_exists($template, 'delete_compiled_templates')) {
            $template->delete_compiled_templates();
        }

        if (!isset($page['infos']) || !is_array($page['infos'])) {
            $page['infos'] = [];
        }
        $page['infos'] = array_merge($page['infos'], $result['infos']);
    } else {
        if (!isset($page['errors']) || !is_array($page['errors'])) {
            $page['errors'] = [];
        }
        $page['errors'] = array_merge($page['errors'], $result['errors']);
    }
}

$stats = ConfigController::fetchGalleryStats();

$template->assign($conf['vjs_conf']);
$template->assign([
    'PWG_TOKEN'           => get_pwg_token(),
    'AVAILABLE_PLAYERS'   => $options['players'],
    'AVAILABLE_SKINS'     => $options['skins'],
    'AVAILABLE_PRELOAD'   => $options['preload'],
    'AVAILABLE_LANGUAGES' => $options['languages'],
    'AVAILABLE_HEIGHT'    => $options['height'],
    'CUSTOM_CSS'          => $customcss,
    'NB_VIDEOS'           => $stats['nb_videos'],
    'NB_VIDEOS_THUMB'     => $stats['nb_videos_thumb'],
    'NB_VIDEOS_GEOTAGGED' => $stats['nb_videos_geotagged'],
    'VIDEOJS_PATH'        => VIDEOJS_PATH,
]);
