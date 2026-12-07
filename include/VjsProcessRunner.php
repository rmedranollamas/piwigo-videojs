<?php
declare(strict_types=1);

if (!defined('PHPWG_ROOT_PATH')) {
    die('Hacking attempt!');
}

/**
 * Immutable execution result returned by VjsProcessRunner.
 */
final class VjsProcessResult
{
    public function __construct(
        public readonly string $tool,
        public readonly int $exitCode,
        public readonly string $stdout,
        public readonly string $stderr,
        public readonly bool $timedOut,
        public readonly float $durationMs,
        public readonly ?string $error = null,
    ) {}

    public function succeeded(): bool
    {
        return $this->error === null && !$this->timedOut && $this->exitCode === 0;
    }
}

/**
 * Hardened argv-only external command runner for ffmpeg, ffprobe, mediainfo, and exiftool.
 * Eliminates OS command injection (CWE-78), FFmpeg protocol SSRF (CWE-918),
 * process-global environment mutation, and fatal aborts.
 */
final class VjsProcessRunner
{
    /** @var array<string, string> */
    private const ALLOWED_TOOLS = [
        'ffmpeg'    => '/^ffmpeg(?:\.exe)?$/i',
        'ffprobe'   => '/^ffprobe(?:\.exe)?$/i',
        'mediainfo' => '/^mediainfo(?:\.exe)?$/i',
        'exiftool'  => '/^exiftool(?:\.exe)?$/i',
    ];

    private const MAX_OUTPUT_BYTES = 4_194_304; // 4 MiB stdout/stderr cap

    /**
     * Checks whether proc_open() is available (case-insensitive disable_functions check).
     */
    public static function isProcOpenAvailable(): bool
    {
        if (!function_exists('proc_open')) {
            return false;
        }
        $disabled = (string) ini_get('disable_functions');
        if ($disabled === '') {
            return true;
        }
        $blocked = array_map(
            static fn(string $fn): string => strtolower(trim($fn)),
            explode(',', $disabled)
        );
        return !in_array('proc_open', $blocked, true);
    }

    /**
     * Resolves and validates an allowlisted executable path without invoking a shell.
     * Returns canonical realpath string or null if invalid/not executable.
     */
    public static function resolveBinary(string $tool, ?string $configuredDir = null, ?string $binaryName = null): ?string
    {
        $toolKey = strtolower($tool);
        if (!isset(self::ALLOWED_TOOLS[$toolKey])) {
            return null;
        }

        $isWin = DIRECTORY_SEPARATOR === '\\';
        if ($binaryName !== null && $binaryName !== '') {
            if (
                str_contains($binaryName, "\0")
                || str_contains($binaryName, '/')
                || str_contains($binaryName, '\\')
                || !preg_match(self::ALLOWED_TOOLS[$toolKey], $binaryName)
            ) {
                return null;
            }
            $candidateName = $binaryName;
        } else {
            $candidateName = $isWin ? $toolKey . '.exe' : $toolKey;
        }

        // 1. Explicit administrator-configured directory from local/config/config.inc.php
        if ($configuredDir !== null && trim($configuredDir) !== '') {
            if (str_contains($configuredDir, "\0")) {
                return null;
            }
            $trimmedDir = trim($configuredDir);
            $normalizedDir = rtrim($trimmedDir, "/\\");
            if ($normalizedDir === '') {
                $normalizedDir = DIRECTORY_SEPARATOR;
            }
            $dir = @realpath($normalizedDir);
            if ($dir === false || !is_dir($dir)) {
                return null;
            }
            $full = rtrim($dir, "/\\") . DIRECTORY_SEPARATOR . $candidateName;
            $real = @realpath($full);
            if (
                $real !== false
                && is_file($real)
                && ($isWin || is_executable($real))
                && preg_match(self::ALLOWED_TOOLS[$toolKey], basename($real))
            ) {
                return $real;
            }
            return null;
        }

        // 2. Safe PATH directory scan (no shell lookup utilities)
        $pathEnv = getenv('PATH');
        if (!is_string($pathEnv) || $pathEnv === '') {
            $pathEnv = $isWin ? '' : '/usr/local/bin:/usr/bin:/bin';
        }
        foreach (explode(PATH_SEPARATOR, $pathEnv) as $dir) {
            if ($dir === '' || str_contains($dir, "\0")) {
                continue;
            }
            $candidate = rtrim($dir, "/\\") . DIRECTORY_SEPARATOR . $candidateName;
            $real = @realpath($candidate);
            if (
                $real !== false
                && is_file($real)
                && ($isWin || is_executable($real))
                && preg_match(self::ALLOWED_TOOLS[$toolKey], basename($real))
            ) {
                return $real;
            }
        }

        return null;
    }

