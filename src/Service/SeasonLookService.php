<?php

declare(strict_types=1);

namespace Photobooth\Service;

use Photobooth\Utility\PathUtility;

/**
 * Decides which seasonal look the screens of the guests wear today. docs/workflow.md has the rules.
 *
 * Setting ui.season: "off", "auto", or one look. With "auto", ui.season_<season> is the look of each season.
 *
 * The days of a season are those of its seasonal strip designs, with the dates that staff chose. Any day of any
 * design counts, but only of designs that are on. If none of them is on, all of them count. Designs that are
 * offered all year have no dates, so they do not count. If staff let seasons overlap, the one that began last wins.
 *
 * @phpstan-import-type Season from StripDesignService
 */
class SeasonLookService
{
    public const OFF = 'off';
    public const AUTO = 'auto';
    /** The first look of each season is the default. */
    public const LOOKS = [
        'christmas' => ['christmas-a', 'christmas-b', 'christmas-c'],
        'halloween' => ['halloween-a', 'halloween-b', 'halloween-c'],
        'summer' => ['summer-a', 'summer-b', 'summer-c'],
    ];

    /** @var \Closure(): \DateTimeImmutable */
    private readonly \Closure $clock;

    /**
     * @param (\Closure(): \DateTimeImmutable)|null $clock Time in the time zone of the booth, only given by tests
     */
    public function __construct(private readonly StripDesignService $designs, ?\Closure $clock = null)
    {
        $this->clock = $clock ?? static fn (): \DateTimeImmutable => new \DateTimeImmutable();
    }

    public static function getInstance(): self
    {
        return $GLOBALS[self::class] ??= new self(StripDesignService::getInstance());
    }

    public static function getStylesheet(string $look): string
    {
        return 'resources/css/season-' . $look . '.css';
    }

    public static function getPicture(string $look): string
    {
        return 'resources/img/seasons/' . $look . '/preview.jpg';
    }

    /**
     * The look of today, or null for the normal screens. A look without its file is left out.
     *
     * @param array<string, mixed> $config
     */
    public function getLook(array $config): ?string
    {
        $setting = $config['ui']['season'] ?? self::OFF;
        // The camera picture is behind the start page then, and nothing may cover it.
        $preview = $config['preview'] ?? [];
        if ($setting === self::OFF || (!empty($preview['asBackground']) && ($preview['mode'] ?? '') === 'device_cam')) {
            return null;
        }
        $season = $setting === self::AUTO ? $this->getSeason() : null;
        $look = $season === null ? $setting : $config['ui']['season_' . $season] ?? self::LOOKS[$season][0];
        if (!in_array($look, array_merge(...array_values(self::LOOKS)), true)) {
            return null;
        }
        if (!is_file(PathUtility::getAbsolutePath(self::getStylesheet($look)))) {
            LoggerService::getInstance()->getLogger('main')->error('The files of a seasonal look are missing: ' . $look);

            return null;
        }

        return $look;
    }

    /**
     * What an open page needs to change its look, or null for the normal screens.
     *
     * @param array<string, mixed> $config
     * @return array{look: string, stylesheet: string}|null
     */
    public function describe(array $config): ?array
    {
        $look = $this->getLook($config);

        return $look === null ? null : [
            'look' => $look,
            'stylesheet' => AssetService::getInstance()->getUrl(self::getStylesheet($look)),
        ];
    }

    /**
     * The season of today, or null.
     */
    public function getSeason(): ?string
    {
        $today = ($this->clock)()->setTime(0, 0);
        $found = null;
        $began = null;
        foreach ($this->getSeasons() as $season => $ranges) {
            foreach ($ranges as $range) {
                if (!StripDesignService::isInSeason($range, $today)) {
                    continue;
                }
                $start = $today->format('Y') . '-' . $range['from'];
                if ($range['from'] > $today->format('m-d')) {
                    $start = ((int) $today->format('Y') - 1) . '-' . $range['from'];
                }
                if ($began === null || $start > $began) {
                    [$found, $began] = [$season, $start];
                }
            }
        }

        return $found;
    }

    /**
     * @return array<string, list<Season>>
     */
    private function getSeasons(): array
    {
        $dates = [];
        foreach ($this->designs->inspect(true) as $id => $inspection) {
            $range = $inspection['design']['season'] ?? null;
            $season = explode('-', (string) $id)[0];
            if ($range !== null && $inspection['isSeasonal'] && isset(self::LOOKS[$season])) {
                $dates[$season][$inspection['enabled'] ? 'on' : 'off'][] = $range;
            }
        }

        return array_map(static fn (array $ranges): array => $ranges['on'] ?? $ranges['off'], $dates);
    }
}
