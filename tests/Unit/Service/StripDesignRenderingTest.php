<?php

declare(strict_types=1);

namespace Photobooth\Tests\Unit\Service;

use Photobooth\Collage;
use Photobooth\Configuration\PhotoboothConfiguration;
use Photobooth\Enum\ImageFilterEnum;
use Photobooth\Exception\StripDesignException;
use Photobooth\Factory\CollageConfigFactory;
use Photobooth\Service\StripDesignService;
use Photobooth\Utility\PathUtility;
use Photobooth\Utility\StripTemplateUtility;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Config\Definition\Processor;
use Symfony\Component\Filesystem\Filesystem;

/**
 * Rules and drawing of strip designs with version 2.
 *
 * The sample photo tells in its colors where a pixel comes from: red grows from left to right,
 * green from top to bottom, and blue is the number of the photo.
 */
final class StripDesignRenderingTest extends TestCase
{
    private const RED_HALF = 0xB02020;
    private const BLUE_HALF = 0x2040A0;

    private ?string $previousRoot;
    private string $root;
    private StripDesignService $service;

    protected function setUp(): void
    {
        $this->previousRoot = PathUtility::$rootPathCache;
        $temp = sys_get_temp_dir();
        $this->root = (realpath($temp) ?: $temp) . DIRECTORY_SEPARATOR . 'photobooth-render-' . bin2hex(random_bytes(6));
        mkdir($this->root, 0700, true);
        PathUtility::$rootPathCache = $this->root . DIRECTORY_SEPARATOR;
        $this->service = new StripDesignService(new NullLogger());
    }

    protected function tearDown(): void
    {
        Collage::reset();
        PathUtility::$rootPathCache = $this->previousRoot;
        (new Filesystem())->remove($this->root);
    }

    /**
     * @param array<string, mixed> $changes
     * @return array<string, mixed>
     */
    private function sheet(array $changes = []): array
    {
        $template = imagecreatetruecolor(1200, 1800);
        imagefilledrectangle($template, 0, 0, 599, 1799, self::RED_HALF);
        imagefilledrectangle($template, 600, 0, 1199, 1799, self::BLUE_HALF);
        imagepng($template, $this->root . '/template.png');

        return array_filter(array_replace([
            'schemaVersion' => 2,
            'id' => 'a',
            'name' => 'A',
            'shotCount' => 2,
            'sheetMode' => 'two-up-sheet',
            'renderLayer' => 'underlay',
            'canvas' => ['width' => 1200, 'height' => 1800],
            'templateImage' => 'template.png',
            'slots' => [
                ['index' => 1, 'x' => 100, 'y' => 100, 'w' => 400, 'h' => 600, 'fit' => 'cover'],
                ['index' => 2, 'x' => 100, 'y' => 900, 'w' => 400, 'h' => 600, 'fit' => 'cover'],
                ['index' => 1, 'x' => 700, 'y' => 100, 'w' => 400, 'h' => 600, 'fit' => 'cover'],
                ['index' => 2, 'x' => 700, 'y' => 900, 'w' => 400, 'h' => 600, 'fit' => 'cover'],
            ],
        ], $changes), static fn (mixed $value): bool => $value !== null);
    }

    /**
     * A strip with one photo in a slot of 400 x 600 at 100 x 100.
     *
     * @param array<string, mixed> $slot
     * @return array<string, mixed>
     */
    private static function strip(array $slot = []): array
    {
        return [
            'schemaVersion' => 2,
            'id' => 'a',
            'name' => 'A',
            'shotCount' => 1,
            'sheetMode' => 'single-strip',
            'renderLayer' => 'overlay',
            'canvas' => ['width' => 600, 'height' => 1800],
            'slots' => [array_replace(['index' => 1, 'x' => 100, 'y' => 100, 'w' => 400, 'h' => 600, 'fit' => 'cover'], $slot)],
        ];
    }

