<?php

declare(strict_types=1);

namespace Photobooth\Tests\Unit\Enum;

use Photobooth\Configuration\PhotoboothConfiguration;
use Photobooth\Enum\ImageFilterEnum;
use Photobooth\Utility\ImageUtility;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Config\Definition\Processor;

final class ImageFilterEnumTest extends TestCase
{
    /**
     * @param array<string, mixed> $filters
     * @return list<string>
     */
    private function choices(array $filters): array
    {
        $config = (new Processor())->processConfiguration(new PhotoboothConfiguration(), [['filters' => $filters]]);

        return array_column(ImageFilterEnum::forGuests($config['filters']), 'value');
    }

    public function testGuestsSeeTheLooksThatAreOn(): void
    {
        $all = array_column(ImageFilterEnum::looks(), 'value');

        self::assertCount(13, $all);
        self::assertSame(['plain', ...array_diff($all, ['dreamy'])], $this->choices([]));
        self::assertNotContains('noir', $this->choices(['looks' => ['noir' => false]]));
        self::assertContains('old-photo', $this->choices(['looks' => ['old-photo' => true, 'noir' => false]]));
        self::assertSame(['plain'], $this->choices(['looks' => array_fill_keys($all, false)]));
        self::assertSame(['plain', 'warm'], $this->choices(['looks' => array_fill_keys($all, false), 'defaults' => 'warm']));
    }

    public function testSettingsFromBeforeAreStillRead(): void
    {
        $choices = $this->choices(['enabled' => true, 'disabled' => ['negate', 'cool'], 'defaults' => 'sepia-dark']);

        self::assertContains('mono', $choices);
        self::assertContains('sepia-dark', $choices, 'The default of the owner stays');
        self::assertNotContains('negate', $choices);
    }

    public function testEachLookChangesThePictureInItsOwnWay(): void
    {
        $results = [];
        foreach (ImageFilterEnum::looks() as $look) {
            $image = imagecreatetruecolor(300, 200);
            for ($x = 0; $x < 300; $x++) {
                imageline($image, $x, 0, $x, 199, (255 - intdiv($x * 2, 3)) << 16 | (170 - intdiv($x, 2)) << 8 | 140);
            }
            imagefilledrectangle($image, 140, 80, 150, 120, 0x203040);
            $before = $this->read($image);

            ImageUtility::applyFilter($look, $image);

            self::assertSame([300, 200], [imagesx($image), imagesy($image)]);
            self::assertNotSame($before, $this->read($image), $look->value);
            self::assertSame(0, imagecolorat($image, 0, 0) >> 24, 'Nothing is transparent');
            $results[$look->value] = $this->read($image);
        }
        self::assertSame($results, array_unique($results), 'No two looks are the same');
    }

    public function testATinyPictureWorks(): void
    {
        foreach (ImageFilterEnum::looks() as $look) {
            $image = imagecreatetruecolor(1, 3);
            ImageUtility::applyFilter($look, $image);
            self::assertSame([1, 3], [imagesx($image), imagesy($image)]);
        }
    }

    private function read(\GdImage $image): string
    {
        ob_start();
        imagepng($image);

        return md5((string) ob_get_clean());
    }
}
