<?php
declare(strict_types=1);

namespace PiwigoVideoJs\Tests\Unit\Phase2B;

use PHPUnit\Framework\TestCase;

final class UnifiedTemplateSecurityTest extends TestCase
{
    private string $repoRoot;

    protected function setUp(): void
    {
        $this->repoRoot = dirname(__DIR__, 3);
    }

    public function testLegacyTemplatesAreDeletedAndUnifiedPlayerAssetsAndGuardsExist(): void
    {
        self::assertFileDoesNotExist($this->repoRoot . '/template/vjs-7-player.tpl');
        self::assertFileDoesNotExist($this->repoRoot . '/template/html5-player.tpl');

        self::assertFileExists($this->repoRoot . '/template/vjs-player.tpl');
        self::assertFileExists($this->repoRoot . '/assets/vjs-player.js');
        self::assertFileExists($this->repoRoot . '/assets/vjs-player.css');

        foreach (['src/Player/index.php', 'assets/index.php'] as $guardRel) {
            $guardPath = $this->repoRoot . '/' . $guardRel;
            self::assertFileExists($guardPath, "Missing directory guard stub: {$guardRel}");
            $content = (string) file_get_contents($guardPath);
            self::assertStringContainsString('Location: ', $content);
        }
    }

    public function testUnifiedTemplateHasZeroInlineExecutableScriptsAndStrictSmartyEscaping(): void
    {
        $tplPath = $this->repoRoot . '/template/vjs-player.tpl';
        $tpl = (string) file_get_contents($tplPath);
        self::assertNotSame('', $tpl);

        // Zero {footer_script} inline JS blocks, zero inline event handlers, zero data-setup double init, zero </track>
        self::assertStringNotContainsString('{footer_script', $tpl);
        self::assertStringNotContainsString('{$OPTIONS}', $tpl);
        self::assertStringNotContainsString('data-setup=', $tpl);
        self::assertStringNotContainsString('</track>', $tpl);
        self::assertDoesNotMatchRegularExpression('/\bon[a-z]+\s*=/i', $tpl, 'Template must not contain inline JS event handlers');
        self::assertDoesNotMatchRegularExpression('/javascript\s*:/i', $tpl, 'Template must not contain javascript: URIs');

        // Every <script> tag MUST be strictly type="application/json" (zero inline executable <script> tags!)
        preg_match_all('/<script\b[^>]*>/i', $tpl, $scriptTags);
        self::assertCount(1, $scriptTags[0], 'vjs-player.tpl must contain exactly one <script> tag (the JSON config payload)');
        self::assertSame(
            '<script type="application/json" id="vjs-config-{$IMAGE_ID|intval}">',
            $scriptTags[0][0]
        );
        self::assertStringContainsString(
            '<script type="application/json" id="vjs-config-{$IMAGE_ID|intval}">{$PLAYER_CONFIG_JSON}</script>',
            $tpl
        );

        // Custom CSS strictly wrapped inside <style>
        self::assertStringContainsString('<style>{$VIDEOJS_CUSTOMCSS}</style>', $tpl);

        // Unique per-image DOM ID and mobile-friendly playsinline
        self::assertStringContainsString('id="vjs-player-{$IMAGE_ID|intval}"', $tpl);
        self::assertStringContainsString('playsinline', $tpl);

        // Loads Video.js core, optional language pack, and external CSP-safe assets/vjs-player.js via {combine_script}
        self::assertStringContainsString("video-js-7/video.min.js", $tpl);
        self::assertStringContainsString("video-js-7/lang/", $tpl);
        self::assertStringContainsString("assets/vjs-player.js", $tpl);
        self::assertStringContainsString("assets/vjs-player.css", $tpl);
        self::assertStringContainsString('{combine_script', $tpl);

        // Every Smarty variable output interpolation MUST be strictly escaped via |escape:'html' or |intval
        preg_match_all('/\{\$[A-Za-z0-9_.\[\]\'"]+(?:\|[^}]+)?\}/', $tpl, $matches);
        self::assertNotEmpty($matches[0]);
        foreach ($matches[0] as $tag) {
            if ($tag === '{$VIDEOJS_CUSTOMCSS}' || $tag === '{$PLAYER_CONFIG_JSON}') {
                continue;
            }
            self::assertMatchesRegularExpression(
                '/\|(?:escape:\'html\'|intval)\}$/',
                $tag,
                "Unescaped Smarty interpolation {$tag} found in template/vjs-player.tpl"
            );
        }
    }

