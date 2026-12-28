<?php

declare(strict_types=1);

namespace Photobooth\Tests\Unit\Utility;

use Photobooth\Utility\PrintAlignmentUtility;
use Photobooth\Utility\PrintSheetUtility;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PrintAlignmentUtilityTest extends TestCase
{
    /** @return array<string, array{array<string, mixed>, array<string, float|int>|string}> */
    public static function readings(): array
    {
        $all = static fn (float|int $left, float|int $right, float|int $top, float|int $bottom, array $more = []): array => compact('left', 'right', 'top', 'bottom') + $more;

        return [
            'nothing is cut off' => [$all(0, 0, 0, 0), ['offsetX' => 0, 'offsetY' => 0, 'bleedScale' => 100]],
            'same at all edges' => [$all(1.5, 1.5, 1.5, 1.5), ['offsetX' => 0, 'offsetY' => 0, 'bleedScale' => 97.0]],
            'only moved' => [$all(1.5, 0.5, 0, 2), ['offsetX' => 6, 'offsetY' => -12, 'bleedScale' => 98.0]],
            'the cut is right' => [$all(1, 1, 1, 1, ['cut' => 0.5]), ['offsetX' => 6, 'offsetY' => 0, 'bleedScale' => 97.0]],
            'the cut is in the middle' => [$all(1, 0, 0, 0, ['cut' => 0]), ['offsetX' => 0, 'offsetY' => 0, 'bleedScale' => 98.0]],
            'white' => [$all(1, 1, 1, 1, ['whiteBorder' => true]), PrintAlignmentUtility::WHITE_BORDER],
            'negative' => [$all(1, -0.5, 1, 1), PrintAlignmentUtility::WHITE_BORDER],
            'too much' => [$all(4, 4, 1, 1), PrintAlignmentUtility::TOO_FAR],
            'not on the sheet' => [$all(8.5, 0, 0, 0), PrintAlignmentUtility::INVALID],
            'not a number' => [$all(NAN, 0, 0, 0), PrintAlignmentUtility::INVALID],
            'missing' => [['left' => 1], PrintAlignmentUtility::INVALID],
            'cut far away' => [$all(0, 0, 0, 0, ['cut' => 5]), PrintAlignmentUtility::INVALID],
        ];
    }

    /**
     * @param array<string, mixed> $reading
     * @param array<string, float|int>|string $expected
     */
    #[DataProvider('readings')]
    public function testMeasure(array $reading, array|string $expected): void
    {
        $result = PrintAlignmentUtility::measure($reading);
        if (is_array($expected)) {
            self::assertIsArray($result);
            self::assertEqualsWithDelta($expected, $result, 0.11);
        } else {
            self::assertSame($expected, $result);
        }
    }

    /**
     * A printer that cuts off a part: what staff read on the test sheet brings the whole picture back on the paper.
     */
    public function testTheCorrectionShowsTheWholePicture(): void
    {
        $sheet = PrintAlignmentUtility::createTestSheet();
        self::assertSame([1200, 1800, [300, 300]], [imagesx($sheet), imagesy($sheet), imageresolution($sheet)]);
        $cutOff = ['left' => 14, 'right' => 27, 'top' => 9, 'bottom' => 30];
        $reading = [];
        // The first line that is still there, on the row or column of its number
        foreach ($cutOff as $edge => $pixels) {
            for ($number = 0; !isset($reading[$edge]); $number++) {
                $line = (int) round($number * 0.5 / 25.4 * 300);
                $place = in_array($edge, ['left', 'right'], true) ? 330 + $number * 58 + 5 : 50 + $number * 58 + 5;
                [$x, $y] = match ($edge) {
                    'left' => [$line + 1, $place],
                    'right' => [1198 - $line, $place],
                    'top' => [$place, $line + 1],
                    'bottom' => [$place, 1798 - $line],
                };
                self::assertSame(0x1E1E1E, imagecolorat($sheet, $x, $y), $edge . ' ' . $number);
                if ($line >= $pixels) {
                    $reading[$edge] = $number * 0.5;
                }
            }
        }
        $values = PrintAlignmentUtility::measure($reading);
        self::assertIsArray($values);

        $picture = imagecreatetruecolor(1200, 1800);
        imagefill($picture, 0, 0, 0xFF0000);
        imagefilledrectangle($picture, 3, 3, 1196, 1796, 0x0000FF);
        $print = PrintSheetUtility::create($picture, $values + ['edgeFill' => true]);
        // The red border is on the paper at all four edges.
        self::assertGreaterThan(150, imagecolorat($print, 14, 900) >> 16);
        self::assertGreaterThan(150, imagecolorat($print, 1199 - 27, 900) >> 16);
        self::assertGreaterThan(150, imagecolorat($print, 600, 9) >> 16);
        self::assertGreaterThan(150, imagecolorat($print, 600, 1799 - 30) >> 16);
    }
}