    /**
     * Executes a validated binary with an explicit argv array and non-blocking wall-clock timeout.
     *
     * @param string       $tool           Allowlisted tool key ('ffmpeg'|'ffprobe'|'mediainfo'|'exiftool')
     * @param string       $binaryPath     Canonical path from resolveBinary()
     * @param list<string> $args           Arguments (never interpolated through a shell)
     * @param int          $timeoutSeconds Wall-clock timeout in seconds (1..300)
     */
    public static function run(string $tool, string $binaryPath, array $args, int $timeoutSeconds = 30): VjsProcessResult
    {
        $start = microtime(true);
        $toolKey = strtolower($tool);
        $timeoutSeconds = max(1, min(300, $timeoutSeconds));
        $isWin = DIRECTORY_SEPARATOR === '\\';

        if (!self::isProcOpenAvailable()) {
            return new VjsProcessResult($toolKey, -1, '', '', false, 0.0, 'PHP proc_open() is disabled');
        }

        if ($binaryPath === '' || str_contains($binaryPath, "\0")) {
            return new VjsProcessResult($toolKey, -1, '', '', false, 0.0, 'Invalid or disallowed binary path');
        }

        $realBin = @realpath($binaryPath);
        if (
            $realBin === false
            || !isset(self::ALLOWED_TOOLS[$toolKey])
            || !preg_match(self::ALLOWED_TOOLS[$toolKey], basename($realBin))
            || !is_file($realBin)
            || (!$isWin && !is_executable($realBin))
        ) {
            return new VjsProcessResult($toolKey, -1, '', '', false, 0.0, 'Invalid or disallowed binary path');
        }

        $safeArgs = [];
        foreach ($args as $arg) {
            if (!is_string($arg)) {
                return new VjsProcessResult($toolKey, -1, '', '', false, 0.0, 'Non-string argument rejected');
            }
            if (str_contains($arg, "\0")) {
                return new VjsProcessResult($toolKey, -1, '', '', false, 0.0, 'NUL byte rejected in process argument');
            }
            $safeArgs[] = $arg;
        }

        $command = array_merge([$realBin], $safeArgs);
        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];

        // Scoped UTF-8 environment without mutating parent process globals
        $env = getenv();
        if (!is_array($env)) {
            $env = [];
        }
        $env['LANG'] = 'en_US.UTF-8';
        $env['LC_ALL'] = 'C.UTF-8';

        $options = $isWin ? ['bypass_shell' => true] : [];
        $process = @proc_open($command, $descriptors, $pipes, null, $env, $options);
        if (!is_resource($process)) {
            return new VjsProcessResult(
                $toolKey,
                -1,
                '',
                '',
                false,
                round((microtime(true) - $start) * 1000.0, 2),
                'proc_open() failed'
            );
        }

