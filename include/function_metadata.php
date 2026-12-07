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

/* Recursively collects trimmed non-empty scalar strings from nested arrays or SimpleXMLElements. */
if (!function_exists('vjs_collect_scalar_strings')) {
	function vjs_collect_scalar_strings($value, array &$out): void {
		if ($value instanceof SimpleXMLElement)
		{
			$text = trim((string)$value);
			if ($text !== '')
			{
				$out[] = $text;
			}
			return;
		}
		if (is_array($value))
		{
			foreach ($value as $item)
			{
				vjs_collect_scalar_strings($item, $out);
			}
			return;
		}
		if (is_scalar($value) && !is_bool($value))
		{
			$text = trim((string)$value);
			if ($text !== '')
			{
				$out[] = $text;
			}
		}
	}
}

/* Returns the first non-empty value found in $source (array or SimpleXMLElement)
 * for the given key names, as a trimmed string. Nested array values and repeated
 * XML child elements are joined with ', '. */
function vjs_first_text($source, $names) {
	if (!is_array($source) && !($source instanceof SimpleXMLElement))
	{
		return '';
	}
	foreach ($names as $name)
	{
		$parts = array();
		if ($source instanceof SimpleXMLElement)
		{
			/* MediaInfo (SimpleXMLElement) stores its fields as child elements (or under <extra>) */
			$nodes = null;
			if (isset($source->{$name}))
			{
				$nodes = $source->{$name};
			}
			elseif (isset($source->extra) && isset($source->extra->{$name}))
			{
				$nodes = $source->extra->{$name};
			}
			if ($nodes !== null)
			{
				foreach ($nodes as $node)
				{
					vjs_collect_scalar_strings($node, $parts);
				}
			}
		}
		elseif (array_key_exists($name, $source))
		{
			vjs_collect_scalar_strings($source[$name], $parts);
		}
		else
		{
			continue;
		}

		if (count($parts) > 0)
		{
			return implode(', ', $parts);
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

if (!function_exists('vjs_parse_rational')) {
	/**
	 * Safely parses a scalar number or rational string ("num/den", e.g. "30000/1001" or "1/600")
	 * into a finite float without ever triggering DivisionByZeroError.
	 */
	function vjs_parse_rational(string|int|float $raw): ?float
	{
		if (is_int($raw) || is_float($raw)) {
			$val = (float) $raw;
			if (!is_finite($val)) {
				return null;
			}
			return $val == 0.0 ? 0.0 : $val;
		}

		$s = trim($raw);
		if ($s === '') {
			return null;
		}

		if (preg_match('/^([+-]?\d+(?:\.\d+)?)\s*\/\s*([+-]?\d+(?:\.\d+)?)$/', $s, $m)) {
			$num = (float) $m[1];
			$den = (float) $m[2];
			if ($den == 0.0 || !is_finite($num) || !is_finite($den)) {
				return null;
			}
			$val = $num / $den;
			if (!is_finite($val)) {
				return null;
			}
			return $val == 0.0 ? 0.0 : $val;
		}

		if (is_numeric($s)) {
			$val = (float) $s;
			if (!is_finite($val)) {
				return null;
			}
			return $val == 0.0 ? 0.0 : $val;
		}

		return null;
	}
}

if (!function_exists('vjs_normalize_rotation_to_piwigo_ccw')) {
	/**
	 * Normalizes a clockwise or counter-clockwise rotation angle into Piwigo's native
	 * counter-clockwise (CCW) rotation code matching pwg_image::get_rotation_angle_from_code():
	 *   - code 0 => 0°   (upright; 0° CW / 0° CCW)
	 *   - code 1 => 90°  CCW (270° CW / +90° FFprobe Display Matrix)
	 *   - code 2 => 180° CCW (180° CW / +-180° FFprobe Display Matrix)
	 *   - code 3 => 270° CCW (90° CW  / -90° FFprobe Display Matrix)
	 *
	 * @param float $angle       Raw angle in degrees.
	 * @param bool  $isClockwise True for CW sources (ExifTool, MediaInfo, FFprobe tags.rotate);
	 *                           false for CCW sources (FFprobe Display Matrix side_data).
	 */
	function vjs_normalize_rotation_to_piwigo_ccw(float $angle, bool $isClockwise): int
	{
		if (!is_finite($angle)) {
			return 0;
		}

		$deg = (int) round($angle);
		$normalized = (($deg % 360) + 360) % 360;
		$ccwDegrees = $isClockwise ? (360 - $normalized) % 360 : $normalized;

		if (!class_exists('pwg_image') && is_file(PHPWG_ROOT_PATH . 'admin/include/image.class.php')) {
			include_once PHPWG_ROOT_PATH . 'admin/include/image.class.php';
		}
		if (class_exists('pwg_image')) {
			$code = pwg_image::get_rotation_code_from_angle($ccwDegrees);
			return is_int($code) ? $code : 0;
		}

		return match ($ccwDegrees) {
			90  => 1,
			180 => 2,
			270 => 3,
			default => 0,
		};
	}
}

if (!function_exists('vjs_rotation_cw_to_piwigo_code')) {
	function vjs_rotation_cw_to_piwigo_code(int|float $cwDegrees): int
	{
		return vjs_normalize_rotation_to_piwigo_ccw((float) $cwDegrees, true);
	}
}

if (!function_exists('vjs_rotation_ccw_to_piwigo_code')) {
	function vjs_rotation_ccw_to_piwigo_code(int|float $ccwDegrees): int
	{
		return vjs_normalize_rotation_to_piwigo_ccw((float) $ccwDegrees, false);
	}
}

if (!function_exists('vjs_piwigo_code_to_css_cw')) {
	/**
	 * Converts a Piwigo DB CCW rotation code (0..3) into a CSS clockwise degree angle (0, 90, 180, 270).
	 */
	function vjs_piwigo_code_to_css_cw(int $code): int
	{
		if (!class_exists('pwg_image') && is_file(PHPWG_ROOT_PATH . 'admin/include/image.class.php')) {
			include_once PHPWG_ROOT_PATH . 'admin/include/image.class.php';
		}
		$ccw = class_exists('pwg_image')
			? (int) pwg_image::get_rotation_angle_from_code($code)
			: match ($code) { 1 => 90, 2 => 180, 3 => 270, default => 0 };
		return (360 - ((($ccw % 360) + 360) % 360)) % 360;
	}
}

if (!function_exists('vjs_parse_safe_date')) {
	/**
	 * Parses and normalizes video creation timestamps consistently to UTC 'Y-m-d H:i:s'.
	 * Rejects zero/sentinel dates ('0000:00:00', QuickTime '1904-01-01', Unix epoch 0)
	 * and invalid strings without PHP 8 TypeError or server-timezone drift.
	 */
	function vjs_parse_safe_date(?string $raw): ?string
	{
		if ($raw === null) {
			return null;
		}
		$s = trim($raw);
		if ($s === '' || preg_match('/^0000[:-]00[:-]00/', $s)) {
			return null;
		}

		// Strip leading 'UTC ' prefix emitted by MediaInfo Recorded_Date / Encoded_Date
		$s = (string) preg_replace('/^UTC\s+/i', '', $s);
		// Normalize EXIF date prefix 'YYYY:MM:DD' -> 'YYYY-MM-DD'
		$s = (string) preg_replace('/^(\d{4}):(\d{2}):(\d{2})\b/', '$1-$2-$3', $s);

		// Pure Unix epoch integer string (9-10 digits)
		if (preg_match('/^\d{9,10}$/', $s)) {
			$ts = (int) $s;
			if ($ts <= 0) {
				return null;
			}
			$formatted = gmdate('Y-m-d H:i:s', $ts);
			$year = (int) substr($formatted, 0, 4);
			return ($year >= 1970 && $year <= 2100) ? $formatted : null;
		}

		// Require an explicit YYYY-MM-DD calendar date so ambiguous strings like "2020" or "now" are rejected
		if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})(?:[T\s](\d{2}):(\d{2})(?::(\d{2})(?:\.\d+)?)?(?:\s*(?:Z|UTC|GMT|[+-]\d{2}:?\d{2}))?)?$/i', $s, $m)) {
			return null;
		}

		$year = (int) $m[1];
		$month = (int) $m[2];
		$day = (int) $m[3];
		if (!checkdate($month, $day, $year)) {
			return null;
		}
		if (isset($m[4]) && $m[4] !== '') {
			$hour = (int) $m[4];
			$min = (int) $m[5];
			$sec = (isset($m[6]) && $m[6] !== '') ? (int) $m[6] : 0;
			if ($hour > 23 || $min > 59 || $sec > 60) {
				return null;
			}
		}

		try {
			$utc = new DateTimeZone('UTC');
			$dt = new DateTimeImmutable($s, $utc);
			$dtUtc = $dt->setTimezone($utc);
			$utcYear = (int) $dtUtc->format('Y');
			if ($dtUtc->getTimestamp() <= 0 || $utcYear < 1970 || $utcYear > 2100) {
				return null;
			}
			return $dtUtc->format('Y-m-d H:i:s');
		} catch (Throwable) {
			return null;
		}
	}
}

