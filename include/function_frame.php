<?php
/***********************************************
* File      :   function_frame.php
* Project   :   piwigo-videojs
* Descr     :   Thin backward-compatible adapter delegating film-frame overlay to PosterExtractor
* Base on   :   Embedded Videos plugin
*
* Created   :   21.06.2013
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

use PiwigoVideoJs\Sync\PosterExtractor;

if (!defined('VJS_FRAME_MAX_DIMENSION')) {
    define('VJS_FRAME_MAX_DIMENSION', PosterExtractor::MAX_FRAME_DIMENSION);
}
if (!defined('VJS_FRAME_MAX_PIXELS')) {
    define('VJS_FRAME_MAX_PIXELS', PosterExtractor::MAX_FRAME_PIXELS);
}

if (!function_exists('vjs_imagefilledroundrectangle')) {
    /**
     * Draws a filled rectangle with rounded corners on a GD image.
     *
     * @param \GdImage|mixed $img
     * @param float|int      $x1
     * @param float|int      $y1
     * @param float|int      $x2
     * @param float|int      $y2
     * @param float|int      $radius
     */
    function vjs_imagefilledroundrectangle($img, $x1, $y1, $x2, $y2, int $color, $radius): void
    {
        if (!$img instanceof \GdImage) {
            return;
        }
        PosterExtractor::drawFilledRoundRectangle($img, $x1, $y1, $x2, $y2, $color, $radius);
    }
}

if (!function_exists('vjs_add_movie_frame')) {
    /**
     * Adds a film-strip movie frame around an image via PosterExtractor::applyFilmFrameOverlay().
     */
    function vjs_add_movie_frame(string $src, ?string $dest = null): bool
    {
        return PosterExtractor::applyFilmFrameOverlay($src, $dest);
    }
}

/**
 * Backward-compatible aliases guarded against collisions with Piwigo's Embedded Videos plugin (BUG-MEDIA-028).
 */
if (!function_exists('add_movie_frame')) {
    function add_movie_frame($src, $dest = null): bool
    {
        return PosterExtractor::applyFilmFrameOverlay((string) $src, $dest !== null ? (string) $dest : null);
    }
}

if (!function_exists('imagefilledroundrectangle')) {
    function imagefilledroundrectangle(&$img, $x1, $y1, $x2, $y2, $color, $radius): void
    {
        vjs_imagefilledroundrectangle($img, $x1, $y1, $x2, $y2, (int) $color, $radius);
    }
}
