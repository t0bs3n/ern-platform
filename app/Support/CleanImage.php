<?php

namespace App\Support;

use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * Makes a clean picture from an uploaded JPEG or PNG: a square one (square(), R8-17; R1-50 uses it for news images) or a
 * logo that keeps its proportions (fit(), R4-18).
 *
 * The type is judged by the content, never by the name. The size of the file and the width and height are checked
 * before anything is decoded, so a huge image cannot use up the server's memory. The picture is decoded with GD,
 * turned upright from the EXIF orientation mark (phones store photos sideways), cut to a centered square, scaled,
 * and written as a new JPEG. GD writes no EXIF (also no GPS position or camera), XMP or ICC profile, and no comment but its own
 * ("CREATOR: gd-jpeg"), so none of it survives. Transparent parts of a PNG become white.
 */
final class CleanImage
{
    public const MAX_BYTES = 5 * 1024 * 1024;

    public const MAX_PIXELS = 4000;

    /**
     * @return string the bytes of the new JPEG
     *
     * @throws ImageRefused
     */
    public static function square(UploadedFile|string $file, int $size = 400): string
    {
        $source = self::load($file);

        $width = imagesx($source);
        $height = imagesy($source);
        $side = min($width, $height);

        $target = imagecreatetruecolor($size, $size);
        if ($target === false) {
            throw new ImageRefused(ImageRefused::NOT_IMAGE);
        }

        imagefill($target, 0, 0, (int) imagecolorallocate($target, 255, 255, 255));
        imagecopyresampled($target, $source, 0, 0, intdiv($width - $side, 2), intdiv($height - $side, 2), $size, $size, $side, $side);

        ob_start();
        $written = imagejpeg($target, null, 85);
        $jpeg = (string) ob_get_clean();

        if (! $written || $jpeg === '') {
            throw new ImageRefused(ImageRefused::NOT_IMAGE);
        }

        return $jpeg;
    }

    /**
     * A logo (R4-18): the whole picture, scaled down to fit into the box, never enlarged, proportions and transparency kept,
     * written as a new PNG. GD writes no text, EXIF or profile chunks, so no metadata survives.
     *
     * @return array{png: string, width: int, height: int}
     *
     * @throws ImageRefused
     */
    public static function fit(UploadedFile|string $file, int $maxWidth = 800, int $maxHeight = 400): array
    {
        $source = self::load($file);

        $width = imagesx($source);
        $height = imagesy($source);
        $factor = min(1, $maxWidth / $width, $maxHeight / $height);
        $newWidth = max(1, (int) round($width * $factor));
        $newHeight = max(1, (int) round($height * $factor));

        $target = imagecreatetruecolor($newWidth, $newHeight);
        if ($target === false) {
            throw new ImageRefused(ImageRefused::NOT_IMAGE);
        }

        imagealphablending($target, false);
        imagesavealpha($target, true);
        imagefill($target, 0, 0, (int) imagecolorallocatealpha($target, 0, 0, 0, 127));
        imagecopyresampled($target, $source, 0, 0, 0, 0, $newWidth, $newHeight, $width, $height);

        ob_start();
        $written = imagepng($target, null, 9);
        $png = (string) ob_get_clean();

        if (! $written || $png === '') {
            throw new ImageRefused(ImageRefused::NOT_IMAGE);
        }

        return ['png' => $png, 'width' => $newWidth, 'height' => $newHeight];
    }

    /**
     * Checks size, type (by content) and pixels before anything is decoded, then decodes with GD and, for a JPEG, turns it upright.
     *
     * @throws ImageRefused
     */
    private static function load(UploadedFile|string $file): \GdImage
    {
        if ($file instanceof UploadedFile) {
            if (! $file->isValid()) {
                throw new ImageRefused(in_array($file->getError(), [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true)
                    ? ImageRefused::FILE_TOO_LARGE : ImageRefused::NOT_IMAGE);
            }
            $path = (string) $file->getRealPath();
        } else {
            $path = $file;
        }

        $bytes = is_file($path) ? filesize($path) : false;
        if ($bytes === false || $bytes === 0) {
            throw new ImageRefused(ImageRefused::NOT_IMAGE);
        }
        if ($bytes > self::MAX_BYTES) {
            throw new ImageRefused(ImageRefused::FILE_TOO_LARGE);
        }

        // By content: the file's own signature, twice (the file tool and the image header).
        $mime = (new \finfo(FILEINFO_MIME_TYPE))->file($path);
        $info = @getimagesize($path);
        $type = is_array($info) ? $info[2] : null;
        $isJpeg = $mime === 'image/jpeg' && $type === IMAGETYPE_JPEG;
        $isPng = $mime === 'image/png' && $type === IMAGETYPE_PNG;
        if (! $isJpeg && ! $isPng) {
            throw new ImageRefused(ImageRefused::NOT_IMAGE);
        }

        [$width, $height] = $info;
        if ($width < 1 || $height < 1) {
            throw new ImageRefused(ImageRefused::NOT_IMAGE);
        }
        if ($width > self::MAX_PIXELS || $height > self::MAX_PIXELS) {
            throw new ImageRefused(ImageRefused::IMAGE_TOO_LARGE);
        }

        $source = $isJpeg ? @imagecreatefromjpeg($path) : @imagecreatefrompng($path);
        if ($source === false) {
            throw new ImageRefused(ImageRefused::NOT_IMAGE);
        }

        // GD pictures are freed by PHP itself when they go out of scope (imagedestroy is deprecated since PHP 8.5).
        if ($isJpeg) {
            $source = self::upright($source, self::orientation($path));
        }
        if (! imageistruecolor($source)) {
            imagepalettetotruecolor($source);
        }

        return $source;
    }

    /** The EXIF orientation mark of a JPEG (1 to 8), or 1 when there is none. */
    private static function orientation(string $path): int
    {
        $exif = @exif_read_data($path, 'IFD0');
        $value = is_array($exif) ? ($exif['Orientation'] ?? 1) : 1;

        return is_int($value) && $value >= 1 && $value <= 8 ? $value : 1;
    }

    /** Turns the picture so that it shows upright (the eight orientation marks of the EXIF standard). */
    private static function upright(\GdImage $image, int $orientation): \GdImage
    {
        if (in_array($orientation, [2, 4, 5, 7], true)) {
            imageflip($image, $orientation === 4 ? IMG_FLIP_VERTICAL : IMG_FLIP_HORIZONTAL);
        }

        // imagerotate turns counterclockwise.
        $angle = match ($orientation) {
            3 => 180,
            6, 7 => -90,
            5, 8 => 90,
            default => 0,
        };
        if ($angle === 0) {
            return $image;
        }

        $turned = imagerotate($image, $angle, 0);
        if ($turned === false) {
            return $image;
        }

        return $turned;
    }
}
