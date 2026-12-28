<?php

declare(strict_types=1);

namespace Photobooth\Utility;

use GdImage;

/**
 * Joins pictures to one moving GIF that repeats without an end.
 *
 * PHP writes only single GIF pictures. So it does the hard part, the colors and the compression, and this
 * class puts the pictures one after another into one file. Every picture keeps its own colors.
 */
final class AnimatedGif
{
    private string $content = '';
    private int $width = 0;
    private int $height = 0;

    /**
     * @param int $delay Time of each picture in 1/100 seconds
     */
    public function __construct(private readonly int $delay)
    {
        if ($delay < 2 || $delay > 65535) {
            // Browsers slow down anything that is faster.
            throw new \InvalidArgumentException('The time of a picture is not valid.');
        }
    }

    /**
     * Adds a picture. All of them need the same size. The picture is not changed.
     *
     * @param int $colors 2 to 256
     * @param bool $dither Mixes dots of two colors, so soft shades such as skin get no visible steps
     */
    public function add(GdImage $picture, int $colors = 256, bool $dither = true): void
    {
        $width = imagesx($picture);
        $height = imagesy($picture);
        if ($this->content !== '' && ($width !== $this->width || $height !== $this->height)) {
            throw new \InvalidArgumentException('All pictures of a GIF need the same size.');
        }
        if ($width > 65535 || $height > 65535) {
            throw new \InvalidArgumentException('The picture is too large for a GIF.');
        }
        $copy = imagecreatetruecolor($width, $height);
        imagecopy($copy, $picture, 0, 0, 0, 0, $width, $height);
        imagetruecolortopalette($copy, $dither, max(2, min(256, $colors)));
        imageinterlace($copy, false);
        ob_start();
        $isWritten = imagegif($copy);
        $gif = (string) ob_get_clean();
        if (!$isWritten) {
            throw new \RuntimeException('A picture of the GIF could not be written.');
        }

        [$colorTable, $colorBits, $data] = self::split($gif);
        $this->content .= "\x21\xF9\x04\x04" . pack('v', $this->delay) . "\x00\x00"
            . "\x2C" . pack('v4', 0, 0, $width, $height) . pack('C', 0x80 | $colorBits) . $colorTable
            . $data;
        $this->width = $width;
        $this->height = $height;
    }

    /**
     * Size of the file so far
     */
    public function getSize(): int
    {
        return strlen($this->content) + 33;
    }

    public function getContent(): string
    {
        if ($this->content === '') {
            throw new \LogicException('A GIF needs a picture.');
        }

        // Without a color table for all pictures. The loop has no end with the number 0.
        return 'GIF89a' . pack('v2', $this->width, $this->height) . "\x70\x00\x00"
            . "\x21\xFF\x0BNETSCAPE2.0\x03\x01\x00\x00\x00"
            . $this->content
            . "\x3B";
    }

    /**
     * Takes the colors and the compressed picture out of a GIF with one picture.
     *
     * @return array{string, int, string} Color table, its size as in the file, and the data with all its blocks
     */
    private static function split(string $gif): array
    {
        $byte = static fn (int $position): int => isset($gif[$position])
            ? ord($gif[$position])
            : throw new \RuntimeException('The GIF ends too early.');
        if (preg_match('/^GIF8[79]a/', $gif) !== 1) {
            throw new \RuntimeException('This is not a GIF.');
        }
        $colorBits = $byte(10) & 7;
        $hasColors = ($byte(10) & 0x80) !== 0;
        $position = 13;
        $colorTable = '';
        if ($hasColors) {
            $colorTable = substr($gif, 13, 3 * 2 ** ($colorBits + 1));
            $position += strlen($colorTable);
        }
        $skipBlocks = static function (int $position) use ($byte): int {
            while (($length = $byte($position)) !== 0) {
                $position += $length + 1;
            }

            return $position + 1;
        };
        while ($byte($position) === 0x21) {
            $position = $skipBlocks($position + 2);
        }
        if ($byte($position) !== 0x2C) {
            throw new \RuntimeException('The GIF has no picture.');
        }
        $flags = $byte($position + 9);
        $position += 10;
        if (($flags & 0x80) !== 0) {
            $colorBits = $flags & 7;
            $colorTable = substr($gif, $position, 3 * 2 ** ($colorBits + 1));
            $position += strlen($colorTable);
        }
        // The first byte is the size of the codes, then come blocks of up to 255 bytes, and an empty one.
        $end = $skipBlocks($position + 1);
        if ($colorTable === '' || $end > strlen($gif)) {
            throw new \RuntimeException('The GIF is not complete.');
        }

        return [$colorTable, $colorBits, substr($gif, $position, $end - $position)];
    }
}
