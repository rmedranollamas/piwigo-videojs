<?php
/***********************************************
* File      :   function_metadata.php
* Project   :   piwigo-videojs
* Descr     :   Thin backward-compatible adapter delegating to PiwigoVideoJs\Metadata\MetadataFormatter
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

require_once __DIR__ . '/autoload.php';

if (!function_exists('vjs_collect_scalar_strings')) {
	function vjs_collect_scalar_strings($value, array &$out): void
	{
		\PiwigoVideoJs\Metadata\MetadataFormatter::collectScalarStrings($value, $out);
	}
}

if (!function_exists('vjs_first_text')) {
	function vjs_first_text($source, $names)
	{
		$nameList = is_array($names) ? array_values(array_map('strval', $names)) : [];
		return \PiwigoVideoJs\Metadata\MetadataFormatter::firstText($source, $nameList);
	}
}

if (!function_exists('vjs_clean_keywords')) {
	function vjs_clean_keywords($keywords)
	{
		return \PiwigoVideoJs\Metadata\MetadataFormatter::cleanKeywords((string) $keywords);
	}
}

if (!function_exists('vjs_parse_rational')) {
	function vjs_parse_rational(string|int|float $raw): ?float
	{
		return \PiwigoVideoJs\Metadata\MetadataFormatter::parseRational($raw);
	}
}

if (!function_exists('vjs_normalize_rotation_to_piwigo_ccw')) {
	function vjs_normalize_rotation_to_piwigo_ccw(float $angle, bool $isClockwise): int
	{
		return \PiwigoVideoJs\Metadata\MetadataFormatter::normalizeRotationToPiwigoCcw($angle, $isClockwise);
	}
}

if (!function_exists('vjs_rotation_cw_to_piwigo_code')) {
	function vjs_rotation_cw_to_piwigo_code(int|float $cwDegrees): int
	{
		return \PiwigoVideoJs\Metadata\MetadataFormatter::rotationCwToPiwigoCode($cwDegrees);
	}
}

if (!function_exists('vjs_rotation_ccw_to_piwigo_code')) {
	function vjs_rotation_ccw_to_piwigo_code(int|float $ccwDegrees): int
	{
		return \PiwigoVideoJs\Metadata\MetadataFormatter::rotationCcwToPiwigoCode($ccwDegrees);
	}
}

if (!function_exists('vjs_piwigo_code_to_css_cw')) {
	function vjs_piwigo_code_to_css_cw(int $code): int
	{
		return \PiwigoVideoJs\Metadata\MetadataFormatter::piwigoCodeToCssCw($code);
	}
}

if (!function_exists('vjs_parse_safe_date')) {
	function vjs_parse_safe_date(?string $raw): ?string
	{
		return \PiwigoVideoJs\Metadata\MetadataFormatter::parseSafeDate($raw);
	}
}

if (!function_exists('vjs_filter_empty_preserve_zero')) {
	/**
	 * @param array<string, mixed> $data
	 * @return array<string, mixed>
	 */
	function vjs_filter_empty_preserve_zero(array $data): array
	{
		return \PiwigoVideoJs\Metadata\MetadataFormatter::filterEmptyPreserveZero($data);
	}
}

if (!function_exists('vjs_parse_iso6709')) {
	/**
	 * @return ?array{lat: float, lon: float, alt: ?string}
	 */
	function vjs_parse_iso6709(string $gps): ?array
	{
		return \PiwigoVideoJs\Metadata\MetadataFormatter::parseIso6709($gps);
	}
}

if (!function_exists('vjs_iso6709_altitude')) {
	function vjs_iso6709_altitude($gps)
	{
		return \PiwigoVideoJs\Metadata\MetadataFormatter::iso6709Altitude((string) $gps);
	}
}

if (!function_exists('vjs_hdr_label')) {
	function vjs_hdr_label($transfer, $dolbyVision = false)
	{
		return \PiwigoVideoJs\Metadata\MetadataFormatter::hdrLabel((string) $transfer, (bool) $dolbyVision);
	}
}

if (!function_exists('vjs_track_summary')) {
	function vjs_track_summary($languages)
	{
		return \PiwigoVideoJs\Metadata\MetadataFormatter::trackSummary(is_array($languages) ? $languages : []);
	}
}

if (!function_exists('formatBytes')) {
	function formatBytes($bytes, $precision = 1)
	{
		return \PiwigoVideoJs\Metadata\MetadataFormatter::formatBytes((float) $bytes, (int) $precision);
	}
}

if (!function_exists('formatBitRate')) {
	function formatBitRate($bps, $precision = 1)
	{
		return \PiwigoVideoJs\Metadata\MetadataFormatter::formatBitRate((float) $bps, (int) $precision);
	}
}

if (!function_exists('formatDuration')) {
	function formatDuration($secs)
	{
		return \PiwigoVideoJs\Metadata\MetadataFormatter::formatDuration((float) $secs);
	}
}

if (!function_exists('logMetadata')) {
	// Logs arrays, sub-arrays of metadata
	function logMetadata($prefix, $general)
	{
		global $logger;
		if (!is_iterable($general) || !isset($logger) || !is_object($logger) || !method_exists($logger, 'debug')) {
			return;
		}
		foreach ($general as $key => $value) {
			if (is_array($value)) {
				logMetadata($prefix . ' [' . $key . ']', $value);
			} else {
				$logger->debug($prefix . ' [' . $key . '] => ' . $value);
			}
		}
	}
}
