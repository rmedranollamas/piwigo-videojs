<?php
/***********************************************
* File      :   function_frame.php
* Project   :   piwigo-videojs
* Descr     :   Generate the thumbnail with frame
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

if (!defined('VJS_FRAME_MAX_DIMENSION')) {
    define('VJS_FRAME_MAX_DIMENSION', 8192);
}
if (!defined('VJS_FRAME_MAX_PIXELS')) {
    define('VJS_FRAME_MAX_PIXELS', 33554432); // 32 MiPx (covers up to 8K UHD, rejects decompression bombs)
}

if (!function_exists('vjs_imagefilledroundrectangle')) {
    /**
     * Draws a filled rectangle with rounded corners on a GD image.
     * http://www.php.net/manual/fr/function.imagefilledrectangle.php#42815
     *
     * @param \GdImage|resource $img
     */
    function vjs_imagefilledroundrectangle($img, $x1, $y1, $x2, $y2, int $color, $radius): void
    {
        $ix1 = (int) round((float) $x1);
        $iy1 = (int) round((float) $y1);
        $ix2 = (int) round((float) $x2);
        $iy2 = (int) round((float) $y2);
        if ($ix2 < $ix1 || $iy2 < $iy1) {
            return;
        }

        $r = max(0, (int) floor((float) $radius));
        $maxR = (int) floor(min($ix2 - $ix1, $iy2 - $iy1) / 2);
        $r = min($r, $maxR);

        imagefilledrectangle($img, $ix1 + $r, $iy1, $ix2 - $r, $iy2, $color);

        if ($r > 0) {
            imagefilledrectangle($img, $ix1, $iy1 + $r, $ix2, $iy2 - $r, $color);
            $d = $r * 2;
            imagefilledellipse($img, $ix1 + $r, $iy1 + $r, $d, $d, $color);
            imagefilledellipse($img, $ix2 - $r, $iy1 + $r, $d, $d, $color);
            imagefilledellipse($img, $ix1 + $r, $iy2 - $r, $d, $d, $color);
            imagefilledellipse($img, $ix2 - $r, $iy2 - $r, $d, $d, $color);
        }
    }
}

