<?php

declare(strict_types=1);

namespace Xaraya\Module\Blog\Media;

/**
 * What an image file's headers say, read without decoding a pixel and without the exif extension. Orientation,
 * animation and the colour profile are read from JPEG, PNG and WebP; other types only get their size.
 */
final class ImageFile
{
    /** PNG chunks that say what the colours mean; GD drops them. */
    private const PNG_COLOUR = ['cHRM', 'cICP', 'gAMA', 'iCCP', 'sRGB'];

    /**
     * @param ?int $channels a JPEG's: 1 grey, 3 colour, 4 CMYK
     * @param bool $grey a grey JPEG or PNG, whose profile doesn't fit a colour copy
     * @param int $orientation the EXIF orientation, 1 (upright) to 8
     * @param string $profile the raw JPEG segments, PNG chunks or WebP chunk that describe the colours, or ""
     */
    private function __construct(
        public readonly string $mime,
        public readonly int $width,
        public readonly int $height,
        public readonly ?int $channels,
        public readonly bool $grey,
        public readonly int $orientation,
        public readonly bool $animated,
        public readonly string $profile,
    ) {}

    /** Null when the header can't be read. $width and $height are as stored; see displaySize(). */
    public static function read(string $bytes): ?self
    {
        $info = @getimagesizefromstring($bytes);
        if ($info === false || $info[0] < 1 || $info[1] < 1) {
            return null;
        }
        [$orientation, $animated, $profile] = match ($info['mime']) {
            'image/jpeg' => self::jpeg($bytes),
            'image/png' => self::png($bytes),
            'image/webp' => self::webp($bytes),
            default => [1, false, ''],
        };

        $channels = $info['channels'] ?? null;
        // Bit 2 of a PNG's colour type (byte 25) says colour.
        $grey = $channels === 1 || ($info['mime'] === 'image/png' && (ord($bytes[25] ?? "\x02") & 2) === 0);

        return new self($info['mime'], $info[0], $info[1], $channels, $grey, $orientation, $animated, $profile);
    }

    /**
     * The size a browser shows: a JPEG's orientation may lay it on its side.
     *
     * @return array{0: int, 1: int}
     */
    public function displaySize(): array
    {
        return $this->mime === 'image/jpeg' && $this->orientation >= 5 ? [$this->height, $this->width] : [$this->width, $this->height];
    }

    /** @return array{0: int, 1: bool, 2: string} */
    private static function jpeg(string $bytes): array
    {
        $orientation = null;
        $profile = '';
        $at = 2;
        $end = strlen($bytes);
        while ($at + 4 <= $end && $bytes[$at] === "\xFF") {
            $marker = ord($bytes[$at + 1]);
            if ($marker === 0xFF) { // a fill byte
                $at++;

                continue;
            }
            $length = self::int('n', $bytes, $at + 2);
            if ($marker === 0xDA || $marker === 0xD9 || $length < 2 || $at + 2 + $length > $end) {
                break; // the picture data starts, or the file is cut short
            }
            $data = substr($bytes, $at + 4, $length - 2);
            if ($marker === 0xE1 && str_starts_with($data, "Exif\0\0")) {
                $orientation ??= self::orientation(substr($data, 6));
            } elseif ($marker === 0xE2 && str_starts_with($data, "ICC_PROFILE\0")) {
                $profile .= substr($bytes, $at, $length + 2);
            }
            $at += $length + 2;
        }

        return [$orientation ?? 1, false, $profile];
    }

    /** @return array{0: int, 1: bool, 2: string} */
    private static function png(string $bytes): array
    {
        $orientation = 1;
        $animated = false;
        $profile = '';
        $at = 8;
        $end = strlen($bytes);
        while ($at + 12 <= $end) {
            $length = self::int('N', $bytes, $at);
            $type = substr($bytes, $at + 4, 4);
            if ($at + 12 + $length > $end) {
                break;
            }
            if ($type === 'acTL') {
                $animated = true;
            } elseif ($type === 'eXIf') {
                $orientation = self::orientation(substr($bytes, $at + 8, $length));
            } elseif (in_array($type, self::PNG_COLOUR, true)) {
                $profile .= substr($bytes, $at, $length + 12);
            }
            $at += $length + 12;
        }

        return [$orientation, $animated, $profile];
    }

    /** @return array{0: int, 1: bool, 2: string} */
    private static function webp(string $bytes): array
    {
        $orientation = 1;
        $animated = false;
        $profile = '';
        $at = 12;
        $end = strlen($bytes);
        while ($at + 8 <= $end) {
            $type = substr($bytes, $at, 4);
            $length = self::int('V', $bytes, $at + 4);
            if ($at + 8 + $length > $end) {
                break;
            }
            if ($type === 'ANIM') {
                $animated = true;
            } elseif ($type === 'EXIF') {
                $data = substr($bytes, $at + 8, $length);
                $orientation = self::orientation(str_starts_with($data, "Exif\0\0") ? substr($data, 6) : $data);
            } elseif ($type === 'ICCP') {
                $profile = substr($bytes, $at, $length + 8);
            }
            $at += 8 + $length + $length % 2;
        }

        return [$orientation, $animated, $profile];
    }

    /** The Orientation tag of a TIFF block's first directory; 1 when it is missing or makes no sense. */
    private static function orientation(string $tiff): int
    {
        [$short, $long] = match (substr($tiff, 0, 4)) {
            "MM\0*" => ['n', 'N'],
            "II*\0" => ['v', 'V'],
            default => [null, null],
        };
        if ($short === null || $long === null || strlen($tiff) < 8) {
            return 1;
        }
        $at = self::int($long, $tiff, 4);
        if ($at + 2 > strlen($tiff)) {
            return 1;
        }
        $entries = self::int($short, $tiff, $at);
        for ($i = 0, $at += 2; $i < $entries && $at + 12 <= strlen($tiff); $i++, $at += 12) {
            if (self::int($short, $tiff, $at) === 0x0112) {
                $value = self::int($short, $tiff, $at + 8);

                return $value >= 1 && $value <= 8 ? $value : 1;
            }
        }

        return 1;
    }

    /** One unsigned number; the caller has checked that its bytes are there. */
    private static function int(string $format, string $bytes, int $at): int
    {
        $value = unpack($format, $bytes, $at);

        return $value === false ? 0 : (int) $value[1];
    }
}
