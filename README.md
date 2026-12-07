# piwigo-videojs

[![Version](https://img.shields.io/github/release/Piwigo/piwigo-videojs.svg)](https://piwigo.org/ext/index.php?eid=610)
[![Release Date](https://img.shields.io/github/release-date/Piwigo/piwigo-videojs.svg?color=screen)](https://piwigo.org/ext/index.php?eid=610)
[![Closed Issues](https://img.shields.io/github/issues-closed-raw/Piwigo/piwigo-videojs.svg?color=success)](https://github.com/Piwigo/piwigo-videojs/issues?q=is%3Aissue+is%3Aclosed)
[![Open Issues](https://img.shields.io/github/issues-raw/Piwigo/piwigo-videojs.svg?style=flat)](https://github.com/Piwigo/piwigo-videojs/issues)

A [Piwigo](https://piwigo.org/) [plugin](https://piwigo.org/ext/extension_view.php?eid=610) that adds modern, security-hardened HTML5 and [Video.js](https://videojs.com/) video playback, metadata extraction, and poster/thumbnail generation to Piwigo galleries:

- **Unified CSP-Safe Player**: Renders videos with either bundled **Video.js 7.21.5** or the **Native HTML5 `<video>`** engine through a single unified Smarty template (`template/vjs-player.tpl`) and external JavaScript initializer (`assets/vjs-player.js`) with zero inline executable `<script>` blocks.
- **Multi-Tool Metadata Extraction**: Extracts dimensions, duration, codecs, GPS coordinates, rotation, creation dates, and tags via `FFprobe`, `ExifTool`, and `MediaInfo` in deterministic priority order.
- **Atomic Poster & Storyboard Thumbnail Generation**: Generates representative posters (with optional GD film-frame overlay) and storyboard thumbnails using `FFmpeg` with atomic staging and inode-safe manual poster adoption.

## Requirements

- **PHP 8.1 or newer** (`8.1`, `8.2`, `8.3`, `8.4` tested in CI) with `gd`, `json`, `mbstring`, and `simplexml` extensions.
- **Zero runtime Composer dependencies**: The plugin ships a built-in PSR-4 autoloader (`include/autoload.php`) and runs directly inside Piwigo without `vendor/`.
- **Optional server CLI tools** (for metadata extraction, posters, and thumbnails):
  - [FFmpeg / FFprobe](https://ffmpeg.org/)
  - [ExifTool](https://exiftool.org/)
  - [MediaInfo](https://mediaarea.net/en/MediaInfo)

## Installation & Configuration

1. Install the plugin in your Piwigo `plugins/piwigo-videojs` directory and activate it from **Administration / Plugins / Manage**.
2. Follow the [installation guide](https://github.com/Piwigo/piwigo-videojs/wiki/How-to-install-the-plugin#installation) to enable video extensions via Piwigo's LocalFiles Editor plugin if needed, and review the [server requirements](https://github.com/Piwigo/piwigo-videojs/wiki/How-to-install-the-plugin#requirements) for installing `FFmpeg`, `ExifTool`, or `MediaInfo`.
3. If `FFmpeg` cannot be installed on your server, you can [upload video posters manually](https://github.com/Piwigo/piwigo-videojs/wiki/How-to-install-the-plugin#upload-video-posters-manually) into each album's `pwg_representative/` directory.

## Supported Formats

Formats supported by modern browsers ([browser support overview](https://caniuse.com/?search=video)) plus remote stream manifests:

- `mp4`, `m4v`
- `webm`, `webmv`
- `ogg`, `ogv`
- `strm` (validated remote HTTP/HTTPS stream pointer files)

## Usage

Upload videos using the same workflow as standard pictures. Then synchronize metadata, generate posters, and create storyboard thumbnails from **Administration / Plugins / VideoJS** (or directly from the **Edit Photo** page and the **Batch Manager**).

## Security Hardening

- **Zero Shell Execution**: All external CLI invocations (`ffmpeg`, `ffprobe`, `mediainfo`, `exiftool`) are routed exclusively through `PiwigoVideoJs\Security\ProcessRunner` using argv-only `proc_open()`, canonical binary allowlists, wall-clock timeouts, and `-protocol_whitelist file` to prevent OS command injection and FFmpeg protocol SSRF.
- **Strict Input, CSRF & Access Controls**: All admin POST actions enforce Piwigo `pwg_token` / `check_pwg_token()` CSRF verification, strict tab allowlisting, `PATTERN_ID` validation, `enable_synchronization` policy checks, and `original_url_protection` / `enabled_high` enforcement.
- **CSP-Safe Templates & Sanitization**: Zero inline executable `<script>` tags, zero `{footer_script}` blocks, zero inline `on*=` event handlers, strict Smarty output escaping, `CssSanitizer` filtering on custom CSS, and strict `.strm` URL/SSRF validation via `StrmUrlValidator`.
- **Safe Metadata Persistence**: Video metadata and plugin settings are encoded as UTF-8 JSON via `PiwigoVideoJs\Security\MetadataCodec`, with read-only legacy deserialization strictly locked to `['allowed_classes' => false]`.

## Architecture

Core plugin logic is organized under the `PiwigoVideoJs\` PSR-4 namespace in `src/` and loaded automatically by `include/autoload.php` (no Composer runtime required):

- `src/Config/` — Typed configuration (`PluginConfig`, `SyncOptions`) and supported media/MIME registry (`MediaTypeRegistry`).
- `src/Security/` — Hardened process execution (`ProcessRunner`, `ProcessResult`), safe JSON/legacy codec (`MetadataCodec`), CSS sanitizer (`CssSanitizer`), and `.strm` URL validator (`StrmUrlValidator`).
- `src/Metadata/` — Unified `VideoMetadata` DTO, `MetadataFormatter`, `CompositeMetadataExtractor`, and tool extractors (`FfprobeExtractor`, `ExiftoolExtractor`, `MediainfoExtractor`).
- `src/Sync/` — Explicit video sync state machine (`VideoSyncCoordinator`, `VideoSyncState`, `VideoSyncResult`), atomic `PosterExtractor`, `ThumbnailExtractor`, and `ArtifactCleaner`.
- `src/Player/` — Deterministic `PlayerViewModelBuilder` and HTML-escaped `PublicMetadataInjector` backing the unified `template/vjs-player.tpl` + `assets/vjs-player.{js,css}`.
- `src/Admin/` — Admin tab router and controllers (`AdminRouter`, `ConfigController`, `SyncController`, `BatchManagerController`, `PhotoEditController`).

Legacy `include/*.php` and `admin/*.php` files remain as thin backward-compatible Piwigo entrypoints and adapters.

## Development & Verification

Development dependencies (`phpunit/phpunit` and `phpstan/phpstan`) are dev-only and never shipped to production galleries.

```bash
# Install dev tools (PHPUnit 10 & PHPStan Level 8)
composer install

# Lint all PHP files with strict E_ALL
composer lint

# Run PHPStan Level 8 static analysis (configured via phpstan.neon)
composer phpstan

# Run the full PHPUnit Unit & 30-Case Audit Regression suite
composer test

# Validate external CSP-safe JavaScript assets
node --check assets/vjs-player.js && node --check assets/vjs-admin.js

# Run automated CI security, Smarty/CSP/CSRF, directory guard, bloat & duplication gates
python3 scripts/ci_security_and_quality_gates.py

# Run the 31-locale internationalization audit gate
python3 scripts/ci_audit_i18n.py

# Run all local CI checks in sequence
composer ci
```

## Support

- Visit the [Piwigo forums](https://piwigo.org/forum/) for community support.
- Report bugs or request features by opening an [issue on GitHub](https://github.com/Piwigo/piwigo-videojs/issues).

## Thanks

- [Video.js](https://videojs.com/)
- [getID3](https://www.getid3.org/)
- [FFmpeg](https://ffmpeg.org/)
- [MediaInfo](https://mediaarea.net/en/MediaInfo)
- [ExifTool](https://exiftool.org/)
- [piwigo-jplayer](https://github.com/d-matt/piwigo-jplayer)
- The Piwigo Team for great gallery software
- The Piwigo translation team

## License

The `piwigo-videojs` plugin for Piwigo is free software: you can redistribute it and/or modify it under the terms of the GNU General Public License as published by the Free Software Foundation, either version 3 of the License, or (at your option) any later version.

This program is distributed in the hope that it will be useful, but WITHOUT ANY WARRANTY; without even the implied warranty of MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE. See the GNU General Public License for more details.

See <https://www.gnu.org/licenses/gpl-3.0.html>.
