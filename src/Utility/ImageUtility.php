<?php

namespace Photobooth\Utility;

use Exception;
use GdImage;
use Photobooth\Enum\ImageFilterEnum;

class ImageUtility
{
    public const supportedFileExtensionsProcessing = [
        'gif',
        'png',
        'jpeg',
        'jpg',
    ];

    public const supportedMimeTypesSelect = [
        'image/jpeg',
        'image/jpg',
        'image/png',
        'image/gif',
        'image/svg+xml',
        'image/bmp',
        'image/webp',
    ];

    public const supportedFileExtensionsSelect = [
        'gif',
        'png',
        'jpeg',
        'jpg',
        'svg',
        'bmp',
        'webp',
    ];

    public const resourcePaths = [
        'resources/img/background',
        'resources/img/frames',
        'resources/img/demo',
        'data/images',
    ];

    /**
     * Decode a photo sent by the browser and make sure it is complete.
     *
     * @throws Exception
     */
    public static function decodeDataUrl(string $dataUrl): string
    {
        if (preg_match('#^data:image/(jpeg|png|webp);base64,#', $dataUrl, $match) !== 1) {
            throw new Exception('The camera did not deliver an image.');
        }
        $data = base64_decode(substr($dataUrl, strlen($match[0])), true);
        // GD accepts JPEGs that were cut off, so check for the end marker.
        if (
            $data === false
            || ($match[1] === 'jpeg' && !str_ends_with($data, "\xFF\xD9"))
            || !@imagecreatefromstring($data) instanceof GdImage
        ) {
            throw new Exception('The camera delivered a damaged image.');
        }

        return $data;
    }

    /**
     * @throws Exception
     */
    public static function getImagesFromPath(string $path, bool $processing = true): array
    {
        $allowedExtensions = $processing ? self::supportedFileExtensionsProcessing : self::supportedFileExtensionsSelect;

        return FileUtility::getFilesFromPath($path, $allowedExtensions);
    }

    /**
     * Write a folder as "private/screensavers", also if it has backslashes or is a full path inside Photobooth.
     */
    public static function normalizeFolder(string $path): string
    {
        $path = (string) preg_replace('#/+#', '/', str_replace('\\', '/', trim($path)));

        return trim(PathUtility::toProjectRelative($path), '/');
    }

    /**
     * @throws Exception If the folder is not allowed, does not exist, or has no images
     */
    public static function getRandomImageFromPath(string $path): string
    {
        $path = self::normalizeFolder($path);
        if (in_array('..', explode('/', $path), true)) {
            throw new Exception('Path ' . $path . ' is not allowed.');
        }
        if ($path === '' || $path === 'demoframes') {
            $path = 'resources/img/frames';
        }

        if (!in_array($path, self::resourcePaths) && !str_starts_with($path, 'private/')) {
            $path = 'private/' . $path;
        }

        if (!is_dir(PathUtility::getAbsolutePath($path))) {
            throw new Exception('Path ' . $path . ' does not exist.');
        }
        $files = self::getImagesFromPath($path);
        if (count($files) === 0) {
            throw new Exception('Path ' . $path . ' does not contain images.');
        }

        return $files[array_rand($files)];
    }

    /**
     * Sample pictures never come from data/, because that folder has photos and finished strips of guests.
     *
     * @return string[]
     * @throws Exception
     */
    public static function getDemoImages(int $filecount = 0, bool $random = true): array
    {
        $folders = [
            'private/images/demo',
            'resources/img/demo',
        ];
        $demoImages = [];

        foreach ($folders as $folder) {
            try {
                $demoImages = self::getImagesFromPath($folder);
            } catch (Exception) {
                $demoImages = [];
            }

            if (!empty($demoImages)) {
                break;
            }
        }

        if (empty($demoImages)) {
            throw new Exception('No images found in any of the demo folders.');
        }

        if ($filecount > 0) {
            if (!$random) {
                sort($demoImages);
            }
            $demoCounted = [];
            for ($i = 0; $i < $filecount; $i++) {
                if (empty($demoImages)) {
                    $demoImages = $demoCounted;
                }

                $index = $random ? array_rand($demoImages) : 0;
                $demoCounted[] = $demoImages[$index];
                unset($demoImages[$index]);
                $demoImages = array_values($demoImages);
            }

            return $demoCounted;
        } else {

            return $demoImages;
        }
    }