    private static function photo(int $number, int $width = 1200, int $height = 900): \GdImage
    {
        $photo = imagecreatetruecolor(max(1, $width), max(1, $height));
        for ($x = 0; $x < 256; $x++) {
            for ($y = 0; $y < 256; $y++) {
                imagefilledrectangle($photo, intdiv($x * $width + 255, 256), intdiv($y * $height + 255, 256), intdiv(($x + 1) * $width - 1, 256), intdiv(($y + 1) * $height - 1, 256), $x << 16 | $y << 8 | $number * 20);
            }
        }

        return $photo;
    }

    /**
     * @param array<string, mixed> $data
     * @param array<string, mixed> $settings
     * @param list<\GdImage>|null $photos
     */
    private function draw(array $data, array $settings = [], ?ImageFilterEnum $filter = null, ?array $photos = null): \GdImage
    {
        $config = $this->config($data, $settings);
        $photos ??= array_map(self::photo(...), range(1, $data['shotCount']));
        $rendered = Collage::renderCollagePreview($config, $photos, $filter, CollageConfigFactory::fromConfig($config));
        self::assertNotFalse($rendered);

        return $rendered[0];
    }

    /**
     * @param array<string, mixed> $data
     * @param array<string, mixed> $settings
     * @return array<string, mixed>
     */
    private function config(array $data, array $settings = []): array
    {
        $config = array_replace_recursive((new Processor())->processConfiguration(new PhotoboothConfiguration(), [[]]), $settings);
        $config['collage'] = StripDesignService::applyTo($config['collage'], $this->service->validate($data, 'a', $this->root));

        return $config;
    }

    /**
     * @return array{float, float, int} Place in the photo from 0 to 1, and its number
     */
    private static function origin(\GdImage $image, int $x, int $y): array
    {
        $color = (int) imagecolorat($image, $x, $y);

        return [(($color >> 16 & 0xFF) + 0.5) / 256, (($color >> 8 & 0xFF) + 0.5) / 256, (int) round(($color & 0xFF) / 20)];
    }

    private static function assertColor(int $expected, \GdImage $image, int $x, int $y, string $message = ''): void
    {
        self::assertSame(sprintf('%06X', $expected), sprintf('%06X', (int) imagecolorat($image, $x, $y) & 0xFFFFFF), $message . ' at ' . $x . ' x ' . $y);
    }

    private static function countDifferences(\GdImage $a, \GdImage $b): int
    {
        self::assertSame([imagesx($a), imagesy($a)], [imagesx($b), imagesy($b)]);
        $different = 0;
        for ($y = 0; $y < imagesy($a); $y++) {
            for ($x = 0; $x < imagesx($a); $x++) {
                $different += imagecolorat($a, $x, $y) === imagecolorat($b, $x, $y) ? 0 : 1;
            }
        }

        return $different;
    }

