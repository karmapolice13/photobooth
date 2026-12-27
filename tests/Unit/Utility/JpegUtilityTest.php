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
        return "\xFF" . chr($marker) . pack('n', strlen($content) + 2) . $content;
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
}