    public static function applyFilter(?ImageFilterEnum $filter, GdImage $image): void
    {
        switch ($filter) {
            case ImageFilterEnum::ANTIQUE:
                imagefilter($image, IMG_FILTER_BRIGHTNESS, 0);
                imagefilter($image, IMG_FILTER_CONTRAST, -30);
                imagefilter($image, IMG_FILTER_COLORIZE, 75, 50, 25);
                break;
            case ImageFilterEnum::AQUA:
                imagefilter($image, IMG_FILTER_COLORIZE, 0, 70, 0, 30);
                break;
            case ImageFilterEnum::BLUE:
                imagefilter($image, IMG_FILTER_COLORIZE, 0, 0, 100);
                break;
            case ImageFilterEnum::BLUR:
                $blur = 5;
                for ($i = 0; $i < $blur; $i++) {
                    // each 5th time apply '_FILTER_SMOOTH' with 'level of smoothness' set to -7
                    if ($i % 5 == 0) {
                        imagefilter($image, IMG_FILTER_SMOOTH, -7);
                    }
                    imagefilter($image, IMG_FILTER_GAUSSIAN_BLUR);
                }
                break;
            case ImageFilterEnum::COLOR:
                imagefilter($image, IMG_FILTER_CONTRAST, -40);
                break;
            case ImageFilterEnum::COOL:
                imagefilter($image, IMG_FILTER_MEAN_REMOVAL);
                imagefilter($image, IMG_FILTER_CONTRAST, -50);
                break;
            case ImageFilterEnum::EDGE:
                $emboss = [[1, 1, 1], [1, -7, 1], [1, 1, 1]];
                imageconvolution($image, $emboss, 1, 0);
                break;
            case ImageFilterEnum::EMBOSS:
                $emboss = [[-2, -1, 0], [-1, 1, 1], [0, 1, 2]];
                imageconvolution($image, $emboss, 1, 0);
                break;
            case ImageFilterEnum::EVERGLOW:
                imagefilter($image, IMG_FILTER_BRIGHTNESS, -30);
                imagefilter($image, IMG_FILTER_CONTRAST, -5);
                imagefilter($image, IMG_FILTER_COLORIZE, 30, 30, 0);
                break;
            case ImageFilterEnum::GRAYSCALE:
                imagefilter($image, IMG_FILTER_GRAYSCALE);
                break;
            case ImageFilterEnum::GREEN:
                imagefilter($image, IMG_FILTER_COLORIZE, 0, 100, 0);
                break;
            case ImageFilterEnum::MEAN:
                imagefilter($image, IMG_FILTER_MEAN_REMOVAL);
                break;
            case ImageFilterEnum::NEGATE:
                imagefilter($image, IMG_FILTER_NEGATE);
                break;
            case ImageFilterEnum::PINK:
                imagefilter($image, IMG_FILTER_COLORIZE, 50, -50, 50);
                break;
            case ImageFilterEnum::PIXELATE:
                imagefilter($image, IMG_FILTER_PIXELATE, 20);
                break;
            case ImageFilterEnum::RED:
                imagefilter($image, IMG_FILTER_COLORIZE, 100, 0, 0);
                break;
            case ImageFilterEnum::RETRO:
                imagefilter($image, IMG_FILTER_GRAYSCALE);
                imagefilter($image, IMG_FILTER_COLORIZE, 100, 25, 25, 50);
                break;
            case ImageFilterEnum::SELECTIVE_BLUR:
                $blur = 5;
                for ($i = 0; $i <= $blur; $i++) {
                    imagefilter($image, IMG_FILTER_SELECTIVE_BLUR);
                }
                break;
            case ImageFilterEnum::SEPIA_DARK:
                imagefilter($image, IMG_FILTER_GRAYSCALE);
                imagefilter($image, IMG_FILTER_BRIGHTNESS, -30);
                imagefilter($image, IMG_FILTER_COLORIZE, 90, 55, 30);
                break;
            case ImageFilterEnum::SEPIA_LIGHT:
                imagefilter($image, IMG_FILTER_GRAYSCALE);
                imagefilter($image, IMG_FILTER_COLORIZE, 90, 60, 40);
                break;
            case ImageFilterEnum::SMOOTH:
                imagefilter($image, IMG_FILTER_SMOOTH, 2);
                break;
            case ImageFilterEnum::SUMMER:
                imagefilter($image, IMG_FILTER_COLORIZE, 0, 150, 0, 50);
                imagefilter($image, IMG_FILTER_NEGATE);
                imagefilter($image, IMG_FILTER_COLORIZE, 25, 50, 0, 50);
                imagefilter($image, IMG_FILTER_NEGATE);
                break;
            case ImageFilterEnum::VINTAGE:
                imagefilter($image, IMG_FILTER_BRIGHTNESS, 10);
                imagefilter($image, IMG_FILTER_GRAYSCALE);
                imagefilter($image, IMG_FILTER_COLORIZE, 40, 10, -15);
                break;
            case ImageFilterEnum::WASHED:
                imagefilter($image, IMG_FILTER_BRIGHTNESS, 30);
                imagefilter($image, IMG_FILTER_NEGATE);
                imagefilter($image, IMG_FILTER_COLORIZE, -50, 0, 20, 50);
                imagefilter($image, IMG_FILTER_NEGATE);
                imagefilter($image, IMG_FILTER_BRIGHTNESS, 10);
                break;
            case ImageFilterEnum::YELLOW:
                imagefilter($image, IMG_FILTER_COLORIZE, 100, 100, -100);
                break;
            default:
                break;
        }
    }
}