    /**
     * @return array<string, array{array<string, mixed>, string}>
     */
    public static function brokenDesigns(): array
    {
        $slot = ['index' => 1, 'x' => 100, 'y' => 100, 'w' => 400, 'h' => 600, 'fit' => 'cover'];
        $with = static fn (array $changes): array => ['shotCount' => 1, 'slots' => [array_replace($slot, $changes)]];

        return [
            'no sheetMode' => [['sheetMode' => null], 'sheetMode is missing'],
            'other sheetMode' => [['sheetMode' => 'sheet'], 'sheetMode must'],
            'no renderLayer' => [['renderLayer' => null], 'renderLayer is missing'],
            'other renderLayer' => [['renderLayer' => 'both'], 'renderLayer must'],
            'canvas of a strip' => [['canvas' => ['width' => 600, 'height' => 1800]], 'canvas must be 1200 x 1800'],
            'canvas of a sheet' => [['sheetMode' => 'single-strip'], 'canvas must be 600 x 1800'],
            'underlay without a picture' => [['templateImage' => null], 'templateImage is missing'],
            'old name of the picture' => [['overlayPng' => 'template.png'], 'Unknown field: overlayPng'],
            'other picture type' => [['templateImage' => 'template.gif'], 'PNG or JPG'],
            'picture in another folder' => [['templateImage' => '../template.png'], 'same folder'],
            'overlay as JPG' => [['renderLayer' => 'overlay', 'templateImage' => 'template.jpg'], 'PNG file'],
            'overlay without holes' => [['renderLayer' => 'overlay'], 'not transparent where photo 1 shows'],
            'no slots' => [['slots' => []], '1 to 12'],
            '13 slots' => [['shotCount' => 1, 'slots' => array_fill(0, 13, $slot)], '1 to 12'],
            'photo 2 is never used' => [['slots' => [$slot, $slot]], 'at least once'],
            'photo 3 of 2' => [['slots' => [$slot, ['index' => 3] + $slot]], 'from 1 to shotCount'],
            'across the cut' => [$with(['x' => 201]), 'cross the cut'],
            'one pixel across the cut' => [$with(['x' => 599]), 'cross the cut'],
            'small zoom' => [$with(['zoom' => 0.9]), 'zoom from 1 to 4'],
            'large zoom' => [$with(['zoom' => 4.01]), 'zoom'],
            'zoom as text' => [$with(['zoom' => '2']), 'zoom'],
            'zoom is not a number' => [$with(['zoom' => NAN]), 'zoom'],
            'panX' => [$with(['panX' => -101]), 'panX from -100 to 100'],
            'panY' => [$with(['panY' => 100.5]), 'panY'],
            'rotation' => [$with(['rotation' => 181]), 'rotation from -180 to 180'],
            'flip' => [$with(['flip' => 'flip-both']), 'flip'],
            'flip as true' => [$with(['flip' => true]), 'flip'],
            'filter' => [$with(['filter' => 'unknown']), 'filter'],
            'filter as list' => [$with(['filter' => ['sepia-dark']]), 'filter'],
            'typing mistake in a slot' => [$with(['pan' => 1]), 'Unknown field: slots.pan'],
        ];
    }

    /**
     * @param array<string, mixed> $changes
     */
    #[DataProvider('brokenDesigns')]
    public function testRulesOfVersion2(array $changes, string $reason): void
    {
        $data = $this->sheet($changes);
        $this->expectException(StripDesignException::class);
        $this->expectExceptionMessage($reason);
        $this->service->validate($data, 'a', $this->root);
    }

    /** @return array<string, array{array<string, mixed>, string}> */
    public static function brokenNewFields(): array
    {
        $slots = [
            ['index' => 1, 'x' => 0, 'y' => 0, 'w' => 500, 'h' => 500, 'fit' => 'cover', 'id' => 'a', 'linkedSlotId' => 'b'],
            ['index' => 1, 'x' => 600, 'y' => 0, 'w' => 500, 'h' => 500, 'fit' => 'cover', 'id' => 'b', 'linkedSlotId' => 'a'],
            ['index' => 2, 'x' => 600, 'y' => 600, 'w' => 500, 'h' => 500, 'fit' => 'cover', 'id' => 'c'],
        ];
        $with = static fn (int $number, array $changes): array => ['slots' => array_replace($slots, [$number => array_replace($slots[$number], $changes)])];

        return [
            'unknown link' => [$with(0, ['linkedSlotId' => 'x']), 'links back'],
            'one way' => [$with(1, ['linkedSlotId' => null]), 'links back'],
            'to itself' => [$with(0, ['linkedSlotId' => 'a']), 'different halves'],
            'without an ID' => [$with(0, ['id' => null]), 'links back'],
            'same ID' => [$with(2, ['id' => 'a']), 'different'],
            'ID with a space' => [$with(2, ['id' => 'a b']), '1 to 20'],
            'long ID' => [$with(2, ['id' => str_repeat('a', 21)]), '1 to 20'],
            'ID is a number' => [$with(2, ['id' => 5]), 'must be text'],
            'same half' => [$with(1, ['x' => 0, 'y' => 600]), 'different halves'],
            'other photo' => [['slots' => [['index' => 2] + $slots[0], $slots[1]]], 'same index'],
            'safe zone' => [['cutGuide' => ['safeZone' => 121]], 'safeZone'],
            'safe zone as text' => [['cutGuide' => 'x'], 'cutGuide'],
            'unknown guide' => [['cutGuide' => ['x' => 600]], 'cutGuide'],
            'offset' => [['printCalibration' => ['offsetX' => 61]], 'printCalibration'],
            'half pixel' => [['printCalibration' => ['offsetY' => 0.5]], 'printCalibration'],
            'scale' => [['printCalibration' => ['bleedScale' => 93.9]], 'printCalibration'],
            'scale as text' => [['printCalibration' => ['bleedScale' => '100']], 'printCalibration'],
        ];
    }

