<?php

declare(strict_types=1);

namespace Photobooth\Tests\Unit\Utility;

use Photobooth\Utility\ImageUtility;
use Photobooth\Utility\PathUtility;
use PHPUnit\Framework\TestCase;

final class ImageUtilityDemoImagesTest extends TestCase
{
    public function testSamplePicturesAreNeverPhotosOfGuests(): void
    {
        $folder = PathUtility::getAbsolutePath('data/tmp');
        $hadFolder = is_dir($folder);
        if (!$hadFolder) {
            mkdir($folder, 0777, true);
        }
        $photo = $folder . DIRECTORY_SEPARATOR . bin2hex(random_bytes(16)) . '.jpg';
        file_put_contents($photo, 'photo of a guest');

        try {
            foreach (ImageUtility::getDemoImages() as $file) {
                self::assertStringNotContainsString('/data/', str_replace('\\', '/', substr($file, strlen(PathUtility::getRootPath()))));
            }
            self::assertCount(8, ImageUtility::getDemoImages(8));
        } finally {
            unlink($photo);
            if (!$hadFolder) {
                rmdir($folder);
            }
        }
    }
}
