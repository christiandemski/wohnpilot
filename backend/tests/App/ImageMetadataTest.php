<?php

declare(strict_types=1);

namespace Wohnpilot\Tests\App;

use PHPUnit\Framework\TestCase;
use Wohnpilot\App\ImageMetadata;

/** Photos lose EXIF and XMP (GPS, camera) but keep their orientation. */
final class ImageMetadataTest extends TestCase
{
    private const APP0 = "\xFF\xE0\x00\x10JFIF\x00\x01\x01\x00\x00\x01\x00\x01\x00\x00";
    private const IMAGE = "\xFF\xDB\x00\x04\x00\x00\xFF\xDA\x00\x02<entropy\xFF\x00data>\xFF\xD9";

    /** A little-endian EXIF block with orientation and a GPS pointer, padded with what a phone would put there */
    public static function exif(int $orientation): string
    {
        $ifd = pack('v', 2)
            . pack('vvVvv', 0x0112, 3, 1, $orientation, 0)
            . pack('vvVV', 0x8825, 4, 1, 38)
            . pack('V', 0);
        $payload = "Exif\0\0" . 'II' . pack('vV', 0x2A, 8) . $ifd . 'GPS 52.5200N 13.4050E Pixel 8';
        return "\xFF\xE1" . pack('n', strlen($payload) + 2) . $payload;
    }

    private static function xmp(): string
    {
        $payload = "http://ns.adobe.com/xap/1.0/\0<x:xmpmeta>exif:GPSLatitude 52,31N</x:xmpmeta>";
        return "\xFF\xE1" . pack('n', strlen($payload) + 2) . $payload;
    }

    public function testRemovesExifAndXmpButKeepsTheImage(): void
    {
        $photo = "\xFF\xD8" . self::APP0 . self::exif(1) . self::xmp() . self::IMAGE;

        $clean = ImageMetadata::strip($photo);

        self::assertSame("\xFF\xD8" . self::APP0 . self::IMAGE, $clean);
        self::assertStringNotContainsString('GPS', $clean);
    }

    public function testKeepsOnlyTheOrientation(): void
    {
        $clean = ImageMetadata::strip("\xFF\xD8" . self::APP0 . self::exif(6) . self::IMAGE);

        self::assertStringNotContainsString('GPS', $clean);
        self::assertStringNotContainsString('Pixel', $clean);
        self::assertStringStartsWith("\xFF\xD8" . self::APP0 . "\xFF\xE1", $clean);
        self::assertStringEndsWith(self::IMAGE, $clean);
        // Read back: the orientation is 6 (rotated 90°), stored big-endian
        self::assertStringContainsString("MM\x00\x2A\x00\x00\x00\x08\x00\x01\x01\x12\x00\x03\x00\x00\x00\x01\x00\x06", $clean);
        self::assertSame($clean, ImageMetadata::strip($clean), 'stripping twice changes nothing');
    }

    public function testLeavesOtherFormatsAndBrokenFilesAlone(): void
    {
        foreach (["\x89PNG\r\n\x1A\nrest", "\xFF\xD8\xFF\xE0\x00\x10JFIF\x00fake-photo-bytes", "\xFF\xD8" . self::exif(1)] as $bytes) {
            self::assertSame($bytes, ImageMetadata::strip($bytes));
        }
    }
}
