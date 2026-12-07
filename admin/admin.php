<?php
/***********************************************
* File      :   admin.php
* Project   :   piwigo-videojs
* Descr     :   Thin delegating admin panel router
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

use PiwigoVideoJs\Admin\AdminRouter;

global $template, $conf, $lang, $page;

if (!class_exists('tabsheet') && is_file(PHPWG_ROOT_PATH . 'admin/include/tabsheet.class.php')) {
    include_once PHPWG_ROOT_PATH . 'admin/include/tabsheet.class.php';
}

if (!function_exists('vjs_resolve_admin_tab')) {
    /**
     * Resolves the requested admin tab against AdminRouter's strict allowlist.
     *
     * @param mixed                $requested_tab
     * @param array<string, mixed> $conf
     */
    function vjs_resolve_admin_tab($requested_tab, array $conf): string
    {
        return AdminRouter::resolveTab($requested_tab, $conf);
    }
}

$confArray = is_array($conf) ? $conf : [];

$template->set_filename('plugin_admin_content', __DIR__ . '/admin.tpl');

$requested_tab = $_GET['tab'] ?? AdminRouter::TAB_CONFIG;
$page['tab'] = vjs_resolve_admin_tab($requested_tab, $confArray);

$my_base_url = get_admin_plugin_menu_link(__FILE__);

$tabsheet = new tabsheet();
$tabsheet->add(
    AdminRouter::TAB_CONFIG,
    '<span class="icon-cog"></span>' . l10n('Configuration'),
    add_url_params($my_base_url, ['tab' => AdminRouter::TAB_CONFIG])
);

// Disable sync tab when Piwigo global synchronization is disabled
if (in_array(AdminRouter::TAB_SYNC, AdminRouter::allowedTabs($confArray), true)) {
    $tabsheet->add(
        AdminRouter::TAB_SYNC,
        '<span class="icon-arrows-cw"></span>' . l10n('Synchronize'),
        add_url_params($my_base_url, ['tab' => AdminRouter::TAB_SYNC])
    );
}

$tabsheet->select($page['tab']);
$tabsheet->assign();

$tabFiles = AdminRouter::tabFiles($page['tab'], __DIR__);
if (isset($tabsheet->sheets[$page['tab']]['url'])) {
    $my_base_url = $tabsheet->sheets[$page['tab']]['url'];
}

$template->set_filename('tab_data', $tabFiles['tpl']);
include_once $tabFiles['php'];
$template->assign_var_from_handle('TAB_DATA', 'tab_data');
$template->assign_var_from_handle('ADMIN_CONTENT', 'plugin_admin_content');
