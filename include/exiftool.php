<?php
/***********************************************
* File      :   exiftool.php
* Project   :   piwigo-videojs
* Descr     :   Handle general video parsing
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

require_once __DIR__ . '/VjsProcessRunner.php';
require_once __DIR__ . '/function_metadata.php';

if (!function_exists('vjs_parse_exiftool_duration')) {
	/**
	 * Parses ExifTool Duration across numeric seconds, HH:MM:SS(.sss), MM:SS(.sss),
	 * and XMP rational structs ({"Scale": "1/600", "Value": 9000} -> 15.0s; Scale * Value is already seconds).
	 *
	 * @param mixed $raw
	 */
	function vjs_parse_exiftool_duration($raw): ?float
	{
		if (is_array($raw)) {
			if (
				!isset($raw['Scale'], $raw['Value'])
				|| !is_numeric($raw['Value'])
				|| (!is_string($raw['Scale']) && !is_int($raw['Scale']) && !is_float($raw['Scale']))
			) {
				return null;
			}
			$scale = vjs_parse_rational($raw['Scale']);
			if ($scale === null) {
				return null;
			}
			$seconds = $scale * (float) $raw['Value'];
			return ($seconds > 0.0 && is_finite($seconds)) ? round($seconds, 3) : null;
		}

		if (is_int($raw) || is_float($raw)) {
			$val = (float) $raw;
			return ($val > 0.0 && is_finite($val)) ? round($val, 3) : null;
		}

		if (!is_string($raw)) {
			return null;
		}
		$s = trim($raw);
		if ($s === '') {
			return null;
		}
		if (is_numeric($s)) {
			$v = (float) $s;
			return ($v > 0.0 && is_finite($v)) ? round($v, 3) : null;
		}

		$parts = explode(':', $s);
		if (count($parts) === 3 && is_numeric($parts[0]) && is_numeric($parts[1]) && is_numeric($parts[2])) {
			$v = ((int) $parts[0] * 3600) + ((int) $parts[1] * 60) + (float) $parts[2];
			return ($v > 0.0 && is_finite($v)) ? round($v, 3) : null;
		}
		if (count($parts) === 2 && is_numeric($parts[0]) && is_numeric($parts[1])) {
			$v = ((int) $parts[0] * 60) + (float) $parts[1];
			return ($v > 0.0 && is_finite($v)) ? round($v, 3) : null;
		}

		return null;
	}
}

