<?php
/***********************************************
* File      :   function_sync.php
* Project   :   piwigo-videojs
* Descr     :   Thin backward-compatible adapter delegating video sync to src/Sync/*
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

require_once __DIR__ . '/autoload.php';
require_once __DIR__ . '/VjsProcessRunner.php';
require_once __DIR__ . '/VjsSyncOptions.php';
require_once __DIR__ . '/VjsMetadataCodec.php';
require_once __DIR__ . '/function_common.php';
require_once __DIR__ . '/function_frame.php';
require_once __DIR__ . '/function_caller.php';
require_once __DIR__ . '/function_dependencies.php';

use PiwigoVideoJs\Config\SyncOptions;
use PiwigoVideoJs\Sync\PosterExtractor;
use PiwigoVideoJs\Sync\ThumbnailExtractor;
use PiwigoVideoJs\Sync\VideoSyncCoordinator;

if (!function_exists('vjs_load_sync_helpers')) {
	/**
	 * Loads legacy probe and dependency adapters in an isolated local scope.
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
	 * @param array<string, mixed> $conf
	 */
	function vjs_sanitize_metadata_text(string $value, int $maxChars, array $conf): string
	{
		return VideoSyncCoordinator::sanitizeMetadataText($value, $maxChars, $conf);
	}
}

if (!function_exists('vjs_sanitize_metadata_tags')) {
	/**
	 * @return list<string>
	 */
	function vjs_sanitize_metadata_tags(string $rawTags): array
	{
		return VideoSyncCoordinator::sanitizeMetadataTags($rawTags);
	}
}

if (!function_exists('vjs_sync_metadata_tags')) {
	/**
	 * @return list<int>
	 */
	function vjs_sync_metadata_tags(string $rawTags, int $imageId): array
	{
		return VideoSyncCoordinator::syncMetadataTags($rawTags, $imageId);
	}
}

if (!function_exists('vjs_sync_is_same_file')) {
	function vjs_sync_is_same_file(string $pathA, string $pathB): bool
	{
		return PosterExtractor::isSameFile($pathA, $pathB);
	}
}

if (!function_exists('vjs_ensure_representative_dir')) {
	function vjs_ensure_representative_dir(string $outputDir, bool $simulate): bool
	{
		return PosterExtractor::ensureRepresentativeDir($outputDir, $simulate);
	}
}

if (!function_exists('vjs_sync_find_thumbnails')) {
	/**
	 * @return list<string>
	 */
	function vjs_sync_find_thumbnails(string $outputDir, string $baseName): array
	{
		return ThumbnailExtractor::findExisting($outputDir, $baseName);
	}
}

if (!function_exists('vjs_adopt_existing_poster')) {
	/**
	 * @param array<string, mixed> $row
	 * @return array{adopted: bool, path: ?string, ext: ?string}
	 */
	function vjs_adopt_existing_poster(array $row, string $outputDir, string $baseName, bool $simulate): array
	{
		return (new PosterExtractor())->adoptExisting($row, $outputDir, $baseName, $simulate);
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
	 * Executes video synchronization via VideoSyncCoordinator.
	 *
	 * @param string                            $query
	 * @param SyncOptions|array<string, mixed>  $syncOptions
	 * @param list<string>                      $initialWarnings
	 * @return array<string, mixed>
	 */
	function vjs_run_sync(string $query, SyncOptions|array $syncOptions, array $initialWarnings = []): array
	{
		global $conf, $prefixeTable;

		$confArray = (isset($conf) && is_array($conf)) ? $conf : [];
		$tablePrefix = (isset($prefixeTable) && is_string($prefixeTable)) ? $prefixeTable : '';

		return VideoSyncCoordinator::runQuery($query, $syncOptions, $confArray, $tablePrefix, $initialWarnings);
	}
}

/***************
 * Backward-compatible procedural include contract:
 * If $query and $sync_options are already set in caller scope, execute immediately
 * while preserving pre-existing $errors/$warnings/$infos.
 */
if (
	isset($query) && is_string($query)
	&& isset($sync_options) && (is_array($sync_options) || $sync_options instanceof SyncOptions)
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
	unset($vjsPrevErrors, $vjsPrevWarnings, $vjsPrevInfos, $vjsResult);
}
