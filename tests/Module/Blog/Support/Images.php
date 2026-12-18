<?php

declare(strict_types=1);

namespace Xaraya\Tests\Module\Blog\Support;

use GdImage;

/** Small test pictures. The quadrants are red, green (top) and blue, white (bottom), so a turned copy can be told. */
final class Images
{
    public const ICC = 'fake-display-p3-profile';

    /** Noise under the colours makes the file big enough that a smaller copy saves bytes. */
    public static function picture(int $width, int $height): GdImage
    {
        $image = imagecreatetruecolor(max(1, $width), max(1, $height));
        $halfW = intdiv($width, 2);
        $halfH = intdiv($height, 2);
        foreach ([[0, 0, 0xE00000], [$halfW, 0, 0x00E000], [0, $halfH, 0x0000E0], [$halfW, $halfH, 0xE0E0E0]] as [$x, $y, $colour]) {
            imagefilledrectangle($image, $x, $y, $x + $halfW, $y + $halfH, $colour);
        }
        mt_srand(7);
        for ($i = 0; $i < $width * $height / 8; $i++) {
            $x = mt_rand(0, $width - 1);
            $y = mt_rand(0, $height - 1);
            imagesetpixel($image, $x, $y, (int) imagecolorat($image, $x, $y) ^ (mt_rand(0, 31) * 0x010101));
        }

        return $image;
    }

    public static function jpeg(int $width, int $height, int $orientation = 1, bool $profile = false): string
    {
        $jpeg = self::encode(self::picture($width, $height), 'jpeg');
        $extra = '';
        if ($orientation !== 1) {
            $extra .= self::segment(0xE1, "Exif\0\0" . self::tiff($orientation));
        }
        if ($profile) {
            $extra .= self::segment(0xE2, "ICC_PROFILE\0\x01\x01" . self::ICC);
        }

        return substr($jpeg, 0, 2) . $extra . substr($jpeg, 2);
    }

    public static function png(int $width, int $height): string
    {
        return self::encode(self::picture($width, $height), 'png');
    }

    public static function webp(int $width, int $height): string
    {
        return self::encode(self::picture($width, $height), 'webp');
    }

    /** $png with extra chunks straight after IHDR. */
    public static function withChunk(string $png, string $type, string $data): string
    {
        return substr($png, 0, 33) . pack('N', strlen($data)) . $type . $data . pack('N', crc32($type . $data)) . substr($png, 33);
    }

    /** An extended WebP with the given extra chunks around the picture of a simple one. */
    public static function extendedWebp(string $webp, string $type, string $data): string
    {
        $size = getimagesizefromstring($webp) ?: [1, 1];
        $vp8x = 'VP8X' . pack('V', 10) . "\0\0\0\0" . substr(pack('V', $size[0] - 1), 0, 3) . substr(pack('V', $size[1] - 1), 0, 3);
        $extra = $type . pack('V', strlen($data)) . $data . (strlen($data) % 2 === 1 ? "\0" : '');
        $body = 'WEBP' . $vp8x . $extra . substr($webp, 12);

        return 'RIFF' . pack('V', strlen($body)) . $body;
    }

    public static function tiff(int $orientation, bool $bigEndian = true): string
    {
        return $bigEndian
            ? "MM\0*" . pack('N', 8) . pack('n', 1) . pack('nnNnn', 0x0112, 3, 1, $orientation, 0) . pack('N', 0)
            : "II*\0" . pack('V', 8) . pack('v', 1) . pack('vvVvv', 0x0112, 3, 1, $orientation, 0) . pack('V', 0);
    }

    private static function segment(int $marker, string $data): string
    {
        return "\xFF" . chr($marker) . pack('n', strlen($data) + 2) . $data;
    }

    private static function encode(GdImage $image, string $type): string
    {
        ob_start();
        match ($type) {
            'png' => imagepng($image),
            'webp' => imagewebp($image, null, 90),
            default => imagejpeg($image, null, 95),
        };

        return (string) ob_get_clean();
    }
}
