<?php

namespace Photobooth\Tests\Unit\Utility;

use Photobooth\Utility\ImageUtility;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ImageDataUrlTest extends TestCase
{
    private static function encode(string $type): string
    {
        $image = imagecreatetruecolor(64, 48);
        ob_start();
        $type === 'png' ? imagepng($image) : imagejpeg($image);

        return (string) ob_get_clean();
    }

    #[DataProvider('validTypes')]
    public function testCompleteImageIsReturnedUnchanged(string $type): void
    {
        $data = self::encode($type);
        self::assertSame($data, ImageUtility::decodeDataUrl('data:image/' . $type . ';base64,' . base64_encode($data)));
    }

    public static function validTypes(): array
    {
        return [['jpeg'], ['png']];
    }

    #[DataProvider('damagedImages')]
    public function testDamagedImageIsRejected(string $dataUrl): void
    {
        $this->expectException(\Exception::class);
        $this->expectExceptionMessage('The camera');
        ImageUtility::decodeDataUrl($dataUrl);
    }

    public static function damagedImages(): array
    {
        $jpeg = self::encode('jpeg');

        return [
            'empty' => [''],
            'canvas without size' => ['data:,'],
            'not base64' => ['data:image/jpeg;base64,***'],
            'not an image' => ['data:image/jpeg;base64,AAAA'],
            'cut off' => ['data:image/jpeg;base64,' . base64_encode(substr($jpeg, 0, -20))],
        ];
    }
}