if (!function_exists('vjs_add_movie_frame')) {
    /**
     * Adds a film-strip movie frame around an image using GD.
     * Guards against missing GD codecs, corrupt images, extreme dimensions (memory bombs),
     * symlinks, preserves PNG alpha transparency, releases all GD resources, and returns strict bool.
     */
    function vjs_add_movie_frame(string $src, ?string $dest = null): bool
    {
        if ($src === '') {
            return false;
        }
        if ($dest === null || $dest === '') {
            $dest = $src;
        }

        // Refuse missing/unreadable sources and symlinks (SEC-EXEC-010)
        if (is_link($src) || is_link($dest) || !is_file($src) || !is_readable($src)) {
            return false;
        }

        // Verify required core GD functions are present
        if (
            !function_exists('imagecreatetruecolor')
            || !function_exists('imagecopy')
            || !function_exists('imagefilledrectangle')
            || !function_exists('getimagesize')
        ) {
            return false;
        }

        $extFn = static fn(string $p): string => strtolower(
            function_exists('get_extension') ? (string) get_extension($p) : pathinfo($p, PATHINFO_EXTENSION)
        );
        $srcExt = $extFn($src);
        $destExt = $extFn($dest);

        $loaderMap = [
            'jpg'  => 'imagecreatefromjpeg',
            'jpeg' => 'imagecreatefromjpeg',
            'png'  => 'imagecreatefrompng',
            'gif'  => 'imagecreatefromgif',
        ];
        $saverMap = [
            'jpg'  => 'imagejpeg',
            'jpeg' => 'imagejpeg',
            'png'  => 'imagepng',
            'gif'  => 'imagegif',
        ];

        if (!isset($loaderMap[$srcExt], $saverMap[$destExt])) {
            return false;
        }
        $loader = $loaderMap[$srcExt];
        $saver = $saverMap[$destExt];
        if (!function_exists($loader) || !function_exists($saver)) {
            return false;
        }

        // Pre-decode dimension & memory-bomb check before allocating pixel buffers
        $imgInfo = @getimagesize($src);
        if (!is_array($imgInfo) || !isset($imgInfo[0], $imgInfo[1])) {
            return false;
        }
        $probeW = (int) $imgInfo[0];
        $probeH = (int) $imgInfo[1];
        if (
            $probeW <= 0
            || $probeH <= 0
            || $probeW > VJS_FRAME_MAX_DIMENSION
            || $probeH > VJS_FRAME_MAX_DIMENSION
            || ($probeW * $probeH) > VJS_FRAME_MAX_PIXELS
        ) {
            return false;
        }

        $srcImage = null;
        $imgBand = null;

        try {
            $srcImage = @$loader($src);
            if ($srcImage === false) {
                return false;
            }

            $srcWidth = imagesx($srcImage);
            $srcHeight = imagesy($srcImage);
            if (
                $srcWidth <= 0
                || $srcHeight <= 0
                || $srcWidth > VJS_FRAME_MAX_DIMENSION
                || $srcHeight > VJS_FRAME_MAX_DIMENSION
                || ($srcWidth * $srcHeight) > VJS_FRAME_MAX_PIXELS
            ) {
                return false;
            }

            // Geometry scaled safely by min dimension to prevent ultra-wide overlap & tiny negative coords (BUG-MEDIA-045)
            $const = max(1, (int) round(min($srcWidth, $srcHeight) * 0.04));
            $bandRadius = (int) floor($const / 8);
            $bandWidth = $srcWidth + 6 * $const;
            $bandHeight = $srcHeight + 3 * $const;

            if (
                $bandWidth <= 0
                || $bandHeight <= 0
                || $bandWidth > (VJS_FRAME_MAX_DIMENSION + 1024)
                || $bandHeight > (VJS_FRAME_MAX_DIMENSION + 1024)
                || ($bandWidth * $bandHeight) > VJS_FRAME_MAX_PIXELS
            ) {
                return false;
            }

            $imgBand = @imagecreatetruecolor($bandWidth, $bandHeight);
            if ($imgBand === false) {
                return false;
            }

            $isPngDest = ($destExt === 'png');
            if ($isPngDest) {
                imagealphablending($imgBand, false);
                imagesavealpha($imgBand, true);
                $black = imagecolorallocatealpha($imgBand, 0, 0, 0, 0);
                $white = imagecolorallocatealpha($imgBand, 245, 245, 245, 0);
            } else {
                $black = imagecolorallocate($imgBand, 0, 0, 0);
                $white = imagecolorallocate($imgBand, 245, 245, 245);
            }

            if ($black === false || $white === false) {
                return false;
            }

            imagefilledrectangle($imgBand, 0, 0, $bandWidth - 1, $bandHeight - 1, $black);

            // Sprocket holes with guaranteed spacing and single center-row draw
            $yStart = (int) floor($bandHeight / 2);
            $aug = max((int) floor($yStart / 5) + 1, (int) ceil($const * 1.5));
            $leftX1 = (int) round(0.75 * $const);
            $leftX2 = max($leftX1, (int) round(2.25 * $const) - 1);
            $rightX1 = $srcWidth + (int) round(3.75 * $const);
            $rightX2 = max($rightX1, $srcWidth + (int) round(5.25 * $const) - 1);
            $halfH = (int) floor($const / 2);

            for ($i = 0; $yStart + $i * $aug < $bandHeight; ++$i) {
                $yPos = $yStart + $i * $aug;
                vjs_imagefilledroundrectangle($imgBand, $leftX1, $yPos - $halfH, $leftX2, $yPos + $halfH, $white, $bandRadius);
                vjs_imagefilledroundrectangle($imgBand, $rightX1, $yPos - $halfH, $rightX2, $yPos + $halfH, $white, $bandRadius);

                if ($i > 0) {
                    $yNeg = $yStart - $i * $aug;
                    if ($yNeg + $halfH >= 0) {
                        vjs_imagefilledroundrectangle($imgBand, $leftX1, $yNeg - $halfH, $leftX2, $yNeg + $halfH, $white, $bandRadius);
                        vjs_imagefilledroundrectangle($imgBand, $rightX1, $yNeg - $halfH, $rightX2, $yNeg + $halfH, $white, $bandRadius);
                    }
                }
            }

            // Copy source frame onto band (with imagealphablending=false for PNG so alpha pixels are preserved verbatim)
            $destX = 3 * $const;
            $destY = (int) floor(1.5 * $const);
            imagecopy($imgBand, $srcImage, $destX, $destY, 0, 0, $srcWidth, $srcHeight);

            // Release source buffer early before encoding output to reduce peak RAM
            imagedestroy($srcImage);
            $srcImage = null;

            if ($destExt === 'jpg' || $destExt === 'jpeg') {
                return (bool) @imagejpeg($imgBand, $dest, 85);
            }
            if ($destExt === 'png') {
                imagesavealpha($imgBand, true);
                return (bool) @imagepng($imgBand, $dest);
            }
            if ($destExt === 'gif') {
                return (bool) @imagegif($imgBand, $dest);
            }

            return false;
        } finally {
            if ($srcImage !== null && $srcImage !== false) {
                imagedestroy($srcImage);
            }
            if ($imgBand !== null && $imgBand !== false) {
                imagedestroy($imgBand);
            }
        }
    }
}

/**
 * Backward-compatible alias guarded against collisions with Piwigo's Embedded Videos plugin (BUG-MEDIA-028).
 */
if (!function_exists('add_movie_frame')) {
    function add_movie_frame($src, $dest = null): bool
    {
        return vjs_add_movie_frame((string) $src, $dest !== null ? (string) $dest : null);
    }
}

if (!function_exists('imagefilledroundrectangle')) {
    function imagefilledroundrectangle(&$img, $x1, $y1, $x2, $y2, $color, $radius): void
    {
        vjs_imagefilledroundrectangle($img, $x1, $y1, $x2, $y2, (int) $color, $radius);
    }
}

