<?php

declare(strict_types=1);

namespace Photobooth\Tests\Unit;

/**
 * Draws sheets like the ones of Canva: with empty photo frames that show sky and hills.
 */
final class CanvaSheet
{
    /** Three frames in the left half, and three in the right one that is a bit closer than 600 px */
    public const FRAMES = [
        [65, 120, 505, 415], [65, 596, 505, 416], [65, 1072, 505, 416],
        [655, 120, 505, 415], [655, 596, 505, 416], [655, 1072, 505, 416],
    ];

    /**
     * @param list<array{int, int, int, int}> $frames x, y, w, h
     */
    public static function draw(array $frames = self::FRAMES, int $color = 0x7A1F2B, int $radius = 24): \GdImage
    {
        $sheet = imagecreatetruecolor(1200, 1800);
        imagefill($sheet, 0, 0, $color);
        // Any artwork around the frames
        for ($y = 10; $y < 1800; $y += 90) {
            imagefilledellipse($sheet, 20, $y, 30, 30, 0xF0C060);
            imagefilledellipse($sheet, 1180, $y, 30, 30, 0xF0C060);
        }
        foreach ($frames as [$x, $y, $w, $h]) {
            self::drawFrame($sheet, $x, $y, $w, $h, $radius);
        }

        return $sheet;
    }

    /**
     * Drawn four times as large, so the round corners get soft edges.
     */
    private static function drawFrame(\GdImage $sheet, int $x, int $y, int $w, int $h, int $radius): void
    {
        [$width, $height] = [max(1, $w * 4), max(1, $h * 4)];
        $large = imagecreatetruecolor($width, $height);
        for ($row = 0; $row < $height; $row++) {
            $part = min(1, $row / ($height * 0.75));
            imageline($large, 0, $row, $width, $row, self::mix([197, 235, 255], [237, 251, 254], $part));
        }
        imagefilledellipse($large, intdiv($width, 3), intdiv($height, 4), intdiv($width, 4), intdiv($height, 10), 0xFFFFFF);
        // A light hill on the left, and a dark one over the whole width
        imagefilledellipse($large, (int) ($width * 0.25), (int) ($height * 0.9), $width, (int) ($height * 0.45), 0xC5E082);
        for ($column = 0; $column < $width; $column++) {
            $hill = (int) ($height * (0.78 + 0.05 * cos($column / $width * 9)));
            imageline($large, $column, $hill, $column, $height, 0x88A201);
        }

        // The corners show what is on the sheet.
        $under = imagecreatetruecolor($width, $height);
        imagecopyresampled($under, $sheet, 0, 0, $x, $y, $width, $height, $w, $h);
        $r = $radius * 4;
        for ($row = 0; $row < $r; $row++) {
            $gap = (int) round($r - sqrt($r * $r - ($r - $row - 0.5) ** 2));
            foreach ([$row, $height - 1 - $row] as $line) {
                imagecopy($large, $under, 0, $line, 0, $line, $gap, 1);
                imagecopy($large, $under, $width - $gap, $line, $width - $gap, $line, $gap, 1);
            }
        }
        imagecopyresampled($sheet, $large, $x, $y, 0, 0, $w, $h, $width, $height);
    }

    /**
     * @param array{int, int, int} $from
     * @param array{int, int, int} $to
     */
    private static function mix(array $from, array $to, float $part): int
    {
        $color = 0;
        foreach ($from as $channel => $value) {
            $color = ($color << 8) | (int) round($value + ($to[$channel] - $value) * $part);
        }

        return $color;
    }
}
