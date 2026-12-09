<?php

namespace Tests\Feature\Support;

use App\Support\CleanImage;
use App\Support\ImageRefused;
use Illuminate\Http\UploadedFile;
use Tests\Support\TestImages;
use Tests\TestCase;

/** R8-17: the one class that makes every uploaded picture clean. All pictures are drawn by the tests. */
class CleanImageTest extends TestCase
{
    private function refusalOf(callable $call): string
    {
        try {
            $call();
        } catch (ImageRefused $e) {
            return $e->reason;
        }
        $this->fail('The image was not refused.');
    }

    private function exifOf(string $bytes): array|false
    {
        $path = tempnam(sys_get_temp_dir(), 'ern-exif-');
        file_put_contents($path, $bytes);
        $exif = @exif_read_data($path, null, true);
        unlink($path);

        return $exif;
    }

    public function test_a_jpeg_with_a_gps_block_is_stored_without_it(): void
    {
        $original = TestImages::withMetadata(TestImages::jpegBytes(TestImages::draw(600, 600)), 1, gps: true, comment: false, icc: false);

        // The test picture really carries what the cleaning must remove.
        $before = $this->exifOf($original);
        $this->assertIsArray($before);
        $this->assertArrayHasKey('GPS', $before);
        $this->assertSame(['N', 'E'], [$before['GPS']['GPSLatitudeRef'], $before['GPS']['GPSLongitudeRef']]);
        $this->assertSame(TestImages::MARKER, $before['IFD0']['Make']);

        $clean = CleanImage::square(TestImages::upload($original));

        $this->assertNotContains(0xE1, TestImages::markers($clean));
        $this->assertStringNotContainsString(TestImages::MARKER, $clean);
        $this->assertStringNotContainsString('Exif', $clean);
        $after = $this->exifOf($clean);
        $this->assertTrue($after === false || ! array_key_exists('GPS', $after));
        $this->assertTrue($after === false || ! array_key_exists('Make', $after['IFD0'] ?? []));
    }

    public function test_comments_and_icc_data_are_gone(): void
    {
        $original = TestImages::withMetadata(TestImages::jpegBytes(TestImages::draw(500, 500)), null, gps: false, comment: true, icc: true);
        $this->assertContains(0xFE, TestImages::markers($original));
        $this->assertContains(0xE2, TestImages::markers($original));

        $clean = CleanImage::square(TestImages::upload($original));

        $markers = TestImages::markers($clean);
        // GD writes one comment of its own ("CREATOR: gd-jpeg ..."): nothing of the member's.
        $this->assertStringNotContainsString(' comment', $clean);
        $this->assertSame(1, preg_match_all('/\xFF\xFE..(.*?)(?=\xFF)/s', $clean, $comments));
        $this->assertStringStartsWith('CREATOR: gd-jpeg', $comments[1][0]);
        $this->assertSame([], array_values(array_filter($markers, fn ($m) => $m >= 0xE1 && $m <= 0xEF)));
        $this->assertStringNotContainsString(TestImages::MARKER, $clean);
        $this->assertStringNotContainsString('ICC_PROFILE', $clean);
    }

    public function test_xmp_data_is_gone(): void
    {
        $original = TestImages::withMetadata(TestImages::jpegBytes(TestImages::draw(500, 500)), null, gps: false, comment: false, icc: false);
        $this->assertStringContainsString('http://ns.adobe.com/xap/1.0/', $original);

        $clean = CleanImage::square(TestImages::upload($original));

        $this->assertStringNotContainsString('ns.adobe.com/xap', $clean);
        $this->assertStringNotContainsString('xmpmeta', $clean);
        $this->assertStringNotContainsString(TestImages::MARKER, $clean);
    }

    public function test_a_png_becomes_a_jpeg_of_400_by_400(): void
    {
        $clean = CleanImage::square(TestImages::upload(TestImages::pngBytes(TestImages::draw(900, 900)), 'photo.png'));

        $info = getimagesizefromstring($clean);
        $this->assertSame([400, 400, IMAGETYPE_JPEG], [$info[0], $info[1], $info[2]]);
        $this->assertStringStartsWith("\xFF\xD8", $clean);
    }

    public function test_a_small_image_is_scaled_up_to_400_by_400(): void
    {
        $clean = CleanImage::square(TestImages::upload(TestImages::jpegBytes(TestImages::draw(90, 60))));

        $this->assertSame([400, 400], array_slice(getimagesizefromstring($clean), 0, 2));
    }

