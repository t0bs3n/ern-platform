<?php

namespace Tests\Support;

use Illuminate\Http\UploadedFile;

/**
 * Pictures drawn with GD for the photo tests (R8-17). Never a photo of a real person and never a fixture file.
 * A picture is a block of colors (left, middle and right thirds, or four corners), so a test can see what was cut or turned.
 */
final class TestImages
{
    public const MARKER = 'ERN-TEST-CAMERA-9731';

    /** @return list<array{int, int, int}> */
    private static function palette(): array
    {
        return [[220, 30, 30], [30, 200, 30], [30, 30, 220], [230, 230, 30]];
    }

    /** A wide or tall picture in three vertical bands (red, green, blue) or, when $corners, in four colored quarters. */
    public static function draw(int $width, int $height, bool $corners = false): \GdImage
    {
        $image = imagecreatetruecolor($width, $height);
        [$red, $green, $blue, $yellow] = array_map(fn ($c) => imagecolorallocate($image, ...$c), self::palette());

        if ($corners) {
            // top left red, top right green, bottom left blue, bottom right yellow
            imagefilledrectangle($image, 0, 0, intdiv($width, 2) - 1, intdiv($height, 2) - 1, $red);
            imagefilledrectangle($image, intdiv($width, 2), 0, $width - 1, intdiv($height, 2) - 1, $green);
            imagefilledrectangle($image, 0, intdiv($height, 2), intdiv($width, 2) - 1, $height - 1, $blue);
            imagefilledrectangle($image, intdiv($width, 2), intdiv($height, 2), $width - 1, $height - 1, $yellow);
        } else {
            $third = intdiv($width, 3);
            imagefilledrectangle($image, 0, 0, $third - 1, $height - 1, $red);
            imagefilledrectangle($image, $third, 0, 2 * $third - 1, $height - 1, $green);
            imagefilledrectangle($image, 2 * $third, 0, $width - 1, $height - 1, $blue);
        }

        return $image;
    }

    public static function jpegBytes(\GdImage $image): string
    {
        ob_start();
        imagejpeg($image, null, 95);

        return (string) ob_get_clean();
    }

    public static function pngBytes(\GdImage $image): string
    {
        ob_start();
        imagepng($image);

        return (string) ob_get_clean();
    }

    /**
     * Puts segments right after the start of a JPEG: an EXIF block (marker text as the camera make, an orientation mark and a
     * GPS position), a comment with the marker text and an ICC profile with the marker text.
     */
    public static function withMetadata(string $jpeg, ?int $orientation = null, bool $gps = true, bool $comment = true, bool $icc = true): string
    {
        $segments = self::exifSegment($orientation, $gps);
        if ($comment) {
            $segments .= "\xFF\xFE".pack('n', 2 + strlen(self::MARKER) + 8).self::MARKER.' comment';
        }
        $xmp = "http://ns.adobe.com/xap/1.0/\0<x:xmpmeta xmlns:x=\"adobe:ns:meta/\"><!-- ".self::MARKER.' xmp --></x:xmpmeta>';
        $segments .= "\xFF\xE1".pack('n', 2 + strlen($xmp)).$xmp;
        if ($icc) {
            $profile = "ICC_PROFILE\0\x01\x01".self::MARKER.str_repeat("\0", 20);
            $segments .= "\xFF\xE2".pack('n', 2 + strlen($profile)).$profile;
        }

        return substr($jpeg, 0, 2).$segments.substr($jpeg, 2);
    }

    /** An APP1 segment: little-endian TIFF with Make (marker text), Orientation and a GPS block (52 N, 13 E). */
    private static function exifSegment(?int $orientation, bool $gps): string
    {
        $make = self::MARKER."\0";
        $entries = [[0x010F, 2, strlen($make), 'OFFSET_MAKE']];
        if ($orientation !== null) {
            $entries[] = [0x0112, 3, 1, pack('v', $orientation)."\0\0"];
        }
        if ($gps) {
            $entries[] = [0x8825, 4, 1, 'OFFSET_GPS'];
        }

        $ifd0 = 8;
        $ifd0Size = 2 + 12 * count($entries) + 4;
        $makeAt = $ifd0 + $ifd0Size;
        $gpsAt = $makeAt + strlen($make) + (strlen($make) % 2);

        $body = pack('v', count($entries));
        foreach ($entries as [$tag, $type, $count, $value]) {
            $value = match ($value) {
                'OFFSET_MAKE' => pack('V', $makeAt),
                'OFFSET_GPS' => pack('V', $gpsAt),
                default => $value,
            };
            $body .= pack('vvV', $tag, $type, $count).$value;
        }
        $body .= pack('V', 0);
        $body .= $make.(strlen($make) % 2 ? "\0" : '');

        if ($gps) {
            $latAt = $gpsAt + 2 + 4 * 12 + 4;
            $lonAt = $latAt + 24;
            $body .= pack('v', 4);
            $body .= pack('vvV', 1, 2, 2)."N\0\0\0";
            $body .= pack('vvV', 2, 5, 3).pack('V', $latAt);
            $body .= pack('vvV', 3, 2, 2)."E\0\0\0";
            $body .= pack('vvV', 4, 5, 3).pack('V', $lonAt);
            $body .= pack('V', 0);
            $body .= pack('V6', 52, 1, 31, 1, 0, 1);
            $body .= pack('V6', 13, 1, 24, 1, 0, 1);
        }

        $tiff = "II*\0".pack('V', 8).$body;
        $payload = "Exif\0\0".$tiff;

        return "\xFF\xE1".pack('n', 2 + strlen($payload)).$payload;
    }

    /** The marker bytes of a JPEG file, in order (for example [0xD8, 0xE0, 0xDB, ...]) up to the start of the picture data. */
    public static function markers(string $jpeg): array
    {
        $found = [];
        $at = 2;
        $length = strlen($jpeg);
        while ($at + 4 <= $length && ord($jpeg[$at]) === 0xFF) {
            $marker = ord($jpeg[$at + 1]);
            $found[] = $marker;
            if ($marker === 0xDA) {
                break;
            }
            $at += 2 + unpack('n', substr($jpeg, $at + 2, 2))[1];
        }

        return $found;
    }

    public static function upload(string $bytes, string $name = 'photo.jpg'): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'ern-img-');
        file_put_contents($path, $bytes);

        return new UploadedFile($path, $name, null, null, true);
    }

    /** The color of a pixel of a JPEG (its bytes) as [r, g, b]. */
    public static function pixel(string $jpeg, int $x, int $y): array
    {
        $image = imagecreatefromstring($jpeg);
        $rgb = imagecolorat($image, $x, $y);

        return [($rgb >> 16) & 255, ($rgb >> 8) & 255, $rgb & 255];
    }

    /** True when the color is near the expected one (JPEG changes colors a little). */
    public static function near(array $actual, array $expected, int $tolerance = 40): bool
    {
        foreach ($expected as $i => $value) {
            if (abs($actual[$i] - $value) > $tolerance) {
                return false;
            }
        }

        return true;
    }

    /** The named color of the palette: 0 red, 1 green, 2 blue, 3 yellow. */
    public static function color(int $index): array
    {
        return self::palette()[$index];
    }
}
