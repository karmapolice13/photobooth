<?php

declare(strict_types=1);

namespace Photobooth\Utility;

use Photobooth\Enum\ImageFilterEnum;
use Photobooth\Exception\StripDesignException;
use Photobooth\Service\StripDesignService;

/**
 * The items of a design that was made in the Template Editor (admin/templates).
 *
 * docs/workflow.md (Contract: template editor) has the rules. The booth never draws the items. The editor draws them
 * into the template of the design, and they are kept only to open the design again.
 *
 * @phpstan-type Artwork array{background: string, items: list<array<string, mixed>>}
 */
final class StripArtwork
{
    public const MAX_ITEMS = 60;
    public const MAX_TEXT = 200;
    public const MAX_LINK = 300;
    /** Longest side of a picture in a design. A sheet has 1800 px. */
    public const MAX_SIDE = 2400;
    /** Fonts of the app in resources/fonts, with the files for normal and bold. Browsers make the missing bold themselves. */
    public const FONTS = [
        'dosis' => ['name' => 'Dosis', 'files' => ['dosis/dosis-v32-latin-regular.woff2', 'dosis/dosis-v32-latin-700.woff2']],
        'great-vibes' => ['name' => 'Great Vibes', 'files' => ['GreatVibes-Regular.ttf']],
        'abril-fatface' => ['name' => 'Abril Fatface', 'files' => ['templates/abril-fatface-400.woff2']],
        'amatic-sc' => ['name' => 'Amatic SC', 'files' => ['templates/amatic-sc-400.woff2', 'templates/amatic-sc-700.woff2']],
        'bebas-neue' => ['name' => 'Bebas Neue', 'files' => ['templates/bebas-neue-400.woff2']],
        'caveat' => ['name' => 'Caveat', 'files' => ['templates/caveat-400.woff2', 'templates/caveat-700.woff2']],
        'cinzel' => ['name' => 'Cinzel', 'files' => ['templates/cinzel-400.woff2', 'templates/cinzel-700.woff2']],
        'dancing-script' => ['name' => 'Dancing Script', 'files' => ['templates/dancing-script-400.woff2', 'templates/dancing-script-700.woff2']],
        'lobster' => ['name' => 'Lobster', 'files' => ['templates/lobster-400.woff2']],
        'montserrat' => ['name' => 'Montserrat', 'files' => ['templates/montserrat-400.woff2', 'templates/montserrat-700.woff2']],
        'pacifico' => ['name' => 'Pacifico', 'files' => ['templates/pacifico-400.woff2']],
        'parisienne' => ['name' => 'Parisienne', 'files' => ['templates/parisienne-400.woff2']],
        'playfair-display' => ['name' => 'Playfair Display', 'files' => ['templates/playfair-display-400.woff2', 'templates/playfair-display-700.woff2']],
        'poppins' => ['name' => 'Poppins', 'files' => ['templates/poppins-400.woff2', 'templates/poppins-700.woff2']],
        'quicksand' => ['name' => 'Quicksand', 'files' => ['templates/quicksand-400.woff2', 'templates/quicksand-700.woff2']],
        'sacramento' => ['name' => 'Sacramento', 'files' => ['templates/sacramento-400.woff2']],
    ];
    private const PICTURE = '/^art-[0-9a-f]{16}\.(?:png|jpg)$/D';
    /** Fields of every item, then those of each type. A list of texts has all allowed values, [min, max] a number. */
    private const COMMON = [
        'x' => [-5400, 5400], 'y' => [-5400, 5400], 'w' => [1, 5400], 'h' => [1, 5400],
        'rotation' => [-180, 180], 'opacity' => [0, 100], 'locked' => 'bool', 'hidden' => 'bool',
    ];
    private const STROKE = ['stroke' => 'color', 'strokeWidth' => [0, 100]];
    private const TYPES = [
        'photo' => self::STROKE + [
            'index' => [1, StripDesignService::MAX_SHOTS], 'shape' => ['rect', 'ellipse'], 'radius' => [0, 100], 'zoom' => [1, 4],
            'panX' => [-100, 100], 'panY' => [-100, 100], 'flip' => ['none', 'horizontal', 'vertical', 'both'], 'filter' => 'filter',
        ],
        'picture' => ['picture' => 'picture', 'radius' => [0, 100], 'flip' => ['none', 'horizontal', 'vertical', 'both']],
        'text' => self::STROKE + [
            'text' => 'text', 'font' => 'font', 'size' => [8, 800], 'color' => 'color', 'align' => ['left', 'center', 'right'],
            'bold' => 'bool', 'italic' => 'bool', 'spacing' => [-20, 100], 'leading' => [60, 300],
        ],
        'rect' => self::STROKE + ['fill' => 'color', 'radius' => [0, 100]],
        'ellipse' => self::STROKE + ['fill' => 'color'],
        'qr' => ['link' => 'link', 'color' => 'color', 'back' => 'color'],
        'date' => [
            'font' => ['dosis', 'script'], 'color' => 'color', 'align' => ['left', 'center', 'right'],
            'format' => ['long', 'short', 'day'],
        ],
    ];

