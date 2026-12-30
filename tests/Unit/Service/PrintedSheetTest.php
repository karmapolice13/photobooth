<?php

declare(strict_types=1);

namespace Photobooth\Tests\Unit\Service;

use Photobooth\Collage;
use Photobooth\Configuration\PhotoboothConfiguration;
use Photobooth\Service\StripDesignService;
use Photobooth\Utility\PathUtility;
use Photobooth\Utility\PrintSheetUtility;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Config\Definition\Processor;
use Symfony\Component\Filesystem\Filesystem;

/**
 * Measures the pixels of the finished sheet, from the photo to the file for the printer, for each kind of design and
 * each correction. Photos are green, the artwork is blue, and the date is red.
 */
final class PrintedSheetTest extends TestCase
{
    private const DESIGN = ['offsetX' => 0, 'offsetY' => 0, 'bleedScale' => 100];

    private ?string $previousRoot;
    private string $root;

    protected function setUp(): void
    {
        $this->previousRoot = PathUtility::$rootPathCache;
        $temp = sys_get_temp_dir();
        $this->root = (realpath($temp) ?: $temp) . DIRECTORY_SEPARATOR . 'photobooth-sheet-' . bin2hex(random_bytes(6));
        (new Filesystem())->mirror(__DIR__ . '/../../../resources/fonts', $this->root . '/resources/fonts');
        PathUtility::$rootPathCache = $this->root . DIRECTORY_SEPARATOR;
    }

    protected function tearDown(): void
    {
        Collage::reset();
        PathUtility::$rootPathCache = $this->previousRoot;
        (new Filesystem())->remove($this->root);
    }

    /**
     * @return array<string, array{string, int, int, string, array<string, int|float>, array<string, int|float>, array{int, int, float}}>
     */
    public static function prints(): array
    {
        $kinds = [
            'strip' => ['single-strip', 600, 1800],
            'sheet' => ['two-up-sheet', 1200, 1800],
            'whole print' => ['full-sheet', 1200, 1800],
            'whole print on its side' => ['full-sheet', 1800, 1200],
        ];
        // Settings of the printer, correction of the design, and what must come out
        $corrections = [
            'as it is' => [[], [], [0, 0, 1.0]],
            'both together' => [['offset_x' => 12, 'offset_y' => -20, 'bleed_scale' => 98.0], ['offsetX' => -4, 'offsetY' => 6, 'bleedScale' => 102], [8, -14, 0.9996]],
            'largest' => [['offset_x' => 50, 'offset_y' => 50, 'bleed_scale' => 108.0], ['offsetX' => 40, 'offsetY' => 40, 'bleedScale' => 108], [60, 60, 1.1]],
            'smallest' => [['offset_x' => -50, 'offset_y' => -50, 'bleed_scale' => 95.0], ['offsetX' => -40, 'offsetY' => -40, 'bleedScale' => 95], [-60, -60, 0.94]],
            'opposite' => [['offset_x' => 60, 'offset_y' => -60, 'bleed_scale' => 110.0], ['offsetX' => -60, 'offsetY' => 60, 'bleedScale' => 94], [0, 0, 1.034]],
        ];
        $prints = [];
        foreach ($kinds as $kind => $size) {
            foreach (['overlay', 'underlay'] as $layer) {
                foreach ($corrections as $name => $correction) {
                    $prints[$kind . ', ' . $layer . ', ' . $name] = [...$size, $layer, ...$correction];
                }
            }
        }

        return $prints;
    }

