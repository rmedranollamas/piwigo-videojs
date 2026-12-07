<?php
/***********************************************
* File      :   admin_boot.php
* Project   :   piwigo-videojs
* Descr     :   Thin admin bootstrap registering Batch Manager and photo edit tab hooks
*
* Created   :   6.06.2013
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

require_once dirname(__DIR__) . '/include/autoload.php';
include_once dirname(__DIR__) . '/include/function_common.php';
include_once __DIR__ . '/admin_batchmanager.php';

use PiwigoVideoJs\Admin\PhotoEditController;

add_event_handler('tabsheet_before_select', 'vjs_add_tab', 55);

/**
 * Adds the VideoJS tab on photo edit screens for supported video items.
 *
 * @param array<string, mixed> $sheets
 * @param string               $id
 * @return array<string, mixed>
 */
function vjs_add_tab($sheets, $id)
{
    return PhotoEditController::addPhotoTab(
        is_array($sheets) ? $sheets : [],
        (string) $id,
        $_GET,
        basename(dirname(__DIR__))
    );
}
