<?php
/***********************************************
* File      :   function_sync.php
* Project   :   piwigo-videojs
* Descr     :   Handle the syncronisation process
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
require_once __DIR__ . '/VjsSyncOptions.php';
require_once __DIR__ . '/VjsMetadataCodec.php';
require_once __DIR__ . '/function_common.php';
require_once __DIR__ . '/function_frame.php';
require_once __DIR__ . '/function_caller.php';

if (!function_exists('vjs_load_sync_helpers')) {
	/**
	 * Loads probe and dependency helper functions in an isolated local scope so their
	 * backward-compatible procedural include fallbacks never execute unexpectedly.
	 */
	function vjs_load_sync_helpers(): void
	{
		require_once __DIR__ . '/function_dependencies.php';
		require_once __DIR__ . '/mediainfo.php';
		require_once __DIR__ . '/ffprobe.php';
		require_once __DIR__ . '/exiftool.php';
	}
}

if (!function_exists('vjs_sanitize_metadata_text')) {
	/**
	 * Sanitizes untrusted text metadata (author, name, comment) before DB persistence.
	 * Strips HTML tags whenever $conf['allow_html_in_metadata'] is falsy and enforces length bounds.
	 *
	 * @param array<string, mixed> $conf
	 */
	function vjs_sanitize_metadata_text(string $value, int $maxChars, array $conf): string
	{
		$clean = trim($value);
		if (empty($conf['allow_html_in_metadata'])) {
			$clean = strip_tags($clean);
		}
		$clean = trim($clean);
		if ($maxChars > 0) {
			$clean = function_exists('mb_substr')
				? mb_substr($clean, 0, $maxChars, 'UTF-8')
				: substr($clean, 0, $maxChars);
		}
		return $clean;
	}
}

if (!function_exists('vjs_sanitize_metadata_tags')) {
	/**
	 * Splits, cleans, deduplicates, and bounds untrusted video metadata keywords.
	 * Neutralizes Piwigo internal ~~<id>~~ tag-ID spoofing, caps <= 50 tags and <= 255 chars each.
	 *
	 * @return list<string>
	 */
	function vjs_sanitize_metadata_tags(string $rawTags): array
	{
		$parts = explode(',', $rawTags);
		$seen = [];
		$cleanTags = [];
		$lowerFn = function_exists('mb_strtolower')
			? static fn(string $s): string => mb_strtolower($s, 'UTF-8')
			: 'strtolower';

		foreach ($parts as $part) {
			if (count($cleanTags) >= 50) {
				break;
			}
			$tag = trim(strip_tags($part));
			if ($tag === '') {
				continue;
			}
			// Reject Piwigo internal ~~<id>~~ tag-ID injection/spoofing syntax (SEC-MISSED-001)
			if (preg_match('/~~\d+~~/', $tag)) {
				continue;
			}
			// Strip any stray commas after sanitization
			$tag = trim(str_replace(',', '', $tag));
			if ($tag === '') {
				continue;
			}
			$tag = function_exists('mb_substr')
				? mb_substr($tag, 0, 255, 'UTF-8')
				: substr($tag, 0, 255);
			$tag = trim($tag);
			if ($tag === '') {
				continue;
			}

			$key = $lowerFn($tag);
			if (!isset($seen[$key])) {
				$seen[$key] = true;
				$cleanTags[] = $tag;
			}
		}

		return $cleanTags;
	}
}

if (!function_exists('vjs_sync_metadata_tags')) {
	/**
	 * Safely synchronizes video metadata tags via get_tag_ids() and add_tags().
	 * Escapes every sanitized tag with pwg_db_real_escape_string() before passing to get_tag_ids()
	 * to neutralize SEC-MISSED-001 (SQLi + ~~<id>~~ spoofing).
	 *
	 * @return list<int>
	 */
	function vjs_sync_metadata_tags(string $rawTags, int $imageId): array
	{
		$cleanTags = vjs_sanitize_metadata_tags($rawTags);
		if ($cleanTags === [] || $imageId <= 0) {
			return [];
		}

		if (
			(!function_exists('get_tag_ids') || !function_exists('add_tags'))
			&& is_file(PHPWG_ROOT_PATH . 'admin/include/functions.php')
		) {
			include_once PHPWG_ROOT_PATH . 'admin/include/functions.php';
		}

		$escapedTags = array_map(
			static fn(string $tag): string => pwg_db_real_escape_string($tag),
			$cleanTags
		);
		$escapedCsv = implode(',', $escapedTags);
		$allowCreate = !function_exists('is_admin') || is_admin();

		$tagIds = get_tag_ids($escapedCsv, $allowCreate);
		if (!is_array($tagIds)) {
			return [];
		}

		$cleanIds = array_values(array_unique(array_filter(
			array_map('intval', $tagIds),
			static fn(int $id): bool => $id > 0
		)));

		if ($cleanIds !== []) {
			add_tags($cleanIds, [$imageId]);
		}

		return $cleanIds;
	}
}

