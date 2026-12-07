<?php
/***********************************************
* File      :   function_metadata.php
* Project   :   piwigo-videojs
* Descr     :   Helper functions for parsing and formatting video metadata
*
* Created   :   23.03.2025
*
* Copyright 2025 <eddy@lelievre-berna.net>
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

/* Returns the first non-empty value found in $source (array or SimpleXMLElement)
 * for the given key names, as a trimmed string. Array values are joined with ', '. */
function vjs_first_text($source, $names) {
	if (!is_array($source) && !($source instanceof SimpleXMLElement))
	{
		return '';
	}
	foreach ($names as $name)
	{
		/* MediaInfo (SimpleXMLElement) stores its fields as child elements */
		if ($source instanceof SimpleXMLElement and isset($source->{$name}))
		{
			$value = $source->{$name};
		}
		else if (isset($source[$name]))
		{
			$value = $source[$name];
		}
		else
		{
			continue;
		}
		if (is_array($value))
		{
			$scalars = array_filter($value, 'is_scalar');
			$value = implode(', ', array_filter(array_map('strval', $scalars), 'strlen'));
		}
		else if (!is_scalar($value) && !($value instanceof SimpleXMLElement))
		{
			continue;
		}
		$value = trim((string)$value);
		if (strlen($value) > 0)
		{
			return $value;
		}
	}
	return '';
}

/* Cleans up a keyword list (separated by , ; or newlines): returns it as 'a, b, c' without duplicates */
function vjs_clean_keywords($keywords) {
	$seen = array();
	$list = array();
	$parts = preg_split('/[,;\r\n]+/', (string)$keywords);
	if (!is_array($parts))
	{
		return '';
	}
	$lowerFn = function_exists('mb_strtolower')
		? static fn(string $s): string => mb_strtolower($s, 'UTF-8')
		: 'strtolower';

	foreach ($parts as $keyword)
	{
		$keyword = trim($keyword);
		if ($keyword === '')
		{
			continue;
		}
		$key = $lowerFn($keyword);
		if (!isset($seen[$key]))
		{
			$seen[$key] = true;
			$list[] = $keyword;
		}
	}
	return implode(', ', $list);
}

/* Returns the altitude (e.g. '29.2 m') of an ISO 6709 location such as '+35.6445-139.7455+029.201/', or '' */
function vjs_iso6709_altitude($gps) {
	$value = preg_split('/(\+|\-|\/)/', (string)$gps, -1, PREG_SPLIT_DELIM_CAPTURE);
	if (is_array($value) and isset($value[5]) and isset($value[6]) and ($value[5] === '+' or $value[5] === '-') and is_numeric($value[6]))
	{
		return (float)($value[5].$value[6]).' m';
	}
	return '';
}

/* Returns 'HDR10 (PQ)' or 'HLG' from a transfer characteristic given by name or by
 * ITU-T H.273 code (16 = SMPTE ST 2084, 18 = ARIB STD-B67), 'Dolby Vision' if flagged, or '' */
function vjs_hdr_label($transfer, $dolbyVision = false) {
	$transfer = strtolower(trim((string)$transfer));
	$hdr = array();
	if ($transfer === '16' or strpos($transfer, '2084') !== false or $transfer === 'pq')
	{
		$hdr[] = 'HDR10 (PQ)';
	}
	else if ($transfer === '18' or strpos($transfer, 'b67') !== false or $transfer === 'hlg')
	{
		$hdr[] = 'HLG';
	}
	if ($dolbyVision)
	{
		$hdr[] = 'Dolby Vision';
	}
	return implode(' + ', $hdr);
}

/* Summarizes tracks from their languages: '2 (eng, fra)', or '1' if no language is known */
function vjs_track_summary($languages) {
	$known = array();
	foreach ($languages as $language)
	{
		$language = trim((string)$language);
		if ($language !== '' and strtolower($language) !== 'und' and !in_array($language, $known, true))
		{
			$known[] = $language;
		}
	}
	return count($languages).(count($known) > 0 ? ' ('.implode(', ', $known).')' : '');
}

// Returns the file size in KB, MB, GB or TB
function formatBytes($bytes, $precision = 1) {
	$units = array('B', 'KB', 'MB', 'GB', 'TB');

	$bytes = max((float)$bytes, 0.0);
	$pow = $bytes >= 1.0 ? (int)floor(log($bytes, 1000.0)) : 0;
	$pow = max(0, min($pow, count($units) - 1));
	$bytes /= pow(1000, $pow);

	return round($bytes, $precision).' '.$units[$pow];
}

// Returns the data rate in Kbit/s, Mbit/s
function formatBitRate($bps, $precision = 1) {
	$units = array('bit/s', 'Kbit/s', 'Mbit/s', 'Gbit/s');

	$bps = max((float)$bps, 0.0);
	$pow = $bps >= 1.0 ? (int)floor(log($bps, 1000.0)) : 0;
	$pow = max(0, min($pow, count($units) - 1));
	$bps /= pow(1000, $pow);

	return round($bps, $precision).' '.$units[$pow];
}

// Returns the video duration as "hh:mm:ss.sss"
function formatDuration($secs) {
	$totalMs = max(0, (int)round(((float)$secs) * 1000.0));
	$ms = $totalMs % 1000;
	$totalSec = intdiv($totalMs, 1000);
	$s = $totalSec % 60;
	$m = intdiv($totalSec, 60) % 60;
	$h = intdiv($totalSec, 3600);

	return sprintf('%02d:%02d:%02d.%03d', $h, $m, $s, $ms);
}

// Logs arrays, sub-arrays… of metadata
function logMetadata($prefix, $general) {
	global $logger;
	if (!is_iterable($general) || !isset($logger) || !is_object($logger) || !method_exists($logger, 'debug')) {
		return;
	}
	foreach ($general as $key => $value) {
		if (is_array($value)) {
			logMetadata($prefix.' ['.$key.']', $value);
		} else {
			$logger->debug($prefix.' ['.$key.'] => '.$value);
		}
	}
}
