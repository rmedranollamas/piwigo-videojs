<?php
/***********************************************
* File      :   admin.php
* Project   :   piwigo-videojs
* Descr     :   Generate the admin panel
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

// Check access and exit when user status is not ok
check_status(ACCESS_ADMINISTRATOR);

// Fetch the template.
global $template, $conf, $lang, $page;

if (!class_exists('tabsheet') && is_file(PHPWG_ROOT_PATH.'admin/include/tabsheet.class.php'))
{
	include_once(PHPWG_ROOT_PATH.'admin/include/tabsheet.class.php');
}

if (!function_exists('vjs_resolve_admin_tab'))
{
	function vjs_resolve_admin_tab($requested_tab, array $conf): string
	{
		$allowed_tabs = array('config');
		if (!empty($conf['enable_synchronization']))
		{
			$allowed_tabs[] = 'sync';
		}

		if (!is_string($requested_tab) || !in_array($requested_tab, $allowed_tabs, true))
		{
			return 'config';
		}

		return $requested_tab;
	}
}

// Add the template to the global template
$template->set_filename('plugin_admin_content', dirname(__FILE__).'/admin.tpl');

$requested_tab = isset($_GET['tab']) ? $_GET['tab'] : 'config';
$page['tab'] = vjs_resolve_admin_tab($requested_tab, is_array($conf) ? $conf : array());

$my_base_url = get_admin_plugin_menu_link(__FILE__);

$tabsheet = new tabsheet();
$tabsheet->add(
	'config',
	'<span class="icon-cog"></span>'.l10n('Configuration'),
	add_url_params($my_base_url, array('tab' => 'config'))
);
// Disable sync if global setting say so, http://piwigo.org/forum/viewtopic.php?id=22376
if (!empty($conf['enable_synchronization']))
{
	$tabsheet->add(
		'sync',
		'<span class="icon-arrows-cw"></span>'.l10n('Synchronize'),
		add_url_params($my_base_url, array('tab' => 'sync'))
	);
}

$tabsheet->select($page['tab']);
$tabsheet->assign();

$tab_map = array(
	'config' => array(__DIR__.'/admin_config.tpl', __DIR__.'/admin_config.php'),
	'sync'   => array(__DIR__.'/admin_sync.tpl',   __DIR__.'/admin_sync.php'),
);
list($tab_tpl, $tab_php) = $tab_map[$page['tab']];

if (isset($tabsheet->sheets[$page['tab']]['url']))
{
	$my_base_url = $tabsheet->sheets[$page['tab']]['url'];
}
$template->set_filename('tab_data', $tab_tpl);
include_once($tab_php);
$template->assign_var_from_handle('TAB_DATA', 'tab_data');
// Assign the template contents to ADMIN_CONTENT
$template->assign_var_from_handle('ADMIN_CONTENT', 'plugin_admin_content');

?>
