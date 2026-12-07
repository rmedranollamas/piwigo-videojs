<?php
/***********************************************
* File      :   function_dependencies.php
* Project   :   piwigo-videojs
* Descr     :   Check for external program dependencies
*
* Created   :   26.09.2014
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
require_once __DIR__ . '/function_caller.php';

// Do the dependencies checks for MediaInfo & FFmpeg & FFprobe & ExifTool
// (this file can be included several times in one request, e.g. by the upload hook)
if (!function_exists('check')) {
	/**
	 * Safely validates and probes an allowlisted external binary without shell execution.
	 *
	 * @param mixed $binary
	 */
	function check($binary): bool
	{
		global $logger;

		if (!is_string($binary) || trim($binary) === '') {
			return false;
		}

		$trimmed = trim($binary);
		$base = basename($trimmed);
		$baseLower = strtolower($base);
		$toolMap = [
			'exiftool'      => ['exiftool', ['-ver']],
			'exiftool.exe'  => ['exiftool', ['-ver']],
			'ffmpeg'        => ['ffmpeg', ['-version']],
			'ffmpeg.exe'    => ['ffmpeg', ['-version']],
			'ffprobe'       => ['ffprobe', ['-version']],
			'ffprobe.exe'   => ['ffprobe', ['-version']],
			'mediainfo'     => ['mediainfo', ['--Version']],
			'mediainfo.exe' => ['mediainfo', ['--Version']],
		];

		if (!isset($toolMap[$baseLower])) {
			return false;
		}

		[$tool, $versionArgs] = $toolMap[$baseLower];
		$dir = (str_contains($trimmed, '/') || str_contains($trimmed, '\\')) ? dirname($trimmed) : null;
		$resolved = VjsProcessRunner::resolveBinary($tool, $dir, $base);
		if ($resolved === null) {
			if (isset($logger) && is_object($logger) && method_exists($logger, 'debug')) {
				$logger->debug('ERROR: Calling ' . $tool . ' did fail (binary not resolved).');
			}
			return false;
		}

		$result = VjsProcessRunner::run($tool, $resolved, $versionArgs, 10);
		if ($result->succeeded()) {
			return true;
		}

		if (isset($logger) && is_object($logger) && method_exists($logger, 'debug')) {
			$logger->debug('ERROR: Calling ' . $tool . ' did fail.');
		}
		return false;
	}
}

if (!function_exists('vjs_discover_sync_dependencies')) {
	/**
	 * Discovers allowlisted external binaries via VjsProcessRunner::discoverTools($conf)
	 * and updates runtime $sync_options and $warnings without shell calls.
	 *
	 * @param array<string, mixed> $conf
	 * @param array<string, mixed> $sync_options
	 * @param list<string>         $warnings
	 * @return array<string, ?string>
	 */
	function vjs_discover_sync_dependencies(array $conf, array &$sync_options, array &$warnings): array
	{
		// Check GD extension for poster film-frame overlay
		if (!empty($sync_options['posteroverlay']) && !function_exists('gd_info')) {
			$warnings[] = l10n('SYNC_POSTEROVERLAY_ERROR');
		}

		$discovery = VjsProcessRunner::discoverTools($conf);
		$binaries = isset($discovery['binaries']) && is_array($discovery['binaries'])
			? $discovery['binaries']
			: ['mediainfo' => null, 'ffprobe' => null, 'exiftool' => null, 'ffmpeg' => null];

		if (isset($discovery['warnings']) && is_array($discovery['warnings'])) {
			foreach ($discovery['warnings'] as $warning) {
				if (is_string($warning) && $warning !== '') {
					$warnings[] = $warning;
				}
			}
		}

		// Defense-in-depth: disable mediainfo cleanly whenever SimpleXMLElement is unavailable
		if (!class_exists('SimpleXMLElement')) {
			if (!empty($binaries['mediainfo'])) {
				$binaries['mediainfo'] = null;
			}
			$miWarning = l10n('SYNC_MEDIAINFO_ERROR');
			if (!empty($sync_options['metadata']) && !in_array($miWarning, $warnings, true)) {
				$warnings[] = $miWarning;
			}
		}

		foreach (['mediainfo', 'ffprobe', 'exiftool', 'ffmpeg'] as $tool) {
			$resolved = $binaries[$tool] ?? null;
			if (is_string($resolved) && $resolved !== '') {
				$sync_options[$tool] = $resolved;
			} else {
				$sync_options[$tool] = false;
				if ($tool === 'ffmpeg') {
					$warnings[] = l10n('SYNC_POSTER_ERROR');
					$sync_options['poster'] = false;
					$sync_options['thumb'] = false;
				}
			}
		}

		if (empty($sync_options['mediainfo']) && empty($sync_options['exiftool']) && empty($sync_options['ffprobe'])) {
			$warnings[] = l10n('SYNC_METADATA_ERROR');
			$sync_options['metadata'] = false;
		}

		return $binaries;
	}
}

// Backward-compatible procedural execution when included with $sync_options in scope
if (isset($sync_options) && is_array($sync_options)) {
	if (!isset($warnings) || !is_array($warnings)) {
		$warnings = [];
	}
	$vjsConfForDeps = (isset($conf) && is_array($conf)) ? $conf : [];
	vjs_discover_sync_dependencies($vjsConfForDeps, $sync_options, $warnings);
}
