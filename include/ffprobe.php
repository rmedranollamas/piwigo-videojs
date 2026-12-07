<?php
/***********************************************
* File      :   ffprobe.php
* Project   :   piwigo-videojs
* Descr     :   Thin backward-compatible adapter delegating to PiwigoVideoJs\Metadata\FfprobeExtractor
*
* Created   :   21.07.2018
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
require_once __DIR__ . '/function_metadata.php';

if (!function_exists('vjs_parse_ffprobe_json')) {
	/**
	 * @return array{exif: array<string, mixed>, warnings: list<string>, errors: list<string>}
	 */
	function vjs_parse_ffprobe_json(string $json, string $filenameLabel = ''): array
	{
		return \PiwigoVideoJs\Metadata\FfprobeExtractor::parseRawToArray($json, $filenameLabel);
	}
}

if (!function_exists('vjs_probe_ffprobe')) {
	/**
	 * @return array{exif: array<string, mixed>, warnings: list<string>, errors: list<string>}
	 */
	function vjs_probe_ffprobe(string $ffprobeBin, string $filename): array
	{
		return \PiwigoVideoJs\Metadata\FfprobeExtractor::probeFileToArray($ffprobeBin, $filename);
	}
}

// Backward-compatible procedural include mode
if (
	isset($sync_options) && is_array($sync_options)
	&& !empty($sync_options['ffprobe']) && is_string($sync_options['ffprobe'])
	&& isset($filename) && is_string($filename)
) {
	unset($general, $video, $audio);
	if (!isset($exif) || !is_array($exif)) {
		$exif = [];
	}
	if (!isset($warnings) || !is_array($warnings)) {
		$warnings = [];
	}
	if (!isset($errors) || !is_array($errors)) {
		$errors = [];
	}
	$vjsFfprobeRes = vjs_probe_ffprobe($sync_options['ffprobe'], $filename);
	$exif = array_merge($exif, $vjsFfprobeRes['exif']);
	$warnings = array_merge($warnings, $vjsFfprobeRes['warnings']);
	$errors = array_merge($errors, $vjsFfprobeRes['errors']);
	unset($vjsFfprobeRes);
}
