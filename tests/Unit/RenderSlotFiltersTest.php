<?php

declare(strict_types=1);

namespace Photobooth\Tests\Unit;

use Photobooth\Enum\ImageFilterEnum;
use Photobooth\Image;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class RenderSlotFiltersTest extends TestCase
{
    /**
     * @return iterable<string, array{array<string, mixed>, string, int}>
     */
    public static function slots(): iterable
    {
        yield 'straight' => [[], 'off', 0];
        yield 'flipped and on its side' => [['flip' => 'horizontal', 'zoom' => 1.4, 'panX' => 20], 'flip-vertical', 90];
        yield 'turned a little' => [['rotation' => 7], 'off', 0];
        yield 'whole photo' => [['fit' => 'contain', 'rotation' => 90], 'off', 180];
    }

    /**
     * @param array<string, mixed> $changes
     */
    #[DataProvider('slots')]
    public function testEachLookIsTheSameAsOnTheStrip(array $changes, string $flip, int $rotation): void
    {
        $photo = imagecreatetruecolor(320, 180);
        self::assertNotFalse($photo);
        foreach ([0xD02020, 0x20B040, 0x3050E0, 0xF0D0B0] as $number => $color) {
            imagefilledrectangle($photo, $number * 80, $number * 20, $number * 80 + 79, 179, $color);
        }
        /** @var array{w: int, h: int, fit: string, zoom: int|float, panX: int|float, panY: int|float, rotation: int|float, flip: string} $slot */
        $slot = $changes + ['w' => 120, 'h' => 90, 'fit' => 'cover', 'zoom' => 1, 'panX' => 0, 'panY' => 0, 'rotation' => 0, 'flip' => 'none'];
        // The original comes again at the end, so no filter may change the picture for the next one.
        $looks = [ImageFilterEnum::PLAIN, ...ImageFilterEnum::looks(), ImageFilterEnum::PLAIN];

        $count = 0;
        foreach (Image::renderSlotFilters($photo, $slot, $flip, $rotation, $looks) as $number => $picture) {
            $single = Image::renderSlot($photo, $slot, $flip, $rotation, $looks[$number]);
            self::assertSame(self::read($single), self::read($picture), $looks[$number]->value);
            $count++;
        }
        self::assertSame(count($looks), $count);
    }

    private static function read(\GdImage $picture): string
    {
        ob_start();
        imagebmp($picture, null, false);

        return (string) ob_get_clean();
    }
}