    /**
     * @param array<string, int|float> $printer
     * @param array<string, int|float> $calibration
     * @param array{int, int, float} $expected
     */
    #[DataProvider('prints')]
    public function testPhotosAndDatesAreInTheirPlace(string $mode, int $width, int $height, string $layer, array $printer, array $calibration, array $expected): void
    {
        $halves = $mode === 'two-up-sheet' ? [0, 600] : [0];
        $slot = $mode === 'full-sheet' ? [100, 120, $width - 200, $height - 400] : [80, 200, 440, 700];
        $date = ['x' => 100, 'y' => $height - 160, 'w' => 400, 'h' => 80];
        $this->saveTemplate($width, $height, $layer, array_map(static fn (int $half): array => [$slot[0] + $half, ...array_slice($slot, 1)], $halves));
        $service = new StripDesignService(new NullLogger());
        $design = $service->validate([
            'schemaVersion' => 3,
            'id' => 'a',
            'name' => 'A',
            'shotCount' => 1,
            'sheetMode' => $mode,
            'renderLayer' => $layer,
            'canvas' => ['width' => $width, 'height' => $height],
            'templateImage' => 'template.png',
            'slots' => array_map(static fn (int $half): array => ['index' => 1, 'x' => $slot[0] + $half, 'y' => $slot[1], 'w' => $slot[2], 'h' => $slot[3], 'fit' => 'cover'], $halves),
            'dates' => array_map(static fn (int $half): array => ['x' => $date['x'] + $half, 'font' => 'dosis', 'color' => '#ff0000', 'align' => 'center', 'format' => 'long'] + $date, $halves),
            'printCalibration' => array_replace(self::DESIGN, $calibration),
        ], 'a', $this->root);

        $config = (new Processor())->processConfiguration(new PhotoboothConfiguration(), [[]]);
        $config['collage'] = StripDesignService::applyTo($config['collage'], $design);
        $photo = imagecreatetruecolor(1200, 800);
        imagefill($photo, 0, 0, 0x00C000);
        imagejpeg($photo, $this->root . '/photo.jpg', 100);
        self::assertTrue(Collage::createCollage($config, [$this->root . '/photo.jpg'], $this->root . '/strip.jpg'));
        $strip = self::open($this->root . '/strip.jpg');
        self::assertSame([$width, $height, [300, 300]], [imagesx($strip), imagesy($strip), imageresolution($strip)]);

        // api/print.php turns an upright picture on its side for frames and texts.
        $turned = $width < $height ? imagerotate($strip, 90, 0) : $strip;
        self::assertNotFalse($turned);
        // @phpstan-ignore argument.type
        $sheet = PrintSheetUtility::create($turned, PrintSheetUtility::getCorrection($printer, $design['printCalibration']));
        [$moveX, $moveY, $scale] = $expected;
        if ($mode === 'single-strip') {
            $left = (int) round(600 - 600 * $scale) + $moveX;
            $distance = 600 + $moveX - $left;
            $different = 0;
            for ($x = max(0, $left); $x < min($left + $distance, 1200 - $distance); $x++) {
                for ($y = 0; $y < 1800; $y += 7) {
                    $different += imagecolorat($sheet, $x, $y) === imagecolorat($sheet, $x + $distance, $y) ? 0 : 1;
                }
            }
            self::assertSame(0, $different, 'Both strips have the same pixels');
        }
        imagejpeg($sheet, $this->root . '/sheet.jpg', 100);
        $sheet = self::open($this->root . '/sheet.jpg');
        self::assertSame([1200, 1800, [300, 300]], [imagesx($sheet), imagesy($sheet), imageresolution($sheet)]);

        // A picture on its side stands on its right side on the paper.
        $place = static fn (int $x, int $y, int $w, int $h): array => $width > $height ? [$height - $y - $h, $x, $h, $w] : [$x, $y, $w, $h];
        foreach ($mode === 'full-sheet' ? [0] : [0, 600] as $half) {
            // Half of the sheet or all of it, without the other strip
            $range = $mode === 'full-sheet' ? [0, 1199] : ($half === 0 ? [0, (int) (600 + $moveX - 5)] : [(int) (600 + $moveX + 5), 1199]);
            [$x, $y, $w, $h] = $place(...$slot);
            $isPhoto = static fn (int $r, int $g, int $b): bool => $g > 96 && $r < 96 && $b < 96;
            $middleX = (int) (600 + ($x + $half + $w / 2 - 600) * $scale + $moveX);
            $middleY = (int) (900 + ($y + $h / 2 - 900) * $scale + $moveY);
            [$left, , $right] = self::findArea($sheet, $range, [$middleY, $middleY], $isPhoto);
            [, $top, , $bottom] = self::findArea($sheet, [$middleX, $middleX], [0, 1799], $isPhoto);
            self::assertArea([
                600 + ($x + $half - 600) * $scale + $moveX, 900 + ($y - 900) * $scale + $moveY,
                600 + ($x + $half + $w - 600) * $scale + $moveX - 1, 900 + ($y + $h - 900) * $scale + $moveY - 1,
            ], [$left, $top, $right, $bottom]);

            [$x, $y, $w, $h] = $place(...array_values($date));
            // With some space around it, where no letter may be
            $rows = [max(0, (int) (900 + ($y - 900) * $scale + $moveY) - 30), min(1799, (int) (900 + ($y + $h - 900) * $scale + $moveY) + 30)];
            $letters = self::findArea($sheet, $range, $rows, static fn (int $r, int $g, int $b): bool => $r > 140 && $g < 110);
            self::assertGreaterThanOrEqual(600 + ($x + $half - 600) * $scale + $moveX - 1, $letters[0]);
            self::assertGreaterThanOrEqual(900 + ($y - 900) * $scale + $moveY - 1, $letters[1]);
            self::assertLessThanOrEqual(600 + ($x + $half + $w - 600) * $scale + $moveX + 1, $letters[2]);
            self::assertLessThanOrEqual(900 + ($y + $h - 900) * $scale + $moveY + 1, $letters[3]);
            self::assertEqualsWithDelta(600 + ($x + $half + $w / 2 - 600) * $scale + $moveX, ($letters[0] + $letters[2]) / 2, 14, 'The date is centered');
        }
    }

