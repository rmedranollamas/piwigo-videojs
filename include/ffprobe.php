<?php
/***********************************************
* File      :   ffprobe.php
* Project   :   piwigo-videojs
* Descr     :   Handle metadata video parsing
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

require_once __DIR__ . '/VjsProcessRunner.php';
require_once __DIR__ . '/function_metadata.php';

if (!function_exists('vjs_parse_ffprobe_json')) {
	/**
	 * Pure, directly unit-testable FFprobe JSON parser.
	 * Initializes fresh local $general, $video, $audio on every invocation so zero
	 * metadata bleeds across silent/audio-only/multi-video sync runs.
	 *
	 * @return array{exif: array<string, mixed>, warnings: list<string>, errors: list<string>}
	 */
	function vjs_parse_ffprobe_json(string $json, string $filenameLabel = ''): array
	{
		$exif = [];
		$warnings = [];
		$errors = [];
		$general = [];
		$video = [];
		$audio = [];

		$labelSuffix = $filenameLabel !== '' ? ' for file: ' . $filenameLabel : '';
		if (trim($json) === '') {
			$errors[] = 'ffprobe returned empty JSON' . $labelSuffix;
			return ['exif' => $exif, 'warnings' => $warnings, 'errors' => $errors];
		}

		$output = json_decode($json, true);
		if (!is_array($output)) {
			$errors[] = 'ffprobe error decoding JSON' . $labelSuffix;
			return ['exif' => $exif, 'warnings' => $warnings, 'errors' => $errors];
		}

		// Any error reported by ffprobe?
		if (isset($output['error']['string']) && is_scalar($output['error']['string'])) {
			$errors[] = 'ffprobe error reading output json: ' . (string) $output['error']['string'];
			return ['exif' => $exif, 'warnings' => $warnings, 'errors' => $errors];
		}

		// Was format or streams returned?
		if (!isset($output['format']) && !isset($output['streams'])) {
			$errors[] = 'ffprobe returned neither format nor streams' . $labelSuffix;
			return ['exif' => $exif, 'warnings' => $warnings, 'errors' => $errors];
		}

		$general = (isset($output['format']) && is_array($output['format'])) ? $output['format'] : [];

		/* Find FIRST primary video (skipping embedded attached_pic cover art) and FIRST audio stream */
		if (isset($output['streams']) && is_array($output['streams'])) {
			foreach ($output['streams'] as $stream) {
				if (!is_array($stream)) {
					continue;
				}
				$codecType = (string) ($stream['codec_type'] ?? '');
				$isAttachedPic = !empty($stream['disposition']['attached_pic']);
				if ($codecType === 'video' && !$isAttachedPic && $video === []) {
					$video = $stream;
				} elseif ($codecType === 'audio' && $audio === []) {
					$audio = $stream;
				}
			}
		}

		$tags_lc = (isset($general['tags']) && is_array($general['tags']))
			? array_change_key_case($general['tags'], CASE_LOWER)
			: [];
		$videoTagsLc = (isset($video['tags']) && is_array($video['tags']))
			? array_change_key_case($video['tags'], CASE_LOWER)
			: [];

		/* For the Piwigo SQL table */
		if (isset($general['size']) && is_numeric($general['size'])) {
			// The size must be stored in kB
			$exif['filesize'] = (int) round(((float) $general['size']) / 1024.0);
		}
		if (isset($video['width']) && is_numeric($video['width'])) {
			$exif['width'] = (string) (int) $video['width'];
		}
		if (isset($video['height']) && is_numeric($video['height'])) {
			$exif['height'] = (string) (int) $video['height'];
		}

		// Unify rotation across tags.rotate (CW) and side_data_list Display Matrix (CCW) into Piwigo CCW code (0..3)
		$rotationCode = null;
		$hasExplicitZeroRotation = false;
		if (isset($videoTagsLc['rotate']) && is_numeric($videoTagsLc['rotate'])) {
			$rotVal = (float) $videoTagsLc['rotate'];
			if ((int) round($rotVal) !== 0) {
				$rotationCode = vjs_normalize_rotation_to_piwigo_ccw($rotVal, true);
			} else {
				$hasExplicitZeroRotation = true;
			}
		}
		if ($rotationCode === null && isset($video['side_data_list']) && is_array($video['side_data_list'])) {
			foreach ($video['side_data_list'] as $sideData) {
				if (is_array($sideData) && isset($sideData['rotation']) && is_numeric($sideData['rotation'])) {
					$rotVal = (float) $sideData['rotation'];
					if ((int) round($rotVal) !== 0) {
						// FFmpeg Display Matrix rotation is already CCW
						$rotationCode = vjs_normalize_rotation_to_piwigo_ccw($rotVal, false);
						break;
					}
					$hasExplicitZeroRotation = true;
				}
			}
		}
		if ($rotationCode !== null) {
			$exif['rotation'] = $rotationCode;
		} elseif ($hasExplicitZeroRotation) {
			$exif['rotation'] = 0;
		}

		// Creation date (case-insensitive format tags, falling back to video stream creation_time)
		$dateCandidates = [
			$tags_lc['com.apple.quicktime.creationdate'] ?? null,
			$tags_lc['creation_time'] ?? null,
			$videoTagsLc['creation_time'] ?? null,
		];
		foreach ($dateCandidates as $rawDate) {
			if (is_scalar($rawDate) && !is_bool($rawDate)) {
				$parsedDate = vjs_parse_safe_date((string) $rawDate);
				if ($parsedDate !== null) {
					$exif['date_creation'] = $parsedDate;
					break;
				}
			}
		}

		// ISO-6709 GPS (supports QuickTime tags, preserves 0.0, rejects human place names)
		$gps = vjs_first_text($tags_lc, ['location', 'location-eng', 'com.apple.quicktime.location.iso6709']);
		if ($gps !== '') {
			$parsedGps = vjs_parse_iso6709($gps);
			if ($parsedGps !== null) {
				$exif['latitude'] = $parsedGps['lat'];
				$exif['longitude'] = $parsedGps['lon'];
				if ($parsedGps['alt'] !== null) {
					$exif['GPSAltitude'] = $parsedGps['alt'];
				}
			}
		}

		/* Author: 'author', then 'artist', then 'com.apple.quicktime.author' */
		if (($authorVal = vjs_first_text($tags_lc, ['author', 'artist', 'com.apple.quicktime.author'])) !== '') {
			$exif['author'] = $authorVal;
		}

		/* Name, comment and tags, for the Piwigo SQL tables (used only to fill empty fields and add tags) */
		if (($value = vjs_first_text($tags_lc, ['title'])) !== '') {
			$exif['name'] = $value;
		}
		if (($value = vjs_first_text($tags_lc, ['description', 'comment', 'synopsis'])) !== '') {
			$exif['comment'] = $value;
		}
		if (($value = vjs_clean_keywords(vjs_first_text($tags_lc, ['keywords', 'category']))) !== '') {
			$exif['tags'] = $value;
		}

		/* For the VideoJS SQL table */
		if (isset($general['size']) && is_numeric($general['size'])) {
			// In a readable format
			$exif['FileSize'] = formatBytes((float) $general['size']);
		}
		if (isset($general['duration']) && is_numeric($general['duration']) && (float) $general['duration'] > 0.0) {
			$durSec = (float) $general['duration'];
			if (is_finite($durSec)) {
				$exif['Duration'] = formatDuration($durSec);
				$exif['DurationSeconds'] = round($durSec, 3);
			}
		}
		if (isset($general['bit_rate']) && is_numeric($general['bit_rate'])) {
			$exif['AvgBitrate'] = formatBitRate((float) $general['bit_rate']);
		}

		/* Video */
		if (isset($video['bit_rate']) && is_scalar($video['bit_rate']) && !is_bool($video['bit_rate'])) {
			$exif['VideoBitrate'] = (string) $video['bit_rate'];
		}

		// Frame rate: avg_frame_rate -> r_frame_rate -> nb_frames / duration (all guarded against 0/0 and N/0)
		foreach (['avg_frame_rate', 'r_frame_rate'] as $rateField) {
			if (!isset($exif['VideoFrameRate']) && isset($video[$rateField]) && (is_string($video[$rateField]) || is_int($video[$rateField]) || is_float($video[$rateField]))) {
				$rate = vjs_parse_rational($video[$rateField]);
				if ($rate !== null && $rate > 0.0 && $rate <= 1000.0) {
					$exif['VideoFrameRate'] = round($rate, 2) . ' fps';
				}
			}
		}
		if (
			!isset($exif['VideoFrameRate'])
			&& isset($general['duration'], $video['nb_frames'])
			&& is_numeric($general['duration']) && (float) $general['duration'] > 0.0
			&& is_numeric($video['nb_frames']) && (int) $video['nb_frames'] > 0
		) {
			$rate = ((int) $video['nb_frames']) / (float) $general['duration'];
			if (is_finite($rate) && $rate > 0.0 && $rate <= 1000.0) {
				$exif['VideoFrameRate'] = round($rate, 2) . ' fps';
			}
		}

		$videoCodecTag = (isset($video['codec_tag_string']) && is_scalar($video['codec_tag_string']))
			? trim((string) $video['codec_tag_string'])
			: '';
		$videoCodecName = (isset($video['codec_name']) && is_scalar($video['codec_name']))
			? trim((string) $video['codec_name'])
			: '';
		if ($videoCodecTag !== '' && $videoCodecTag !== '[0][0][0][0]') {
			$exif['VideoCodecID'] = $videoCodecTag;
		} elseif ($videoCodecName !== '' && strtolower($videoCodecName) !== 'unknown') {
			$exif['VideoCodecID'] = $videoCodecName;
		}
		if (isset($video['codec_long_name']) && is_scalar($video['codec_long_name']) && !is_bool($video['codec_long_name'])) {
			$exif['VideoCodecInfo'] = (string) $video['codec_long_name'];
		}

		/* Audio */
		$audioCodecTag = (isset($audio['codec_tag_string']) && is_scalar($audio['codec_tag_string']))
			? trim((string) $audio['codec_tag_string'])
			: '';
		$audioCodecName = (isset($audio['codec_name']) && is_scalar($audio['codec_name']))
			? trim((string) $audio['codec_name'])
			: '';
		if ($audioCodecTag !== '' && $audioCodecTag !== '[0][0][0][0]') {
			$exif['AudioCodecID'] = $audioCodecTag;
		} elseif ($audioCodecName !== '' && strtolower($audioCodecName) !== 'unknown') {
			$exif['AudioCodecID'] = $audioCodecName;
		}
		if (isset($audio['codec_long_name']) && is_scalar($audio['codec_long_name']) && !is_bool($audio['codec_long_name'])) {
			$exif['AudioCodecInfo'] = (string) $audio['codec_long_name'];
		}
		if (isset($audio['channels']) && is_scalar($audio['channels']) && !is_bool($audio['channels'])) {
			$exif['AudioChannels'] = (string) $audio['channels'];
		}
		if (isset($audio['sample_rate']) && is_numeric($audio['sample_rate'])) {
			$exif['AudioSampleRate'] = round(((float) $audio['sample_rate']) / 1000.0, 2) . ' kHz';
		}

		/* Title, Author, etc. (case-insensitive for MKV/WebM/OGV uppercase tags) */
		foreach (['title' => 'Title', 'genre' => 'Genre', 'artist' => 'Artist', 'description' => 'Description', 'copyright' => 'Copyright'] as $srcKey => $dstKey) {
			if (($value = vjs_first_text($tags_lc, [$srcKey])) !== '') {
				$exif[$dstKey] = $value;
			}
		}

		/* Video details */
		// Guard display_aspect_ratio & sample_aspect_ratio against 0:0 / 0:1 / N:0 / 0/0 / N/0 / N/A
		if (isset($video['display_aspect_ratio']) && is_scalar($video['display_aspect_ratio']) && !is_bool($video['display_aspect_ratio'])) {
			$darStr = trim((string) $video['display_aspect_ratio']);
			if ($darStr !== '') {
				$darRatio = vjs_parse_rational(str_replace(':', '/', $darStr));
				if ($darRatio !== null && $darRatio > 0.0) {
					$exif['AspectRatio'] = $darStr;
				}
			}
		}
		if (isset($video['sample_aspect_ratio']) && is_scalar($video['sample_aspect_ratio']) && !is_bool($video['sample_aspect_ratio'])) {
			// Safely parse SAR without DivisionByZeroError (e.g. 0/0, 0:0, N/0)
			$sarStr = trim((string) $video['sample_aspect_ratio']);
			if ($sarStr !== '') {
				vjs_parse_rational(str_replace(':', '/', $sarStr));
			}
		}

		if (isset($video['profile']) && is_scalar($video['profile']) && !is_bool($video['profile'])) {
			$profileStr = trim((string) $video['profile']);
			if ($profileStr !== '' && strtolower($profileStr) !== 'unknown') {
				$exif['VideoProfile'] = $profileStr;
				// The level is coded as 41 for H.264/VP9 level 4.1, 120 for HEVC level 4.0; -99 is unknown
				if (isset($video['level']) && is_numeric($video['level']) && (int) $video['level'] > 0) {
					$codecLc = strtolower($videoCodecName);
					$divisor = ($codecLc === 'hevc') ? 30 : (($codecLc === 'h264' || $codecLc === 'vp9') ? 10 : 1);
					$exif['VideoProfile'] .= ' @ L' . round((int) $video['level'] / $divisor, 1);
				}
			}
		}
		if (isset($video['pix_fmt']) && is_string($video['pix_fmt']) && trim($video['pix_fmt']) !== '') {
			$pixFmt = trim($video['pix_fmt']);
			$exif['PixelFormat'] = $pixFmt;
			if (preg_match('/^(?:yuvj?|yuva)(4(?:20|22|44))/', $pixFmt, $matches)) {
				$exif['ChromaSubsampling'] = implode(':', str_split($matches[1]));
			} elseif (preg_match('/^(?:nv12|nv21|p010)/i', $pixFmt)) {
				$exif['ChromaSubsampling'] = '4:2:0';
			} elseif (preg_match('/^(?:yuyv422|uyvy422)/i', $pixFmt)) {
				$exif['ChromaSubsampling'] = '4:2:2';
			}
		}
		if (isset($video['bits_per_raw_sample']) && is_numeric($video['bits_per_raw_sample']) && (int) $video['bits_per_raw_sample'] > 0) {
			$exif['VideoBitDepth'] = (string) (int) $video['bits_per_raw_sample'];
		} elseif (isset($exif['PixelFormat']) && preg_match('/(?:p|p0)(10|12|16)(?:le|be)?$/i', $exif['PixelFormat'], $depthMatch)) {
			$exif['VideoBitDepth'] = $depthMatch[1];
		}

		if (isset($video['field_order']) && is_string($video['field_order'])) {
			$fieldOrder = strtolower(trim($video['field_order']));
			if ($fieldOrder !== '' && $fieldOrder !== 'unknown') {
				$exif['ScanType'] = ($fieldOrder === 'progressive') ? 'Progressive' : 'Interlaced';
			}
		}

		foreach ([
			'color_primaries' => 'ColorPrimaries',
			'color_transfer'  => 'TransferCharacteristics',
			'color_space'     => 'MatrixCoefficients',
		] as $srcKey => $dstKey) {
			if (isset($video[$srcKey]) && is_scalar($video[$srcKey]) && !is_bool($video[$srcKey])) {
				$colorVal = trim((string) $video[$srcKey]);
				if ($colorVal !== '' && !in_array(strtolower($colorVal), ['unknown', 'reserved', 'unspecified'], true)) {
					$exif[$dstKey] = $colorVal;
				}
			}
		}

		$dolbyVision = false;
		if (isset($video['side_data_list']) && is_array($video['side_data_list'])) {
			foreach ($video['side_data_list'] as $sideData) {
				if (is_array($sideData) && isset($sideData['side_data_type']) && is_string($sideData['side_data_type']) && stripos($sideData['side_data_type'], 'DOVI') !== false) {
					$dolbyVision = true;
				}
			}
		}
		if (($value = vjs_hdr_label(isset($video['color_transfer']) && is_scalar($video['color_transfer']) ? (string) $video['color_transfer'] : '', $dolbyVision)) !== '') {
			$exif['HDR'] = $value;
		}

		/* Audio, subtitle tracks and chapters */
		$audioLanguages = [];
		$subtitleLanguages = [];
		if (isset($output['streams']) && is_array($output['streams'])) {
			foreach ($output['streams'] as $stream) {
				if (!is_array($stream)) {
					continue;
				}
				$codecType = (string) ($stream['codec_type'] ?? '');
				$streamTagsLc = (isset($stream['tags']) && is_array($stream['tags']))
					? array_change_key_case($stream['tags'], CASE_LOWER)
					: [];
				$language = (isset($streamTagsLc['language']) && is_scalar($streamTagsLc['language']))
					? (string) $streamTagsLc['language']
					: '';
				if ($codecType === 'audio') {
					$audioLanguages[] = $language;
				}
				if ($codecType === 'subtitle') {
					$subtitleLanguages[] = $language;
				}
			}
		}
		if (count($audioLanguages) > 0) {
			$exif['AudioTracks'] = vjs_track_summary($audioLanguages);
		}
		if (count($subtitleLanguages) > 0) {
			$exif['SubtitleTracks'] = vjs_track_summary($subtitleLanguages);
		}
		if (isset($output['chapters']) && is_array($output['chapters']) && count($output['chapters']) > 0) {
			$exif['Chapters'] = (string) count($output['chapters']);
		}

		/* Camera, Software */
		if (($make = vjs_first_text($tags_lc, ['com.apple.quicktime.make'])) !== '') {
			$exif['Make'] = $make;
		}
		if (($model = vjs_first_text($tags_lc, ['com.apple.quicktime.model'])) !== '') {
			$exif['Model'] = $model;
		}
		if (($software = vjs_first_text($tags_lc, ['com.apple.quicktime.software'])) !== '') {
			$exif['Software'] = $software;
		}

		unset($general, $video, $audio);

		return [
			'exif'     => vjs_filter_empty_preserve_zero($exif),
			'warnings' => $warnings,
			'errors'   => $errors,
		];
	}
}

if (!function_exists('vjs_probe_ffprobe')) {
	/**
	 * Extracts video metadata via VjsProcessRunner::probeWithFfprobe() without shell calls,
	 * process-global environment mutation, or fatal exits.
	 *
	 * @return array{exif: array<string, mixed>, warnings: list<string>, errors: list<string>}
	 */
	function vjs_probe_ffprobe(string $ffprobeBin, string $filename): array
	{
		$res = VjsProcessRunner::probeWithFfprobe($ffprobeBin, $filename);
		if (!$res->succeeded() || trim($res->stdout) === '') {
			$detail = $res->error !== null && $res->error !== '' ? ' (' . $res->error . ')' : '';
			return [
				'exif'     => [],
				'warnings' => [],
				'errors'   => ['ffprobe error reading file: ' . basename($filename) . $detail],
			];
		}

		return vjs_parse_ffprobe_json($res->stdout, basename($filename));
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
