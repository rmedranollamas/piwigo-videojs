<?php
/***********************************************
* File      :   function_upload.php
* Project   :   piwigo-videojs
* Descr     :   Thin Piwigo upload hook adapter delegating to VideoSyncCoordinator
*
* Created   :   4.10.2026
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
require_once __DIR__ . '/function_common.php';
require_once __DIR__ . '/function_sync.php';

use PiwigoVideoJs\Sync\VideoSyncCoordinator;

// Hook called by add_uploaded_file() once the new file is in place and before Piwigo reads metadata.
if (!function_exists('vjs_upload_file')) {
	add_event_handler('upload_file', 'vjs_upload_file', 60);
	function vjs_upload_file($representative_ext, $file_path)
	{
		return VideoSyncCoordinator::alignUploadedRepresentativeExt($representative_ext, $file_path);
	}
}

// Hook called at the end of add_uploaded_file() for new uploads and replaced videos.
if (!function_exists('vjs_end_add_uploaded_file')) {
	add_event_handler('loc_end_add_uploaded_file', 'vjs_end_add_uploaded_file');
	function vjs_end_add_uploaded_file($image_infos): void
	{
		global $conf, $prefixeTable;

		$confArray = (isset($conf) && is_array($conf)) ? $conf : [];
		$tablePrefix = (isset($prefixeTable) && is_string($prefixeTable)) ? $prefixeTable : '';

		VideoSyncCoordinator::syncUploadedElement($image_infos, $confArray, $tablePrefix);
	}
}
