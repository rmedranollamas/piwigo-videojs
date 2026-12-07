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
	 * and XMP rational structs ({"Scale": "1/600", "Value": 9000} -> 15.0s).
	 *
	 * @param mixed $raw
	 */
	function vjs_parse_exiftool_duration($raw): ?float
	{
		if (is_array($raw)) {
			if (!isset($raw['Scale'], $raw['Value']) || !is_numeric($raw['Value'])) {
				return null;
			}
			$scaleStr = trim((string) $raw['Scale']);
			if (preg_match('/^([+-]?\d+(?:\.\d+)?)\s*\/\s*([+-]?\d+(?:\.\d+)?)$/', $scaleStr, $m)) {
				$den = (float) $m[2];
				if ($den === 0.0) {
					return null;
				}
				$scale = (float) $m[1] / $den;
			} elseif (is_numeric($scaleStr)) {
				$scale = (float) $scaleStr;
			} else {
				return null;
			}
			$seconds = $scale * (float) $raw['Value'];
			return ($seconds > 0.0 && is_finite($seconds)) ? round($seconds, 3) : null;
		}

		if (is_int($raw) || is_float($raw)) {
			return ($raw > 0 && is_finite((float) $raw)) ? round((float) $raw, 3) : null;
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
			return $v > 0.0 ? round($v, 3) : null;
		}
		if (count($parts) === 2 && is_numeric($parts[0]) && is_numeric($parts[1])) {
			$v = ((int) $parts[0] * 60) + (float) $parts[1];
			return $v > 0.0 ? round($v, 3) : null;
		}

		return null;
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
		$exif = [];
		$warnings = [];
		$errors = [];

		$res = VjsProcessRunner::probeWithExifTool($exiftoolBin, $filename);
		if (!$res->succeeded() || trim($res->stdout) === '') {
			$detail = $res->error !== null && $res->error !== '' ? ' (' . $res->error . ')' : '';
			$errors[] = 'ExifTool error reading file: ' . basename($filename) . $detail;
			return ['exif' => $exif, 'warnings' => $warnings, 'errors' => $errors];
		}

		$output = json_decode($res->stdout, true);
		if (!is_array($output) || !isset($output[0]) || !is_array($output[0])) {
			$errors[] = 'ExifTool error decoding JSON for file: ' . basename($filename);
			return ['exif' => $exif, 'warnings' => $warnings, 'errors' => $errors];
		}

		$general = $output[0];

		/* For the Piwigo SQL table */
		if (isset($general['FileSize']) && is_numeric($general['FileSize'])) {
			// The size must be stored in kB
			$exif['filesize'] = (float) $general['FileSize'] / 1024;
			$exif['FileSize'] = formatBytes((float) $general['FileSize']);
		}
		if (isset($general['ImageWidth']) && is_numeric($general['ImageWidth'])) {
			$exif['width'] = (string) (int) $general['ImageWidth'];
		}
		if (isset($general['ImageHeight']) && is_numeric($general['ImageHeight'])) {
			$exif['height'] = (string) (int) $general['ImageHeight'];
		}
		if (isset($general['Rotation']) && is_numeric($general['Rotation']) && (int) $general['Rotation'] !== 0) {
			if (!class_exists('pwg_image') && is_file(PHPWG_ROOT_PATH . 'admin/include/image.class.php')) {
				include_once PHPWG_ROOT_PATH . 'admin/include/image.class.php';
			}
			if (class_exists('pwg_image')) {
				$exif['rotation'] = pwg_image::get_rotation_code_from_angle((int) $general['Rotation']);
			}
		}
		if (isset($general['MediaCreateDate']) && is_scalar($general['MediaCreateDate'])) {
			$rawDate = trim((string) $general['MediaCreateDate']);
			if ($rawDate !== '' && !preg_match('/^0000[:-]00[:-]00/', $rawDate)) {
				if (strpos($rawDate, ':') !== false) {
					$normalized = (string) preg_replace('/^(\d{4}):(\d{2}):(\d{2})\b/', '$1-$2-$3', $rawDate);
					$timestamp = strtotime($normalized);
					if ($timestamp !== false && $timestamp > 0) {
						$exif['date_creation'] = date('Y-m-d H:i:s', $timestamp);
					}
				} elseif (preg_match('/^\d{9,10}/', $rawDate, $m)) {
					$exif['date_creation'] = date('Y-m-d H:i:s', (int) $m[0]);
				}
			}
		}
		if (
			isset($general['GPSLatitude'], $general['GPSLongitude'])
			&& is_numeric($general['GPSLatitude'])
			&& is_numeric($general['GPSLongitude'])
		) {
			$exif['latitude'] = $general['GPSLatitude'];
			$exif['longitude'] = $general['GPSLongitude'];
		}

		/* Author: 'Author' (includes QuickTime 'com.apple.quicktime.author'), then 'Artist' */
		foreach (['Author', 'Artist'] as $authorTag) {
			if (isset($general[$authorTag]) && is_scalar($general[$authorTag]) && trim((string) $general[$authorTag]) !== '') {
				$exif['author'] = trim((string) $general[$authorTag]);
				break;
			}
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
		$places = [];
		foreach ([
			'City'    => ['City', 'LocationShownCity'],
			'State'   => ['State', 'Province-State', 'LocationShownProvinceState'],
			'Country' => ['Country', 'Country-PrimaryLocationName', 'LocationShownCountryName'],
		] as $names) {
			if (($value = vjs_first_text($general, $names)) !== '') {
				$places[] = $value;
			}
		}
		if (count($places) > 0) {
			$exif['Location'] = implode(', ', $places);
		}

		/* For the VideoJS SQL table */
		if (isset($general['FileType']) && is_scalar($general['FileType'])) {
			$exif['FileType'] = (string) $general['FileType'];
		}
		if (isset($general['MIMEType']) && is_scalar($general['MIMEType'])) {
			$exif['MIMEtype'] = (string) $general['MIMEType'];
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
			$exif['GPSAltitude'] = $altVal . ' m';
		}

		/* Video */
		if (isset($general['VideoFrameRate']) && is_numeric($general['VideoFrameRate'])) {
			$exif['VideoFrameRate'] = round((float) $general['VideoFrameRate'], 2) . ' fps';
		}
		if (($codecId = vjs_first_text($general, ['CompressorID', 'VideoCodecID', 'CodecID', 'MajorBrand'])) !== '') {
			$exif['VideoCodecID'] = $codecId;
		}

		/* Audio */
		if (isset($general['AudioFormat']) && is_scalar($general['AudioFormat'])) {
			$exif['AudioCodecID'] = (string) $general['AudioFormat'];
		}
		if (isset($general['AudioBitsPerSample']) && is_scalar($general['AudioBitsPerSample'])) {
			$exif['AudioBitsPerSample'] = (string) $general['AudioBitsPerSample'];
		}
		if (isset($general['AudioChannels']) && is_scalar($general['AudioChannels'])) {
			$exif['AudioChannels'] = (string) $general['AudioChannels'];
		}
		if (isset($general['AudioSampleRate']) && is_numeric($general['AudioSampleRate'])) {
			$exif['AudioSampleRate'] = ((float) $general['AudioSampleRate'] / 1000) . ' kHz';
		}

		/* Title, Author, etc. */
		foreach (['Title', 'Genre', 'Artist', 'Description', 'Copyright'] as $tag) {
			if (isset($general[$tag]) && is_scalar($general[$tag])) {
				$exif[$tag] = (string) $general[$tag];
			}
		}

		/* Color (QuickTime 'nclc' or 'nclx' color information; numeric codes as ITU-T H.273) */
		$colorNames = [
			'ColorPrimaries' => [1 => 'BT.709', 5 => 'BT.601 PAL', 6 => 'BT.601 NTSC', 9 => 'BT.2020', 12 => 'Display P3'],
			'TransferCharacteristics' => [1 => 'BT.709', 13 => 'sRGB', 14 => 'BT.2020', 15 => 'BT.2020', 16 => 'SMPTE ST 2084 (PQ)', 18 => 'ARIB STD-B67 (HLG)'],
			'MatrixCoefficients' => [1 => 'BT.709', 5 => 'BT.601', 6 => 'BT.601', 9 => 'BT.2020 non-constant', 10 => 'BT.2020 constant'],
		];
		foreach ($colorNames as $colorTag => $names) {
			if (isset($general[$colorTag]) && is_scalar($general[$colorTag]) && (string) $general[$colorTag] !== '') {
				$rawColor = $general[$colorTag];
				$exif[$colorTag] = (is_int($rawColor) || ctype_digit((string) $rawColor)) && isset($names[(int) $rawColor])
					? $names[(int) $rawColor]
					: (string) $rawColor;
			}
		}
		if (isset($general['TransferCharacteristics']) && is_scalar($general['TransferCharacteristics']) && ($value = vjs_hdr_label((string) $general['TransferCharacteristics'])) !== '') {
			$exif['HDR'] = $value;
		}

		/* Camera, Software */
		foreach (['Make', 'Model', 'Software'] as $camKey) {
			if (isset($general[$camKey]) && is_scalar($general[$camKey])) {
				$exif[$camKey] = (string) $general[$camKey];
			}
		}

		return ['exif' => $exif, 'warnings' => $warnings, 'errors' => $errors];
	}
}

// Backward-compatible procedural include mode
if (
	isset($sync_options) && is_array($sync_options)
	&& !empty($sync_options['exiftool']) && is_string($sync_options['exiftool'])
	&& isset($filename) && is_string($filename)
) {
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
}