    public function test_a_wide_image_is_cropped_to_its_centered_square(): void
    {
        // 900 by 300: bands of 300. The centered square is the green middle band only.
        $clean = CleanImage::square(TestImages::upload(TestImages::jpegBytes(TestImages::draw(900, 300))));

        foreach ([[5, 200], [200, 200], [394, 200]] as [$x, $y]) {
            $this->assertTrue(TestImages::near(TestImages::pixel($clean, $x, $y), TestImages::color(1)), "pixel $x,$y");
        }
    }

    public function test_a_tall_image_is_cropped_to_its_centered_square(): void
    {
        $image = imagecreatetruecolor(300, 900);
        imagefilledrectangle($image, 0, 0, 299, 299, imagecolorallocate($image, 220, 30, 30));
        imagefilledrectangle($image, 0, 300, 299, 599, imagecolorallocate($image, 30, 200, 30));
        imagefilledrectangle($image, 0, 600, 299, 899, imagecolorallocate($image, 30, 30, 220));

        $clean = CleanImage::square(TestImages::upload(TestImages::jpegBytes($image)));

        foreach ([[200, 5], [200, 200], [200, 394]] as [$x, $y]) {
            $this->assertTrue(TestImages::near(TestImages::pixel($clean, $x, $y), TestImages::color(1)), "pixel $x,$y");
        }
    }

    public function test_a_transparent_png_gets_a_white_background(): void
    {
        $image = imagecreatetruecolor(300, 300);
        imagealphablending($image, false);
        imagesavealpha($image, true);
        imagefill($image, 0, 0, imagecolorallocatealpha($image, 0, 0, 0, 127));
        imagealphablending($image, true);
        imagefilledrectangle($image, 150, 0, 299, 299, imagecolorallocate($image, 220, 30, 30));

        $clean = CleanImage::square(TestImages::upload(TestImages::pngBytes($image), 'photo.png'));

        $this->assertTrue(TestImages::near(TestImages::pixel($clean, 20, 200), [255, 255, 255]));
        $this->assertTrue(TestImages::near(TestImages::pixel($clean, 380, 200), TestImages::color(0)));
    }

    /** The picture shows four colored quarters; the mark says how the camera was held. After turning, the sky (red, green) is up. */
    public function test_the_orientation_tag_is_applied(): void
    {
        // Each case is a stored picture that must be turned. The quarters are TL red, TR green, BL blue, BR yellow.
        // The expected upright picture (TL, TR, BL, BR) as colors 0 red, 1 green, 2 blue, 3 yellow.
        $cases = [
            1 => [0, 1, 2, 3],
            2 => [1, 0, 3, 2], // mirrored left to right
            3 => [3, 2, 1, 0], // turned half way
            4 => [2, 3, 0, 1], // mirrored top to bottom
            5 => [0, 2, 1, 3], // mirrored along the main diagonal
            6 => [2, 0, 3, 1], // turned a quarter clockwise
            7 => [3, 1, 2, 0], // mirrored along the other diagonal
            8 => [1, 3, 0, 2], // turned a quarter counterclockwise
        ];

        foreach ($cases as $orientation => $expected) {
            $original = TestImages::withMetadata(TestImages::jpegBytes(TestImages::draw(400, 400, corners: true)), $orientation, gps: false, comment: false, icc: false);
            $clean = CleanImage::square(TestImages::upload($original));

            foreach ([[50, 50], [350, 50], [50, 350], [350, 350]] as $i => [$x, $y]) {
                $this->assertTrue(
                    TestImages::near(TestImages::pixel($clean, $x, $y), TestImages::color($expected[$i])),
                    "orientation $orientation, quarter $i",
                );
            }
        }
    }

    public function test_a_wide_photo_held_sideways_is_turned_before_it_is_cropped(): void
    {
        // Stored 900 by 300 with bands red, green, blue from left to right and the mark "turn a quarter clockwise":
        // upright it is 300 by 900 with red at the top, green in the middle, blue at the bottom. The square is the green middle.
        $original = TestImages::withMetadata(TestImages::jpegBytes(TestImages::draw(900, 300)), 6, gps: false, comment: false, icc: false);

        $clean = CleanImage::square(TestImages::upload($original));

        foreach ([[200, 5], [200, 200], [200, 394]] as [$x, $y]) {
            $this->assertTrue(TestImages::near(TestImages::pixel($clean, $x, $y), TestImages::color(1)), "pixel $x,$y");
        }
    }

