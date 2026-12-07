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

if (!function_exists('vjs_probe_ffprobe')) {
	/**
	 * Extracts video metadata via VjsProcessRunner::probeWithFfprobe() without shell calls,
	 * process-global environment mutation, or fatal exits.
	 *
	 * @return array{exif: array<string, mixed>, warnings: list<string>, errors: list<string>}
	 */
	function vjs_probe_ffprobe(string $ffprobeBin, string $filename): array
	{
		$exif = [];
		$warnings = [];
		$errors = [];

		$res = VjsProcessRunner::probeWithFfprobe($ffprobeBin, $filename);
		if (!$res->succeeded() || trim($res->stdout) === '') {
			$detail = $res->error !== null && $res->error !== '' ? ' (' . $res->error . ')' : '';
			$errors[] = 'ffprobe error reading file: ' . basename($filename) . $detail;
			return ['exif' => $exif, 'warnings' => $warnings, 'errors' => $errors];
		}

		$output = json_decode($res->stdout, true);
		if (!is_array($output)) {
			$errors[] = 'ffprobe error decoding JSON for file: ' . basename($filename);
			return ['exif' => $exif, 'warnings' => $warnings, 'errors' => $errors];
		}

		// Any error reported by ffprobe?
		if (isset($output['error']['string']) && is_scalar($output['error']['string'])) {
			$errors[] = 'ffprobe error reading output json: ' . (string) $output['error']['string'];
			return ['exif' => $exif, 'warnings' => $warnings, 'errors' => $errors];
		}

		// Was format or streams returned?
		if (!isset($output['format']) && !isset($output['streams'])) {
			$errors[] = 'ffprobe returned neither format nor streams for file: ' . basename($filename);
			return ['exif' => $exif, 'warnings' => $warnings, 'errors' => $errors];
		}

		$general = (isset($output['format']) && is_array($output['format'])) ? $output['format'] : [];
		$video = [];
		$audio = [];

		/* Find primary video (skipping attached_pic cover art) and audio streams */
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

		/* For the Piwigo SQL table */
		if (isset($general['size']) && is_numeric($general['size'])) {
			// The size must be stored in kB
			$exif['filesize'] = (float) $general['size'] / 1024;
		}
		if (isset($video['width']) && is_numeric($video['width'])) {
			$exif['width'] = (string) (int) $video['width'];
		}
		if (isset($video['height']) && is_numeric($video['height'])) {
			$exif['height'] = (string) (int) $video['height'];
		}

		$rotationAngle = null;
		if (isset($video['tags']['rotate']) && is_numeric($video['tags']['rotate']) && (int) $video['tags']['rotate'] !== 0) {
			$rotationAngle = (((int) $video['tags']['rotate'] % 360) + 360) % 360;
		} elseif (isset($video['side_data_list']) && is_array($video['side_data_list'])) {
			foreach ($video['side_data_list'] as $sideData) {
				if (is_array($sideData) && isset($sideData['rotation']) && is_numeric($sideData['rotation']) && (int) round((float) $sideData['rotation']) !== 0) {
					$rotationAngle = (((int) round((float) $sideData['rotation']) % 360) + 360) % 360;
					break;
				}
			}
		}
		if ($rotationAngle !== null && $rotationAngle !== 0) {
			if (!class_exists('pwg_image') && is_file(PHPWG_ROOT_PATH . 'admin/include/image.class.php')) {
				include_once PHPWG_ROOT_PATH . 'admin/include/image.class.php';
			}
			if (class_exists('pwg_image')) {
				$exif['rotation'] = pwg_image::get_rotation_code_from_angle($rotationAngle);
			}
		}

		if (isset($general['tags']['creation_time']) && is_scalar($general['tags']['creation_time'])) {
			$ts = strtotime((string) $general['tags']['creation_time']);
			if ($ts !== false) {
				$exif['date_creation'] = date('Y-m-d H:i:s', $ts);
			}
		}
		if (isset($general['tags']['location']) && is_scalar($general['tags']['location'])) {
			$gps = (string) $general['tags']['location'];
			$value = preg_split('/(\+|\-|\/)/', $gps, -1, PREG_SPLIT_DELIM_CAPTURE);
			if (is_array($value) && isset($value[1], $value[2], $value[3], $value[4]) && is_numeric($value[2]) && is_numeric(rtrim($value[4], '/'))) {
				$exif['latitude'] = $value[1] . $value[2];
				$exif['longitude'] = $value[3] . rtrim($value[4], '/');
			}
			if (($altitude = vjs_iso6709_altitude($gps)) !== '') {
				$exif['GPSAltitude'] = $altitude;
			}
		}

		/* Author: 'author', then 'artist', then 'com.apple.quicktime.author' */
		foreach (['author', 'artist', 'com.apple.quicktime.author'] as $authorTag) {
			if (isset($general['tags'][$authorTag]) && is_scalar($general['tags'][$authorTag]) && trim((string) $general['tags'][$authorTag]) !== '') {
				$exif['author'] = trim((string) $general['tags'][$authorTag]);
				break;
			}
		}

		/* Name, comment and tags, for the Piwigo SQL tables (used only to fill empty fields and add tags) */
		$tags_lc = (isset($general['tags']) && is_array($general['tags'])) ? array_change_key_case($general['tags'], CASE_LOWER) : [];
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
			$exif['Duration'] = formatDuration((float) $general['duration']);
			$exif['DurationSeconds'] = round((float) $general['duration'], 3);
		}
		if (isset($general['bit_rate']) && is_numeric($general['bit_rate'])) {
			$exif['AvgBitrate'] = formatBitRate((float) $general['bit_rate']);
		}

		/* Video */
		if (isset($video['bit_rate']) && is_scalar($video['bit_rate'])) {
			$exif['VideoBitrate'] = (string) $video['bit_rate'];
		}
		if (isset($video['avg_frame_rate']) && is_string($video['avg_frame_rate'])) {
			$parts = explode('/', $video['avg_frame_rate'], 2);
			if (count($parts) === 2 && is_numeric($parts[0]) && is_numeric($parts[1]) && (float) $parts[1] > 0.0) {
				$rate = (float) $parts[0] / (float) $parts[1];
				if ($rate > 0.0 && $rate <= 1000.0) {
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
			$exif['VideoFrameRate'] = round($rate, 2) . ' fps';
		}
		if (isset($video['codec_tag_string']) && is_scalar($video['codec_tag_string'])) {
			$exif['VideoCodecID'] = (string) $video['codec_tag_string'];
		}
		if (isset($video['codec_long_name']) && is_scalar($video['codec_long_name'])) {
			$exif['VideoCodecInfo'] = (string) $video['codec_long_name'];
		}

		/* Audio */
		if (isset($audio['codec_tag_string']) && is_scalar($audio['codec_tag_string'])) {
			$exif['AudioCodecID'] = (string) $audio['codec_tag_string'];
		}
		if (isset($audio['codec_long_name']) && is_scalar($audio['codec_long_name'])) {
			$exif['AudioCodecInfo'] = (string) $audio['codec_long_name'];
		}
		if (isset($audio['channels']) && is_scalar($audio['channels'])) {
			$exif['AudioChannels'] = (string) $audio['channels'];
		}
		if (isset($audio['sample_rate']) && is_numeric($audio['sample_rate'])) {
			$exif['AudioSampleRate'] = ((float) $audio['sample_rate'] / 1000) . ' kHz';
		}

		/* Title, Author, etc. */
		foreach (['title' => 'Title', 'genre' => 'Genre', 'artist' => 'Artist', 'description' => 'Description'] as $srcKey => $dstKey) {
			if (isset($general['tags'][$srcKey]) && is_scalar($general['tags'][$srcKey])) {
				$exif[$dstKey] = (string) $general['tags'][$srcKey];
			}
		}
		if (($value = vjs_first_text($tags_lc, ['copyright'])) !== '') {
			$exif['Copyright'] = $value;
		}

		/* Video details */
		if (isset($video['display_aspect_ratio']) && is_scalar($video['display_aspect_ratio']) && (string) $video['display_aspect_ratio'] !== '0:1') {
			$exif['AspectRatio'] = (string) $video['display_aspect_ratio'];
		}
		if (isset($video['profile']) && is_scalar($video['profile']) && (string) $video['profile'] !== '') {
			$exif['VideoProfile'] = (string) $video['profile'];
			// The level is coded as 41 for H.264 level 4.1, 120 for HEVC level 4.0; -99 is unknown
			if (isset($video['level']) && is_numeric($video['level']) && (int) $video['level'] > 0) {
				$codecName = isset($video['codec_name']) && is_string($video['codec_name']) ? $video['codec_name'] : '';
				$divisor = ($codecName === 'hevc') ? 30 : (($codecName === 'h264') ? 10 : 1);
				$exif['VideoProfile'] .= ' @ L' . round((int) $video['level'] / $divisor, 1);
			}
		}
		if (isset($video['pix_fmt']) && is_string($video['pix_fmt'])) {
			$exif['PixelFormat'] = $video['pix_fmt'];
			if (preg_match('/^(?:yuvj?|yuva)(4(?:20|22|44))/', $video['pix_fmt'], $matches)) {
				$exif['ChromaSubsampling'] = implode(':', str_split($matches[1]));
			}
		}
		if (isset($video['bits_per_raw_sample']) && is_numeric($video['bits_per_raw_sample']) && (int) $video['bits_per_raw_sample'] > 0) {
			$exif['VideoBitDepth'] = (string) (int) $video['bits_per_raw_sample'];
		}
		if (isset($video['field_order']) && is_string($video['field_order']) && $video['field_order'] !== 'unknown') {
			$exif['ScanType'] = ($video['field_order'] === 'progressive') ? 'Progressive' : 'Interlaced';
		}
		if (isset($video['color_primaries']) && is_scalar($video['color_primaries'])) {
			$exif['ColorPrimaries'] = (string) $video['color_primaries'];
		}
		if (isset($video['color_transfer']) && is_scalar($video['color_transfer'])) {
			$exif['TransferCharacteristics'] = (string) $video['color_transfer'];
		}
		if (isset($video['color_space']) && is_scalar($video['color_space'])) {
			$exif['MatrixCoefficients'] = (string) $video['color_space'];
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
				$language = (isset($stream['tags']['language']) && is_scalar($stream['tags']['language'])) ? (string) $stream['tags']['language'] : '';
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
		if (isset($general['tags']['com.apple.quicktime.make']) && is_scalar($general['tags']['com.apple.quicktime.make'])) {
			$exif['Make'] = (string) $general['tags']['com.apple.quicktime.make'];
		}
		if (isset($general['tags']['com.apple.quicktime.model']) && is_scalar($general['tags']['com.apple.quicktime.model'])) {
			$exif['Model'] = (string) $general['tags']['com.apple.quicktime.model'];
		}
		if (isset($general['tags']['com.apple.quicktime.software']) && is_scalar($general['tags']['com.apple.quicktime.software'])) {
			$exif['Software'] = (string) $general['tags']['com.apple.quicktime.software'];
		}

		return ['exif' => $exif, 'warnings' => $warnings, 'errors' => $errors];
	}
}

// Backward-compatible procedural include mode
if (
	isset($sync_options) && is_array($sync_options)
	&& !empty($sync_options['ffprobe']) && is_string($sync_options['ffprobe'])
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
	$vjsFfprobeRes = vjs_probe_ffprobe($sync_options['ffprobe'], $filename);
	$exif = array_merge($exif, $vjsFfprobeRes['exif']);
	$warnings = array_merge($warnings, $vjsFfprobeRes['warnings']);
	$errors = array_merge($errors, $vjsFfprobeRes['errors']);
}