if (!function_exists('vjs_sync_is_same_file')) {
	/**
	 * Case-insensitive filesystem-safe test: returns true if two paths point to the same inode/file.
	 */
	function vjs_sync_is_same_file(string $pathA, string $pathB): bool
	{
		$statA = @stat($pathA);
		$statB = @stat($pathB);
		if (is_array($statA) && is_array($statB)) {
			if ($statA['ino'] !== 0 && $statB['ino'] !== 0) {
				return $statA['dev'] === $statB['dev'] && $statA['ino'] === $statB['ino'];
			}
		}
		$realA = @realpath($pathA);
		$realB = @realpath($pathB);
		if ($realA === false || $realB === false) {
			return false;
		}
		return DIRECTORY_SEPARATOR === '\\'
			? strcasecmp($realA, $realB) === 0
			: $realA === $realB;
	}
}

if (!function_exists('vjs_ensure_representative_dir')) {
	/**
	 * Ensures pwg_representative/ exists (with index.php guard) only when $simulate is false,
	 * and refuses symlinked directories.
	 */
	function vjs_ensure_representative_dir(string $outputDir, bool $simulate): bool
	{
		$trimmed = rtrim($outputDir, "/\\");
		if (is_link($trimmed)) {
			return false;
		}
		if (is_dir($outputDir)) {
			return is_writable($outputDir);
		}
		if ($simulate) {
			return is_writable(dirname($trimmed));
		}
		if (!@mkdir($outputDir, 0755, true) && !is_dir($outputDir)) {
			return false;
		}
		$guard = $trimmed . DIRECTORY_SEPARATOR . 'index.php';
		if (!file_exists($guard) && !is_link($guard)) {
			@file_put_contents($guard, "<?php\n// Silence is golden.\n");
		}
		return is_writable($outputDir);
	}
}

if (!function_exists('vjs_sync_find_thumbnails')) {
	/**
	 * Enumerates existing thumbnail files safely using DirectoryIterator (avoids glob() wildcard issues)
	 * and ignores symlinks.
	 *
	 * @return list<string>
	 */
	function vjs_sync_find_thumbnails(string $outputDir, string $baseName): array
	{
		if (!is_dir($outputDir) || is_link(rtrim($outputDir, "/\\"))) {
			return [];
		}
		$pattern = '/^' . preg_quote($baseName, '/') . '-th_\d+\.(?:jpe?g|png|gif)$/i';
		$found = [];

		foreach (new DirectoryIterator($outputDir) as $entry) {
			if (!$entry->isFile() || $entry->isLink()) {
				continue;
			}
			if (preg_match($pattern, $entry->getFilename())) {
				$found[] = rtrim($outputDir, "/\\") . '/' . $entry->getFilename();
			}
		}

		return $found;
	}
}

if (!function_exists('vjs_sync_log_debug')) {
	function vjs_sync_log_debug(string $message): void
	{
		global $logger;
		if (isset($logger) && is_object($logger) && method_exists($logger, 'debug')) {
			$logger->debug($message);
		}
	}
}