    /**
     * @param array<string, mixed> $changes
     */
    #[DataProvider('brokenNewFields')]
    public function testRulesOfVersion3(array $changes, string $reason): void
    {
        $data = $this->sheet($changes + ['schemaVersion' => 3]);
        $this->expectException(StripDesignException::class);
        $this->expectExceptionMessage($reason);
        $this->service->validate($data, 'a', $this->root);
    }

    public function testVersion2HasNoNewFields(): void
    {
        foreach ([['cutGuide' => ['safeZone' => 24]], ['printCalibration' => ['offsetX' => 1]]] as $changes) {
            try {
                $this->service->validate($this->sheet($changes), 'a', $this->root);
                self::fail('Not refused');
            } catch (StripDesignException $e) {
                self::assertStringContainsString((string) array_key_first($changes), $e->getMessage());
            }
        }
    }

    public function testSlotsMayTouchTheCutAndUseTheLimits(): void
    {
        $slots = [
            ['index' => 2, 'x' => 600, 'y' => 0, 'w' => 600, 'h' => 1800, 'fit' => 'cover', 'zoom' => 4, 'panX' => -100, 'panY' => 100, 'rotation' => -180, 'flip' => 'both', 'filter' => 'plain'],
            ['index' => 1, 'x' => 0, 'y' => 0, 'w' => 600, 'h' => 900, 'fit' => 'contain', 'zoom' => 1.5, 'rotation' => 180],
            ['index' => 1, 'x' => 550, 'y' => 1750, 'w' => 50, 'h' => 50, 'fit' => 'cover'],
        ];
        $design = $this->service->validate($this->sheet(['slots' => $slots]), 'a', $this->root);

        self::assertSame([1, 1, 2], array_column($design['slots'], 'index'));
        self::assertSame([0, 550, 600], array_column($design['slots'], 'x'), 'Slots with the same photo keep their order');
        self::assertSame($slots[0] + StripDesignService::SLOT_LINKS, $design['slots'][2]);
        self::assertSame(['zoom' => 1.5, 'panX' => 0, 'panY' => 0, 'rotation' => 180, 'flip' => 'none', 'filter' => null], array_slice($design['slots'][0], 6, 6));
        self::assertSame(2, StripDesignService::applyTo([], $design)['limit']);
        // Reading what was written gives the same design.
        self::assertSame(['schemaVersion' => 3] + $design, ['schemaVersion' => 3] + $this->service->validate(json_decode((string) json_encode(StripDesignService::toData($design, true)), true), 'a', $this->root));
    }

