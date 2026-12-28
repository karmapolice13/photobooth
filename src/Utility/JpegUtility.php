<?php

namespace Photobooth\Utility;

final class JpegUtility
{
    private const APP0 = 0xE0;
    private const COMMENT = 0xFE;
    private const START_OF_SCAN = 0xDA;
    // Huffman tables, reserved, and arithmetic tables share the range of the frame headers.
    private const NOT_A_FRAME = [0xC4, 0xC8, 0xCC];
    private const GD_COMMENT = 'CREATOR: gd-jpeg';

    /**
     * True if the file is a colour JPEG with nothing but the picture in it.
     *
     * Saving a photo with GD drops the camera data, such as the place, the rotation,
     * and the colour profile. A copy keeps them, so it is only the same for plain files.
     */
    public static function isPlain(string $path): bool
    {
        $handle = @fopen($path, 'rb');
        if ($handle === false) {
            return false;
        }
        try {
            if (fread($handle, 2) !== "\xFF\xD8") {
                return false;
            }
            $components = 0;
            while (true) {
                $header = (string) fread($handle, 4);
                if (strlen($header) !== 4 || $header[0] !== "\xFF") {
                    return false;
                }
                $marker = ord($header[1]);
                $length = (ord($header[2]) << 8 | ord($header[3])) - 2;
                if ($marker === self::START_OF_SCAN) {
                    return $components === 3;
                }
                $content = $length > 0 ? (string) fread($handle, $length) : '';
                if (strlen($content) !== $length) {
                    return false;
                }
                if ($marker > self::APP0 && $marker <= self::APP0 + 15) {
                    return false;
                }
                if ($marker === self::COMMENT && !str_starts_with($content, self::GD_COMMENT)) {
                    return false;
                }
                if ($marker >= 0xC0 && $marker <= 0xCF && !in_array($marker, self::NOT_A_FRAME, true)) {
                    $components = ord($content[5] ?? "\0");
                }
            }
        } finally {
            fclose($handle);
        }
    }

    /**
     * False if the end of the picture is missing, for example after a broken download.
     *
     * Only the part after the headers counts, because a preview picture in them has an end of its own.
     */
    public static function hasEnd(string $path): bool
    {
        $handle = @fopen($path, 'rb');
        if ($handle === false) {
            return false;
        }
        try {
            if (fread($handle, 2) !== "\xFF\xD8") {
                return false;
            }
            do {
                $header = (string) fread($handle, 4);
                if (strlen($header) !== 4) {
                    return false;
                }
                $length = (ord($header[2]) << 8 | ord($header[3])) - 2;
                // GD decides about files with unusual headers.
                if ($header[0] !== "\xFF" || $length < 0) {
                    return true;
                }
                fseek($handle, $length, SEEK_CUR);
            } while (ord($header[1]) !== self::START_OF_SCAN);

            $last = '';
            while (!feof($handle)) {
                $content = $last . fread($handle, 65536);
                if (str_contains($content, "\xFF\xD9")) {
                    return true;
                }
                $last = substr($content, -1);
            }

            return false;
        } finally {
            fclose($handle);
        }
    }

    /**
     * How a camera or phone says the picture has to be turned: 1 to 8, or 1 if it does not say.
     *
     * The Exif extension of PHP is off on the Windows booth.
     */
    public static function getOrientation(string $path): int
    {
        $content = (string) @file_get_contents($path, false, null, 0, 262144);
        if (!str_starts_with($content, "\xFF\xD8")) {
            return 1;
        }
        $offset = 2;
        while (preg_match('/\G\xFF[\xE0-\xEF\xFE]/', $content, $match, 0, $offset) === 1) {
            $length = self::readNumber($content, $offset + 2, 2, false);
            if ($length < 2) {
                break;
            }
            if ($match[0] === "\xFF\xE1" && substr($content, $offset + 4, 6) === "Exif\0\0") {
                return self::readOrientation(substr($content, $offset + 10, $length - 8));
            }
            $offset += 2 + $length;
        }

        return 1;
    }

    private static function readOrientation(string $tiff): int
    {
        $isLittleEndian = str_starts_with($tiff, 'II');
        $directory = self::readNumber($tiff, 4, 4, $isLittleEndian);
        $count = min(200, self::readNumber($tiff, $directory, 2, $isLittleEndian));
        for ($i = 0; $i < $count; $i++) {
            $entry = $directory + 2 + 12 * $i;
            if (self::readNumber($tiff, $entry, 2, $isLittleEndian) === 0x0112) {
                $orientation = self::readNumber($tiff, $entry + 8, 2, $isLittleEndian);

                return $orientation >= 1 && $orientation <= 8 ? $orientation : 1;
            }
        }

        return 1;
    }

    private static function readNumber(string $content, int $offset, int $length, bool $isLittleEndian): int
    {
        $bytes = substr($content, $offset, $length);
        if (strlen($bytes) !== $length) {
            return 0;
        }

        return (int) hexdec(bin2hex($isLittleEndian ? strrev($bytes) : $bytes));
    }
}
