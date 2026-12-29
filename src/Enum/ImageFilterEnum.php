<?php

declare(strict_types=1);

namespace Photobooth\Enum;

use Photobooth\Enum\Interface\LabelInterface;

enum ImageFilterEnum: string implements LabelInterface
{
    case PLAIN = 'plain';
    // The looks that guests can choose
    case MONO = 'mono';
    case SOFT_MONO = 'soft-mono';
    case NOIR = 'noir';
    case SEPIA = 'sepia';
    case WARM = 'warm';
    case GOLDEN = 'golden';
    case FRESH = 'fresh';
    case ROSY = 'rosy';
    case VIVID = 'vivid';
    case OLD_PHOTO = 'old-photo';
    case FILM = 'film';
    case GLOW = 'glow';
    case DREAMY = 'dreamy';
    // Older filters, only for the photos of a strip design
    case ANTIQUE = 'antique';
    case AQUA = 'aqua';
    case BLUE = 'blue';
    case BLUR = 'blur';
    case COLOR = 'color';
    case COOL = 'cool';
    case EDGE = 'edge';
    case EMBOSS = 'emboss';
    case EVERGLOW = 'everglow';
    case GRAYSCALE = 'grayscale';
    case GREEN = 'green';
    case MEAN = 'mean';
    case NEGATE = 'negate';
    case PINK = 'pink';
    case PIXELATE = 'pixelate';
    case RED = 'red';
    case RETRO = 'retro';
    case SELECTIVE_BLUR = 'selective-blur';
    case SEPIA_LIGHT = 'sepia-light';
    case SEPIA_DARK = 'sepia-dark';
    case SMOOTH = 'smooth';
    case SUMMER = 'summer';
    case VINTAGE = 'vintage';
    case WASHED = 'washed';
    case YELLOW = 'yellow';

    public function label(): string
    {
        return match($this) {
            ImageFilterEnum::PLAIN => 'Original',
            ImageFilterEnum::MONO => 'Black & white',
            ImageFilterEnum::SOFT_MONO => 'Soft mono',
            ImageFilterEnum::NOIR => 'Noir',
            ImageFilterEnum::SEPIA => 'Sepia',
            ImageFilterEnum::WARM => 'Warm',
            ImageFilterEnum::GOLDEN => 'Golden hour',
            ImageFilterEnum::FRESH => 'Cool',
            ImageFilterEnum::ROSY => 'Rosy',
            ImageFilterEnum::VIVID => 'Vivid',
            ImageFilterEnum::OLD_PHOTO => 'Vintage',
            ImageFilterEnum::FILM => 'Faded film',
            ImageFilterEnum::GLOW => 'Soft glow',
            ImageFilterEnum::DREAMY => 'Dreamy blur',
            ImageFilterEnum::ANTIQUE => 'Antique',
            ImageFilterEnum::AQUA => 'Aqua',
            ImageFilterEnum::BLUE => 'Blue',
            ImageFilterEnum::BLUR => 'Blur',
            ImageFilterEnum::COLOR => 'Color',
            ImageFilterEnum::COOL => 'Cool, strong',
            ImageFilterEnum::EDGE => 'Edge',
            ImageFilterEnum::EMBOSS => 'Emboss',
            ImageFilterEnum::EVERGLOW => 'Everglow',
            ImageFilterEnum::GRAYSCALE => 'Grayscale',
            ImageFilterEnum::GREEN => 'Green',
            ImageFilterEnum::MEAN => 'Mean',
            ImageFilterEnum::NEGATE => 'Negate',
            ImageFilterEnum::PINK => 'Pink',
            ImageFilterEnum::PIXELATE => 'Pixelate',
            ImageFilterEnum::RED => 'Red',
            ImageFilterEnum::RETRO => 'Retro',
            ImageFilterEnum::SELECTIVE_BLUR => 'Selective blur',
            ImageFilterEnum::SEPIA_LIGHT => 'Sepia light',
            ImageFilterEnum::SEPIA_DARK => 'Sepia dark',
            ImageFilterEnum::SMOOTH => 'Smooth',
            ImageFilterEnum::SUMMER => 'Summer',
            ImageFilterEnum::VINTAGE => 'Vintage, brown',
            ImageFilterEnum::WASHED => 'Washed',
            ImageFilterEnum::YELLOW => 'Yellow',
        };
    }

    /**
     * @return non-empty-list<self> Every look that the owner can offer, without the original
     */
    public static function looks(): array
    {
        return [
            self::MONO,
            self::SOFT_MONO,
            self::NOIR,
            self::SEPIA,
            self::WARM,
            self::GOLDEN,
            self::FRESH,
            self::ROSY,
            self::VIVID,
            self::OLD_PHOTO,
            self::FILM,
            self::GLOW,
            self::DREAMY,
        ];
    }

    /**
     * What guests can choose: the original, the looks that are on, and the default.
     *
     * @param array<string, mixed> $filters The settings for filters
     * @return non-empty-list<self>
     */
    public static function forGuests(array $filters): array
    {
        $looks = array_filter(self::looks(), static fn (self $look): bool => $filters['looks'][$look->value] ?? false);

        return array_values(array_unique([self::PLAIN, ...$looks, $filters['defaults']], SORT_REGULAR));
    }
}