    public function testBothHalvesOfASheetShowTheSamePhotosOnTheirOwnArtwork(): void
    {
        $sheet = $this->draw($this->sheet());

        self::assertSame([1200, 1800], [imagesx($sheet), imagesy($sheet)]);
        foreach ([[0, 0], [599, 1799], [99, 300], [300, 700], [500, 1000]] as [$x, $y]) {
            self::assertColor(self::RED_HALF, $sheet, $x, $y);
        }
        foreach ([[600, 0], [1199, 1799], [699, 300], [900, 700], [1100, 1000]] as [$x, $y]) {
            self::assertColor(self::BLUE_HALF, $sheet, $x, $y);
        }
        self::assertSame(1, self::origin($sheet, 300, 400)[2]);
        self::assertSame(2, self::origin($sheet, 300, 1200)[2]);
        for ($y = 100; $y < 700; $y += 3) {
            for ($x = 100; $x < 500; $x += 3) {
                self::assertSame(imagecolorat($sheet, $x, $y), imagecolorat($sheet, $x + 600, $y));
                self::assertSame(imagecolorat($sheet, $x, $y + 800), imagecolorat($sheet, $x + 600, $y + 800));
            }
        }
    }

    public function testHalvesMayBeDifferent(): void
    {
        $sheet = $this->draw($this->sheet(['slots' => [
            ['index' => 1, 'x' => 100, 'y' => 100, 'w' => 400, 'h' => 600, 'fit' => 'cover'],
            ['index' => 2, 'x' => 700, 'y' => 100, 'w' => 400, 'h' => 300, 'fit' => 'cover'],
            ['index' => 1, 'x' => 700, 'y' => 500, 'w' => 400, 'h' => 300, 'fit' => 'cover', 'flip' => 'horizontal'],
        ]]));

        self::assertSame([1, 2, 1], [self::origin($sheet, 300, 400)[2], self::origin($sheet, 900, 250)[2], self::origin($sheet, 900, 650)[2]]);
        self::assertGreaterThan(0.9, self::origin($sheet, 705, 650)[0]);
        self::assertColor(self::BLUE_HALF, $sheet, 900, 450);
        self::assertColor(self::RED_HALF, $sheet, 300, 1200);
    }

    public function testOverlayIsOnTopAndUnderlayIsBehindThePhotos(): void
    {
        $data = $this->sheet();
        $overlay = StripTemplateUtility::prepareForCutting(imagecreatefrompng($this->root . '/template.png') ?: self::photo(1));
        foreach ($data['slots'] as $slot) {
            StripTemplateUtility::cutBox($overlay, ['x' => $slot['x'] + 20, 'y' => $slot['y'] + 20, 'w' => $slot['w'] - 40, 'h' => $slot['h'] - 40], 30);
        }
        StripTemplateUtility::savePng($overlay, $this->root . '/holes.png');

        $top = $this->draw(['renderLayer' => 'overlay', 'templateImage' => 'holes.png'] + $data);
        self::assertColor(self::RED_HALF, $top, 110, 300);
        self::assertColor(self::BLUE_HALF, $top, 722, 122, 'Round corner');
        self::assertSame(1, self::origin($top, 900, 400)[2]);

        // The same picture as an underlay: photos cover it, and holes elsewhere would be white.
        StripTemplateUtility::cutBox($overlay, ['x' => 0, 'y' => 1600, 'w' => 600, 'h' => 200], 0);
        StripTemplateUtility::savePng($overlay, $this->root . '/holes.png');
        $below = $this->draw(['templateImage' => 'holes.png'] + $data);
        self::assertSame(1, self::origin($below, 101, 300)[2]);
        self::assertColor(0xFFFFFF, $below, 300, 1700);
        self::assertColor(self::BLUE_HALF, $below, 900, 1700);
    }

    public function testJpgWorksAsAnUnderlay(): void
    {
        $data = $this->sheet(['templateImage' => 'photo.JPG']);
        imagejpeg(imagecreatefrompng($this->root . '/template.png') ?: self::photo(1), $this->root . '/photo.JPG', 100);
        $sheet = $this->draw($data);
        self::assertEqualsWithDelta(0xB0, imagecolorat($sheet, 50, 50) >> 16 & 0xFF, 3);
        self::assertEqualsWithDelta(0xA0, imagecolorat($sheet, 1150, 50) & 0xFF, 3);
        self::assertSame(2, self::origin($sheet, 900, 1200)[2]);
    }

