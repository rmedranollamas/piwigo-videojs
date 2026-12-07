<?php
/***********************************************
* File      :   function_caller.php
* Project   :   piwigo-videojs
* Descr     :   Delegates external tool execution safely to VjsProcessRunner
*               via argv-only proc_open without shell interpolation
*
* Created   :   26.12.2023
*
* Copyright 2023-2025 <eddy@lelievre-berna.net>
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

if (!function_exists('isAvailable')) {
	/**
	 * Checks whether a PHP process function is available and not disabled in php.ini.
	 *
	 * @param string $func
	 */
	function isAvailable($func): bool
	{
		if (!is_string($func) || $func === '') {
			return false;
		}
		if (strtolower($func) === 'proc_open') {
			return VjsProcessRunner::isProcOpenAvailable();
		}
		if (!function_exists($func)) {
			return false;
		}
		$disabled = (string) ini_get('disable_functions');
		if ($disabled !== '') {
			$blocked = array_map(
				static fn(string $fn): string => strtolower(trim($fn)),
				explode(',', $disabled)
			);
			return !in_array(strtolower($func), $blocked, true);
		}
		return true;
	}
}

if (!function_exists('vjs_run_tool')) {
	/**
	 * Runs an allowlisted external binary with an explicit argv list via VjsProcessRunner.
	 *
	 * @param list<string> $args
	 */
	function vjs_run_tool(string $tool, string $binaryPath, array $args = [], int $timeoutSeconds = 30): VjsProcessResult
	{
		global $logger;

		$result = VjsProcessRunner::run($tool, $binaryPath, $args, $timeoutSeconds);
		if (isset($logger) && is_object($logger) && method_exists($logger, 'debug')) {
			$logger->debug(sprintf(
				'VjsProcessRunner::run(%s) exit=%d timedOut=%s error=%s',
				$tool,
				$result->exitCode,
				$result->timedOut ? 'true' : 'false',
				(string) ($result->error ?? '')
			));
		}
		return $result;
	}
}

if (!function_exists('execCMD')) {
	/**
	 * Backward-compatible hardened wrapper around VjsProcessRunner::run().
	 * Refuses raw shell command strings; callers must supply tool key, binary path, and argv array.
	 *
	 * @param string       $tool
	 * @param ?string      $binaryPath
	 * @param list<string> $args
	 */
	function execCMD($tool, $binaryPath = null, array $args = [], int $timeoutSeconds = 30): int
	{
		global $logger;

		if (!is_string($tool) || !is_string($binaryPath) || $binaryPath === '') {
			if (isset($logger) && is_object($logger) && method_exists($logger, 'debug')) {
				$logger->debug('execCMD() refused shell-string invocation; use VjsProcessRunner::run() with argv array.');
			}
			return -1;
		}

		$result = vjs_run_tool($tool, $binaryPath, $args, $timeoutSeconds);
		return $result->succeeded() ? 0 : ($result->exitCode !== 0 ? $result->exitCode : -1);
	}
}
