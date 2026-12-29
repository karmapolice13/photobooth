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
            case ImageFilterEnum::MONO:
                imagefilter($image, IMG_FILTER_GRAYSCALE);
                imagefilter($image, IMG_FILTER_CONTRAST, -8);
                break;
            case ImageFilterEnum::SOFT_MONO:
                imagefilter($image, IMG_FILTER_GRAYSCALE);
                imagefilter($image, IMG_FILTER_CONTRAST, 12);
                self::tint($image, 0xFFFAF0, 8);
                break;
            case ImageFilterEnum::NOIR:
                imagefilter($image, IMG_FILTER_GRAYSCALE);
                imagefilter($image, IMG_FILTER_CONTRAST, -28);
                self::darkenEdges($image, -110, 0.55);
                break;
            case ImageFilterEnum::SEPIA:
                imagefilter($image, IMG_FILTER_GRAYSCALE);
                imagefilter($image, IMG_FILTER_COLORIZE, 28, 8, -22);
                imagefilter($image, IMG_FILTER_BRIGHTNESS, 8);
                break;
            case ImageFilterEnum::WARM:
                self::multiply($image, 0xFFF0D4);
                imagefilter($image, IMG_FILTER_BRIGHTNESS, 12);
                break;
            case ImageFilterEnum::GOLDEN:
                self::multiply($image, 0xFFE4B4);
                imagefilter($image, IMG_FILTER_BRIGHTNESS, 20);
                self::tint($image, 0xFFBE6E, 8);
                break;
            case ImageFilterEnum::FRESH:
                self::multiply($image, 0xDEEEFF);
                imagefilter($image, IMG_FILTER_BRIGHTNESS, 12);
                break;
            case ImageFilterEnum::ROSY:
                self::tint($image, 0xFFBEC8, 14);
                imagefilter($image, IMG_FILTER_CONTRAST, -6);
                break;
            case ImageFilterEnum::VIVID:
                imagefilter($image, IMG_FILTER_CONTRAST, -14);
                imagefilter($image, IMG_FILTER_BRIGHTNESS, 6);
                break;
            case ImageFilterEnum::OLD_PHOTO:
                self::fadeColors($image, 35);
                self::multiply($image, 0xFFEECD);
                self::tint($image, 0x785A46, 12);
                self::darkenEdges($image, -60, 0.65);
                break;
            case ImageFilterEnum::FILM:
                self::fadeColors($image, 25);
                self::tint($image, 0xCDCDBE, 20);
                break;
            case ImageFilterEnum::GLOW:
                $soft = self::soften($image, 320);
                imagefilter($soft, IMG_FILTER_BRIGHTNESS, 22);
                imagecopymerge($image, $soft, 0, 0, 0, 0, imagesx($image), imagesy($image), 60);
                break;
            case ImageFilterEnum::DREAMY:
                $soft = self::soften($image, 90);
                imagefilter($soft, IMG_FILTER_BRIGHTNESS, 12);
                self::blendEdges($image, $soft, 0.45);
                break;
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

    /**
     * Lays one color over the picture.
     */
    private static function tint(GdImage $image, int $color, int $percent): void
    {
        [$width, $height] = [imagesx($image), imagesy($image)];
        $layer = self::createCanvas($width, $height);
        imagefilledrectangle($layer, 0, 0, $width, $height, $color);
        imagecopymerge($image, $layer, 0, 0, 0, 0, $width, $height, $percent);
    }

    /**
     * Like colored light: white takes the color, and black stays black.
     */
    private static function multiply(GdImage $image, int $color): void
    {
        imagelayereffect($image, IMG_EFFECT_MULTIPLY);
        imagefilledrectangle($image, 0, 0, imagesx($image), imagesy($image), $color);
        imagelayereffect($image, IMG_EFFECT_NORMAL);
    }

    private static function fadeColors(GdImage $image, int $percent): void
    {
        [$width, $height] = [imagesx($image), imagesy($image)];
        $gray = self::createCanvas($width, $height);
        imagecopy($gray, $image, 0, 0, 0, 0, $width, $height);
        imagefilter($gray, IMG_FILTER_GRAYSCALE);
        imagecopymerge($image, $gray, 0, 0, 0, 0, $width, $height, $percent);
    }

    /**
     * A blurred copy. It is blurred in a small size, which is fast and looks the same for photos of any size.
     */
    private static function soften(GdImage $image, int $size): GdImage
    {
        [$width, $height] = [imagesx($image), imagesy($image)];
        $scale = $size / max($width, $height);
        $small = self::resample($image, max(1, (int) round($width * $scale)), max(1, (int) round($height * $scale)));
        for ($i = 0; $i < 3; $i++) {
            imagefilter($small, IMG_FILTER_GAUSSIAN_BLUR);
        }

        return self::resample($small, $width, $height);
    }

    private static function darkenEdges(GdImage $image, int $brightness, float $clear): void
    {
        $dark = self::resample($image, imagesx($image), imagesy($image));
        imagefilter($dark, IMG_FILTER_BRIGHTNESS, $brightness);
        self::blendEdges($image, $dark, $clear);
    }

    /**
     * Fades into the other picture toward the edges.
     *
     * @param float $clear Part of the way from the center to the edge that stays as it is
     */
    private static function blendEdges(GdImage $image, GdImage $edges, float $clear): void
    {
        [$width, $height] = [imagesx($image), imagesy($image)];
        // A small mask is enough for a smooth change, because PHP is slow with single pixels.
        $scale = 240 / max($width, $height);
        [$maskWidth, $maskHeight] = [max(2, (int) round($width * $scale)), max(2, (int) round($height * $scale))];
        $small = self::resample($edges, $maskWidth, $maskHeight);
        $layer = self::createCanvas($maskWidth, $maskHeight);
        imagealphablending($layer, false);
        for ($y = 0; $y < $maskHeight; $y++) {
            for ($x = 0; $x < $maskWidth; $x++) {
                $distance = hypot(2 * $x / ($maskWidth - 1) - 1, 2 * $y / ($maskHeight - 1) - 1);
                $part = max(0.0, min(1.0, ($distance - $clear) / 0.45));
                $part = $part * $part * (3 - 2 * $part);
                imagesetpixel($layer, $x, $y, (127 - (int) (127 * $part)) << 24 | (int) imagecolorat($small, $x, $y) & 0xFFFFFF);
            }
        }
        imagecopyresampled($image, $layer, 0, 0, 0, 0, $width, $height, $maskWidth, $maskHeight);
    }

    /**
     * @param positive-int $width
     * @param positive-int $height
     */
    private static function resample(GdImage $image, int $width, int $height): GdImage
    {
        $result = self::createCanvas($width, $height);
        imagecopyresampled($result, $image, 0, 0, 0, 0, $width, $height, imagesx($image), imagesy($image));

        return $result;
    }

    /**
     * @param positive-int $width
     * @param positive-int $height
     */
    private static function createCanvas(int $width, int $height): GdImage
    {
        $canvas = imagecreatetruecolor($width, $height);
        if ($canvas === false) {
            throw new \RuntimeException('Failed to create an image for a filter.');
        }

        return $canvas;
    }
}