        fclose($pipes[0]); // Close stdin immediately to prevent interactive hangs
        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);

        $stdout = '';
        $stderr = '';
        $timedOut = false;
        $deadline = microtime(true) + $timeoutSeconds;
        $openPipes = [1 => $pipes[1], 2 => $pipes[2]];

        try {
            while ($openPipes !== []) {
                $remaining = $deadline - microtime(true);
                if ($remaining <= 0.0) {
                    $timedOut = true;
                    @proc_terminate($process, 9);
                    break;
                }

                $read = array_values($openPipes);
                $write = null;
                $except = null;
                $sec = max(0, (int) floor($remaining));
                $usec = max(0, min(999_999, (int) (($remaining - $sec) * 1_000_000)));

                $ready = @stream_select($read, $write, $except, $sec, $usec);
                if ($ready === false) {
                    break;
                }
                if ($ready === 0) {
                    continue;
                }

                foreach ($read as $stream) {
                    $chunk = fread($stream, 8192);
                    if ($chunk === '' || $chunk === false) {
                        if (feof($stream)) {
                            $idx = array_search($stream, $openPipes, true);
                            if ($idx !== false) {
                                fclose($stream);
                                unset($openPipes[$idx]);
                            }
                        }
                        continue;
                    }
                    if ($stream === $pipes[1] && strlen($stdout) < self::MAX_OUTPUT_BYTES) {
                        $stdout .= substr($chunk, 0, self::MAX_OUTPUT_BYTES - strlen($stdout));
                    } elseif ($stream === $pipes[2] && strlen($stderr) < self::MAX_OUTPUT_BYTES) {
                        $stderr .= substr($chunk, 0, self::MAX_OUTPUT_BYTES - strlen($stderr));
                    }
                }
            }
        } finally {
            foreach ($openPipes as $stream) {
                if (is_resource($stream)) {
                    fclose($stream);
                }
            }
            $exitCode = proc_close($process);
        }

        return new VjsProcessResult(
            $toolKey,
            $timedOut ? -1 : $exitCode,
            $stdout,
            $stderr,
            $timedOut,
            round((microtime(true) - $start) * 1000.0, 2),
            $timedOut ? sprintf('%s timed out after %ds', $toolKey, $timeoutSeconds) : null
        );
    }

    /**
     * Resolves and verifies a readable local media file path, rejecting remote URIs and NUL bytes.
     */
    public static function validateLocalInputFile(string $inputPath): ?string
    {
        if ($inputPath === '' || str_contains($inputPath, "\0")) {
            return null;
        }
        if (preg_match('#^[a-zA-Z][a-zA-Z0-9+.-]*://#', $inputPath)) {
            return null;
        }
        if (function_exists('url_is_remote') && url_is_remote($inputPath)) {
            return null;
        }
        $real = @realpath($inputPath);
        if ($real === false || !is_file($real) || !is_readable($real)) {
            return null;
        }
        return $real;
    }

    /**
     * Builds hardened argv list for FFprobe JSON extraction with file-only protocol whitelist.
     *
     * @return list<string>
     */
    public static function buildFfprobeArgs(string $inputPath): array
    {
        return [
            '-hide_banner',
            '-loglevel', 'error',
            '-protocol_whitelist', 'file',
            '-show_error',
            '-show_format',
            '-show_streams',
            '-show_programs',
            '-show_chapters',
            '-show_private_data',
            '-print_format', 'json',
            '-i', $inputPath,
        ];
    }

    /**
     * Builds hardened argv list for MediaInfo XML extraction with option terminator.
     *
     * @return list<string>
     */
    public static function buildMediaInfoArgs(string $inputPath): array
    {
        return [
            '--Full',
            '--Output=XML',
            '--Language=raw',
            '--',
            $inputPath,
        ];
    }

    /**
     * Builds hardened argv list for ExifTool JSON extraction with option terminator.
     *
     * @return list<string>
     */
    public static function buildExifToolArgs(string $inputPath): array
    {
        return [
            '-struct',
            '-n',
            '-json',
            '-charset', 'filename=utf8',
            '--',
            $inputPath,
        ];
    }

    /**
     * Builds hardened argv list for FFmpeg single-frame extraction.
     *
     * @return list<string>
     */
    public static function buildFfmpegArgs(
        string $inputPath,
        string $outputPath,
        float $second,
        string $format = 'jpg',
        ?int $scaleWidth = null,
        bool $noAutoRotate = true,
    ): array {
        $normalizedFormat = strtolower($format) === 'png' ? 'png' : 'jpg';
        $safeSec = is_finite($second) ? max(0.0, $second) : 0.0;
        $args = [
            '-hide_banner',
            '-loglevel', 'error',
            '-nostdin',
            '-protocol_whitelist', 'file',
        ];
        if ($noAutoRotate) {
            $args[] = '-noautorotate';
        }
        $args = array_merge($args, [
            '-ss', sprintf('%.3F', $safeSec),
            '-i', $inputPath,
            '-frames:v', '1',
            '-an', '-sn', '-dn',
        ]);

        // Filter chain: scale to even dimensions and normalize 10-bit HDR to 8-bit sRGB/YUVJ420P
        $filters = [];
        if ($scaleWidth !== null) {
            $w = max(32, min(1920, $scaleWidth));
            $filters[] = sprintf('scale=%d:trunc(ow/a/2)*2', $w);
        }
        $filters[] = $normalizedFormat === 'png' ? 'format=rgb24' : 'format=yuvj420p';
        $args[] = '-vf';
        $args[] = implode(',', $filters);

        if ($normalizedFormat === 'png') {
            $args = array_merge($args, ['-c:v', 'png', '-f', 'image2']);
        } else {
            $args = array_merge($args, ['-c:v', 'mjpeg', '-q:v', '3', '-f', 'image2']);
        }

        $args[] = '-y';
        $args[] = $outputPath;

        return $args;
    }

    /**
     * Hardened FFprobe JSON extraction with explicit file-only protocol whitelist.
     */
    public static function probeWithFfprobe(string $ffprobeBin, string $videoPath, int $timeoutSeconds = 30): VjsProcessResult
    {
        $realInput = self::validateLocalInputFile($videoPath);
        if ($realInput === null) {
            return new VjsProcessResult('ffprobe', -1, '', '', false, 0.0, 'Input file not readable');
        }
        return self::run('ffprobe', $ffprobeBin, self::buildFfprobeArgs($realInput), $timeoutSeconds);
    }

    /**
     * Hardened MediaInfo XML extraction (stderr strictly separated from stdout).
     */
    public static function probeWithMediaInfo(string $mediainfoBin, string $videoPath, int $timeoutSeconds = 30): VjsProcessResult
    {
        $realInput = self::validateLocalInputFile($videoPath);
        if ($realInput === null) {
            return new VjsProcessResult('mediainfo', -1, '', '', false, 0.0, 'Input file not readable');
        }
        return self::run('mediainfo', $mediainfoBin, self::buildMediaInfoArgs($realInput), $timeoutSeconds);
    }

    /**
     * Hardened ExifTool JSON extraction with `--` option terminator.
     */
    public static function probeWithExifTool(string $exiftoolBin, string $videoPath, int $timeoutSeconds = 30): VjsProcessResult
    {
        $realInput = self::validateLocalInputFile($videoPath);
        if ($realInput === null) {
            return new VjsProcessResult('exiftool', -1, '', '', false, 0.0, 'Input file not readable');
        }
        return self::run('exiftool', $exiftoolBin, self::buildExifToolArgs($realInput), $timeoutSeconds);
    }

    /**
     * Hardened FFmpeg single-frame extraction (poster or thumbnail).
     */
    public static function extractFrameWithFfmpeg(
        string $ffmpegBin,
        string $videoPath,
        string $outputPath,
        float $second,
        string $format = 'jpg',
        ?int $scaleWidth = null,
        bool $noAutoRotate = true,
        int $timeoutSeconds = 60,
    ): VjsProcessResult {
        $realInput = self::validateLocalInputFile($videoPath);
        if ($realInput === null) {
            return new VjsProcessResult('ffmpeg', -1, '', '', false, 0.0, 'Input file not readable');
        }

        $normalizedFormat = strtolower($format);
        if (!in_array($normalizedFormat, ['jpg', 'png'], true)) {
            return new VjsProcessResult('ffmpeg', -1, '', '', false, 0.0, 'Disallowed output image format');
        }

        if ($outputPath === '' || str_contains($outputPath, "\0")) {
            return new VjsProcessResult('ffmpeg', -1, '', '', false, 0.0, 'Invalid output file path');
        }

        // Refuse to write through a symlink at outputPath (mitigates SEC-EXEC-010)
        if (is_link($outputPath)) {
            return new VjsProcessResult('ffmpeg', -1, '', '', false, 0.0, 'Refusing to overwrite symlink');
        }

        $args = self::buildFfmpegArgs(
            $realInput,
            $outputPath,
            $second,
            $normalizedFormat,
            $scaleWidth,
            $noAutoRotate
        );

        return self::run('ffmpeg', $ffmpegBin, $args, $timeoutSeconds);
    }

    /**
     * Checks availability of all 4 external tools without mutating caller's persisted options.
     *
     * @param array<string, mixed> $conf Piwigo global $conf
     * @return array{binaries: array<string, ?string>, warnings: list<string>}
     */
    public static function discoverTools(array $conf): array
    {
        $warnings = [];
        $dirMap = [
            'mediainfo' => isset($conf['vjs_mediainfo_dir']) && is_string($conf['vjs_mediainfo_dir']) ? $conf['vjs_mediainfo_dir'] : null,
            'ffprobe'   => isset($conf['ffmpeg_dir']) && is_string($conf['ffmpeg_dir']) ? $conf['ffmpeg_dir'] : null,
            'exiftool'  => isset($conf['vjs_exiftool_dir']) && is_string($conf['vjs_exiftool_dir']) ? $conf['vjs_exiftool_dir'] : null,
            'ffmpeg'    => isset($conf['ffmpeg_dir']) && is_string($conf['ffmpeg_dir']) ? $conf['ffmpeg_dir'] : null,
        ];
        $versionFlag = [
            'mediainfo' => ['--Version'],
            'ffprobe'   => ['-version'],
            'exiftool'  => ['-ver'],
            'ffmpeg'    => ['-version'],
        ];

        $resolved = [];
        foreach ($dirMap as $tool => $dir) {
            $bin = self::resolveBinary($tool, $dir);
            if ($bin !== null && self::run($tool, $bin, $versionFlag[$tool], 10)->succeeded()) {
                $resolved[$tool] = $bin;
            } else {
                $resolved[$tool] = null;
            }
        }

        // Disable mediainfo cleanly if PHP SimpleXML extension is absent
        if ($resolved['mediainfo'] !== null && !class_exists('SimpleXMLElement')) {
            $resolved['mediainfo'] = null;
            $warnings[] = function_exists('l10n') ? l10n('SYNC_MEDIAINFO_ERROR') : 'SYNC_MEDIAINFO_ERROR';
        }

        return ['binaries' => $resolved, 'warnings' => $warnings];
    }
}
