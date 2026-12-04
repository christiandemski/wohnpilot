<?php

declare(strict_types=1);

namespace Wohnpilot\App;

/**
 * Removes what a photo tells about where and with what it was taken (EXIF
 * with GPS, XMP) before it goes to the Nextcloud. Only the orientation
 * stays, so the photo is not shown on its side. The app sends photos
 * redrawn and without metadata already; this catches the rest.
 */
final class ImageMetadata
{
    private const APP1 = 0xE1;
    private const SOS = 0xDA;
    private const ORIENTATION = 0x0112;

    /** JPEG without APP1 segments (EXIF, XMP); other formats and broken files unchanged. */
    public static function strip(string $bytes): string
    {
        if (!str_starts_with($bytes, "\xFF\xD8")) {
            return $bytes;
        }
        $out = "\xFF\xD8";
        $orientation = null;
        $insertAt = null;
        $length = strlen($bytes);
        for ($pos = 2; $pos < $length;) {
            if ($bytes[$pos] !== "\xFF") {
                return $bytes;
            }
            $marker = ord($bytes[$pos + 1] ?? "\0");
            if ($marker === 0xFF) {
                // fill byte before a marker
                $pos++;
                continue;
            }
            if ($marker === self::SOS) {
                // the image data follows; nothing after it is metadata we look at
                break;
            }
            if ($pos + 4 > $length) {
                return $bytes;
            }
            $size = unpack('n', substr($bytes, $pos + 2, 2))[1];
            if ($size < 2 || $pos + 2 + $size > $length) {
                return $bytes;
            }
            if ($marker === self::APP1) {
                $orientation ??= self::orientation(substr($bytes, $pos + 4, $size - 2));
                $insertAt ??= strlen($out);
            } else {
                $out .= substr($bytes, $pos, $size + 2);
            }
            $pos += $size + 2;
        }
        if ($pos >= $length) {
            return $bytes;
        }
        $out .= substr($bytes, $pos);
        if ($orientation !== null && $orientation !== 1) {
            $out = substr($out, 0, (int) $insertAt) . self::orientationSegment($orientation) . substr($out, (int) $insertAt);
        }
        return $out;
    }

    /** The orientation (1–8) in an EXIF block, or null */
    private static function orientation(string $app1): ?int
    {
        if (!str_starts_with($app1, "Exif\0\0") || strlen($app1) < 14) {
            return null;
        }
        $tiff = substr($app1, 6);
        $order = substr($tiff, 0, 2);
        if ($order !== 'II' && $order !== 'MM') {
            return null;
        }
        $short = static fn (int $at): ?int => $at + 2 <= strlen($tiff) ? unpack($order === 'II' ? 'v' : 'n', substr($tiff, $at, 2))[1] : null;
        $long = static fn (int $at): ?int => $at + 4 <= strlen($tiff) ? unpack($order === 'II' ? 'V' : 'N', substr($tiff, $at, 4))[1] : null;
        $ifd = $long(4);
        $count = $ifd === null ? null : $short($ifd);
        for ($i = 0; $count !== null && $i < $count; $i++) {
            $entry = $ifd + 2 + 12 * $i;
            if ($short($entry) === self::ORIENTATION) {
                $value = $short($entry + 8);
                return $value !== null && $value >= 1 && $value <= 8 ? $value : null;
            }
        }
        return null;
    }

    /** An EXIF block holding nothing but the orientation */
    private static function orientationSegment(int $orientation): string
    {
        $payload = "Exif\0\0" . 'MM' . pack('nN', 0x2A, 8) . pack('n', 1)
            . pack('nnNnn', self::ORIENTATION, 3, 1, $orientation, 0) . pack('N', 0);
        return "\xFF\xE1" . pack('n', strlen($payload) + 2) . $payload;
    }
}
