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
}