if (!function_exists('vjs_filter_empty_preserve_zero')) {
	/**
	 * Strips null, false, empty/whitespace-only strings, and empty arrays while
	 * preserving valid numeric zero values (0, 0.0, '0', '0.0').
	 *
	 * @param array<string, mixed> $data
	 * @return array<string, mixed>
	 */
	function vjs_filter_empty_preserve_zero(array $data): array
	{
		return array_filter(
			$data,
			static function ($v): bool {
				if ($v === null || $v === false) {
					return false;
				}
				if (is_string($v)) {
					return trim($v) !== '';
				}
				if (is_array($v)) {
					return $v !== [];
				}
				return true;
			}
		);
	}
}

if (!function_exists('vjs_parse_iso6709')) {
	/**
	 * Strict ISO 6709 GPS parser validating coordinate bounds and stripping CRS suffixes.
	 * Preserves 0.0 coordinates at the Equator and Prime Meridian.
	 *
	 * @return ?array{lat: float, lon: float, alt: ?string}
	 */
	function vjs_parse_iso6709(string $gps): ?array
	{
		if (!preg_match('/^([+-]\d{1,2}(?:\.\d+)?)([+-]\d{1,3}(?:\.\d+)?)([+-]\d+(?:\.\d+)?)?(?:CRS[^\/]*)?\/?$/', trim($gps), $m)) {
			return null;
		}
		$lat = (float) $m[1];
		$lon = (float) $m[2];
		if ($lat < -90.0 || $lat > 90.0 || $lon < -180.0 || $lon > 180.0) {
			return null;
		}
		if ($lat == 0.0) {
			$lat = 0.0;
		}
		if ($lon == 0.0) {
			$lon = 0.0;
		}
		$alt = null;
		if (isset($m[3]) && $m[3] !== '') {
			$altVal = (float) $m[3];
			if ($altVal == 0.0) {
				$altVal = 0.0;
			}
			$alt = $altVal . ' m';
		}
		return ['lat' => $lat, 'lon' => $lon, 'alt' => $alt];
	}
}