    /**
     * Where three points of the slot come from. The slot is 2:3 and the photo 4:3, so cover shows half of its width.
     *
     * @return array<string, array{array<string, mixed>, array<string, string>, array{float, float}, array{float, float}, array{float, float}}>
     */
    public static function photoSettings(): array
    {
        // Settings of the slot, settings of the camera, top left, center, bottom right
        return [
            'cover' => [[], [], [0.25, 0], [0.5, 0.5], [0.75, 1]],
            'left edge' => [['panX' => -100], [], [0, 0], [0.25, 0.5], [0.5, 1]],
            'right edge' => [['panX' => 100], [], [0.5, 0], [0.75, 0.5], [1, 1]],
            'half way' => [['panX' => 50], [], [0.375, 0], [0.625, 0.5], [0.875, 1]],
            'nothing is cut off at the top' => [['panY' => -100], [], [0.25, 0], [0.5, 0.5], [0.75, 1]],
            'zoom' => [['zoom' => 2], [], [0.375, 0.25], [0.5, 0.5], [0.625, 0.75]],
            'zoom to a corner' => [['zoom' => 2, 'panX' => 100, 'panY' => 100], [], [0.75, 0.5], [0.875, 0.75], [1, 1]],
            'mirrored' => [['flip' => 'horizontal'], [], [0.75, 0], [0.5, 0.5], [0.25, 1]],
            'upside down' => [['flip' => 'vertical'], [], [0.25, 1], [0.5, 0.5], [0.75, 0]],
            'both' => [['flip' => 'both'], [], [0.75, 1], [0.5, 0.5], [0.25, 0]],
            'pan is what is seen after the flip' => [['flip' => 'horizontal', 'panX' => -100], [], [1, 0], [0.75, 0.5], [0.5, 1]],
            'camera flips as well' => [['flip' => 'horizontal', 'panX' => -100], ['flip' => 'flip-horizontal'], [0, 0], [0.25, 0.5], [0.5, 1]],
            'camera flips' => [['panX' => -100], ['flip' => 'flip-both'], [1, 1], [0.75, 0.5], [0.5, 0]],
            // A quarter to the right: the left edge of the photo is on top. Now 800 of 900 px of the height are seen.
            'turned to the right' => [['rotation' => 90], [], [0, 0.944], [0.5, 0.5], [1, 0.056]],
            'turned to the left' => [['rotation' => -90, 'panY' => -100], [], [1, 0], [0.5, 0.444], [0, 0.889]],
            'half a turn' => [['rotation' => 180, 'panX' => -100], [], [0.5, 1], [0.25, 0.5], [0, 0]],
            'camera on its side' => [[], ['rotation' => '90'], [1, 0.056], [0.5, 0.5], [0, 0.944]],
            'camera on its other side' => [[], ['rotation' => '270'], [0, 0.944], [0.5, 0.5], [1, 0.056]],
            'camera upside down' => [['panX' => -100], ['rotation' => '180'], [1, 1], [0.75, 0.5], [0.5, 0]],
        ];
    }

    /**
     * @param array<string, mixed> $slot
     * @param array<string, string> $camera
     * @param array{float, float} $topLeft
     * @param array{float, float} $center
     * @param array{float, float} $bottomRight
     */
    #[DataProvider('photoSettings')]
    public function testPhotoSettings(array $slot, array $camera, array $topLeft, array $center, array $bottomRight): void
    {
        $strip = $this->draw(self::strip($slot), ['picture' => $camera]);
        foreach ([[101, 101, $topLeft], [300, 400, $center], [498, 698, $bottomRight]] as [$x, $y, $expected]) {
            $origin = self::origin($strip, $x, $y);
            self::assertEqualsWithDelta($expected[0], $origin[0], 0.01, 'Left to right at ' . $x);
            self::assertEqualsWithDelta($expected[1], $origin[1], 0.01, 'Top to bottom at ' . $y);
        }
        // Only the slot is changed.
        foreach ([[99, 400], [500, 400], [300, 99], [300, 700]] as [$x, $y]) {
            self::assertColor(0xFFFFFF, $strip, $x, $y);
        }
    }