    public function testExternalPlayerJsIsValidSyntaxAndSupportsVideoJsAndNativeHtml5(): void
    {
        $jsPath = $this->repoRoot . '/assets/vjs-player.js';
        $js = (string) file_get_contents($jsPath);
        self::assertNotSame('', $js);

        self::assertStringContainsString("'use strict'", $js);
        self::assertStringContainsString('script[type="application/json"][id^="vjs-config-"]', $js);
        self::assertStringContainsString('JSON.parse', $js);
        self::assertStringContainsString('window.videojs', $js);
        self::assertStringContainsString('fluid: true', $js);
        self::assertStringContainsString('playbackRates', $js);
        self::assertStringContainsString('videoEl.volume', $js);
        self::assertStringContainsString('rotate(', $js);
        self::assertStringContainsString('vjsInitialized', $js);

        // Verify syntax with node --check
        $descriptors = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
        $proc = proc_open(['node', '--check', $jsPath], $descriptors, $pipes, $this->repoRoot);
        self::assertIsResource($proc);
        fclose($pipes[0]);
        $stderr = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exitCode = proc_close($proc);
        self::assertSame(0, $exitCode, 'node --check assets/vjs-player.js failed: ' . $stderr);

        // Execute assets/vjs-player.js in Node with a lightweight DOM stub for both engines
        $harness = <<<'JS'
const fs = require('fs');
const vm = require('vm');
const code = fs.readFileSync(process.argv[1], 'utf8');

function makeEl(id) {
  return { id, dataset: {}, style: {}, volume: 1, muted: false };
}

const vjsVideo = makeEl('vjs-player-10');
const html5Video = makeEl('vjs-player-20');
const mutedVideo = makeEl('vjs-player-30');
const techEl = { style: {} };
const vjsCalls = [];

const configs = [
  { textContent: JSON.stringify({ domId: 'vjs-player-10', engine: 'videojs', controls: true, autoplay: false, loop: true, preload: 'metadata', volume: 0.4, language: 'zh-CN', aspectRatio: '405:720', rotationCw: 90, playbackRates: [0.5, 1, 2] }) },
  { textContent: JSON.stringify({ domId: 'vjs-player-20', engine: 'html5', volume: 0.6, rotationCw: 270 }) },
  { textContent: JSON.stringify({ domId: 'vjs-player-30', engine: 'html5', volume: 0, rotationCw: 45 }) },
  { textContent: '{invalid-json' },
  { textContent: JSON.stringify({ domId: 'vjs-player-10', engine: 'videojs', volume: 0.9 }) }, // duplicate -> ignored by idempotency guard
];

const byId = { 'vjs-player-10': vjsVideo, 'vjs-player-20': html5Video, 'vjs-player-30': mutedVideo };
const sandbox = {
  document: {
    readyState: 'complete',
    querySelectorAll: () => configs,
    getElementById: (id) => byId[id] || null,
    addEventListener: () => {},
  },
  window: {},
};
sandbox.window.videojs = (el, opts) => {
  const rec = { id: el.id, opts, volume: null, muted: false };
  vjsCalls.push(rec);
  return {
    ready: (cb) => cb(),
    volume: (v) => { rec.volume = v; },
    muted: (m) => { rec.muted = m; },
    el: () => ({ querySelector: () => techEl }),
  };
};

vm.runInNewContext(code, sandbox);

console.log(JSON.stringify({
  vjsCallCount: vjsCalls.length,
  vjsOpts: vjsCalls[0].opts,
  vjsVolume: vjsCalls[0].volume,
  vjsTransform: techEl.style.transform,
  vjsObjectFit: techEl.style.objectFit,
  html5Volume: html5Video.volume,
  html5Transform: html5Video.style.transform,
  mutedFlag: mutedVideo.muted,
  invalidRotationIgnored: mutedVideo.style.transform === undefined,
}));
JS;

        $procRun = proc_open(['node', '-e', $harness, $jsPath], $descriptors, $pipesRun, $this->repoRoot);
        self::assertIsResource($procRun);
        fclose($pipesRun[0]);
        $stdoutRun = (string) stream_get_contents($pipesRun[1]);
        $stderrRun = (string) stream_get_contents($pipesRun[2]);
        fclose($pipesRun[1]);
        fclose($pipesRun[2]);
        $exitRun = proc_close($procRun);

        self::assertSame(0, $exitRun, 'Node runtime harness failed: ' . $stderrRun);
        $res = json_decode($stdoutRun, true, 16, JSON_THROW_ON_ERROR);
        self::assertSame(1, $res['vjsCallCount'], 'Idempotency guard must prevent double initialization');
        self::assertTrue($res['vjsOpts']['fluid']);
        self::assertSame('zh-CN', $res['vjsOpts']['language']);
        self::assertSame('405:720', $res['vjsOpts']['aspectRatio']);
        self::assertSame([0.5, 1, 2], $res['vjsOpts']['playbackRates']);
        self::assertSame(0.4, $res['vjsVolume']);
        self::assertSame('rotate(90deg)', $res['vjsTransform']);
        self::assertSame('contain', $res['vjsObjectFit']);
        self::assertSame(0.6, $res['html5Volume']);
        self::assertSame('rotate(270deg)', $res['html5Transform']);
        self::assertTrue($res['mutedFlag']);
        self::assertTrue($res['invalidRotationIgnored']);
    }

