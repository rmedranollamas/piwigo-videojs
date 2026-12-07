<?php
/***********************************************
* File      :   mediainfo.php
* Project   :   piwigo-videojs
* Descr     :   Handle metadata video parsing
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

require_once __DIR__ . '/VjsProcessRunner.php';
require_once __DIR__ . '/function_metadata.php';

if (!function_exists('vjs_mediainfo_field')) {
	/**
	 * Safely reads a SimpleXMLElement child element (or MediaInfo 2.0 <extra> child element)
	 * as a trimmed UTF-8 string. Never reads XML attributes and never leaks SimpleXMLElement objects.
	 */
	function vjs_mediainfo_field(?SimpleXMLElement $node, string $name): ?string
	{
		if ($node === null) {
			return null;
		}
		if (isset($node->{$name})) {
			$val = trim((string) $node->{$name});
			if ($val !== '') {
				return $val;
			}
		}
		if (isset($node->extra) && isset($node->extra->{$name})) {
			$val = trim((string) $node->extra->{$name});
			if ($val !== '') {
				return $val;
			}
		}
		return null;
	}
}

if (!function_exists('vjs_parse_mediainfo_xml')) {
	/**
	 * Pure, directly unit-testable MediaInfo XML parser supporting both modern
	 * MediaInfo 18+ (<media>) and legacy MediaInfo < 18 (<File>) schemas.
	 *
	 * @return array{exif: array<string, mixed>, warnings: list<string>, errors: list<string>}
	 */
	function vjs_parse_mediainfo_xml(string $xml, string $filenameLabel = ''): array
	{
		$exif = [];
		$warnings = [];
		$errors = [];

		if (!class_exists('SimpleXMLElement')) {
			$warnings[] = l10n('SYNC_MEDIAINFO_ERROR');
			return ['exif' => $exif, 'warnings' => $warnings, 'errors' => $errors];
		}

		$labelSuffix = $filenameLabel !== '' ? ' for file: ' . $filenameLabel : '';
		if (trim($xml) === '') {
			$errors[] = 'MediaInfo returned empty XML' . $labelSuffix;
			return ['exif' => $exif, 'warnings' => $warnings, 'errors' => $errors];
		}

		$prevErrors = libxml_use_internal_errors(true);
		libxml_clear_errors();
		$doc = simplexml_load_string($xml, SimpleXMLElement::class, LIBXML_NONET | LIBXML_NOCDATA);
		libxml_clear_errors();
		libxml_use_internal_errors($prevErrors);

		if (!($doc instanceof SimpleXMLElement) || (!isset($doc->media) && !isset($doc->File))) {
			$errors[] = 'MediaInfo error reading XML' . $labelSuffix;
			return ['exif' => $exif, 'warnings' => $warnings, 'errors' => $errors];
		}

		/*
		[version] => 0.7.58 Initial usage of MediaInfo
		[version] => 0.7.64 Change XML Output
		[version] => 0.7.72 [mediainfo:bugs] #886 XML Output broken
		[version] => from v0.7.83 to v0.7.86 [mediainfo:bugs] #1002 XML version
		[version] => 0.2 / 2.0 starting version 18.x
		*/
		if (isset($doc['version'])) {
			$xmlVersion = trim((string) $doc['version']);
			if ($xmlVersion === '0.1') {
				$warnings[] = 'Please use at least MediaInfo version 0.7.87 or higher due to known XML version bug (#1002).';
			} elseif ($xmlVersion === '0.7.72') {
				$errors[] = 'Please DO NOT use MediaInfo version 0.7.72 due to known broken XML output (#886).';
				return ['exif' => $exif, 'warnings' => $warnings, 'errors' => $errors];
			} elseif (
				$xmlVersion !== ''
				&& !in_array($xmlVersion, ['0.1', '0.2', '2.0'], true)
				&& version_compare($xmlVersion, '0.7.64', '<')
			) {
				$errors[] = 'Please use at least MediaInfo version 0.7.64 or higher, not ' . $xmlVersion . '.';
				return ['exif' => $exif, 'warnings' => $warnings, 'errors' => $errors];
			}
		}

		$isLegacySchema = !isset($doc->media);
		$tracks = $isLegacySchema ? $doc->File->track : $doc->media->track;
		$general = null;
		$video = null;
		$audio = null;
		$audioLanguages = [];
		$subtitleLanguages = [];
		$totalChapters = 0;

		if ($tracks !== null) {
			foreach ($tracks as $track) {
				$type = (string) ($track['type'] ?? '');
				if ($type === 'General' && $general === null) {
					$general = $track;
				} elseif ($type === 'Video' && $video === null) {
					$video = $track;
				} elseif ($type === 'Audio') {
					if ($audio === null) {
						$audio = $track;
					}
					$audioLanguages[] = vjs_first_text($track, ['Language']);
				} elseif ($type === 'Text') {
					$subtitleLanguages[] = vjs_first_text($track, ['Language']);
				} elseif ($type === 'Menu') {
					foreach ($track->children() as $name => $child) {
						if (preg_match('/^_\d\d_\d\d_\d\d_\d+$/', (string) $name)) {
							$totalChapters++;
						}
					}
					if (isset($track->extra)) {
						foreach ($track->extra->children() as $name => $child) {
							if (preg_match('/^_\d\d_\d\d_\d\d_\d+$/', (string) $name)) {
								$totalChapters++;
							}
						}
					}
				}
			}
		}
		if ($totalChapters > 0) {
			$exif['Chapters'] = (string) $totalChapters;
		}

		/* For the Piwigo SQL table */
		if (($fileSize = vjs_mediainfo_field($general, 'FileSize')) !== null && is_numeric($fileSize)) {
			// The size must be stored in kB
			$exif['filesize'] = (int) round(((float) $fileSize) / 1024.0);
			$exif['FileSize'] = formatBytes((float) $fileSize);
		}
		if (($width = vjs_mediainfo_field($video, 'Width')) !== null && is_numeric($width)) {
			$exif['width'] = (string) (int) $width;
		}
		if (($height = vjs_mediainfo_field($video, 'Height')) !== null && is_numeric($height)) {
			$exif['height'] = (string) (int) $height;
		}
		if (($rotation = vjs_mediainfo_field($video, 'Rotation')) !== null && is_numeric($rotation)) {
			// MediaInfo reports CW degrees -> normalize to Piwigo's native CCW rotation code (0..3)
			$exif['rotation'] = vjs_normalize_rotation_to_piwigo_ccw((float) $rotation, true);
		}

		$parsedDate = vjs_parse_safe_date(vjs_mediainfo_field($general, 'Recorded_Date'));
		if ($parsedDate === null) {
			$parsedDate = vjs_parse_safe_date(vjs_mediainfo_field($general, 'Encoded_Date'));
		}
		if ($parsedDate !== null) {
			$exif['date_creation'] = $parsedDate;
		}

		$gps = vjs_mediainfo_field($general, 'xyz') ?? vjs_mediainfo_field($general, 'comapplequicktimelocationISO6709');
		if ($gps !== null) {
			$parsedGps = vjs_parse_iso6709($gps);
			if ($parsedGps !== null) {
				$exif['latitude'] = $parsedGps['lat'];
				$exif['longitude'] = $parsedGps['lon'];
				if ($parsedGps['alt'] !== null) {
					$exif['GPSAltitude'] = $parsedGps['alt'];
				}
			}
		}

		/* Author: 'Author', then 'Artist', then 'Performer', then 'com.apple.quicktime.author' */
		foreach (['Author', 'Artist', 'Performer', 'comapplequicktimeauthor'] as $authorTag) {
			$authorVal = vjs_mediainfo_field($general, $authorTag);
			if ($authorVal !== null) {
				$exif['author'] = $authorVal;
				break;
			}
		}

		/* Name, comment and tags, for the Piwigo SQL tables (used only to fill empty fields and add tags) */
		if ($general !== null) {
			if (($value = vjs_first_text($general, ['Title', 'Movie'])) !== '') {
				$exif['name'] = $value;
			}
			if (($value = vjs_first_text($general, ['Description', 'Comment'])) !== '') {
				$exif['comment'] = $value;
			}
			if (($value = vjs_clean_keywords(vjs_first_text($general, ['Keywords']))) !== '') {
				$exif['tags'] = $value;
			}
		}

		/* For the VideoJS SQL table */
		if (($format = vjs_mediainfo_field($general, 'Format')) !== null) {
			$exif['FileType'] = $format;
		}
		if (($mime = vjs_mediainfo_field($general, 'InternetMediaType')) !== null) {
			$exif['MIMEtype'] = $mime;
		}
		if (($duration = vjs_mediainfo_field($general, 'Duration')) !== null && is_numeric($duration)) {
			// Legacy MediaInfo < 18 (<File>) outputs milliseconds; modern <media> outputs seconds
			$durSec = $isLegacySchema ? ((float) $duration) / 1000.0 : (float) $duration;
			if ($durSec > 0.0 && is_finite($durSec)) {
				$exif['Duration'] = formatDuration($durSec);
				$exif['DurationSeconds'] = round($durSec, 3);
			}
		}
		if (($overallBitrate = vjs_mediainfo_field($general, 'OverallBitRate')) !== null && is_numeric($overallBitrate)) {
			$exif['AvgBitrate'] = formatBitRate((float) $overallBitrate);
		}
		if (($darStr = vjs_mediainfo_field($video, 'DisplayAspectRatio_String')) !== null) {
			$exif['AspectRatio'] = $darStr;
		} elseif (($dar = vjs_mediainfo_field($video, 'DisplayAspectRatio')) !== null) {
			$exif['AspectRatio'] = $dar;
		}

		/* Video */
		if (($videoBitrate = vjs_mediainfo_field($video, 'BitRate')) !== null) {
			$exif['VideoBitrate'] = $videoBitrate;
		}
		if (($frameRate = vjs_mediainfo_field($video, 'FrameRate')) !== null) {
			$fps = vjs_parse_rational($frameRate);
			if ($fps !== null && $fps > 0.0 && $fps <= 1000.0) {
				$exif['VideoFrameRate'] = round($fps, 2) . ' fps';
			}
		}
		if (($videoCodecId = vjs_mediainfo_field($video, 'CodecID')) !== null) {
			$exif['VideoCodecID'] = $videoCodecId;
		}
		if (($videoCodecInfo = vjs_mediainfo_field($video, 'CodecID_Info')) !== null) {
			$exif['VideoCodecInfo'] = $videoCodecInfo;
		}

		/* Audio */
		if (($audioCodecId = vjs_mediainfo_field($audio, 'CodecID')) !== null) {
			$exif['AudioCodecID'] = $audioCodecId;
		}
		if (($audioCodecInfo = vjs_mediainfo_field($audio, 'Format_Info')) !== null) {
			$exif['AudioCodecInfo'] = $audioCodecInfo;
		}
		if (($channels = vjs_mediainfo_field($audio, 'Channel_s_') ?? vjs_mediainfo_field($audio, 'Channels')) !== null) {
			$exif['AudioChannels'] = $channels;
		}
		if (($samplingRate = vjs_mediainfo_field($audio, 'SamplingRate')) !== null && is_numeric($samplingRate)) {
			$exif['AudioSampleRate'] = round(((float) $samplingRate) / 1000.0, 2) . ' kHz';
		}

		/* Title, Author, etc. */
		foreach (['Title', 'Genre', 'Artist', 'Description', 'Copyright'] as $tag) {
			if (($val = vjs_mediainfo_field($general, $tag)) !== null) {
				$exif[$tag] = $val;
			}
		}

		/* Video details */
		if ($video !== null) {
			if (($value = vjs_first_text($video, ['Format_Profile'])) !== '') {
				$exif['VideoProfile'] = $value;
				if (($level = vjs_first_text($video, ['Format_Level'])) !== '' && strpos($value, '@') === false) {
					$exif['VideoProfile'] .= ' @ L' . $level;
				}
			}
			if (($value = vjs_first_text($video, ['ChromaSubsampling'])) !== '') {
				$exif['ChromaSubsampling'] = $value;
			}
			if (($value = vjs_first_text($video, ['BitDepth'])) !== '') {
				$exif['VideoBitDepth'] = $value;
			}
			if (($value = vjs_first_text($video, ['ScanType'])) !== '') {
				$exif['ScanType'] = $value;
			}
			if (($value = vjs_first_text($video, ['colour_primaries'])) !== '') {
				$exif['ColorPrimaries'] = $value;
			}
			if (($value = vjs_first_text($video, ['transfer_characteristics'])) !== '') {
				$exif['TransferCharacteristics'] = $value;
			}
			if (($value = vjs_first_text($video, ['matrix_coefficients'])) !== '') {
				$exif['MatrixCoefficients'] = $value;
			}
			$hdrFormat = vjs_first_text($video, ['HDR_Format']);
			if ($hdrFormat !== '') {
				$exif['HDR'] = $hdrFormat;
			} elseif (($value = vjs_hdr_label($exif['TransferCharacteristics'] ?? '')) !== '') {
				$exif['HDR'] = $value;
			}
		}

		if (count($audioLanguages) > 0) {
			$exif['AudioTracks'] = vjs_track_summary($audioLanguages);
		}
		if (count($subtitleLanguages) > 0) {
			$exif['SubtitleTracks'] = vjs_track_summary($subtitleLanguages);
		}

		/* Camera, Software */
		if (($make = vjs_mediainfo_field($general, 'Make') ?? vjs_mediainfo_field($general, 'comapplequicktimemake')) !== null) {
			$exif['Make'] = $make;
		}
		if (($model = vjs_mediainfo_field($general, 'Model') ?? vjs_mediainfo_field($general, 'comapplequicktimemodel')) !== null) {
			$exif['Model'] = $model;
		}
		if (($software = vjs_mediainfo_field($general, 'comapplequicktimesoftware')) !== null && isset($exif['Model'])) {
			$exif['Model'] .= ' ' . $software;
		}

		return [
			'exif'     => vjs_filter_empty_preserve_zero($exif),
			'warnings' => $warnings,
			'errors'   => $errors,
		];
	}
}

if (!function_exists('vjs_probe_mediainfo')) {
	/**
	 * Extracts video metadata via VjsProcessRunner::probeWithMediaInfo() without shell calls,
	 * process-global environment mutation, or fatal exits.
	 *
	 * @return array{exif: array<string, mixed>, warnings: list<string>, errors: list<string>}
	 */
	function vjs_probe_mediainfo(string $mediainfoBin, string $filename): array
	{
		if (!class_exists('SimpleXMLElement')) {
			return ['exif' => [], 'warnings' => [l10n('SYNC_MEDIAINFO_ERROR')], 'errors' => []];
		}

		$res = VjsProcessRunner::probeWithMediaInfo($mediainfoBin, $filename);
		if (!$res->succeeded() || trim($res->stdout) === '') {
			$detail = $res->error !== null && $res->error !== '' ? ' (' . $res->error . ')' : '';
			return [
				'exif'     => [],
				'warnings' => [],
				'errors'   => ['MediaInfo error reading file: ' . basename($filename) . $detail],
			];
		}

		return vjs_parse_mediainfo_xml($res->stdout, basename($filename));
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
