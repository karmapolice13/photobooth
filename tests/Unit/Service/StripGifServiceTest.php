<?php

declare(strict_types=1);

namespace Photobooth\Tests\Unit\Service;

use Photobooth\Configuration\PhotoboothConfiguration;
use Photobooth\Enum\FolderEnum;
use Photobooth\Enum\ImageFilterEnum;
use Photobooth\Service\StripGifService;
use Photobooth\Tests\Unit\Utility\AnimatedGifTest;
use Photobooth\Utility\PathUtility;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Config\Definition\Processor;
use Symfony\Component\Filesystem\Filesystem;

final class StripGifServiceTest extends TestCase
{
    private const SLOT = ['fit' => 'cover', 'zoom' => 1, 'panX' => 0, 'panY' => 0, 'rotation' => 0, 'flip' => 'none', 'filter' => null];

    private string $root;
    private ?string $previousRoot;
    private StripGifService $gifs;

    protected function setUp(): void
    {
        $this->previousRoot = PathUtility::$rootPathCache;
        $this->root = sys_get_temp_dir() . '/pb-gif-' . bin2hex(random_bytes(6));
        PathUtility::$rootPathCache = $this->root . '/';
        mkdir(FolderEnum::TEMP->absolute(), 0700, true);
        mkdir(FolderEnum::IMAGES->absolute(), 0700, true);
        $this->gifs = new StripGifService();
    }

    protected function tearDown(): void
    {
        PathUtility::$rootPathCache = $this->previousRoot;
        (new Filesystem())->remove($this->root);
    }

    /**
     * The left half has the first color, the right half the second one.
     */
    private function createPhoto(int $number, int $left, int $right, FolderEnum $folder = FolderEnum::TEMP): string
    {
        $photo = imagecreatetruecolor(1200, 800);
        imagefilledrectangle($photo, 0, 0, 599, 799, $left);
        imagefilledrectangle($photo, 600, 0, 1199, 799, $right);
        $path = $folder->absolute() . '/a-' . $number . '.jpg';
        imagejpeg($photo, $path, 95);

        return FolderEnum::TEMP->absolute() . '/a-' . $number . '.jpg';
    }

    /**
     * @param list<array<string, mixed>> $slots
     * @param array<string, mixed> $picture
     * @return array<string, mixed>
     */
    private function configure(array $slots, array $picture = []): array
    {
        $config = (new Processor())->processConfiguration(new PhotoboothConfiguration(), []);
        $config['picture'] = $picture + $config['picture'];
        $config['collage']['strip'] = [
            'photos' => count(array_unique(array_column($slots, 'index'))),
            'slots' => array_map(static fn (array $slot): array => $slot + ['x' => 0, 'y' => 0] + self::SLOT, $slots),
            'template' => null,
            'template_first' => false,
            'layout' => [],
        ];

        return $config;
    }

    /**
     * @param array<string, mixed>|null $strip
     * @return array{width: int, height: int, colors: list<array{int, int}>} Colors on the left and on the right of each picture
     */
    private function look(?array $strip): array
    {
        self::assertNotNull($strip);
        // It is kept in a file until the GIF is made.
        $strip = json_decode((string) json_encode($strip), true);
        $gif = AnimatedGifTest::read((string) $this->gifs->create($strip, static fn (): bool => true));
        self::assertSame(0, $gif['loop']);
        self::assertSame([50], array_values(array_unique(array_column($gif['pictures'], 'delay'))));
        $colors = array_map(static function (array $picture): array {
            $image = imagecreatefromstring($picture['gif']);
            self::assertInstanceOf(\GdImage::class, $image);
            imagepalettetotruecolor($image);
            // One digit for each part of the color is enough.
            $round = static fn (int $color): int => (int) round(($color >> 16 & 255) / 255) * 100 + (int) round(($color >> 8 & 255) / 255) * 10 + (int) round(($color & 255) / 255);
            $y = intdiv(imagesy($image), 2);

            return [$round((int) imagecolorat($image, 6, $y)), $round((int) imagecolorat($image, imagesx($image) - 7, $y))];
        }, $gif['pictures']);

        return ['width' => $gif['width'], 'height' => $gif['height'], 'colors' => $colors];
    }

    public function testShowsEveryPhotoOnceAsOnTheStrip(): void
    {
        $photos = [$this->createPhoto(0, 0xFF0000, 0x00FF00), $this->createPhoto(1, 0x0000FF, 0xFFFFFF)];
        // Twin strips: every photo is there twice.
        $slots = [['index' => 1, 'w' => 540, 'h' => 360], ['index' => 1, 'w' => 540, 'h' => 360, 'x' => 600], ['index' => 2, 'w' => 540, 'h' => 360, 'flip' => 'horizontal'], ['index' => 2, 'w' => 540, 'h' => 360, 'flip' => 'horizontal']];

        self::assertSame(
            ['width' => 480, 'height' => 320, 'colors' => [[100, 10], [111, 1]]],
            $this->look($this->gifs->describe($this->configure($slots), $photos, null))
        );
        self::assertSame(
            [[10, 100], [1, 111]],
            $this->look($this->gifs->describe($this->configure($slots, ['flip' => 'flip-horizontal']), $photos, ImageFilterEnum::PLAIN))['colors'],
            'With the camera settings'
        );
        self::assertSame(
            [[11, 101], [0, 110]],
            $this->look($this->gifs->describe($this->configure($slots), $photos, ImageFilterEnum::NEGATE))['colors'],
            'With the chosen filter'
        );
    }

