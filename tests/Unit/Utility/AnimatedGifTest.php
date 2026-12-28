<?php

declare(strict_types=1);

namespace Photobooth\Tests\Unit\Utility;

use Photobooth\Utility\AnimatedGif;
use PHPUnit\Framework\TestCase;

final class AnimatedGifTest extends TestCase
{
    /**
     * @param positive-int $width
     * @param positive-int $height
     */
    private static function createPicture(int $color, int $width = 40, int $height = 30, bool $isNoisy = false): \GdImage
    {
        $picture = imagecreatetruecolor($width, $height);
        imagefill($picture, 0, 0, $color);
        if ($isNoisy) {
            mt_srand(1);
            for ($x = 0; $x < $width; $x++) {
                for ($y = 0; $y < $height; $y++) {
                    imagesetpixel($picture, $x, $y, mt_rand(0, 0xFFFFFF));
                }
            }
        }

        return $picture;
    }

    /**
     * Reads a GIF by its own rules, without the code under test.
     *
     * @return array{width: int, height: int, loop: ?int, pictures: list<array{delay: int, size: string, colors: int, gif: string}>}
     */
    public static function read(string $gif): array
    {
        self::assertSame('GIF89a', substr($gif, 0, 6));
        ['w' => $width, 'h' => $height] = (array) unpack('vw/vh', $gif, 6);
        self::assertSame(0, ord($gif[10]) & 0x80, 'No colors for all pictures');
        $position = 13;
        $loop = null;
        $delay = 0;
        $pictures = [];
        $readBlocks = static function () use ($gif, &$position): string {
            $data = '';
            while (($length = ord($gif[$position])) > 0) {
                $data .= substr($gif, $position + 1, $length);
                $position += $length + 1;
            }
            $position++;

            return $data;
        };
        while ($gif[$position] !== "\x3B") {
            if ($gif[$position] === "\x21") {
                $type = ord($gif[$position + 1]);
                $position += 2;
                $data = $readBlocks();
                if ($type === 0xFF && str_starts_with($data, 'NETSCAPE2.0')) {
                    $loop = ((array) unpack('v', $data, 12))[1];
                } elseif ($type === 0xF9) {
                    $delay = ((array) unpack('v', $data, 1))[1];
                }
                continue;
            }
            self::assertSame("\x2C", $gif[$position], 'Only known blocks');
            $start = $position;
            $flags = ord($gif[$position + 9]);
            self::assertSame(0x80, $flags & 0xC0, 'Own colors, and no interlacing');
            $colors = 2 ** (($flags & 7) + 1);
            $position += 10 + 3 * $colors + 1;
            $readBlocks();
            $pictures[] = [
                'delay' => $delay,
                'size' => implode('x', (array) unpack('v2', $gif, $start + 5)),
                'colors' => $colors,
                'gif' => substr($gif, 0, 13) . substr($gif, $start, $position - $start) . "\x3B",
            ];
        }
        self::assertSame(strlen($gif), $position + 1, 'Nothing comes after the end');

        return ['width' => $width, 'height' => $height, 'loop' => $loop, 'pictures' => $pictures];
    }

    public function testPicturesFollowEachOtherWithoutAnEnd(): void
    {
        $gif = new AnimatedGif(50);
        $colors = [0xE0AC69, 0x8D5524, 0x2040C0];
        foreach ($colors as $color) {
            $gif->add(self::createPicture($color));
        }
        $content = $gif->getContent();
        self::assertSame(strlen($content), $gif->getSize());
        $result = self::read($content);

        self::assertSame([40, 30, 0], [$result['width'], $result['height'], $result['loop']]);
        self::assertSame([50, 50, 50], array_column($result['pictures'], 'delay'));
        self::assertSame(['40x30', '40x30', '40x30'], array_column($result['pictures'], 'size'));
        foreach ($result['pictures'] as $number => $picture) {
            $image = imagecreatefromstring($picture['gif']);
            self::assertInstanceOf(\GdImage::class, $image);
            $color = imagecolorsforindex($image, (int) imagecolorat($image, 20, 15));
            self::assertEqualsWithDelta([$colors[$number] >> 16, $colors[$number] >> 8 & 255, $colors[$number] & 255], [$color['red'], $color['green'], $color['blue']], 4);
        }
    }

    public function testLargeDataStaysCompleteAndThePictureIsNotChanged(): void
    {
        $picture = self::createPicture(0, 200, 150, true);
        $before = imagecolorat($picture, 7, 9);
        $gif = new AnimatedGif(50);
        $gif->add($picture);
        $gif->add($picture, 16, false);
        self::assertTrue(imageistruecolor($picture));
        self::assertSame($before, imagecolorat($picture, 7, 9));

        $pictures = self::read($gif->getContent())['pictures'];
        self::assertSame([256, 16], array_column($pictures, 'colors'));
        self::assertGreaterThan(20000, strlen($pictures[0]['gif']), 'Many blocks');
        $single = imagecreatefromstring($pictures[0]['gif']);
        self::assertInstanceOf(\GdImage::class, $single);
        self::assertSame([200, 150], [imagesx($single), imagesy($single)]);
    }

    public function testOtherSizesAreRefused(): void
    {
        $gif = new AnimatedGif(50);
        $gif->add(self::createPicture(0));
        $this->expectException(\InvalidArgumentException::class);
        $gif->add(self::createPicture(0, 41));
    }

    public function testEmptyGifIsRefused(): void
    {
        $this->expectException(\LogicException::class);
        (new AnimatedGif(50))->getContent();
    }
}
