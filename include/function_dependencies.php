<?php
/***********************************************
* File      :   function_dependencies.php
* Project   :   piwigo-videojs
* Descr     :   Thin backward-compatible adapter delegating tool checks to VideoSyncCoordinator
*
* Created   :   26.09.2014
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

require_once __DIR__ . '/autoload.php';
require_once __DIR__ . '/function_caller.php';

use PiwigoVideoJs\Sync\VideoSyncCoordinator;

if (!function_exists('check')) {
	/**
	 * Safely validates and probes an allowlisted external binary without shell execution.
	 *
	 * @param mixed $binary
	 */
	function check($binary): bool
	{
		return VideoSyncCoordinator::checkBinary($binary);
	}
}

if (!function_exists('vjs_discover_sync_dependencies')) {
	/**
	 * Discovers allowlisted external binaries and updates runtime $sync_options and $warnings.
	 *
	 * @param array<string, mixed> $conf
	 * @param array<string, mixed> $sync_options
	 * @param list<string>         $warnings
	 * @return array<string, ?string>
	 */
	function vjs_discover_sync_dependencies(array $conf, array &$sync_options, array &$warnings): array
	{
		return VideoSyncCoordinator::discoverDependencies($conf, $sync_options, $warnings);
	}
}

// Backward-compatible procedural execution when included with $sync_options in scope
if (isset($sync_options) && is_array($sync_options)) {
	if (!isset($warnings) || !is_array($warnings)) {
		$warnings = [];
	}
	$vjsConfForDeps = (isset($conf) && is_array($conf)) ? $conf : [];
	vjs_discover_sync_dependencies($vjsConfForDeps, $sync_options, $warnings);
	unset($vjsConfForDeps);
}
