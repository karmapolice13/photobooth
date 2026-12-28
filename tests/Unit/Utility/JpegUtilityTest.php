<?php

declare(strict_types=1);

namespace Photobooth\Tests\Unit\Utility;

use Photobooth\Utility\JpegUtility;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class JpegUtilityTest extends TestCase
{
    private string $file;

    protected function setUp(): void
    {
        $this->file = (string) tempnam(sys_get_temp_dir(), 'pb-jpeg');
    }

    protected function tearDown(): void
    {
        unlink($this->file);
    }

    private static function jpeg(): string
    {
        ob_start();
        imagejpeg(imagecreatetruecolor(32, 16), null, 100);

        return (string) ob_get_clean();
    }

    private static function segment(int $marker, string $content): string
    {
        return "\xFF" . pack('Cn', $marker, strlen($content) + 2) . $content;
    }

    /** @return iterable<string, array{string, bool}> */
    public static function files(): iterable
    {
        $jpeg = self::jpeg();
        $with = static fn (string $segment): string => substr($jpeg, 0, 2) . $segment . substr($jpeg, 2);

        yield 'saved by GD' => [$jpeg, true];
        yield 'camera data' => [$with(self::segment(0xE1, "Exif\0\0data")), false];
        yield 'colour profile' => [$with(self::segment(0xE2, "ICC_PROFILE\0data")), false];
        yield 'CMYK marker' => [$with(self::segment(0xEE, 'Adobe')), false];
        yield 'foreign comment' => [$with(self::segment(0xFE, 'Taken by someone')), false];
        yield 'cut off' => [substr($jpeg, 0, 40), false];
        yield 'not a JPEG' => ["\x89PNG\r\n", false];
        yield 'empty' => ['', false];
    }

    #[DataProvider('files')]
    public function testRecognisesFilesWithOnlyAPicture(string $content, bool $expected): void
    {
        file_put_contents($this->file, $content);
        self::assertSame($expected, JpegUtility::isPlain($this->file));
    }

    public function testMissingFile(): void
    {
        self::assertFalse(JpegUtility::isPlain($this->file . '-missing'));
    }

    /** @return iterable<string, array{string, int}> */
    public static function orientations(): iterable
    {
        $motorola = "MM\0*\0\0\0\x08\0\x02\x01\x0F\0\x02\0\0\0\x01A\0\0\0\x01\x12\0\x03\0\0\0\x01\0\x06\0\0\0\0\0\0";
        $intel = "II*\0\x08\0\0\0\x01\0\x12\x01\x03\0\x01\0\0\0\x03\0\0\0\0\0\0\0";
        $app0 = self::segment(0xE0, "JFIF\0\1\1\0\0\1\0\1\0\0");

        yield 'saved by GD' => [self::jpeg(), 1];
        yield 'big-endian' => ["\xFF\xD8" . self::segment(0xE1, "Exif\0\0" . $motorola), 6];
        yield 'little-endian after another segment' => ["\xFF\xD8" . $app0 . self::segment(0xE1, "Exif\0\0" . $intel), 3];
        yield 'unknown value' => ["\xFF\xD8" . self::segment(0xE1, "Exif\0\0" . str_replace("\x03\0\0\0\0\0\0\0", "\x09\0\0\0\0\0\0\0", $intel)), 1];
        yield 'cut off' => ["\xFF\xD8" . self::segment(0xE1, "Exif\0\0" . substr($intel, 0, 12)), 1];
        yield 'directory far away' => ["\xFF\xD8" . self::segment(0xE1, "Exif\0\0II*\0\xFF\xFF\xFF\xFF"), 1];
        yield 'length 0' => ["\xFF\xD8\xFF\xE1\0\0", 1];
        yield 'PNG' => ["\x89PNG\r\n", 1];
        yield 'empty' => ['', 1];
    }

    #[DataProvider('orientations')]
    public function testReadsHowThePictureHasToBeTurned(string $content, int $expected): void
    {
        file_put_contents($this->file, $content);
        self::assertSame($expected, JpegUtility::getOrientation($this->file));
    }

    /** @return iterable<string, array{string, bool}> */
    public static function endings(): iterable
    {
        $jpeg = self::jpeg();
        $preview = self::segment(0xE1, "Exif\0\0" . $jpeg);

        yield 'complete' => [$jpeg, true];
        yield 'data after the picture' => [$jpeg . str_repeat("\0", 70000), true];
        yield 'last byte missing' => [substr($jpeg, 0, -1), false];
        yield 'cut off in the picture' => [substr($jpeg, 0, -20), false];
        yield 'cut off in the headers' => [substr($jpeg, 0, 40), false];
        yield 'cut off, with a complete preview' => [substr($jpeg, 0, 2) . $preview . substr($jpeg, 2, -20), false];
        yield 'not a JPEG' => ["\x89PNG\r\n", false];
        yield 'empty' => ['', false];
        // The first block that is read ends between the two bytes of the end marker.
        $scan = (int) strpos($jpeg, "\xFF\xDA");
        $start = substr($jpeg, 0, $scan + 14);
        yield 'marker on the edge of a block' => [$start . str_repeat('a', 65535) . "\xFF\xD9", true];
    }

    #[DataProvider('endings')]
    public function testFindsTheEndOfThePicture(string $content, bool $expected): void
    {
        file_put_contents($this->file, $content);
        self::assertSame($expected, JpegUtility::hasEnd($this->file));
    }
}