    public function test_a_renamed_text_file_is_refused(): void
    {
        $this->assertSame(ImageRefused::NOT_IMAGE, $this->refusalOf(fn () => CleanImage::square(TestImages::upload("<html><script>alert(1)</script></html>\n", 'photo.jpg'))));
        $this->assertSame(ImageRefused::NOT_IMAGE, $this->refusalOf(fn () => CleanImage::square(TestImages::upload('', 'photo.png'))));
    }

    public function test_a_gif_and_a_webp_are_refused(): void
    {
        $image = TestImages::draw(100, 100);
        ob_start();
        imagegif($image);
        $gif = (string) ob_get_clean();
        ob_start();
        imagewebp($image);
        $webp = (string) ob_get_clean();

        $this->assertSame(ImageRefused::NOT_IMAGE, $this->refusalOf(fn () => CleanImage::square(TestImages::upload($gif, 'photo.jpg'))));
        $this->assertSame(ImageRefused::NOT_IMAGE, $this->refusalOf(fn () => CleanImage::square(TestImages::upload($webp, 'photo.png'))));
    }

    public function test_a_file_over_5_mb_is_refused(): void
    {
        $jpeg = TestImages::jpegBytes(TestImages::draw(100, 100));
        $over = $jpeg.str_repeat("\0", CleanImage::MAX_BYTES + 1 - strlen($jpeg));
        $this->assertSame(CleanImage::MAX_BYTES + 1, strlen($over));
        $this->assertSame(ImageRefused::FILE_TOO_LARGE, $this->refusalOf(fn () => CleanImage::square(TestImages::upload($over))));

        // Exactly 5 MB is still taken (padding after the end of a JPEG is ignored by the decoder).
        $exact = $jpeg.str_repeat("\0", CleanImage::MAX_BYTES - strlen($jpeg));
        $this->assertSame(CleanImage::MAX_BYTES, strlen($exact));
        $this->assertSame([400, 400], array_slice(getimagesizefromstring(CleanImage::square(TestImages::upload($exact))), 0, 2));
    }

    public function test_an_upload_that_hit_the_php_limit_is_too_large(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'ern-img-');
        file_put_contents($path, TestImages::jpegBytes(TestImages::draw(50, 50)));

        foreach ([UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE] as $error) {
            $this->assertSame(ImageRefused::FILE_TOO_LARGE, $this->refusalOf(fn () => CleanImage::square(new UploadedFile($path, 'a.jpg', null, $error, true))));
        }
        $this->assertSame(ImageRefused::NOT_IMAGE, $this->refusalOf(fn () => CleanImage::square(new UploadedFile($path, 'a.jpg', null, UPLOAD_ERR_PARTIAL, true))));
    }

    /** A PNG that is only a header of 4001 by 10 pixels: it must be refused for its size, which proves that nothing was decoded. */
    public function test_an_image_over_4000_pixels_is_refused_before_decoding(): void
    {
        foreach ([[4001, 10], [10, 4001]] as [$width, $height]) {
            $header = "\x89PNG\r\n\x1a\n".pack('N', 13).'IHDR'.pack('NN', $width, $height)."\x08\x02\x00\x00\x00".pack('N', 0);
            $this->assertSame(ImageRefused::IMAGE_TOO_LARGE, $this->refusalOf(fn () => CleanImage::square(TestImages::upload($header, 'photo.png'))));
        }

        // 4000 by 10 passes the size check and then fails on the missing data, as a broken file.
        $header = "\x89PNG\r\n\x1a\n".pack('N', 13).'IHDR'.pack('NN', 4000, 10)."\x08\x02\x00\x00\x00".pack('N', 0);
        $this->assertSame(ImageRefused::NOT_IMAGE, $this->refusalOf(fn () => CleanImage::square(TestImages::upload($header, 'photo.png'))));
    }

    public function test_a_broken_jpeg_is_refused(): void
    {
        $jpeg = TestImages::jpegBytes(TestImages::draw(300, 300));
        // Start and header only, with no picture data.
        $cut = substr($jpeg, 0, (int) strpos($jpeg, "\xFF\xDA"));

        $this->assertSame(ImageRefused::NOT_IMAGE, $this->refusalOf(fn () => CleanImage::square(TestImages::upload($cut))));
        $this->assertSame(ImageRefused::NOT_IMAGE, $this->refusalOf(fn () => CleanImage::square(TestImages::upload("\xFF\xD8\xFF\xE0garbage"))));
    }

    public function test_a_path_that_does_not_exist_is_refused(): void
    {
        $this->assertSame(ImageRefused::NOT_IMAGE, $this->refusalOf(fn () => CleanImage::square('/nonexistent/ern-photo.jpg')));
    }
}
