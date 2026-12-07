<?php
/***********************************************
* File      :   mediainfo.php
* Project   :   piwigo-videojs
* Descr     :   Thin backward-compatible adapter delegating to PiwigoVideoJs\Metadata\MediainfoExtractor
*
* Created   :   9.07.2013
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

if (!function_exists('vjs_mediainfo_field')) {
	function vjs_mediainfo_field(?SimpleXMLElement $node, string $name): ?string
	{
		return \PiwigoVideoJs\Metadata\MediainfoExtractor::readField($node, $name);
	}
}

if (!function_exists('vjs_parse_mediainfo_xml')) {
	/**
	 * @return array{exif: array<string, mixed>, warnings: list<string>, errors: list<string>}
	 */
	function vjs_parse_mediainfo_xml(string $xml, string $filenameLabel = ''): array
	{
		return \PiwigoVideoJs\Metadata\MediainfoExtractor::parseRawToArray($xml, $filenameLabel);
	}
}

if (!function_exists('vjs_probe_mediainfo')) {
	/**
	 * @return array{exif: array<string, mixed>, warnings: list<string>, errors: list<string>}
	 */
	function vjs_probe_mediainfo(string $mediainfoBin, string $filename): array
	{
		return \PiwigoVideoJs\Metadata\MediainfoExtractor::probeFileToArray($mediainfoBin, $filename);
	}
}

// Backward-compatible procedural include mode
if (
	isset($sync_options) && is_array($sync_options)
	&& !empty($sync_options['mediainfo']) && is_string($sync_options['mediainfo'])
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
	$vjsMediaInfoRes = vjs_probe_mediainfo($sync_options['mediainfo'], $filename);
	$exif = array_merge($exif, $vjsMediaInfoRes['exif']);
	$warnings = array_merge($warnings, $vjsMediaInfoRes['warnings']);
	$errors = array_merge($errors, $vjsMediaInfoRes['errors']);
	unset($vjsMediaInfoRes);
}