if (!function_exists('vjs_parse_exiftool_json')) {
	/**
	 * Pure, directly unit-testable ExifTool JSON parser (-struct -n -json output).
	 * Initializes fresh local track state on every call so zero cross-video leakage occurs.
	 *
	 * @return array{exif: array<string, mixed>, warnings: list<string>, errors: list<string>}
	 */
	function vjs_parse_exiftool_json(string $json, string $filenameLabel = ''): array
	{
		$exif = [];
		$warnings = [];
		$errors = [];
		$general = [];
		$video = [];
		$audio = [];

		$labelSuffix = $filenameLabel !== '' ? ' for file: ' . $filenameLabel : '';
		if (trim($json) === '') {
			$errors[] = 'ExifTool returned empty JSON' . $labelSuffix;
			return ['exif' => $exif, 'warnings' => $warnings, 'errors' => $errors];
		}

		$output = json_decode($json, true);
		if (!is_array($output) || !isset($output[0]) || !is_array($output[0])) {
			$errors[] = 'ExifTool error decoding JSON' . $labelSuffix;
			return ['exif' => $exif, 'warnings' => $warnings, 'errors' => $errors];
		}

		$general = $output[0];

		/* For the Piwigo SQL table */
		if (isset($general['FileSize']) && is_numeric($general['FileSize'])) {
			// The size must be stored in kB
			$exif['filesize'] = (int) round(((float) $general['FileSize']) / 1024.0);
			$exif['FileSize'] = formatBytes((float) $general['FileSize']);
		}
		if (isset($general['ImageWidth']) && is_numeric($general['ImageWidth'])) {
			$exif['width'] = (string) (int) $general['ImageWidth'];
		}
		if (isset($general['ImageHeight']) && is_numeric($general['ImageHeight'])) {
			$exif['height'] = (string) (int) $general['ImageHeight'];
		}
		if (isset($general['Rotation']) && is_numeric($general['Rotation'])) {
			// ExifTool reports CW degrees -> normalize to Piwigo's native CCW rotation code (0..3)
			$exif['rotation'] = vjs_normalize_rotation_to_piwigo_ccw((float) $general['Rotation'], true);
		}

		foreach (['CreationDate', 'MediaCreateDate', 'CreateDate', 'DateTimeOriginal'] as $dateTag) {
			if (isset($general[$dateTag]) && is_scalar($general[$dateTag]) && !is_bool($general[$dateTag])) {
				$parsedDate = vjs_parse_safe_date((string) $general[$dateTag]);
				if ($parsedDate !== null) {
					$exif['date_creation'] = $parsedDate;
					break;
				}
			}
		}

		if (
			isset($general['GPSLatitude'], $general['GPSLongitude'])
			&& is_numeric($general['GPSLatitude'])
			&& is_numeric($general['GPSLongitude'])
		) {
			$lat = (float) $general['GPSLatitude'];
			$lon = (float) $general['GPSLongitude'];
			if (
				isset($general['GPSLatitudeRef'])
				&& is_scalar($general['GPSLatitudeRef'])
				&& stripos(trim((string) $general['GPSLatitudeRef']), 's') === 0
				&& $lat > 0.0
			) {
				$lat = -$lat;
			}
			if (
				isset($general['GPSLongitudeRef'])
				&& is_scalar($general['GPSLongitudeRef'])
				&& stripos(trim((string) $general['GPSLongitudeRef']), 'w') === 0
				&& $lon > 0.0
			) {
				$lon = -$lon;
			}
			if ($lat >= -90.0 && $lat <= 90.0 && $lon >= -180.0 && $lon <= 180.0) {
				$exif['latitude'] = $lat == 0.0 ? 0.0 : $lat;
				$exif['longitude'] = $lon == 0.0 ? 0.0 : $lon;
			}
		}

		/* Author: 'Author' (includes QuickTime 'com.apple.quicktime.author'), then 'Artist' */
		if (($authorVal = vjs_first_text($general, ['Author', 'Artist'])) !== '') {
			$exif['author'] = $authorVal;
		}

		/* Name, comment and tags, for the Piwigo SQL tables (used only to fill empty fields and add tags) */
		if (($value = vjs_first_text($general, ['Title'])) !== '') {
			$exif['name'] = $value;
		}
		if (($value = vjs_first_text($general, ['Description', 'Comment', 'Synopsis'])) !== '') {
			$exif['comment'] = $value;
		}
		if (($value = vjs_clean_keywords(vjs_first_text($general, ['Keywords', 'Subject', 'Category']))) !== '') {
			$exif['tags'] = $value;
		}

		/* Place names (City, State, Country): shown as 'Location' (not added to the tags) */
		$locationShownEntry = null;
		if (isset($general['LocationShown']) && is_array($general['LocationShown'])) {
			if (isset($general['LocationShown'][0]) && is_array($general['LocationShown'][0])) {
				$locationShownEntry = $general['LocationShown'][0];
			} else {
				$locationShownEntry = $general['LocationShown'];
			}
		}
		$places = [];
		foreach ([
			'City'    => [['City', 'LocationShownCity'], ['City']],
			'State'   => [['State', 'Province-State', 'LocationShownProvinceState'], ['ProvinceState', 'State']],
			'Country' => [['Country', 'Country-PrimaryLocationName', 'LocationShownCountryName'], ['CountryName', 'Country']],
		] as [$flatNames, $structNames]) {
			$value = vjs_first_text($general, $flatNames);
			if ($value === '' && is_array($locationShownEntry)) {
				$value = vjs_first_text($locationShownEntry, $structNames);
			}
			if ($value !== '') {
				$places[] = $value;
			}
		}
		if (count($places) > 0) {
			$exif['Location'] = implode(', ', $places);
		}

		/* For the VideoJS SQL table */
		if (($fileType = vjs_first_text($general, ['FileType'])) !== '') {
			$exif['FileType'] = $fileType;
		}
		if (($mimeType = vjs_first_text($general, ['MIMEType'])) !== '') {
			$exif['MIMEtype'] = $mimeType;
		}
		if (isset($general['Duration'])) {
			$parsedDuration = vjs_parse_exiftool_duration($general['Duration']);
			if ($parsedDuration !== null) {
				$exif['Duration'] = formatDuration($parsedDuration);
				$exif['DurationSeconds'] = $parsedDuration;
			}
		}
		if (!isset($exif['Duration']) && isset($general['TrackDuration'])) {
			$parsedTrackDuration = vjs_parse_exiftool_duration($general['TrackDuration']);
			if ($parsedTrackDuration !== null) {
				$exif['Duration'] = formatDuration($parsedTrackDuration);
				$exif['DurationSeconds'] = $parsedTrackDuration;
			}
		}
		if (isset($general['AvgBitrate']) && is_numeric($general['AvgBitrate'])) {
			$exif['AvgBitrate'] = formatBitRate((float) $general['AvgBitrate']);
		}
		if (isset($general['GPSAltitude']) && is_numeric($general['GPSAltitude'])) {
			$altVal = (float) $general['GPSAltitude'];
			if (
				isset($general['GPSAltitudeRef'])
				&& is_scalar($general['GPSAltitudeRef'])
				&& ((string) $general['GPSAltitudeRef'] === '1' || stripos((string) $general['GPSAltitudeRef'], 'below') !== false)
			) {
				$altVal = -abs($altVal);
			}
			$exif['GPSAltitude'] = ($altVal == 0.0 ? 0.0 : $altVal) . ' m';
		}

		/* Video */
		if (isset($general['VideoFrameRate']) && is_numeric($general['VideoFrameRate'])) {
			$fps = (float) $general['VideoFrameRate'];
			if ($fps > 0.0 && $fps <= 1000.0 && is_finite($fps)) {
				$exif['VideoFrameRate'] = round($fps, 2) . ' fps';
			}
		}
		if (($codecId = vjs_first_text($general, ['CompressorID', 'VideoCodecID', 'VideoCodec', 'CodecID'])) !== '') {
			$exif['VideoCodecID'] = $codecId;
		}

		/* Audio */
		if (($audioCodec = vjs_first_text($general, ['AudioFormat'])) !== '') {
			$exif['AudioCodecID'] = $audioCodec;
		}
		if (isset($general['AudioBitsPerSample']) && is_scalar($general['AudioBitsPerSample']) && !is_bool($general['AudioBitsPerSample'])) {
			$exif['AudioBitsPerSample'] = (string) $general['AudioBitsPerSample'];
		}
		if (isset($general['AudioChannels']) && is_scalar($general['AudioChannels']) && !is_bool($general['AudioChannels'])) {
			$exif['AudioChannels'] = (string) $general['AudioChannels'];
		}
		if (isset($general['AudioSampleRate']) && is_numeric($general['AudioSampleRate'])) {
			$exif['AudioSampleRate'] = round(((float) $general['AudioSampleRate']) / 1000.0, 2) . ' kHz';
		}

		/* Title, Author, etc. (uses vjs_first_text() so -struct XMP arrays flatten safely) */
		foreach (['Title', 'Genre', 'Artist', 'Description', 'Copyright'] as $tag) {
			if (($val = vjs_first_text($general, [$tag])) !== '') {
				$exif[$tag] = $val;
			}
		}

		/* Color (QuickTime 'nclc' or 'nclx' color information; numeric codes as ITU-T H.273) */
		$colorNames = [
			'ColorPrimaries' => [1 => 'BT.709', 5 => 'BT.601 PAL', 6 => 'BT.601 NTSC', 9 => 'BT.2020', 12 => 'Display P3'],
			'TransferCharacteristics' => [1 => 'BT.709', 13 => 'sRGB', 14 => 'BT.2020', 15 => 'BT.2020', 16 => 'SMPTE ST 2084 (PQ)', 18 => 'ARIB STD-B67 (HLG)'],
			'MatrixCoefficients' => [1 => 'BT.709', 5 => 'BT.601', 6 => 'BT.601', 9 => 'BT.2020 non-constant', 10 => 'BT.2020 constant'],
		];
		foreach ($colorNames as $colorTag => $names) {
			if (isset($general[$colorTag]) && is_scalar($general[$colorTag]) && !is_bool($general[$colorTag])) {
				$rawStr = trim((string) $general[$colorTag]);
				$rawLc = strtolower($rawStr);
				// Skip empty, 'unknown', 'unspecified', 'reserved', and ITU-T H.273 code 2 (Unspecified)
				if ($rawStr === '' || $rawStr === '2' || in_array($rawLc, ['unknown', 'unspecified', 'reserved'], true)) {
					continue;
				}
				$exif[$colorTag] = ctype_digit($rawStr) && isset($names[(int) $rawStr])
					? $names[(int) $rawStr]
					: $rawStr;
			}
		}
		if (isset($general['TransferCharacteristics']) && is_scalar($general['TransferCharacteristics']) && !is_bool($general['TransferCharacteristics'])) {
			if (($value = vjs_hdr_label((string) $general['TransferCharacteristics'])) !== '') {
				$exif['HDR'] = $value;
			}
		}

		/* Camera, Software */
		foreach (['Make', 'Model', 'Software'] as $camKey) {
			if (($val = vjs_first_text($general, [$camKey])) !== '') {
				$exif[$camKey] = $val;
			}
		}

		unset($general, $video, $audio);

		return [
			'exif'     => vjs_filter_empty_preserve_zero($exif),
			'warnings' => $warnings,
			'errors'   => $errors,
		];
	}
}

if (!function_exists('vjs_probe_exiftool')) {
	/**
	 * Extracts video metadata via VjsProcessRunner::probeWithExifTool() without shell calls,
	 * process-global environment mutation, or fatal exits.
	 *
	 * @return array{exif: array<string, mixed>, warnings: list<string>, errors: list<string>}
	 */
	function vjs_probe_exiftool(string $exiftoolBin, string $filename): array
	{
		$res = VjsProcessRunner::probeWithExifTool($exiftoolBin, $filename);
		if (!$res->succeeded() || trim($res->stdout) === '') {
			$detail = $res->error !== null && $res->error !== '' ? ' (' . $res->error . ')' : '';
			return [
				'exif'     => [],
				'warnings' => [],
				'errors'   => ['ExifTool error reading file: ' . basename($filename) . $detail],
			];
		}

		return vjs_parse_exiftool_json($res->stdout, basename($filename));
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