    public function testCoverNeverLeavesAGap(): void
    {
        $photo = imagecreatetruecolor(1600, 900);
        imagefill($photo, 0, 0, 0x204060);
        foreach ([1, 7.5, 45, 60, 89, 91, 135, 179, -1, -30, -100, -179.5] as $rotation) {
            foreach ([[1, 0, 0], [1, 100, -100], [1.7, -100, 100], [4, 100, 100]] as [$zoom, $panX, $panY]) {
                $strip = $this->draw(self::strip(['rotation' => $rotation, 'zoom' => $zoom, 'panX' => $panX, 'panY' => $panY]), [], null, [$photo]);
                for ($i = 0; $i < 600; $i++) {
                    $x = 100 + intdiv($i * 399, 599);
                    foreach ([[$x, 100], [$x, 699], [100, 100 + $i], [499, 100 + $i]] as [$px, $py]) {
                        if (imagecolorat($strip, $px, $py) !== 0x204060) {
                            self::assertColor(0x204060, $strip, $px, $py, $rotation . ' degrees, zoom ' . $zoom);
                        }
                    }
                }
                self::assertColor(0xFFFFFF, $strip, 99, 400);
                self::assertColor(0xFFFFFF, $strip, 500, 400);
            }
        }
        $this->addToAssertionCount(1);
    }

    public function testRotationIsClockwiseAroundTheCenter(): void
    {
        $strip = $this->draw(self::strip(['rotation' => 30]));
        [$u, $v] = self::origin($strip, 300, 400);
        self::assertEqualsWithDelta(0.5, $u, 0.01);
        self::assertEqualsWithDelta(0.5, $v, 0.01);
        // 150 px to the right of the center in the photo is now 150 px to the lower right.
        [$right, $level] = self::origin($strip, 300 + 130, 400 + 75);
        self::assertGreaterThan(0.6, $right);
        self::assertEqualsWithDelta(0.5, $level, 0.01);
    }

    public function testContainShowsTheWholePhotoOnWhite(): void
    {
        // 400 x 300 of 400 x 600
        $strip = $this->draw(self::strip(['fit' => 'contain']));
        self::assertColor(0xFFFFFF, $strip, 300, 249);
        self::assertColor(0xFFFFFF, $strip, 300, 550);
        self::assertEqualsWithDelta(0, self::origin($strip, 100, 250)[0], 0.01);
        self::assertEqualsWithDelta(1, self::origin($strip, 499, 549)[0], 0.01);
        self::assertEqualsWithDelta(1, self::origin($strip, 499, 549)[1], 0.01);

        // Turned, it is smaller, so that no corner is cut off.
        $strip = $this->draw(self::strip(['fit' => 'contain', 'rotation' => 45]));
        self::assertColor(0xFFFFFF, $strip, 110, 110);
        self::assertColor(0xFFFFFF, $strip, 490, 690);
        self::assertEqualsWithDelta(0.5, self::origin($strip, 300, 400)[0], 0.01);

        // Zoomed, the sides are cut off and can be moved.
        $strip = $this->draw(self::strip(['fit' => 'contain', 'zoom' => 1.5, 'panX' => 100, 'panY' => 100]));
        self::assertEqualsWithDelta(1, self::origin($strip, 498, 400)[0], 0.01);
        self::assertEqualsWithDelta(1 / 3, self::origin($strip, 101, 400)[0], 0.01);
        self::assertColor(0xFFFFFF, $strip, 300, 170);
        self::assertColor(0xFFFFFF, $strip, 300, 630);
    }

