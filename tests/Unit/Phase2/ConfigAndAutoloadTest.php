<?php
declare(strict_types=1);

namespace PiwigoVideoJs\Tests\Unit\Phase2;

use PHPUnit\Framework\TestCase;
use PiwigoTestStubs;
use PiwigoVideoJs\Config\MediaTypeRegistry;
use PiwigoVideoJs\Config\PluginConfig;
use PiwigoVideoJs\Config\SyncOptions;
use PiwigoVideoJs\Security\CssSanitizer;
use PiwigoVideoJs\Security\MetadataCodec;
use PiwigoVideoJs\Security\ProcessResult;
use PiwigoVideoJs\Security\ProcessRunner;
use PiwigoVideoJs\Security\StrmUrlValidator;

final class ConfigAndAutoloadTest extends TestCase
{
    private string $repoRoot;
    private string $tmpDir;

    protected function setUp(): void
    {
        PiwigoTestStubs::reset();
        $this->repoRoot = dirname(__DIR__, 3);
        $this->tmpDir = sys_get_temp_dir() . '/vjs_p2_cfg_' . bin2hex(random_bytes(6));
        mkdir($this->tmpDir, 0775, true);
    }

    protected function tearDown(): void
    {
        $this->removeDir($this->tmpDir);
    }

    private function removeDir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        $items = scandir($dir);
        if (!is_array($items)) {
            return;
        }
        foreach ($items as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $path = $dir . DIRECTORY_SEPARATOR . $item;
            if (is_link($path) || is_file($path)) {
                @unlink($path);
            } elseif (is_dir($path)) {
                $this->removeDir($path);
            }
        }
        @rmdir($dir);
    }

    /**
     * Runs an isolated PHP CLI snippet without loading Composer's vendor/autoload.php.
     *
     * @return array{exitCode: int, stdout: string, stderr: string}
     */
    private function runIsolatedPhp(string $code): array
    {
        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];
        $proc = proc_open([PHP_BINARY, '-d', 'display_errors=1', '-d', 'error_reporting=-1', '-r', $code], $descriptors, $pipes, $this->repoRoot);
        self::assertIsResource($proc);
        fclose($pipes[0]);
        $stdout = (string) stream_get_contents($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exitCode = proc_close($proc);

        return ['exitCode' => $exitCode, 'stdout' => $stdout, 'stderr' => $stderr];
    }

    public function testAutoloaderGuardsDirectAccessAndIsIdempotentWithoutComposer(): void
    {
        // 1. Direct inclusion without PHPWG_ROOT_PATH must abort with "Hacking attempt!"
        $direct = $this->runIsolatedPhp('require ' . var_export($this->repoRoot . '/include/autoload.php', true) . ';');
        self::assertStringContainsString('Hacking attempt!', $direct['stdout']);

        // 2. Repeated inclusion registers exactly one autoloader and loads all Config & Security classes without vendor/autoload.php
        $script = sprintf(
            'define("PHPWG_ROOT_PATH", %s);'
            . ' $before = count(spl_autoload_functions() ?: []);'
            . ' include %s;'
            . ' include %s;'
            . ' $after = count(spl_autoload_functions() ?: []);'
            . ' $classes = ['
            . '   PiwigoVideoJs\Config\PluginConfig::class,'
            . '   PiwigoVideoJs\Config\MediaTypeRegistry::class,'
            . '   PiwigoVideoJs\Config\SyncOptions::class,'
            . '   PiwigoVideoJs\Security\ProcessResult::class,'
            . '   PiwigoVideoJs\Security\ProcessRunner::class,'
            . '   PiwigoVideoJs\Security\MetadataCodec::class,'
            . '   PiwigoVideoJs\Security\StrmUrlValidator::class,'
            . '   PiwigoVideoJs\Security\CssSanitizer::class,'
            . ' ];'
            . ' $loaded = array_map(static fn(string $c): bool => class_exists($c), $classes);'
            . ' echo json_encode(["added" => $after - $before, "allLoaded" => !in_array(false, $loaded, true)]);',
            var_export($this->repoRoot . '/', true),
            var_export($this->repoRoot . '/include/autoload.php', true),
            var_export($this->repoRoot . '/include/autoload.php', true)
        );
        $res = $this->runIsolatedPhp($script);

        self::assertSame(0, $res['exitCode'], 'Standalone autoloader failed: ' . $res['stderr']);
        self::assertSame('', $res['stderr']);
        $decoded = json_decode($res['stdout'], true, 16, JSON_THROW_ON_ERROR);
        self::assertSame(1, $decoded['added'], 'Autoloader registration must be idempotent');
        self::assertTrue($decoded['allLoaded'], 'All Config and Security classes must autoload without Composer');
    }

    public function testClassAliasShimsWorkInBothLoadOrdersWithoutComposer(): void
    {
        $shimFiles = [
            'include/VjsProcessRunner.php',
            'include/VjsSyncOptions.php',
            'include/VjsMetadataCodec.php',
            'include/VjsStrmValidator.php',
            'include/VjsCssSanitizer.php',
        ];
        $pairs = [
            ['VjsProcessResult', ProcessResult::class],
            ['VjsProcessRunner', ProcessRunner::class],
            ['VjsSyncOptions', SyncOptions::class],
            ['VjsMetadataCodec', MetadataCodec::class],
            ['VjsStrmValidator', StrmUrlValidator::class],
            ['VjsCssSanitizer', CssSanitizer::class],
        ];

        // Order A: Load shims first (including duplicate include to ensure zero warnings)
        $orderA = 'define("PHPWG_ROOT_PATH", ' . var_export($this->repoRoot . '/', true) . ');';
        foreach ($shimFiles as $shim) {
            $path = var_export($this->repoRoot . '/' . $shim, true);
            $orderA .= " require_once {$path}; include {$path};";
        }
        $orderA .= ' $pairs = ' . var_export($pairs, true) . ';'
            . ' $ok = true;'
            . ' foreach ($pairs as [$alias, $fqcn]) {'
            . '   if (!class_exists($alias, false) || !class_exists($fqcn, false) || (new ReflectionClass($alias))->getName() !== $fqcn) { $ok = false; }'
            . ' }'
            . ' $pr = VjsProcessRunner::probeWithFfprobe("/nonexistent/ffprobe", "/nonexistent/video.mp4");'
            . ' $ok = $ok && ($pr instanceof VjsProcessResult) && ($pr instanceof PiwigoVideoJs\Security\ProcessResult);'
            . ' echo $ok ? "OK" : "FAIL";';

        $resA = $this->runIsolatedPhp($orderA);
        self::assertSame(0, $resA['exitCode'], 'Order A failed: ' . $resA['stderr']);
        self::assertSame('', $resA['stderr']);
        self::assertSame('OK', $resA['stdout']);

        // Order B: Autoload namespaced classes FIRST, then require shims
        $orderB = 'define("PHPWG_ROOT_PATH", ' . var_export($this->repoRoot . '/', true) . ');'
            . ' require_once ' . var_export($this->repoRoot . '/include/autoload.php', true) . ';'
            . ' $pairs = ' . var_export($pairs, true) . ';'
            . ' foreach ($pairs as [$alias, $fqcn]) { class_exists($fqcn); }';
        foreach ($shimFiles as $shim) {
            $path = var_export($this->repoRoot . '/' . $shim, true);
            $orderB .= " require_once {$path};";
        }
        $orderB .= ' $ok = true;'
            . ' foreach ($pairs as [$alias, $fqcn]) {'
            . '   if (!class_exists($alias, false) || (new ReflectionClass($alias))->getName() !== $fqcn) { $ok = false; }'
            . ' }'
            . ' $opts = new VjsSyncOptions();'
            . ' $ok = $ok && ($opts instanceof PiwigoVideoJs\Config\SyncOptions);'
            . ' echo $ok ? "OK" : "FAIL";';

        $resB = $this->runIsolatedPhp($orderB);
        self::assertSame(0, $resB['exitCode'], 'Order B failed: ' . $resB['stderr']);
        self::assertSame('', $resB['stderr']);
        self::assertSame('OK', $resB['stdout']);
    }

    public function testSrcDirectoriesHaveIndexPhpGuards(): void
    {
        foreach (['src', 'src/Config', 'src/Security', 'src/Metadata', 'src/Sync'] as $dir) {
            $guard = $this->repoRoot . '/' . $dir . '/index.php';
            self::assertFileExists($guard, "Missing directory guard stub: {$dir}/index.php");
            $contents = (string) file_get_contents($guard);
            self::assertStringContainsString("Location: ", $contents);
        }
    }

    public function testPluginConfigDefaultsAndCatalogsAreCanonical(): void
    {
        $defaults = PluginConfig::defaults();
        self::assertSame([
            'skin'       => 'vjs-default-skin',
            'max_height' => '720',
            'preload'    => 'auto',
            'controls'   => true,
            'autoplay'   => false,
            'loop'       => false,
            'volume'     => '1',
            'language'   => 'en',
            'upscale'    => false,
            'plugins'    => [
                'zoomrotate' => false,
                'thumbnails' => false,
                'watermark'  => false,
                'resolution' => false,
            ],
            'player'     => 'html5-player.tpl',
            'metadata'   => true,
        ], $defaults);

        self::assertSame([
            'html5-player.tpl' => 'Native Browser',
            'vjs-7-player.tpl' => 'Video.js v7',
        ], PluginConfig::availablePlayers());

        self::assertSame([
            'vjs-default-skin' => 'default',
        ], PluginConfig::availableSkins());

        $preloads = PluginConfig::availablePreloads();
        self::assertArrayHasKey('auto', $preloads);
        self::assertArrayHasKey('none', $preloads);
        self::assertArrayHasKey('metadata', $preloads);

        $volumes = PluginConfig::availableVolumes();
        self::assertArrayHasKey('0', $volumes);
        self::assertArrayHasKey('0.5', $volumes);
        self::assertArrayHasKey('1', $volumes);
        self::assertCount(11, $volumes);

        $heights = PluginConfig::availableHeights();
        self::assertArrayHasKey('480', $heights);
        self::assertArrayHasKey('720', $heights);
        self::assertArrayHasKey('1080', $heights);
        self::assertArrayHasKey('2160', $heights);
        self::assertArrayHasKey('4320', $heights);
    }

    public function testPluginConfigAvailableLanguagesScansValidIsoFilesOnly(): void
    {
        // Real repo language directory
        $realLangs = PluginConfig::availableLanguages($this->repoRoot . '/video-js-7/lang');
        self::assertArrayHasKey('en', $realLangs);
        self::assertArrayHasKey('fr', $realLangs);
        self::assertArrayHasKey('zh-CN', $realLangs);
        self::assertArrayHasKey('zh-Hans', $realLangs);
        self::assertArrayNotHasKey('index', $realLangs);
        self::assertArrayNotHasKey('index.php', $realLangs);
        self::assertSame('zh-CN', $realLangs['zh-CN']);

        // Missing directory still safely returns ['en' => 'en']
        self::assertSame(['en' => 'en'], PluginConfig::availableLanguages($this->tmpDir . '/does_not_exist'));

        // Custom temp directory filters invalid filenames
        $langDir = $this->tmpDir . '/lang';
        mkdir($langDir, 0775, true);
        file_put_contents($langDir . '/de.js', '');
        file_put_contents($langDir . '/pt-BR.js', '');
        file_put_contents($langDir . '/5.js', '');
        file_put_contents($langDir . '/index.php', '');
        file_put_contents($langDir . '/invalid_name.js', '');

        self::assertSame(
            ['de' => 'de', 'en' => 'en', 'pt-BR' => 'pt-BR'],
            PluginConfig::availableLanguages($langDir)
        );
    }

    public function testPluginConfigMigrateLegacyConfigNormalizesAndStripsDeadKeys(): void
    {
        // Legacy players v4/v5/v6 map to vjs-7-player.tpl
        foreach (['vjs-4-player.tpl', 'vjs-5-player.tpl', 'vjs-6-player.tpl'] as $legacyPlayer) {
            $migrated = PluginConfig::migrateLegacyConfig(['player' => $legacyPlayer]);
            self::assertSame('vjs-7-player.tpl', $migrated['player'], "Legacy player {$legacyPlayer} must migrate to vjs-7-player.tpl");
        }

        // Unknown / malicious player falls back to html5-player.tpl
        $badPlayer = PluginConfig::migrateLegacyConfig(['player' => '../../etc/passwd']);
        self::assertSame('html5-player.tpl', $badPlayer['player']);

        // Legacy redtube skin and unknown skins map to vjs-default-skin
        self::assertSame('vjs-default-skin', PluginConfig::migrateLegacyConfig(['skin' => 'vjs-redtube-skin'])['skin']);
        self::assertSame('vjs-default-skin', PluginConfig::migrateLegacyConfig(['skin' => 'custom-evil-skin'])['skin']);

        // Dead keys and invalid values are stripped/normalized cleanly
        $dirty = [
            'player'       => 'vjs-5-player.tpl',
            'skin'         => 'vjs-redtube-skin',
            'max_height'   => 1080,
            'preload'      => 'METADATA',
            'controls'     => 'false',
            'autoplay'     => '1',
            'loop'         => true,
            'volume'       => '0.8',
            'language'     => '5', // legacy numeric readdir index
            'upscale'      => 'yes',
            'metadata'     => '0',
            'plugins'      => [
                'zoomrotate' => true,
                'thumbnails' => '1',
                'watermark'  => false,
                'resolution' => 'true',
                'flash'      => true, // dead plugin key
            ],
            'dead_key'     => 'should_be_removed',
            'width'        => '640',
            'ffmpeg'       => '/bin/sh',
        ];

        $clean = PluginConfig::migrateLegacyConfig($dirty);
        self::assertSame(array_keys(PluginConfig::defaults()), array_keys($clean));
        self::assertArrayNotHasKey('dead_key', $clean);
        self::assertArrayNotHasKey('width', $clean);
        self::assertArrayNotHasKey('ffmpeg', $clean);
        self::assertSame('vjs-7-player.tpl', $clean['player']);
        self::assertSame('vjs-default-skin', $clean['skin']);
        self::assertSame('1080', $clean['max_height']);
        self::assertSame('metadata', $clean['preload']);
        self::assertFalse($clean['controls']);
        self::assertTrue($clean['autoplay']);
        self::assertTrue($clean['loop']);
        self::assertSame('0.8', $clean['volume']);
        self::assertSame('en', $clean['language']);
        self::assertTrue($clean['upscale']);
        self::assertFalse($clean['metadata']);
        self::assertSame([
            'zoomrotate' => true,
            'thumbnails' => true,
            'watermark'  => false,
            'resolution' => true,
        ], $clean['plugins']);

        // Out-of-range volume and invalid max_height fall back to defaults
        $badNumbers = PluginConfig::migrateLegacyConfig([
            'volume'     => '9.9',
            'max_height' => '99999',
            'preload'    => 'bogus',
        ]);
        self::assertSame('1', $badNumbers['volume']);
        self::assertSame('720', $badNumbers['max_height']);
        self::assertSame('auto', $badNumbers['preload']);

        // Edge volumes 0.0 and 1.0 normalize to '0' and '1'
        self::assertSame('0', PluginConfig::migrateLegacyConfig(['volume' => '0.0'])['volume']);
        self::assertSame('1', PluginConfig::migrateLegacyConfig(['volume' => '1.0'])['volume']);
    }

    public function testPluginConfigFromRawHydratesJsonLegacySerializedAndRejectsObjects(): void
    {
        // Default instance matches defaults()
        $defaultObj = new PluginConfig();
        self::assertSame(PluginConfig::defaults(), $defaultObj->toArray());
        self::assertSame(1.0, $defaultObj->volumeFloat());
        self::assertSame(720, $defaultObj->maxHeightInt());
        self::assertFalse($defaultObj->hasPlugin('zoomrotate'));
        self::assertFalse($defaultObj->hasPlugin('nonexistent'));

        // From JSON string
        $json = MetadataCodec::encode([
            'player'   => 'vjs-6-player.tpl',
            'language' => 'zh-CN',
            'volume'   => '0.5',
            'plugins'  => ['watermark' => true],
        ]);
        $fromJson = PluginConfig::fromRaw($json);
        self::assertSame('vjs-7-player.tpl', $fromJson->player);
        self::assertSame('zh-CN', $fromJson->language);
        self::assertSame('0.5', $fromJson->volume);
        self::assertSame(0.5, $fromJson->volumeFloat());
        self::assertTrue($fromJson->hasPlugin('watermark'));
        self::assertFalse($fromJson->hasPlugin('thumbnails'));
        self::assertSame(PluginConfig::migrateLegacyConfig(MetadataCodec::decode($json)), $fromJson->toArray());

        // From legacy PHP-serialized string
        $legacy = serialize(['player' => 'vjs-4-player.tpl', 'skin' => 'vjs-redtube-skin', 'controls' => false]);
        $fromLegacy = PluginConfig::fromRaw($legacy);
        self::assertSame('vjs-7-player.tpl', $fromLegacy->player);
        self::assertSame('vjs-default-skin', $fromLegacy->skin);
        self::assertFalse($fromLegacy->controls);

        // From malicious serialized PHP object -> safe defaults
        $fromObject = PluginConfig::fromRaw('O:8:"stdClass":1:{s:6:"player";s:4:"evil";}');
        self::assertSame(PluginConfig::defaults(), $fromObject->toArray());

        // From null
        self::assertSame(PluginConfig::defaults(), PluginConfig::fromRaw(null)->toArray());
    }

    public function testMediaTypeRegistryProvidesCanonicalExtensionsMimesSqlAndIcons(): void
    {
        $expectedExts = ['ogg', 'ogv', 'mp4', 'm4v', 'webm', 'webmv', 'strm'];
        self::assertSame($expectedExts, MediaTypeRegistry::supportedExtensions());

        // Case-insensitive extension validation
        foreach (['ogg', 'OGG', 'ogv', 'mp4', 'MP4', 'm4v', 'M4V', 'webm', 'WebM', 'webmv', 'strm', 'STRM'] as $ok) {
            self::assertTrue(MediaTypeRegistry::isSupportedExtension($ok), "{$ok} must be supported");
        }
        foreach (['', '   ', 'jpg', 'jpeg', 'png', 'php', 'avi', '.mp4', '../mp4'] as $bad) {
            self::assertFalse(MediaTypeRegistry::isSupportedExtension($bad), "{$bad} must NOT be supported");
        }

        // MIME types
        self::assertSame('video/ogg', MediaTypeRegistry::mimeTypeForExtension('ogg'));
        self::assertSame('video/ogg', MediaTypeRegistry::mimeTypeForExtension('OGV'));
        self::assertSame('video/mp4', MediaTypeRegistry::mimeTypeForExtension('mp4'));
        self::assertSame('video/mp4', MediaTypeRegistry::mimeTypeForExtension('M4V'));
        self::assertSame('video/webm', MediaTypeRegistry::mimeTypeForExtension('webm'));
        self::assertSame('video/webm', MediaTypeRegistry::mimeTypeForExtension('WEBMV'));
        self::assertSame('application/x-mpegURL', MediaTypeRegistry::mimeTypeForExtension('strm'));
        self::assertSame('application/x-mpegURL', MediaTypeRegistry::mimeTypeForExtension('STRM'));
        self::assertNull(MediaTypeRegistry::mimeTypeForExtension('jpg'));
        self::assertNull(MediaTypeRegistry::mimeTypeForExtension(''));

        // Canonical SQL_VIDEOS clause
        $expectedSql = "(LOWER(`file`) LIKE '%.ogg' OR LOWER(`file`) LIKE '%.ogv' OR "
            . "LOWER(`file`) LIKE '%.mp4' OR LOWER(`file`) LIKE '%.m4v' OR "
            . "LOWER(`file`) LIKE '%.webm' OR LOWER(`file`) LIKE '%.webmv' OR "
            . "LOWER(`file`) LIKE '%.strm')";
        self::assertSame($expectedSql, MediaTypeRegistry::sqlVideosClause());
        // Invalid column name falls back safely to `file`
        self::assertSame($expectedSql, MediaTypeRegistry::sqlVideosClause('file; DROP TABLE users'));

        // Extra source extensions & subtitle extensions
        self::assertSame(['ogg', 'ogv', 'mp4', 'm4v', 'webm', 'webmv'], MediaTypeRegistry::extraSourceExtensions());
        self::assertSame(['vtt', 'srt'], MediaTypeRegistry::subtitleExtensions());

        // Mimetype icon filenames match actual assets in mimetypes/
        foreach ($expectedExts as $ext) {
            $icon = MediaTypeRegistry::mimetypeIconFilename(strtoupper($ext));
            self::assertSame($ext . '.png', $icon);
            self::assertFileExists($this->repoRoot . '/mimetypes/' . $icon);
        }
        self::assertNull(MediaTypeRegistry::mimetypeIconFilename('jpg'));
        self::assertNull(MediaTypeRegistry::mimetypeIconFilename(''));
    }

    public function testNamespacedSecurityPrimitivesAndSyncOptionsMatchAliases(): void
    {
        self::assertSame(SyncOptions::class, (new \ReflectionClass(\VjsSyncOptions::class))->getName());
        self::assertSame(ProcessResult::class, (new \ReflectionClass(\VjsProcessResult::class))->getName());
        self::assertSame(ProcessRunner::class, (new \ReflectionClass(\VjsProcessRunner::class))->getName());
        self::assertSame(MetadataCodec::class, (new \ReflectionClass(\VjsMetadataCodec::class))->getName());
        self::assertSame(StrmUrlValidator::class, (new \ReflectionClass(\VjsStrmValidator::class))->getName());
        self::assertSame(CssSanitizer::class, (new \ReflectionClass(\VjsCssSanitizer::class))->getName());

        // Smoke-check namespaced calls directly
        self::assertSame('.vjs{color:red}', CssSanitizer::sanitize('<script>x()</script>.vjs{color:red}'));
        self::assertSame('https://cdn.example.org/stream.m3u8', StrmUrlValidator::validateUrl('https://cdn.example.org/stream.m3u8'));
        self::assertSame(['a' => 1], MetadataCodec::decode(MetadataCodec::encode(['a' => 1])));
        self::assertTrue(SyncOptions::defaults()['simulate']);
    }
}