    public function testExternalPlayerCssHasResponsiveAndFullscreenSafeRules(): void
    {
        $css = (string) file_get_contents($this->repoRoot . '/assets/vjs-player.css');
        self::assertNotSame('', $css);

        self::assertStringContainsString('.vjs-player-shell', $css);
        self::assertStringContainsString('.vjs-native-html5', $css);
        self::assertStringContainsString('aspect-ratio:', $css);
        self::assertStringContainsString('object-fit: contain', $css);
        self::assertMatchesRegularExpression('/\.video-js\.vjs-fullscreen[^{]*\{[^}]*max-width:\s*none\s*!important/s', $css);
        self::assertMatchesRegularExpression('/\.video-js\.vjs-fullscreen[^{]*\{[^}]*max-height:\s*none\s*!important/s', $css);
        self::assertMatchesRegularExpression('/\.video-js\.vjs-fullscreen[^{]*\{[^}]*padding-top:\s*0\s*!important/s', $css);
        self::assertMatchesRegularExpression('/\.video-js\.vjs-fullscreen[^{]*\{[^}]*width:\s*100%\s*!important/s', $css);
        self::assertMatchesRegularExpression('/\.video-js\.vjs-fullscreen[^{]*\{[^}]*height:\s*100%\s*!important/s', $css);
    }

    public function testMainIncIsThinDeadCodeFreeHookAdapter(): void
    {
        $mainPath = $this->repoRoot . '/main.inc.php';
        $code = (string) file_get_contents($mainPath);
        $lines = explode("\n", $code);

        self::assertLessThan(200, count($lines), 'main.inc.php must be a thin hook adapter (< 200 lines)');
        self::assertStringContainsString('PlayerViewModelBuilder', $code);
        self::assertStringContainsString('PublicMetadataInjector', $code);
        self::assertStringContainsString('PluginConfig', $code);
        self::assertStringContainsString('MediaTypeRegistry', $code);
        self::assertStringNotContainsString('array_multisort', $code);
        self::assertStringNotContainsString('get_gallery_home_url', $code);
        self::assertStringNotContainsString('vjs_get_poster_file', $code);
        self::assertStringNotContainsString('function strbool', $code);
        self::assertStringNotContainsString('?>', $code, 'main.inc.php should omit closing PHP tag to prevent trailing-whitespace bugs');
    }
}