    /** @param list<list<int>> $slots */
    private function saveTemplate(int $width, int $height, string $layer, array $slots): void
    {
        $template = imagecreatetruecolor(max(1, $width), max(1, $height));
        imagealphablending($template, false);
        imagesavealpha($template, true);
        imagefill($template, 0, 0, 0xB0C8FF);
        foreach ($layer === 'overlay' ? $slots : [] as [$x, $y, $w, $h]) {
            imagefilledrectangle($template, $x, $y, $x + $w - 1, $y + $h - 1, 0x7F000000);
        }
        imagepng($template, $this->root . '/template.png');
    }

    private static function open(string $file): \GdImage
    {
        $image = imagecreatefromjpeg($file);
        self::assertNotFalse($image);

        return $image;
    }

    /**
     * Left, top, right, and bottom edge of all pixels that match
     *
     * @param array{int, int} $columns
     * @param array{int, int} $rows
     * @param \Closure(int, int, int): bool $matches
     * @return array{int, int, int, int}
     */
    private static function findArea(\GdImage $image, array $columns, array $rows, \Closure $matches): array
    {
        $area = [PHP_INT_MAX, PHP_INT_MAX, -1, -1];
        for ($y = $rows[0]; $y <= $rows[1]; $y++) {
            for ($x = $columns[0]; $x <= $columns[1]; $x++) {
                $color = (int) imagecolorat($image, $x, $y);
                if ($matches($color >> 16 & 0xFF, $color >> 8 & 0xFF, $color & 0xFF)) {
                    $area = [min($area[0], $x), min($area[1], $y), max($area[2], $x), max($area[3], $y)];
                }
            }
        }
        self::assertGreaterThan(0, $area[2], 'Nothing was found');

        return $area;
    }

    /**
     * @param array{float|int, float|int, float|int, float|int} $expected
     * @param array{int, int, int, int} $actual
     */
    private static function assertArea(array $expected, array $actual): void
    {
        foreach ([[0, 'left', 1199], [1, 'top', 1799], [2, 'right', 1199], [3, 'bottom', 1799]] as [$index, $side, $end]) {
            // The largest correction moves a part over the edge of the paper.
            self::assertEqualsWithDelta(max(0, min($end, $expected[$index])), $actual[$index], 1.5, 'Photo, ' . $side);
        }
    }
}