    /**
     * @return Artwork
     * @throws StripDesignException invalid
     */
    public static function check(mixed $artwork): array
    {
        self::assert(is_array($artwork) && array_diff_key($artwork, ['background' => 0, 'items' => 0]) === [], 'artwork must have background and items.');
        $background = $artwork['background'] ?? null;
        self::assert(is_string($background) && self::isColor($background), 'artwork.background must be # and six hex digits.');
        $entries = $artwork['items'] ?? null;
        self::assert(is_array($entries) && array_is_list($entries) && count($entries) <= self::MAX_ITEMS, 'artwork.items must be a list with at most ' . self::MAX_ITEMS . ' entries.');
        $items = $ids = [];
        foreach ($entries as $entry) {
            self::assert(is_array($entry), 'Each item must be an object.');
            $id = $entry['id'] ?? null;
            self::assert(is_string($id) && preg_match('/^[a-z0-9-]{1,20}$/D', $id) === 1 && !isset($ids[$id]), 'items.id must be different for each item, with a-z, 0-9, and -.');
            $ids[$id] = true;
            $type = $entry['type'] ?? null;
            self::assert(is_string($type) && isset(self::TYPES[$type]), 'items.type is unknown.');
            $rules = self::COMMON + self::TYPES[$type];
            $unknown = array_key_first(array_diff_key($entry, $rules, ['id' => 0, 'type' => 0]));
            self::assert($unknown === null, 'items.' . $unknown . ' is not a field of ' . $type . '.');
            $item = ['id' => $id, 'type' => $type];
            foreach ($rules as $field => $rule) {
                self::assert(array_key_exists($field, $entry) && self::isAllowed($entry[$field], $rule), 'items.' . $field . ' of ' . $type . ' is missing or wrong.');
                $item[$field] = $entry[$field];
            }
            $items[] = $item;
        }

        return ['background' => $background, 'items' => $items];
    }

    /**
     * @param Artwork $artwork
     * @return list<string> Names of all pictures, each once
     */
    public static function getPictures(array $artwork): array
    {
        return array_values(array_unique(array_map(
            static fn (array $item): string => (string) $item['picture'],
            array_filter($artwork['items'], static fn (array $item): bool => $item['type'] === 'picture')
        )));
    }

    /**
     * @param Artwork $artwork
     * @param array<string, string> $names Old and new name
     * @return Artwork
     */
    public static function renamePictures(array $artwork, array $names): array
    {
        foreach ($artwork['items'] as &$item) {
            if ($item['type'] === 'picture') {
                $item['picture'] = $names[$item['picture']] ?? $item['picture'];
            }
        }

        return $artwork;
    }

    public static function isPicture(string $name): bool
    {
        return preg_match(self::PICTURE, $name) === 1;
    }

    /**
     * @param string|list<string>|array{int, int} $rule
     */
    private static function isAllowed(mixed $value, string|array $rule): bool
    {
        if (is_array($rule)) {
            return is_int($rule[0])
                ? (is_int($value) || is_float($value)) && $value >= $rule[0] && $value <= $rule[1]
                : in_array($value, $rule, true);
        }
        if ($rule === 'bool') {
            return is_bool($value);
        }
        if ($rule === 'filter' && $value === null) {
            return true;
        }

        return is_string($value) && match ($rule) {
            'color' => self::isColor($value),
            'filter' => ImageFilterEnum::tryFrom($value) !== null,
            'picture' => self::isPicture($value),
            // Line breaks are allowed, other control characters are not.
            'text' => preg_match('/^(?:[^\p{Cc}]|\n){0,' . self::MAX_TEXT . '}$/Du', $value) === 1,
            'link' => preg_match('/^[^\p{Cc}]{0,' . self::MAX_LINK . '}$/Du', $value) === 1,
            // A font of the app, or the name of a file in private/fonts. A missing file changes only the editor.
            'font' => isset(self::FONTS[$value]) || preg_match('/^[^\p{Cc}\/\\\\:*?"<>|]{1,100}\.ttf$/Diu', $value) === 1,
            default => false,
        };
    }

    private static function isColor(string $value): bool
    {
        return preg_match('/^#[0-9a-f]{6}$/Di', $value) === 1;
    }

    /**
     * @phpstan-assert true $condition
     */
    private static function assert(bool $condition, string $message): void
    {
        if (!$condition) {
            throw new StripDesignException(StripDesignException::INVALID, $message);
        }
    }
}
