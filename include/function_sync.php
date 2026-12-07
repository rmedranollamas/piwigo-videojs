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
		$inoA = @fileinode($pathA);
		$inoB = @fileinode($pathB);
		if (is_int($inoA) && is_int($inoB) && $inoA !== 0 && $inoB !== 0) {
			$devA = is_array($statA) ? $statA['dev'] : null;
			$devB = is_array($statB) ? $statB['dev'] : null;
			if ($devA === $devB) {
				return $inoA === $inoB;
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
		$pattern = '/^' . preg_quote($baseName, '/') . '-th_\d+(?:\.\d+)?\.(?:jpe?g|png|gif)$/i';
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

if (!function_exists('vjs_adopt_existing_poster')) {
	/**
	 * Adopts an existing manual poster in pwg_representative/ safely.
	 * Protects against case-insensitive FS self-deletion (BUG-MEDIA-002), enforces simulate=true purity
	 * (BUG-MEDIA-003), stops on deterministic first match to prevent multi-extension ping-pong
	 * (ARCH-MISSED-001), uses $row['representative_ext'] directly (BUG-MEDIA-031), and invalidates
	 * Piwigo derivatives on adoption.
	 *
	 * @param array<string, mixed> $row
	 * @return array{adopted: bool, path: ?string, ext: ?string}
	 */
	function vjs_adopt_existing_poster(array $row, string $outputDir, string $baseName, bool $simulate): array
	{
		if ($baseName === '') {
			return ['adopted' => false, 'path' => null, 'ext' => null];
		}

		$trimmedDir = rtrim($outputDir, "/\\");
		if (is_link($trimmedDir) || !is_dir($trimmedDir)) {
			return ['adopted' => false, 'path' => null, 'ext' => null];
		}
		$normalizedDir = $trimmedDir . '/';

		$currentExt = isset($row['representative_ext']) && is_string($row['representative_ext'])
			? strtolower(trim($row['representative_ext']))
			: '';

		foreach (['jpg', 'jpeg', 'png', 'gif'] as $ext) {
			$lcFile = $normalizedDir . $baseName . '.' . $ext;
			$ucFile = $normalizedDir . $baseName . '.' . strtoupper($ext);
			$hasLc = is_file($lcFile) && !is_link($lcFile);
			$hasUc = is_file($ucFile) && !is_link($ucFile);

			if (!$hasLc && !$hasUc) {
				continue;
			}

			// Case-insensitive FS / same-inode guard: NEVER unlink() $ucFile when it refers to the same inode as $lcFile!
			$sameFile = $hasLc && $hasUc && vjs_sync_is_same_file($lcFile, $ucFile);

			if ($hasUc && !$sameFile && !$simulate) {
				if ($hasLc) {
					@unlink($ucFile); // Truly distinct uppercase duplicate on case-sensitive POSIX FS
				} else {
					@rename($ucFile, $lcFile);
					$hasLc = is_file($lcFile) && !is_link($lcFile);
				}
			} elseif ($sameFile && !$simulate) {
				// On single-entry case-insensitive FS (Windows/macOS/SMB), normalize casing via two-step rename
				$statUc = @stat($ucFile);
				$realUc = @realpath($ucFile);
				if (
					is_array($statUc)
					&& ($statUc['nlink'] ?? 0) === 1
					&& $realUc !== false
					&& basename($realUc) !== $baseName . '.' . $ext
				) {
					$tmpCase = $normalizedDir . '.' . $baseName . '.vjs.tmp.' . getmypid() . '.' . $ext;
					if (!is_link($tmpCase) && @rename($ucFile, $tmpCase)) {
						@rename($tmpCase, $lcFile);
					}
				}
			}

			$finalPath = $hasLc ? $lcFile : $ucFile;
			if ($currentExt === $ext) {
				// Already aligned — return immediately to prevent multi-extension ping-pong (ARCH-MISSED-001)
				return ['adopted' => false, 'path' => $finalPath, 'ext' => $ext];
			}

			if (!$simulate) {
				$imageId = (int) ($row['id'] ?? 0);
				$extEsc = pwg_db_real_escape_string($ext);
				pwg_query('UPDATE ' . IMAGES_TABLE . " SET `representative_ext`='" . $extEsc . "' WHERE `id`=" . $imageId . ';');

				if (!function_exists('delete_element_derivatives') && is_file(PHPWG_ROOT_PATH . 'admin/include/functions.php')) {
					include_once PHPWG_ROOT_PATH . 'admin/include/functions.php';
				}
				if (function_exists('delete_element_derivatives')) {
					if ($currentExt !== '' && $currentExt !== $ext) {
						delete_element_derivatives($row);
					}
					$updatedRow = $row;
					$updatedRow['representative_ext'] = $ext;
					delete_element_derivatives($updatedRow);
				}
			}

			// Deterministic first match
			return ['adopted' => true, 'path' => $finalPath, 'ext' => $ext];
		}

		return ['adopted' => false, 'path' => null, 'ext' => null];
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

		// Short-circuit cleanly before tool probing or DB query when caller enabled no operations (BUG-MEDIA-042 / PS-027)
		if (!$opts->metadata && !$opts->representative && !$opts->poster && !$opts->thumb) {
			$errors[] = l10n('SYNC_NONE');
			return [
				'errors'     => $errors,
				'warnings'   => $warnings,
				'infos'      => $infos,
				'sync_infos' => $sync_infos,
				'videos'     => 0,
				'metadata'   => 0,
				'posters'    => 0,
				'thumbs'     => 0,
				'summary'    => [
					'NB_ELEMENTS_POSTER'     => 0,
					'NB_ELEMENTS_THUMB'      => 0,
					'NB_ELEMENTS_EXIF'       => 0,
					'NB_ELEMENTS_CANDIDATES' => 0,
					'NB_ERRORS'              => count($errors),
					'NB_WARNINGS'            => count($warnings),
				],
			];
		}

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

		$isSimulate = !empty($sync_options['simulate']);

		$result = pwg_query($query);
		while ($row = pwg_db_fetch_assoc($result)) {
			// Strict per-video loop-carryover reset (PS-001, PS-002, PS-003)
			$representative_created = false;
			$representative_ext = null;
			$exif = [];
			$videoMetadata = [];
			$general = null;
			$video = null;
			$audio = null;
			$poster = null;
			$thumb = null;

			$imageId = (int) ($row['id'] ?? 0);
			$filename = isset($row['path']) && is_string($row['path']) ? $row['path'] : '';

			/* Check full-res local file (reject remote URLs cleanly — BUG-MEDIA-050) */
			if (
				$filename === ''
				|| (function_exists('url_is_remote') && url_is_remote($filename))
				|| !is_file($filename)
			) {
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
				$sync_infos[] = $sync_arr;
				continue;
			}

			/* Retrieve metadata if requested */
			if (!empty($sync_options['metadata'])) {
				$probeErrors = [];
				$probeWarnings = [];

				$mergeProbe = static function (array $probeRes) use (&$exif, &$probeWarnings, &$probeErrors): void {
					$probeExif = isset($probeRes['exif']) && is_array($probeRes['exif']) ? $probeRes['exif'] : [];
					if (isset($probeExif['error'])) {
						$probeErrors[] = (string) $probeExif['error'];
						unset($probeExif['error']);
					}
					if (isset($probeExif['warning'])) {
						$probeWarnings[] = (string) $probeExif['warning'];
						unset($probeExif['warning']);
					}
					// Filter null/empty strings per probe BEFORE merging so a failing/sparse secondary tool
					// never clobbers valid metadata from an earlier tool, while preserving numeric 0 / 0.0 / '0'
					$probeExif = array_filter($probeExif, static fn($v): bool => $v !== null && $v !== '');
					if ($probeExif !== []) {
						$exif = array_merge($exif, $probeExif);
					}
					if (isset($probeRes['warnings']) && is_array($probeRes['warnings'])) {
						$probeWarnings = array_merge($probeWarnings, $probeRes['warnings']);
					}
					if (isset($probeRes['errors']) && is_array($probeRes['errors'])) {
						$probeErrors = array_merge($probeErrors, $probeRes['errors']);
					}
				};

				if (!empty($sync_options['mediainfo']) && is_string($sync_options['mediainfo'])) {
					$mergeProbe(vjs_probe_mediainfo($sync_options['mediainfo'], $filename));
				}
				if (!empty($sync_options['ffprobe']) && is_string($sync_options['ffprobe'])) {
					$mergeProbe(vjs_probe_ffprobe($sync_options['ffprobe'], $filename));
				}
				if (!empty($sync_options['exiftool']) && is_string($sync_options['exiftool'])) {
					$mergeProbe(vjs_probe_exiftool($sync_options['exiftool'], $filename));
				}

				foreach ($probeWarnings as $w) {
					$warnings[] = $w;
				}
				foreach ($probeErrors as $e) {
					$errors[] = $e;
				}

				// Preserve valid numeric zero values (e.g., latitude=0.0, longitude=0.0, rotation=0) while removing null/empty strings
				$exif = array_filter($exif, static fn($v): bool => $v !== null && $v !== '');

				// Extract any residual error/warning keys WITHOUT discarding valid metadata from succeeding tools
				if (isset($exif['error'])) {
					$errors[] = (string) $exif['error'];
					unset($exif['error']);
				}
				if (isset($exif['warning'])) {
					$warnings[] = (string) $exif['warning'];
					unset($exif['warning']);
				}

				// Normalize filesize to strict integer KiB (BUG-MEDIA-025 MySQL strict mode)
				if (isset($exif['filesize']) && is_numeric($exif['filesize'])) {
					$exif['filesize'] = max(0, (int) round((float) $exif['filesize']));
				}

				$videoMetadata = $exif;

				if (!empty($exif)) {
					/* Will report it */
					$metadata++;
					$metadataSummary = rtrim(vjs_pprint_r($exif, ''), ', ');
					$infos[] = l10n('VIDEO') . ': ' . $filename;
					$infos[] = l10n('METADATA_COUNT') . ' ' . count($exif);
					$infos[] = l10n('SYNC_METADATA') . ': ' . $metadataSummary;
					$sync_arr['metadataCount'] = count($exif);
					$sync_arr['metadata'] = $metadataSummary;

					/* Save metadata ONLY when not simulating (BUG-MEDIA-003 / PS-005) */
					if (!$isSimulate) {
						/* Update Piwigo SQL table with strict-mode safe values */
						$dbfields = ['filesize', 'width', 'height', 'latitude', 'longitude', 'date_creation', 'rotation'];
						$dbData = [];
						if (isset($exif['filesize']) && is_numeric($exif['filesize'])) {
							$dbData['filesize'] = (string) max(0, (int) round((float) $exif['filesize']));
						}
						foreach (['width', 'height'] as $dimField) {
							if (isset($exif[$dimField]) && is_numeric($exif[$dimField])) {
								$dimInt = (int) round((float) $exif[$dimField]);
								if ($dimInt > 0) {
									$dbData[$dimField] = (string) $dimInt;
								}
							}
						}
						foreach (['latitude', 'longitude'] as $coordField) {
							if (isset($exif[$coordField]) && is_numeric($exif[$coordField])) {
								$coordFloat = (float) $exif[$coordField];
								if (is_finite($coordFloat)) {
									// Avoid '-0' and normalize '+0.0000' -> '0' while preserving equator/prime meridian 0 (BUG-MEDIA-012)
									if ($coordFloat == 0.0) {
										$coordFloat = 0.0;
									}
									$dbData[$coordField] = (string) $coordFloat;
								}
							}
						}
						if (isset($exif['date_creation']) && is_string($exif['date_creation']) && trim($exif['date_creation']) !== '') {
							$dbData['date_creation'] = trim($exif['date_creation']);
						}
						if (isset($exif['rotation']) && is_numeric($exif['rotation'])) {
							$dbData['rotation'] = (string) (int) $exif['rotation'];
						}

						$set = ($dbData !== []) ? vjs_dbSet($dbfields, $dbData) : '';

						/* Fill the author only if empty in the database (<= 255 UTF-8 chars, strip_tags when allow_html_in_metadata is empty) */
						if (isset($exif['author']) && is_scalar($exif['author']) && !is_bool($exif['author'])) {
							$authorClean = vjs_sanitize_metadata_text((string) $exif['author'], 255, $confArray);
							$exif['author'] = $authorClean;
							if ($authorClean !== '') {
								$authorEsc = pwg_db_real_escape_string($authorClean);
								$set .= ($set !== '' ? ', ' : '') . "`author`=IF(`author` IS NULL OR `author`='', '" . $authorEsc . "', `author`)";
							}
						}
						/* Fill the name (<= 255 UTF-8 chars) and the comment only if empty in the database (BUG-MISSED-006) */
						foreach (['name' => 255, 'comment' => 65535] as $textField => $maxLen) {
							if (isset($exif[$textField]) && is_scalar($exif[$textField]) && !is_bool($exif[$textField])) {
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
					$videoMetadata = $exif;
				}
			}

			// Emit duration warning regardless of whether metadata=true or metadata=false (BUG-MEDIA-039)
			if ((!empty($sync_options['poster']) || !empty($sync_options['thumb'])) && !isset($exif['DurationSeconds'])) {
				$warnings[] = l10n('VIDEO') . ' ' . $filename . ' — ' . l10n('SYNC_DURATION_ERROR');
			}

			/* Should we create a poster? Not if one exists and overwriting is not allowed */
			$keep_poster = empty($sync_options['posteroverwrite']) && !empty($row['representative_ext']);
			if (!empty($sync_options['poster']) && !$keep_poster) {
				$file_wo_ext = pathinfo($filename);
				$baseName = isset($file_wo_ext['filename']) && is_string($file_wo_ext['filename']) ? $file_wo_ext['filename'] : '';
				if ($baseName === '') {
					$errors[] = l10n('VIDEO') . ' ' . $filename . ' — ' . l10n('FILE_NOT_READABLE');
				} else {
					$output_dir = dirname($filename) . '/pwg_representative/';
					$outputExt = $opts->output; // Strictly validated 'jpg' | 'png'
					$out = $output_dir . $baseName . '.' . $outputExt;

					// Refuse symlinked output directory or symlinked output file (SEC-EXEC-010)
					if (is_link(rtrim($output_dir, "/\\")) || is_link($out)) {
						$errors[] = l10n('VIDEO') . ' ' . $filename . ' — ' . l10n('POSTER_ERROR');
					} elseif (!vjs_ensure_representative_dir($output_dir, $isSimulate)) {
						$errors[] = l10n('VIDEO') . ' ' . $filename . ' — ' . l10n('DIR_NOT_WRITABLE');
					} elseif (isset($exif['DurationSeconds']) && $opts->postersec >= 0.0) {
						// Strict >= 0.0 allows postersec=0 (ARCH-MISSED-003); >= duration prevents EOF seek (BUG-MEDIA-040)
						$posterSec = $opts->postersec;
						$durationSec = (float) $exif['DurationSeconds'];
						if ($posterSec >= $durationSec && $durationSec > 0.0) {
							$warnings[] = l10n('VIDEO') . ' ' . $filename . ' — ' . l10n('SYNC_DURATION_SHORT');
							$posterSec = round($durationSec / 2.0, 3, PHP_ROUND_HALF_DOWN);
							vjs_sync_log_debug(l10n('VIDEO') . ' ' . $filename . ' — ' . l10n('SYNC_DURATION_SHORT'));
						}

						if (!$isSimulate) {
							$tmpOut = $output_dir . '.' . $baseName . '.vjs.tmp.' . getmypid() . '.' . bin2hex(random_bytes(4)) . '.' . $outputExt;
							$ffmpegBin = is_string($sync_options['ffmpeg'] ?? null) ? $sync_options['ffmpeg'] : '';

							try {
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
									$errors[] = l10n('VIDEO') . ' ' . $filename . ' — ' . l10n('POSTER_ERROR');
									vjs_sync_log_debug(l10n('VIDEO') . ' ' . $filename . ' — ' . l10n('POSTER_ERROR'));
								} else {
									/* Apply optional GD movie-frame overlay on staged temp file BEFORE exposing (PS-006 / PS-024) */
									$overlayOk = true;
									if (!empty($sync_options['posteroverlay'])) {
										$overlayOk = vjs_add_movie_frame($tmpOut, $tmpOut);
									}

									if (!$overlayOk) {
										$errors[] = l10n('VIDEO') . ' ' . $filename . ' — ' . l10n('POSTER_ERROR');
										vjs_sync_log_debug(l10n('VIDEO') . ' ' . $filename . ' — Poster overlay failed');
									} elseif (is_link($out) || !@rename($tmpOut, $out)) {
										$errors[] = l10n('VIDEO') . ' ' . $filename . ' — ' . l10n('POSTER_ERROR');
									} else {
										/* Remove alternate-extension stale posters ONLY after atomic commit (never symlinks, never self) */
										foreach (['jpg', 'jpeg', 'png', 'gif'] as $ext) {
											if ($ext === $outputExt) {
												continue;
											}
											foreach ([$ext, strtoupper($ext)] as $variant) {
												$stale = $output_dir . $baseName . '.' . $variant;
												if (is_file($stale) && !is_link($stale) && !vjs_sync_is_same_file($stale, $out)) {
													@unlink($stale);
												}
											}
										}

										$posters++;
										$poster = $out;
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
											$prevExt = isset($row['representative_ext']) && is_string($row['representative_ext'])
												? strtolower(trim($row['representative_ext']))
												: '';
											if ($prevExt !== '' && $prevExt !== $outputExt) {
												delete_element_derivatives($row);
											}
											$updatedRow = $row;
											$updatedRow['representative_ext'] = $outputExt;
											delete_element_derivatives($updatedRow);
										}
									}
								}
							} finally {
								if (is_file($tmpOut) && !is_link($tmpOut)) {
									@unlink($tmpOut);
								}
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
				$baseName = isset($file_wo_ext['filename']) && is_string($file_wo_ext['filename']) ? $file_wo_ext['filename'] : '';

				$adoptRes = vjs_adopt_existing_poster($row, $output_dir, $baseName, $isSimulate);
				if ($adoptRes['adopted'] && $adoptRes['path'] !== null) {
					$posters++;
					$poster = $adoptRes['path'];
					$infos[] = l10n('POSTER') . ': ' . $adoptRes['path'];
					$sync_arr['poster'] = $adoptRes['path'];
					vjs_sync_log_debug('sync: adopt poster ' . $adoptRes['path']);
				}
			}

			/* Create multiple frames for VideoJS player */
			if (!empty($sync_options['thumb'])) {
				if (isset($exif['DurationSeconds']) && $opts->thumbsec >= 1) {
					$file_wo_ext = pathinfo($filename);
					$baseName = isset($file_wo_ext['filename']) && is_string($file_wo_ext['filename']) ? $file_wo_ext['filename'] : '';
					$output_dir = dirname($filename) . '/pwg_representative/';

					if ($baseName === '') {
						$errors[] = l10n('VIDEO') . ' ' . $filename . ' — ' . l10n('FILE_NOT_READABLE');
					} elseif (!vjs_ensure_representative_dir($output_dir, $isSimulate)) {
						// Ensures pwg_representative/ exists even in thumb-only mode (ARCH-MISSED-002), never mutating on simulate=true
						$errors[] = l10n('VIDEO') . ' ' . $filename . ' — ' . l10n('DIR_NOT_WRITABLE');
					} else {
						$existingThumbs = vjs_sync_find_thumbnails($output_dir, $baseName);
						$keep_thumbs = empty($sync_options['thumboverwrite']) && !empty($existingThumbs);

						if (!$isSimulate && !$keep_thumbs) {
							$ffmpegBin = is_string($sync_options['ffmpeg'] ?? null) ? $sync_options['ffmpeg'] : '';
							$durationSec = (float) $exif['DurationSeconds'];
							$stagedThumbs = [];
							$thumbFailed = false;

							try {
								// Strict `< $durationSec` avoids seeking to EOF on exact multiples (BUG-MEDIA-040)
								for ($second = 0; $second < $durationSec; $second += $opts->thumbsec) {
									$target = $output_dir . $baseName . '-th_' . $second . '.' . $opts->output;
									if (is_link($target)) {
										$thumbFailed = true;
										$errors[] = l10n('VIDEO') . ' ' . $filename . ' — ' . l10n('SYNC_THUMB_ERROR');
										continue;
									}

									$tmpThumb = $output_dir . '.' . $baseName . '-th_' . $second . '.vjs.tmp.' . getmypid() . '.' . bin2hex(random_bytes(4)) . '.' . $opts->output;
									$thumbRes = VjsProcessRunner::extractFrameWithFfmpeg(
										$ffmpegBin,
										$filename,
										$tmpThumb,
										(float) $second,
										$opts->output,
										$opts->thumbWidth,
										true
									);

									if (!$thumbRes->succeeded() || !is_file($tmpThumb) || filesize($tmpThumb) === 0) {
										if (is_file($tmpThumb) && !is_link($tmpThumb)) {
											@unlink($tmpThumb);
										}
										$thumbFailed = true;
										$errors[] = l10n('VIDEO') . ' ' . $filename . ' — ' . l10n('SYNC_THUMB_ERROR');
										continue;
									}

									$stagedThumbs[] = [
										'second' => $second,
										'tmp'    => $tmpThumb,
										'target' => $target,
									];
								}

								// Atomic replacement (PS-006): if existing thumbs exist and regeneration failed, preserve existing thumbs intact!
								$shouldCommit = $stagedThumbs !== [] && ($existingThumbs === [] || !$thumbFailed);
								if ($shouldCommit) {
									$writtenTargets = [];
									$thumbLines = [];
									foreach ($stagedThumbs as $item) {
										if (is_link($item['target']) || !@rename($item['tmp'], $item['target'])) {
											$thumbFailed = true;
											$errors[] = l10n('VIDEO') . ' ' . $filename . ' — ' . l10n('SYNC_THUMB_ERROR');
											continue;
										}
										$writtenTargets[$item['target']] = true;
										$thumbs++;
										$thumb = $item['target'];
										$line = $item['second'] . ' s — ' . $item['target'];
										$thumbLines[] = $line;
										$sync_arr['thumbnails'][] = $line;
									}

									if ($thumbLines !== []) {
										$infos[] = l10n('SYNC_THUMB') . ':';
										foreach ($thumbLines as $line) {
											$infos[] = '    ' . $line;
										}
									}

									// Clean up stale old thumbnails ONLY after new thumbnails are atomically committed
									if ($writtenTargets !== [] && !$thumbFailed) {
										foreach ($existingThumbs as $eachfile) {
											if (isset($writtenTargets[$eachfile])) {
												continue;
											}
											if (is_file($eachfile) && !is_link($eachfile)) {
												$isSameAsNew = false;
												foreach (array_keys($writtenTargets) as $newTarget) {
													if (vjs_sync_is_same_file($eachfile, $newTarget)) {
														$isSameAsNew = true;
														break;
													}
												}
												if (!$isSameAsNew) {
													@unlink($eachfile);
												}
											}
										}
									}
								}
							} finally {
								foreach ($stagedThumbs as $item) {
									if (is_file($item['tmp']) && !is_link($item['tmp'])) {
										@unlink($item['tmp']);
									}
								}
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