/* Returns the altitude (e.g. '29.2 m') of an ISO 6709 location such as '+35.6445-139.7455+029.201/', or '' */
function vjs_iso6709_altitude($gps) {
	$parsed = vjs_parse_iso6709((string)$gps);
	return ($parsed !== null && $parsed['alt'] !== null) ? $parsed['alt'] : '';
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
	$scaled = $bytes / pow(1000, $pow);
	if (round($scaled, $precision) >= 1000.0 && $pow < count($units) - 1)
	{
		$scaled /= 1000.0;
		$pow++;
	}

	return round($scaled, $precision).' '.$units[$pow];
}

// Returns the data rate in Kbit/s, Mbit/s
function formatBitRate($bps, $precision = 1) {
	$units = array('bit/s', 'Kbit/s', 'Mbit/s', 'Gbit/s');

	$bps = max((float)$bps, 0.0);
	$pow = $bps >= 1.0 ? (int)floor(log($bps, 1000.0)) : 0;
	$pow = max(0, min($pow, count($units) - 1));
	$scaled = $bps / pow(1000, $pow);
	if (round($scaled, $precision) >= 1000.0 && $pow < count($units) - 1)
	{
		$scaled /= 1000.0;
		$pow++;
	}

	return round($scaled, $precision).' '.$units[$pow];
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