if (!function_exists('vjs_run_sync')) {
	/**
	 * Executes video synchronization (metadata probing, poster generation/adoption, thumbnails)
	 * using VjsProcessRunner, VjsSyncOptions, and VjsMetadataCodec.
	 *
	 * @param string                          $query           SQL query selecting video rows (id, file, path, representative_ext)
	 * @param VjsSyncOptions|array<string,mixed> $syncOptions  Validated sync options DTO or raw option array
	 * @param list<string>                    $initialWarnings Pre-existing warnings to preserve
	 * @return array{
	 *   errors: list<string>,
	 *   warnings: list<string>,
	 *   infos: list<string>,
	 *   sync_infos: list<array<string, mixed>>,
	 *   videos: int,
	 *   metadata: int,
	 *   posters: int,
	 *   thumbs: int,
	 *   summary: array{
	 *     NB_ELEMENTS_POSTER: int,
	 *     NB_ELEMENTS_THUMB: int,
	 *     NB_ELEMENTS_EXIF: int,
	 *     NB_ELEMENTS_CANDIDATES: int,
	 *     NB_ERRORS: int,
	 *     NB_WARNINGS: int
	 *   }
	 * }
	 */
	function vjs_run_sync(string $query, VjsSyncOptions|array $syncOptions, array $initialWarnings = []): array
	{
		global $conf, $prefixeTable;

		vjs_load_sync_helpers();

		$confArray = (isset($conf) && is_array($conf)) ? $conf : [];
		$tablePrefix = isset($prefixeTable) && is_string($prefixeTable) ? $prefixeTable : '';

		$opts = $syncOptions instanceof VjsSyncOptions
			? $syncOptions
			: VjsSyncOptions::fromConfig($syncOptions);
		$sync_options = $opts->toRuntimeArray();

		$videos = 0;
		$metadata = 0;
		$posters = 0;
		$thumbs = 0;
		$errors = [];
		$warnings = array_values($initialWarnings);
		$infos = [];
		$sync_infos = [];

		// Discover allowlisted external tools via VjsProcessRunner::discoverTools($conf)
		vjs_discover_sync_dependencies($confArray, $sync_options, $warnings);

		if (
			empty($sync_options['metadata'])
			&& empty($sync_options['representative'])
			&& empty($sync_options['poster'])
			&& empty($sync_options['thumb'])
		) {
			$errors[] = l10n('SYNC_NONE');
		}

		$result = pwg_query($query);
		while ($row = pwg_db_fetch_assoc($result)) {
			// Strict per-video state isolation
			$representative_created = false;
			$exif = [];
			$imageId = (int) ($row['id'] ?? 0);
			$filename = isset($row['path']) && is_string($row['path']) ? $row['path'] : '';

			/* Check full-res file */
			if ($filename === '' || !is_file($filename)) {
				$errors[] = l10n('VIDEO') . ' ' . $filename . ' — ' . l10n('FILE_NOT_READABLE');
				vjs_sync_log_debug('sync: No full-res. file "' . $filename . '"');
				continue;
			}

			/* Will report it */
			$videos++;
			$sync_arr = ['file' => $filename];
			vjs_sync_log_debug('sync: $filename = ' . $filename);

			/* Ensure file is readable */
			if (!is_readable($filename)) {
				$errors[] = l10n('VIDEO') . ' ' . $filename . ' — ' . l10n('FILE_NOT_READABLE');
				vjs_sync_log_debug('sync: Unable to read file for synchronisation process');
				continue;
			}

			/* Retrieve metadata if requested */
			if (!empty($sync_options['metadata'])) {
				$probeErrors = [];
				$probeWarnings = [];

				if (!empty($sync_options['mediainfo']) && is_string($sync_options['mediainfo'])) {
					$probeRes = vjs_probe_mediainfo($sync_options['mediainfo'], $filename);
					$exif = array_merge($exif, $probeRes['exif']);
					$probeWarnings = array_merge($probeWarnings, $probeRes['warnings']);
					$probeErrors = array_merge($probeErrors, $probeRes['errors']);
				}
				if (!empty($sync_options['ffprobe']) && is_string($sync_options['ffprobe'])) {
					$probeRes = vjs_probe_ffprobe($sync_options['ffprobe'], $filename);
					$exif = array_merge($exif, $probeRes['exif']);
					$probeWarnings = array_merge($probeWarnings, $probeRes['warnings']);
					$probeErrors = array_merge($probeErrors, $probeRes['errors']);
				}
				if (!empty($sync_options['exiftool']) && is_string($sync_options['exiftool'])) {
					$probeRes = vjs_probe_exiftool($sync_options['exiftool'], $filename);
					$exif = array_merge($exif, $probeRes['exif']);
					$probeWarnings = array_merge($probeWarnings, $probeRes['warnings']);
					$probeErrors = array_merge($probeErrors, $probeRes['errors']);
				}

				foreach ($probeWarnings as $w) {
					$warnings[] = $w;
				}
				foreach ($probeErrors as $e) {
					$errors[] = $e;
				}

				// Preserve valid numeric zero values (e.g., latitude=0.0, rotation=0) while removing null/empty strings
				$exif = array_filter($exif, static fn($v): bool => $v !== null && $v !== '');

				if (isset($exif['error'])) {
					$errors[] = (string) $exif['error'];
					unset($exif['error']);
				} elseif (!empty($exif)) {
					/* Will report it */
					$metadata++;
					$metadataSummary = rtrim(vjs_pprint_r($exif, ''), ', ');
					$infos[] = l10n('VIDEO') . ': ' . $filename;
					$infos[] = l10n('METADATA_COUNT') . ' ' . count($exif);
					$infos[] = l10n('SYNC_METADATA') . ': ' . $metadataSummary;
					$sync_arr['metadataCount'] = count($exif);
					$sync_arr['metadata'] = $metadataSummary;

					/* Save metadata */
					if (empty($sync_options['simulate'])) {
						/* Update Piwigo SQL table */
						$dbfields = ['filesize', 'width', 'height', 'latitude', 'longitude', 'date_creation', 'rotation'];
						$dbData = [];
						foreach ($dbfields as $dbf) {
							if (isset($exif[$dbf]) && is_scalar($exif[$dbf])) {
								$dbData[$dbf] = (string) $exif[$dbf];
							}
						}
						$set = ($dbData !== []) ? vjs_dbSet($dbfields, $dbData) : '';

						/* Fill the author only if empty in the database (strip_tags when allow_html_in_metadata is empty) */
						if (isset($exif['author']) && is_scalar($exif['author'])) {
							$authorClean = vjs_sanitize_metadata_text((string) $exif['author'], 255, $confArray);
							$exif['author'] = $authorClean;
							if ($authorClean !== '') {
								$authorEsc = pwg_db_real_escape_string($authorClean);
								$set .= ($set !== '' ? ', ' : '') . "`author`=IF(`author` IS NULL OR `author`='', '" . $authorEsc . "', `author`)";
							}
						}
						/* Fill the name and the comment only if empty in the database */
						foreach (['name' => 255, 'comment' => 65535] as $textField => $maxLen) {
							if (isset($exif[$textField]) && is_scalar($exif[$textField])) {
								$textClean = vjs_sanitize_metadata_text((string) $exif[$textField], $maxLen, $confArray);
								$exif[$textField] = $textClean;
								if ($textClean !== '') {
									$textEsc = pwg_db_real_escape_string($textClean);
									$set .= ($set !== '' ? ', ' : '') . "`" . $textField . "`=IF(`" . $textField . "` IS NULL OR `" . $textField . "`='', '" . $textEsc . "', `" . $textField . "`)";
								}
							}
						}

						$updateQuery = 'UPDATE ' . IMAGES_TABLE . ' SET ' . $set . ($set !== '' ? ', ' : '')
							. '`date_metadata_update`=CURDATE() WHERE `id`=' . $imageId . ';';
						pwg_query($updateQuery);

						/* Add sanitized keywords as Piwigo tags (fixes SEC-MISSED-001) */
						if (isset($exif['tags']) && is_string($exif['tags']) && trim($exif['tags']) !== '') {
							vjs_sync_metadata_tags($exif['tags'], $imageId);
						}

						/* Sanitize untrusted string metadata before persisting JSON in image_videojs */
						$persistedExif = $exif;
						if (empty($confArray['allow_html_in_metadata'])) {
							foreach ($persistedExif as $k => $v) {
								if (is_string($v)) {
									$persistedExif[$k] = trim(strip_tags($v));
								}
							}
						}

						/* Update VideoJS SQL table using safe JSON codec (VjsMetadataCodec) */
						$sqlMetadata = pwg_db_real_escape_string(VjsMetadataCodec::encode($persistedExif));
						$vjsQuery = 'INSERT INTO ' . $tablePrefix . "image_videojs (`metadata`, `date_metadata_update`, `id`)"
							. " VALUES ('" . $sqlMetadata . "', CURDATE(), " . $imageId . ')'
							. " ON DUPLICATE KEY UPDATE `metadata`='" . $sqlMetadata . "', `date_metadata_update`=CURDATE();";
						pwg_query($vjsQuery);
					}
				}
			} elseif (!empty($sync_options['poster']) || !empty($sync_options['thumb'])) {
				/* Fetch metadata silently from DB via VjsMetadataCodec::decode() */
				$metaQuery = 'SELECT * FROM ' . $tablePrefix . 'image_videojs WHERE `id`=' . $imageId . ';';
				$sql_metadata = pwg_query($metaQuery);
				$videojs_metadata = pwg_db_fetch_assoc($sql_metadata);
				if (is_array($videojs_metadata) && isset($videojs_metadata['metadata'])) {
					$video_metadata = VjsMetadataCodec::decode($videojs_metadata['metadata']);
					$exif = array_merge($exif, $video_metadata);
				}
				if (!isset($exif['DurationSeconds'])) {
					$warnings[] = l10n('VIDEO') . ' ' . $filename . ' — ' . l10n('SYNC_DURATION_ERROR');
				}
			}

			/* Should we create a poster? Not if one exists and overwriting is not allowed */
			$keep_poster = empty($sync_options['posteroverwrite']) && !empty($row['representative_ext']);
			if (!empty($sync_options['poster']) && !$keep_poster) {
				$file_wo_ext = pathinfo($filename);
				if (!isset($file_wo_ext['filename']) || $file_wo_ext['filename'] === '') {
					$errors[] = l10n('VIDEO') . ' ' . $filename . ' — ' . l10n('FILE_NOT_READABLE');
					continue;
				}
				$output_dir = dirname($filename) . '/pwg_representative/';
				$outputExt = $opts->output; // Strictly validated 'jpg' | 'png'
				$out = $output_dir . $file_wo_ext['filename'] . '.' . $outputExt;

				// Refuse symlinked output directory or symlinked output file (SEC-EXEC-010)
				if (is_link(rtrim($output_dir, "/\\")) || is_link($out)) {
					$errors[] = l10n('VIDEO') . ' ' . $filename . ' — ' . l10n('POSTER_ERROR');
					continue;
				}

				if (!vjs_ensure_representative_dir($output_dir, !empty($sync_options['simulate']))) {
					$errors[] = l10n('VIDEO') . ' ' . $filename . ' — ' . l10n('DIR_NOT_WRITABLE');
					continue;
				}

				if (isset($exif['DurationSeconds']) && empty($sync_options['simulate'])) {
					$posterSec = $opts->postersec;
					$durationSec = (float) $exif['DurationSeconds'];
					if ($posterSec > $durationSec && $durationSec > 0.0) {
						$warnings[] = l10n('VIDEO') . ' ' . $filename . ' — ' . l10n('SYNC_DURATION_SHORT');
						$posterSec = round($durationSec / 2.0, 3, PHP_ROUND_HALF_DOWN);
						vjs_sync_log_debug(l10n('VIDEO') . ' ' . $filename . ' — ' . l10n('SYNC_DURATION_SHORT'));
					}

					$tmpOut = $output_dir . '.vjs_tmp_' . bin2hex(random_bytes(6)) . '.' . $outputExt;
					$ffmpegBin = is_string($sync_options['ffmpeg'] ?? null) ? $sync_options['ffmpeg'] : '';
					$extractRes = VjsProcessRunner::extractFrameWithFfmpeg(
						$ffmpegBin,
						$filename,
						$tmpOut,
						$posterSec,
						$outputExt,
						null,
						true
					);

					if (!$extractRes->succeeded() || !is_file($tmpOut) || filesize($tmpOut) === 0) {
						if (is_file($tmpOut) && !is_link($tmpOut)) {
							@unlink($tmpOut);
						}
						$errors[] = l10n('VIDEO') . ' ' . $filename . ' — ' . l10n('POSTER_ERROR');
						vjs_sync_log_debug(l10n('VIDEO') . ' ' . $filename . ' — ' . l10n('POSTER_ERROR'));
					} else {
						/* Apply optional GD movie-frame overlay on staged file before exposing */
						if (!empty($sync_options['posteroverlay'])) {
							add_movie_frame($tmpOut);
						}

						// Final symlink check before atomic swap
						if (is_link($out) || !@rename($tmpOut, $out)) {
							if (is_file($tmpOut) && !is_link($tmpOut)) {
								@unlink($tmpOut);
							}
							$errors[] = l10n('VIDEO') . ' ' . $filename . ' — ' . l10n('POSTER_ERROR');
						} else {
							/* Remove alternate-extension stale posters safely (never symlinks, never self) */
							foreach (['jpg', 'jpeg', 'png', 'gif'] as $ext) {
								if ($ext === $outputExt) {
									continue;
								}
								foreach ([$ext, strtoupper($ext)] as $variant) {
									$stale = $output_dir . $file_wo_ext['filename'] . '.' . $variant;
									if (is_file($stale) && !is_link($stale) && !vjs_sync_is_same_file($stale, $out)) {
										@unlink($stale);
									}
								}
							}

							$posters++;
							$infos[] = l10n('POSTER') . ': ' . $out;
							$sync_arr['poster'] = $out;
							vjs_sync_log_debug('sync: $out = ' . $out);

							$representative_created = true;

							/* Update database with escaped validated extension */
							$extEsc = pwg_db_real_escape_string($outputExt);
							pwg_query('UPDATE ' . IMAGES_TABLE . " SET `representative_ext`='" . $extEsc . "' WHERE `id`=" . $imageId . ';');

							/* Delete previous thumbnails so Piwigo regenerates derivatives */
							if (!function_exists('delete_element_derivatives') && is_file(PHPWG_ROOT_PATH . 'admin/include/functions.php')) {
								include_once PHPWG_ROOT_PATH . 'admin/include/functions.php';
							}
							if (function_exists('delete_element_derivatives')) {
								$updatedRow = $row;
								$updatedRow['representative_ext'] = $outputExt;
								delete_element_derivatives($updatedRow);
							}
						}
					}
				}
			} /* End poster */

			/* Should we adopt an existing poster? */
			if (!empty($sync_options['representative']) && !$representative_created) {
				vjs_sync_log_debug(l10n('VIDEO') . ' ' . $filename . ' — Adopt poster…');
				$output_dir = dirname($filename) . '/pwg_representative/';
				$file_wo_ext = pathinfo($filename);
				$baseName = $file_wo_ext['filename'] ?? '';
				$currentExt = isset($row['representative_ext']) && is_string($row['representative_ext'])
					? strtolower($row['representative_ext'])
					: '';

				if ($baseName !== '' && !is_link(rtrim($output_dir, "/\\"))) {
					foreach (['jpg', 'jpeg', 'png', 'gif'] as $extension) {
						$ilcfile = $output_dir . $baseName . '.' . $extension;
						$iucfile = $output_dir . $baseName . '.' . strtoupper($extension);
						$hasLc = is_file($ilcfile) && !is_link($ilcfile);
						$hasUc = is_file($iucfile) && !is_link($iucfile);

						if (!$hasLc && !$hasUc) {
							continue;
						}

						$sameFile = $hasLc && $hasUc && vjs_sync_is_same_file($ilcfile, $iucfile);
						if ($hasUc && !$sameFile && empty($sync_options['simulate'])) {
							if ($hasLc) {
								@unlink($iucfile);
							} else {
								@rename($iucfile, $ilcfile);
								$hasLc = is_file($ilcfile) && !is_link($ilcfile);
							}
						}

						$adoptedPath = $hasLc ? $ilcfile : $iucfile;
						if ($currentExt === $extension) {
							break;
						}

						$posters++;
						$infos[] = l10n('POSTER') . ': ' . $adoptedPath;
						$sync_arr['poster'] = $adoptedPath;
						vjs_sync_log_debug('sync: adopt poster ' . $adoptedPath);

						if (empty($sync_options['simulate'])) {
							$extEsc = pwg_db_real_escape_string($extension);
							pwg_query('UPDATE ' . IMAGES_TABLE . " SET `representative_ext`='" . $extEsc . "' WHERE `id`=" . $imageId . ';');
							if (!function_exists('delete_element_derivatives') && is_file(PHPWG_ROOT_PATH . 'admin/include/functions.php')) {
								include_once PHPWG_ROOT_PATH . 'admin/include/functions.php';
							}
							if (function_exists('delete_element_derivatives')) {
								$updatedRow = $row;
								$updatedRow['representative_ext'] = $extension;
								delete_element_derivatives($updatedRow);
							}
						}
						break;
					}
				}
			}

			/* Create multiple frames for VideoJS player */
			if (!empty($sync_options['thumb'])) {
				if (isset($exif['DurationSeconds']) && $opts->thumbsec >= 1) {
					$file_wo_ext = pathinfo($filename);
					$baseName = $file_wo_ext['filename'] ?? '';
					if ($baseName === '') {
						$errors[] = l10n('VIDEO') . ' ' . $filename . ' — ' . l10n('FILE_NOT_READABLE');
						continue;
					}
					$output_dir = dirname($filename) . '/pwg_representative/';
					if (!vjs_ensure_representative_dir($output_dir, !empty($sync_options['simulate']))) {
						$errors[] = l10n('VIDEO') . ' ' . $filename . ' — ' . l10n('DIR_NOT_WRITABLE');
						continue;
					}

					$existingThumbs = vjs_sync_find_thumbnails($output_dir, $baseName);
					$keep_thumbs = empty($sync_options['thumboverwrite']) && !empty($existingThumbs);

					if (empty($sync_options['simulate']) && !$keep_thumbs) {
						foreach ($existingThumbs as $eachfile) {
							if (is_file($eachfile) && !is_link($eachfile)) {
								@unlink($eachfile);
							}
						}

						$ffmpegBin = is_string($sync_options['ffmpeg'] ?? null) ? $sync_options['ffmpeg'] : '';
						$infos[] = l10n('SYNC_THUMB') . ':';
						$durationSec = (float) $exif['DurationSeconds'];

						for ($second = 0; $second <= $durationSec; $second += $opts->thumbsec) {
							$out = $output_dir . $baseName . '-th_' . $second . '.' . $opts->output;
							if (is_link($out)) {
								$errors[] = l10n('VIDEO') . ' ' . $filename . ' — ' . l10n('SYNC_THUMB_ERROR');
								continue;
							}

							$thumbs++;
							$infos[] = '    ' . $second . ' s — ' . $out;
							$sync_arr['thumbnails'][] = $second . ' s — ' . $out;

							$thumbRes = VjsProcessRunner::extractFrameWithFfmpeg(
								$ffmpegBin,
								$filename,
								$out,
								(float) $second,
								$opts->output,
								$opts->thumbWidth,
								true
							);
							if (!$thumbRes->succeeded() || !is_file($out) || filesize($out) === 0) {
								$errors[] = l10n('VIDEO') . ' ' . $filename . ' — ' . l10n('SYNC_THUMB_ERROR');
							}
						}
					}
				}
			} /* End thumbnails */

			/* Report for custom page_info */
			$sync_infos[] = $sync_arr;
		}

		return [
			'errors'     => $errors,
			'warnings'   => $warnings,
			'infos'      => $infos,
			'sync_infos' => $sync_infos,
			'videos'     => $videos,
			'metadata'   => $metadata,
			'posters'    => $posters,
			'thumbs'     => $thumbs,
			'summary'    => [
				'NB_ELEMENTS_POSTER'     => $posters,
				'NB_ELEMENTS_THUMB'      => $thumbs,
				'NB_ELEMENTS_EXIF'       => $metadata,
				'NB_ELEMENTS_CANDIDATES' => $videos,
				'NB_ERRORS'              => count($errors),
				'NB_WARNINGS'            => count($warnings),
			],
		];
	}
}

/***************
 * Backward-compatible procedural include contract (board #51):
 * If $query and $sync_options are already set in caller scope, execute immediately
 * while preserving pre-existing $errors/$warnings/$infos.
 * If require_once'd before $query is set, only defines vjs_run_sync() without executing.
 */
if (
	isset($query) && is_string($query)
	&& isset($sync_options) && (is_array($sync_options) || $sync_options instanceof VjsSyncOptions)
) {
	$vjsPrevErrors = (isset($errors) && is_array($errors)) ? $errors : [];
	$vjsPrevWarnings = (isset($warnings) && is_array($warnings)) ? $warnings : [];
	$vjsPrevInfos = (isset($infos) && is_array($infos)) ? $infos : [];

	$vjsResult = vjs_run_sync($query, $sync_options, $vjsPrevWarnings);

	$errors = array_merge($vjsPrevErrors, $vjsResult['errors']);
	$warnings = $vjsResult['warnings'];
	$infos = array_merge($vjsPrevInfos, $vjsResult['infos']);
	$sync_infos = $vjsResult['sync_infos'];
	$videos = $vjsResult['videos'];
	$metadata = $vjsResult['metadata'];
	$posters = $vjsResult['posters'];
	$thumbs = $vjsResult['thumbs'];
}
