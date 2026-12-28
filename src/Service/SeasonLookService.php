<?php

declare(strict_types=1);

namespace Photobooth\Service;

use Photobooth\Utility\MotionUtility;
use Photobooth\Utility\PathUtility;
use Photobooth\Utility\StartPageUtility;

/**
 * Decides which seasonal look the screens of the guests wear today. docs/workflow.md has the rules.
 *
 * Setting ui.season: "off", "auto", or one look. With "auto", ui.season_<season> is the look of each season. An own
 * screen is "own:<id>", see ScreenDesignService. If it is missing or broken, guests see the normal screens.
 *
 * The days of a season are those of its seasonal strip designs, with the dates that staff chose. Any day of any
 * design counts, but only of designs that are on. If none of them is on, all of them count. Designs that are
 * offered all year have no dates, so they do not count. If staff let seasons overlap, the one that began last wins.
 *
 * With ui.season_random, all screens of the theme take turns, see RandomScreenService. The theme is the season of
 * the chosen screen, or of today with "auto".
 *
 * @phpstan-import-type Season from StripDesignService
 * @phpstan-import-type Entry from ScreenDesignService
 * @phpstan-import-type Mix from RandomScreenService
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

    /** The names in the section ui of the configuration. Only api/screens.php changes them. */
    public const SETTINGS = ['season', 'season_christmas', 'season_halloween', 'season_summer', 'season_random', 'animations'];

    /** @var \Closure(): \DateTimeImmutable */
    private readonly \Closure $clock;
    private readonly RandomScreenService $random;

    /**
     * @param (\Closure(): \DateTimeImmutable)|null $clock Time in the time zone of the booth, only given by tests
     */
    public function __construct(
        private readonly StripDesignService $designs,
        ?\Closure $clock = null,
        private readonly ScreenDesignService $screens = new ScreenDesignService(),
        ?RandomScreenService $random = null,
    ) {
        $this->clock = $clock ?? static fn (): \DateTimeImmutable => new \DateTimeImmutable();
        $this->random = $random ?? new RandomScreenService();
    }

    public static function getInstance(): self
    {
        return $GLOBALS[self::class] ??= new self(StripDesignService::getInstance(), null, ScreenDesignService::getInstance());
    }

    public static function getStylesheet(string $look): string
    {
        return 'resources/css/season-' . $look . '.css';
    }

    /**
     * The allowed values of a setting, the default first. An unknown name has none.
     *
     * @return list<string>
     */
    public static function getValues(string $setting): array
    {
        return match ($setting) {
            'season' => [self::OFF, self::AUTO, ...array_merge(...array_values(self::LOOKS))],
            // Stored as true or false
            'animations' => ['on', 'off'],
            'season_random' => ['off', 'on'],
            default => self::LOOKS[str_replace('season_', '', $setting)] ?? [],
        };
    }

    /**
     * True for the values above, and for own screens. It does not check that the own screen is there.
     */
    public static function isValue(string $setting, mixed $value): bool
    {
        return in_array($value, self::getValues($setting), true)
            || (in_array($setting, self::SETTINGS, true) && !self::isSwitch($setting) && ScreenDesignService::getOwnId($value) !== null);
    }

    /**
     * True for settings that are stored as true or false.
     */
    public static function isSwitch(string $setting): bool
    {
        return $setting === 'animations' || $setting === 'season_random';
    }

    /**
     * A picture of the start page. "off" gives that of the normal screens.
     */
    public static function getPicture(string $look): string
    {
        return 'resources/img/seasons/' . ($look === self::OFF ? 'normal' : $look) . '/preview.jpg';
    }

    /**
     * The look of today, or null for the normal screens. A look without its file is left out.
     *
     * @param array<string, mixed> $config
     */
    public function getLook(array $config): ?string
    {
        $setting = $config['ui']['season'] ?? self::OFF;
        if ($setting === self::OFF || self::isCameraBehind($config)) {
            return null;
        }
        $mix = $this->getMix($config);
        if ($mix !== null) {
            return $this->random->getCurrent($mix);
        }
        $season = $setting === self::AUTO ? $this->getSeason() : null;
        $look = $season === null ? $setting : $config['ui']['season_' . $season] ?? self::LOOKS[$season][0];
        $id = ScreenDesignService::getOwnId($look);
        if ($id !== null) {
            return $this->screens->find($id) === null ? null : $look;
        }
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
     * Call this while the start page waits, before the look is asked for. With "Randomize theme", the next screen may
     * be due. Only the booth itself moves it, so phones and other computers in the network change nothing.
     *
     * @param array<string, mixed> $config
     * @param array<string, mixed> $server $_SERVER
     */
    public function moveOn(array $config, array $server): void
    {
        // Guests who are asked to continue their strip are still on their visit.
        $mix = UnfinishedStripService::isBooth($server) ? $this->getMix($config) : null;
        if ($mix !== null && !(new UnfinishedStripService($config))->isWaiting()) {
            $this->random->moveOn($mix);
        }
    }

    /**
     * Call this for each photo. With "Randomize theme", the next guests see another screen.
     *
     * @param array<string, mixed> $config
     * @param array<string, mixed> $server $_SERVER
     */
    public function rememberVisit(array $config, array $server): void
    {
        $mix = UnfinishedStripService::isBooth($server) ? $this->getMix($config) : null;
        if ($mix !== null) {
            $this->random->rememberVisit($mix);
        }
    }

    /**
     * Staff turned "Randomize theme" on, so it begins with the chosen screen.
     */
    public function restartRandom(): void
    {
        $this->random->restart();
    }

    /**
     * What takes turns now, or null if there is only the chosen screen.
     *
     * @param array<string, mixed> $config
     * @return Mix|null
     */
    private function getMix(array $config): ?array
    {
        if (empty($config['ui']['season_random']) || self::isCameraBehind($config)) {
            return null;
        }
        $theme = $this->getTheme($config);
        $screens = $theme === null ? [] : $this->getScreens($theme, $this->screens->list());
        if ($theme === null || count($screens) < 2) {
            return null;
        }
        $setting = $config['ui']['season'];

        return [
            'theme' => $theme,
            'screens' => $screens,
            'chosen' => $setting === self::AUTO ? $config['ui']['season_' . $theme] ?? self::LOOKS[$theme][0] : $setting,
        ];
    }

    /**
     * The season of the chosen screen, or of today with "auto". Null for the normal screens and own ones without a season.
     *
     * @param array<string, mixed> $config
     */
    private function getTheme(array $config): ?string
    {
        $setting = $config['ui']['season'] ?? self::OFF;
        if ($setting === self::AUTO) {
            return $this->getSeason();
        }
        $id = ScreenDesignService::getOwnId($setting);
        if ($id !== null) {
            return $this->screens->find($id)['screen']['season'] ?? null;
        }

        return array_find_key(self::LOOKS, static fn (array $looks): bool => in_array($setting, $looks, true));
    }

    /**
     * All screens of a season that work, those of the app first.
     *
     * @param list<Entry> $own
     * @return list<string>
     */
    private function getScreens(string $season, array $own): array
    {
        $own = array_filter($own, static fn (array $screen): bool => $screen['season'] === $season && $screen['reason'] === null);

        return [
            ...array_values(array_filter(self::LOOKS[$season], static fn (string $look): bool => is_file(PathUtility::getAbsolutePath(self::getStylesheet($look))))),
            ...array_column($own, 'look'),
        ];
    }

    /**
     * The camera picture is behind the start page then, and nothing may cover it.
     *
     * @param array<string, mixed> $config
     */
    public static function isCameraBehind(array $config): bool
    {
        return !empty($config['preview']['asBackground']) && ($config['preview']['mode'] ?? '') === 'device_cam';
    }

    /**
     * Everything the Booth Screens page shows. api/screens.php describes it.
     *
     * @param array<string, mixed> $config
     * @return array{season: string, looks: array<string, string>, today: string, dates: \ArrayObject<string, non-empty-list<Season>>, isCameraBehind: bool, random: array{on: bool, theme: string|null, screens: array<string, list<string>>}, animations: bool, motion: array<string, string>, own: list<Entry>, start: array<string, mixed>, view: array{data: array<string, mixed>, urls: array<string, string>}|null}
     */
    public function getOverview(array $config): array
    {
        $looks = [];
        foreach (self::LOOKS as $season => $values) {
            $looks[$season] = $config['ui']['season_' . $season] ?? $values[0];
        }

        $today = $this->getLook($config) ?? self::OFF;
        $own = $this->screens->list();
        $screens = [];
        foreach (array_keys(self::LOOKS) as $season) {
            $screens[$season] = $this->getScreens($season, $own);
        }

        return [
            'season' => $config['ui']['season'] ?? self::OFF,
            'looks' => $looks,
            'today' => $today,
            // An object in JSON, also without a season
            'dates' => new \ArrayObject($this->getSeasons()),
            'isCameraBehind' => self::isCameraBehind($config),
            'random' => [
                'on' => !empty($config['ui']['season_random']),
                'theme' => $this->getTheme($config),
                'screens' => $screens,
            ],
            'animations' => $config['ui']['animations'] ?? true,
            'motion' => MotionUtility::getChoices($config),
            'own' => $own,
            'start' => StartPageUtility::describe($config),
            // The content of a look of the app that is shown today, for the small picture of the start page
            'view' => $today === self::OFF || ScreenDesignService::getOwnId($today) !== null ? null : $this->screens->getAppView($today),
        ];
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
        $id = ScreenDesignService::getOwnId($look);
        if ($id !== null) {
            // With the token, an open page also sees that the screen itself was changed.
            $look .= ':' . ($this->screens->find($id)['token'] ?? '');

            return ['look' => $look, 'stylesheet' => PathUtility::getPublicPath('api/screenStyle.php') . '?look=' . rawurlencode($look)];
        }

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
     * The days of each season, sorted and without duplicates. A season whose designs have no dates is left out.
     *
     * @return array<string, non-empty-list<Season>>
     */
    public function getSeasons(): array
    {
        $dates = [];
        foreach ($this->designs->inspect(true) as $id => $inspection) {
            $range = $inspection['design']['season'] ?? null;
            $season = explode('-', (string) $id)[0];
            if ($range !== null && $inspection['isSeasonal'] && isset(self::LOOKS[$season])) {
                $dates[$season][$inspection['enabled'] ? 'on' : 'off'][] = $range;
            }
        }

        return array_map(static function (array $ranges): array {
            $ranges = $ranges['on'] ?? $ranges['off'];
            sort($ranges);

            return array_values(array_unique($ranges, SORT_REGULAR));
        }, $dates);
    }
}
