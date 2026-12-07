<?php
/***********************************************
* File      :   exiftool.php
* Project   :   piwigo-videojs
* Descr     :   Thin backward-compatible adapter delegating to PiwigoVideoJs\Metadata\ExiftoolExtractor
*
* Created   :   02.04.2015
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

if (!function_exists('vjs_parse_exiftool_duration')) {
	/**
	 * @param mixed $raw
	 */
	function vjs_parse_exiftool_duration($raw): ?float
	{
		return \PiwigoVideoJs\Metadata\MetadataFormatter::extractDurationSeconds($raw);
	}
}

if (!function_exists('vjs_parse_exiftool_json')) {
	/**
	 * @return array{exif: array<string, mixed>, warnings: list<string>, errors: list<string>}
	 */
	function vjs_parse_exiftool_json(string $json, string $filenameLabel = ''): array
	{
		return \PiwigoVideoJs\Metadata\ExiftoolExtractor::parseRawToArray($json, $filenameLabel);
	}
}

if (!function_exists('vjs_probe_exiftool')) {
	/**
	 * @return array{exif: array<string, mixed>, warnings: list<string>, errors: list<string>}
	 */
	function vjs_probe_exiftool(string $exiftoolBin, string $filename): array
	{
		return \PiwigoVideoJs\Metadata\ExiftoolExtractor::probeFileToArray($exiftoolBin, $filename);
	}
}

// Backward-compatible procedural include mode
if (
	isset($sync_options) && is_array($sync_options)
	&& !empty($sync_options['exiftool']) && is_string($sync_options['exiftool'])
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
	$vjsExiftoolRes = vjs_probe_exiftool($sync_options['exiftool'], $filename);
	$exif = array_merge($exif, $vjsExiftoolRes['exif']);
	$warnings = array_merge($warnings, $vjsExiftoolRes['warnings']);
	$errors = array_merge($errors, $vjsExiftoolRes['errors']);
	unset($vjsExiftoolRes);
}