    public function testFilterOfASlotReplacesTheChosenOne(): void
    {
        $gray = imagecreatetruecolor(400, 600);
        imagefill($gray, 0, 0, 0x204060);
        $data = $this->sheet();
        $data['slots'][2]['filter'] = 'plain';
        $data['slots'][3]['filter'] = 'grayscale';
        $data['slots'][3]['fit'] = 'contain';
        $data['slots'][3]['rotation'] = 90;

        $sheet = $this->draw($data, [], ImageFilterEnum::NEGATE, [$gray, $gray]);
        self::assertColor(0xDFBF9F, $sheet, 300, 400);
        self::assertColor(0xDFBF9F, $sheet, 300, 1200);
        self::assertColor(0x204060, $sheet, 900, 400);
        self::assertColor(0x3A3A3A, $sheet, 900, 1200);
        self::assertColor(0xFFFFFF, $sheet, 900, 910, 'The filter does not change the border');
        self::assertColor(self::RED_HALF, $sheet, 50, 50, 'The filter does not change the artwork');

        $sheet = $this->draw($data, [], null, [$gray, $gray]);
        self::assertColor(0x204060, $sheet, 300, 400);
        self::assertColor(0x3A3A3A, $sheet, 900, 1200);
        self::assertColor(0x204060, $gray, 10, 10, 'The photo itself stays');
    }

    public function testPrintAndPreviewAreTheSameAndThePhotosStay(): void
    {
        $data = $this->sheet();
        $data['slots'][1] += ['zoom' => 1.3, 'panY' => 40, 'rotation' => 12, 'flip' => 'horizontal', 'filter' => 'sepia-dark'];
        $paths = [];
        foreach ([1, 2] as $number) {
            $paths[] = $path = $this->root . '/photo-' . $number . '.jpg';
            imagejpeg(self::photo($number), $path, 95);
        }
        $hashes = array_map(md5_file(...), $paths);
        $config = $this->config($data, ['picture' => ['flip' => 'flip-horizontal', 'rotation' => '90']]);

        self::assertTrue(Collage::createCollage($config, $paths, $this->root . '/print.jpg', ImageFilterEnum::BLUR));
        $preview = Collage::renderCollagePreview($config, $paths, ImageFilterEnum::BLUR, CollageConfigFactory::fromConfig($config));
        self::assertNotFalse($preview);
        imagejpeg($preview[0], $this->root . '/preview.jpg', 100);

        self::assertFileEquals($this->root . '/print.jpg', $this->root . '/preview.jpg');
        self::assertSame($hashes, array_map(md5_file(...), $paths));
        self::assertCount(5, glob($this->root . '/*.*') ?: [], 'No temporary files are left');
    }

    public function testOneMissingPhotoIsAnError(): void
    {
        $this->expectExceptionMessage('Invalid number of images');
        $this->draw($this->sheet(), [], null, [self::photo(1)]);
    }

    /**
     * An older design that is opened in the editor gets the fields of version 3.
     */
    public function testAPlainDesignLooksTheSameInBothVersions(): void
    {
        $directory = dirname(__DIR__, 2) . '/fixtures/strips/test-3';
        $first = $this->service->validate(json_decode((string) file_get_contents($directory . '/strip.json'), true), 'test-3', $directory);
        $second = $this->service->validate(StripDesignService::toData($first, true), 'test-3', $directory);
        self::assertSame([1, 3], [$first['schemaVersion'], $second['schemaVersion']]);

        $strips = [];
        foreach ([$first, $second] as $design) {
            $config = (new Processor())->processConfiguration(new PhotoboothConfiguration(), [[]]);
            $config['collage'] = StripDesignService::applyTo($config['collage'], $design);
            $rendered = Collage::renderCollagePreview($config, [self::photo(1, 1283, 857), self::photo(2, 857, 1283), self::photo(3, 411, 300)], null, CollageConfigFactory::fromConfig($config));
            self::assertNotFalse($rendered);
            $strips[] = $rendered[0];
        }
        self::assertSame(0, self::countDifferences(...$strips));
    }
}