    public function testCropAndShapeComeFromTheDesign(): void
    {
        $photos = [$this->createPhoto(0, 0xFF0000, 0x00FF00), $this->createPhoto(1, 0xFF0000, 0x00FF00)];
        // Only the right part of the first photo. The second one is upright, so the page color is next to it.
        $slots = [['index' => 1, 'w' => 540, 'h' => 360, 'zoom' => 2.5, 'panX' => 100], ['index' => 2, 'w' => 200, 'h' => 400]];

        self::assertSame(
            ['width' => 480, 'height' => 480, 'colors' => [[10, 10], [111, 111]]],
            $this->look($this->gifs->describe($this->configure($slots), $photos, null))
        );
    }

    public function testFinishedSinglePhotosAreUsedWithoutTheOriginals(): void
    {
        $photos = [$this->createPhoto(0, 0xFF0000, 0x00FF00, FolderEnum::IMAGES), $this->createPhoto(1, 0xFF0000, 0x00FF00, FolderEnum::IMAGES)];
        $slots = [['index' => 1, 'w' => 540, 'h' => 360], ['index' => 2, 'w' => 540, 'h' => 360]];

        self::assertSame(
            [[100, 10], [100, 10]],
            $this->look($this->gifs->describe($this->configure($slots, ['flip' => 'flip-horizontal']), $photos, ImageFilterEnum::NEGATE))['colors'],
            'They have the filter already'
        );
    }

    public function testOnePhotoHasNoGif(): void
    {
        self::assertNull($this->gifs->describe($this->configure([['index' => 1, 'w' => 540, 'h' => 360]]), [$this->createPhoto(0, 0, 0)], null));
    }

    public function testPhotoThatWasTakenAgainIsNotMixedIn(): void
    {
        $photos = [$this->createPhoto(0, 0xFF0000, 0x00FF00), $this->createPhoto(1, 0xFF0000, 0x00FF00)];
        $slots = [['index' => 1, 'w' => 540, 'h' => 360], ['index' => 2, 'w' => 540, 'h' => 360]];
        $strip = $this->gifs->describe($this->configure($slots), $photos, null);
        self::assertNotNull($strip);
        self::assertNull($this->gifs->create($strip, static fn (): bool => false));
        file_put_contents($photos[1], 'x', FILE_APPEND);

        $this->expectExceptionMessage('A photo was deleted or changed.');
        $this->gifs->create($strip, static fn (): bool => true);
    }

    public function testLooksShowThePhotosAsOnTheStrip(): void
    {
        $photos = [$this->createPhoto(0, 0xFF0000, 0x0000FF), $this->createPhoto(1, 0x00FF00, 0xFFFFFF)];
        $config = $this->configure([
            ['index' => 1, 'w' => 300, 'h' => 200, 'flip' => 'horizontal'],
            ['index' => 2, 'w' => 200, 'h' => 200, 'filter' => 'grayscale'],
        ]);
        $files = scandir(FolderEnum::TEMP->absolute());

        $looks = $this->gifs->createLooks($config, $photos, [ImageFilterEnum::PLAIN, ImageFilterEnum::MONO]);

        self::assertSame(['plain', 'mono'], array_keys($looks));
        $colors = [];
        foreach ($looks as $look => $pictures) {
            self::assertCount(2, $pictures);
            foreach ($pictures as $number => $data) {
                $picture = imagecreatefromstring($data);
                self::assertNotFalse($picture);
                self::assertSame([480, $number === 0 ? 320 : 480], [imagesx($picture), imagesy($picture)]);
                $colors[$look][] = (int) imagecolorat($picture, 20, 100);
            }
        }
        self::assertGreaterThan(200, $colors['plain'][0] & 0xFF, 'The photo is flipped as on the strip');
        self::assertLessThan(60, $colors['plain'][0] >> 16);
        self::assertEqualsWithDelta($colors['mono'][0] >> 16, $colors['mono'][0] & 0xFF, 3, 'Black and white');
        self::assertSame($colors['plain'][1], $colors['mono'][1], 'The filter of the design stays');
        self::assertSame($files, scandir(FolderEnum::TEMP->absolute()), 'Nothing is stored');
    }

    public function testAStripWithOnePhotoHasLooks(): void
    {
        $config = $this->configure([['index' => 1, 'w' => 300, 'h' => 200]]);

        self::assertCount(1, $this->gifs->createLooks($config, [$this->createPhoto(0, 0, 0)], [ImageFilterEnum::WARM])['warm']);
    }
}
