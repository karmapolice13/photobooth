<?php

declare(strict_types=1);

namespace Photobooth\Tests\Unit\Service;

use Photobooth\Exception\StripDesignException;
use Photobooth\Service\StripDesignEditorService;
use Photobooth\Service\StripDesignService;
use Photobooth\Utility\PathUtility;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Filesystem\Filesystem;

/**
 * The designs that come with the app, and the days on which guests can choose a design.
 */
final class StripSeasonTest extends TestCase
{
    private const REPOSITORY = __DIR__ . '/../../..';
    private const CHRISTMAS = ['from' => '11-16', 'to' => '01-06'];

    private ?string $previousRoot;
    private mixed $previousDocumentRoot;
    private string $root;
    private string $now = '2026-12-24 12:00';

    protected function setUp(): void
    {
        $this->previousRoot = PathUtility::$rootPathCache;
        $this->previousDocumentRoot = $_SERVER['DOCUMENT_ROOT'] ?? null;
        $temp = sys_get_temp_dir();
        $this->root = (realpath($temp) ?: $temp) . DIRECTORY_SEPARATOR . 'photobooth-season-' . bin2hex(random_bytes(6));
        mkdir($this->root . '/private/strips', 0700, true);
        PathUtility::$rootPathCache = $this->root . DIRECTORY_SEPARATOR;
        $_SERVER['DOCUMENT_ROOT'] = $this->root;
    }

    protected function tearDown(): void
    {
        PathUtility::$rootPathCache = $this->previousRoot;
        $_SERVER['DOCUMENT_ROOT'] = $this->previousDocumentRoot;
        (new Filesystem())->remove($this->root);
    }

    private function service(string $timeZone = 'Asia/Manila'): StripDesignService
    {
        return new StripDesignService(
            new NullLogger(),
            fn (): \DateTimeImmutable => new \DateTimeImmutable($this->now, new \DateTimeZone($timeZone))
        );
    }

    private function editor(): StripDesignEditorService
    {
        return new StripDesignEditorService($this->service());
    }

    /** @return list<string> */
    private function idsOfToday(): array
    {
        return array_keys($this->service()->getDesigns());
    }

    private function ship(string ...$ids): void
    {
        foreach ($ids as $id) {
            (new Filesystem())->mirror(self::REPOSITORY . '/resources/strips/' . $id, $this->root . '/resources/strips/' . $id);
        }
    }

    /**
     * @param array<string, mixed> $changes
     */
    private function addOwn(string $id, array $changes = []): void
    {
        $directory = $this->root . '/private/strips/' . $id;
        $fixture = self::REPOSITORY . '/tests/fixtures/strips/test-3';
        (new Filesystem())->mirror($fixture, $directory);
        $data = json_decode((string) file_get_contents($fixture . '/strip.json'), true, flags: JSON_THROW_ON_ERROR);
        file_put_contents($directory . '/strip.json', json_encode(array_replace($data, ['id' => $id], $changes), JSON_THROW_ON_ERROR));
    }

    /**
     * @param array<string, mixed>|string $choices
     */
    private function choose(array|string $choices): void
    {
        file_put_contents(
            $this->root . '/private/strips/' . StripDesignService::CHOICES,
            is_string($choices) ? $choices : json_encode($choices, JSON_THROW_ON_ERROR)
        );
    }

    /** @return \Generator<string, array{array{from: string, to: string}|null, string, bool}> */
    public static function days(): \Generator
    {
        $halloween = ['from' => '10-01', 'to' => '11-02'];
        $oneDay = ['from' => '02-14', 'to' => '02-14'];
        // 2028 has a February 29.
        $leapDay = ['from' => '02-29', 'to' => '02-29'];
        $february = ['from' => '02-01', 'to' => '02-29'];
        $fromLeapDay = ['from' => '02-29', 'to' => '02-28'];
        $untilFebruary = ['from' => '03-01', 'to' => '02-28'];
        foreach ([
            [null, ['2026-07-01'], []],
            [self::CHRISTMAS, ['2026-11-16', '2026-12-31', '2027-01-01', '2027-01-06'], ['2026-11-15', '2027-01-07']],
            [$halloween, ['2026-10-01', '2026-11-02'], ['2026-09-30', '2026-11-03']],
            [$oneDay, ['2026-02-14'], ['2026-02-13', '2026-02-15']],
            [$leapDay, ['2027-02-28', '2028-02-29'], ['2027-02-27', '2027-03-01', '2028-02-28', '2028-03-01']],
            [$february, ['2027-02-28', '2028-02-29'], ['2027-03-01', '2028-03-01']],
            [$fromLeapDay, ['2027-02-28', '2027-07-01', '2028-02-28', '2028-02-29'], []],
            [$untilFebruary, ['2027-02-28', '2028-02-28', '2028-03-01'], ['2028-02-29']],
        ] as [$season, $inside, $outside]) {
            foreach ([...$inside, ...$outside] as $day) {
                yield implode(' to ', $season ?? ['all year']) . ' on ' . $day => [$season, $day, in_array($day, $inside, true)];
            }
        }
    }

    /** @param array{from: string, to: string}|null $season */
    #[DataProvider('days')]
    public function testBothDaysCountAlsoPastNewYearAndInALeapYear(?array $season, string $day, bool $expected): void
    {
        self::assertSame($expected, StripDesignService::isInSeason($season, new \DateTimeImmutable($day . ' 12:00')));
    }

    /** @return array<string, array{mixed}> */
    public static function wrongSeasons(): array
    {
        return [
            'text' => ['11-16'],
            'null' => [null],
            'one day' => [['from' => '11-16']],
            'unknown field' => [self::CHRISTMAS + ['year' => 2026]],
            'no such day' => [['from' => '02-30', 'to' => '03-01']],
            'no such month' => [['from' => '13-01', 'to' => '03-01']],
            'other form' => [['from' => '1-6', 'to' => '03-01']],
            'line break' => [['from' => "11-16\n", 'to' => '01-06']],
            'number' => [['from' => 1116, 'to' => '01-06']],
        ];
    }

    #[DataProvider('wrongSeasons')]
    public function testADesignWithWrongDatesIsLeftOut(mixed $season): void
    {
        $this->addOwn('own', ['season' => $season]);

        self::assertSame([], $this->idsOfToday());
        self::assertStringContainsString('season', (string) $this->service()->inspect()['own']['reason']);
    }

    public function testAnOwnDesignIsOnlyOfferedOnItsDays(): void
    {
        $this->addOwn('always', ['group' => 'other']);
        $this->addOwn('own', ['season' => self::CHRISTMAS]);
        self::assertSame(['always', 'own'], $this->idsOfToday());

        $this->now = '2027-01-07 00:00';
        self::assertSame(['always'], $this->idsOfToday());
        // Guests who chose right before midnight keep their design. A design that is off is never used.
        self::assertSame('own', $this->service()->resolve('own')['id'] ?? null);
        self::assertSame('always', $this->service()->resolve(null)['id'] ?? null);
        $this->addOwn('own', ['season' => self::CHRISTMAS, 'enabled' => false]);
        self::assertSame('always', $this->service()->resolve('own')['id'] ?? null);
    }

    public function testTheDayChangesAtMidnightOfTheBooth(): void
    {
        $this->now = '2026-12-31 23:59:30';
        self::assertSame(30, $this->service()->getSecondsUntilTomorrow());
        $this->now = '2027-01-01 00:00:00';
        self::assertSame(86400, $this->service()->getSecondsUntilTomorrow());
        // The clocks go forward, so this day has 23 hours.
        $this->now = '2026-03-29 00:00:00';
        self::assertSame(23 * 3600, $this->service('Europe/Berlin')->getSecondsUntilTomorrow());

        // Without a clock from a test, the time zone of the app counts.
        $previous = date_default_timezone_get();
        try {
            foreach (['Pacific/Kiritimati', 'Pacific/Pago_Pago'] as $zone) {
                date_default_timezone_set($zone);
                $today = (new \DateTimeImmutable('now', new \DateTimeZone($zone)))->format('m-d');
                $this->addOwn('own', ['season' => ['from' => $today, 'to' => $today]]);
                self::assertSame(['own'], array_keys((new StripDesignService(new NullLogger()))->getDesigns()), $zone);
            }
        } finally {
            date_default_timezone_set($previous);
        }
    }

    public function testSeasonalDesignsAreOffUntilStaffTurnThemOn(): void
    {
        $this->ship('christmas-a', 'christmas-a-3', 'summer-a');
        $this->addOwn('own');
        self::assertSame(['own'], $this->idsOfToday());
        self::assertSame(['own'], array_keys($this->service()->inspect()));

        $this->choose(['christmas-a' => ['enabled' => true], 'christmas-a-3' => ['enabled' => true], 'summer-a' => ['enabled' => true]]);
        self::assertSame(['own', 'christmas-a', 'christmas-a-3'], $this->idsOfToday());
        $menu = $this->service()->getMenu();
        self::assertSame(['christmas-a', 'christmas-a'], [$menu[1]['group'], $menu[2]['group']]);
        self::assertStringStartsWith('/resources/strips/christmas-a/template.png?v=', (string) $menu[1]['templateUrl']);

        $this->now = '2027-04-01 12:00';
        self::assertSame(['own', 'summer-a'], $this->idsOfToday());
    }

    public function testChoicesWithMistakesTurnNothingOn(): void
    {
        $this->ship('christmas-a', 'christmas-b', 'christmas-c');
        $this->choose('{"christmas-a": {"enabled": tr');
        self::assertSame([], $this->idsOfToday());

        $this->choose([
            'christmas-a' => ['enabled' => 'yes'],
            'christmas-b' => ['enabled' => true, 'season' => ['from' => 'x']],
            'christmas-c' => true,
            'gone' => ['enabled' => true],
        ]);
        self::assertSame(['christmas-b'], $this->idsOfToday());
        self::assertSame(self::CHRISTMAS, $this->service()->getDesigns()['christmas-b']['season']);
    }

    public function testAnOwnDesignTakesThePlaceOfASeasonalOneWithItsId(): void
    {
        $this->ship('christmas-a');
        $this->choose(['christmas-a' => ['enabled' => true]]);
        $this->addOwn('christmas-a', ['name' => 'Mine']);

        self::assertSame('Mine', $this->service()->getDesigns()['christmas-a']['name']);
        self::assertStringStartsWith('/private/strips/', (string) $this->service()->getMenu()[0]['templateUrl']);
        self::assertCount(1, $this->editor()->list());
    }

    public function testDesignsOfTheSameGroupOnlyCollideOnTheSameDay(): void
    {
        $this->addOwn('one', ['group' => 'x', 'season' => self::CHRISTMAS]);
        $this->addOwn('two', ['group' => 'x', 'season' => ['from' => '01-06', 'to' => '05-01']]);
        self::assertSame(['one'], $this->idsOfToday());
        self::assertNull($this->service()->inspect()['two']['reason']);

        $this->now = '2027-01-06 12:00';
        self::assertSame(['one'], $this->idsOfToday());
        self::assertStringContainsString('one', (string) $this->service()->inspect()['two']['reason']);
        $this->now = '2027-01-07 12:00';
        self::assertSame(['two'], $this->idsOfToday());
    }

    public function testStaffTurnOnASeasonAndChangeItsDates(): void
    {
        $this->ship('christmas-a', 'christmas-a-3', 'summer-a');
        $this->choose(['from-another-version' => ['enabled' => true]]);
        $this->editor()->changeSeasonal(['christmas-a', 'christmas-a-3'], ['enabled' => true]);
        self::assertSame(['christmas-a', 'christmas-a-3'], $this->idsOfToday());
        $entry = $this->editor()->get('christmas-a');
        self::assertSame([true, true, true, true, self::CHRISTMAS], [$entry['enabled'], $entry['used'], $entry['isSeasonal'], $entry['isToday'], $entry['season']]);

        $this->editor()->changeSeasonal(['christmas-a'], ['season' => ['from' => '12-01', 'to' => '12-23']]);
        self::assertSame(['christmas-a-3'], $this->idsOfToday());
        self::assertSame([true, false, false], array_values(array_intersect_key($this->editor()->get('christmas-a'), ['enabled' => 1, 'used' => 1, 'isToday' => 1])));
        $this->editor()->changeSeasonal(['summer-a'], ['season' => null]);
        self::assertSame(['christmas-a-3'], $this->idsOfToday(), 'New dates do not turn a design on.');
        $this->editor()->changeSeasonal(['summer-a'], ['enabled' => true]);
        self::assertSame(['christmas-a-3', 'summer-a'], $this->idsOfToday());
        $this->editor()->changeSeasonal(['christmas-a-3', 'summer-a'], ['enabled' => false]);
        self::assertSame([], $this->idsOfToday());
        self::assertNull($this->editor()->get('summer-a')['season']);

        self::assertTrue($this->service()->getChoices()['from-another-version']['enabled'] ?? null);
        self::assertFileEquals(self::REPOSITORY . '/resources/strips/christmas-a/strip.json', $this->root . '/resources/strips/christmas-a/strip.json');
    }

    public function testNothingChangesAfterAWrongRequest(): void
    {
        $this->ship('christmas-a');
        $this->addOwn('own');
        foreach ([
            [['christmas-a', 'own'], ['enabled' => true]],
            [['christmas-a', 'gone'], ['enabled' => true]],
            [['christmas-a', '../strips/christmas-a'], ['enabled' => true]],
            [['christmas-a', 5], ['enabled' => true]],
            [[], ['enabled' => true]],
            ['christmas-a', ['enabled' => true]],
            [['christmas-a'], ['season' => ['from' => '02-30', 'to' => '03-01']]],
        ] as [$ids, $changes]) {
            try {
                $this->editor()->changeSeasonal($ids, $changes);
                self::fail(json_encode([$ids, $changes], JSON_THROW_ON_ERROR));
            } catch (StripDesignException) {
                self::assertFileDoesNotExist($this->root . '/private/strips/' . StripDesignService::CHOICES);
            }
        }
    }

    public function testSeasonalDesignsAreNotEditedOrDeletedButCopied(): void
    {
        $this->ship('christmas-a', 'christmas-a-3');
        $entry = $this->editor()->get('christmas-a');
        self::assertNotNull($entry['data']);
        foreach ([
            fn () => $this->editor()->save($entry['data'], $entry['token']),
            fn () => $this->editor()->setEnabled('christmas-a', true, $entry['token']),
            fn () => $this->editor()->setSeason('christmas-a', null, $entry['token']),
            fn () => $this->editor()->delete('christmas-a', $entry['token']),
        ] as $number => $forbidden) {
            try {
                $forbidden();
                self::fail('Change ' . $number . ' was possible.');
            } catch (StripDesignException) {
                self::assertFileExists($this->root . '/resources/strips/christmas-a/strip.json');
            }
        }

        $copy = $this->editor()->duplicate('christmas-a');
        $second = $this->editor()->duplicate('christmas-a-3', $copy['name']);
        self::assertSame('Maligayang Pasko 2', $copy['name']);
        self::assertSame([false, false, self::CHRISTMAS], [$copy['isSeasonal'], $copy['enabled'], $copy['season']]);
        self::assertFileEquals($this->root . '/resources/strips/christmas-a/template.png', $this->root . '/private/strips/' . $copy['id'] . '/template.png');

        // The originals and the copies can be on together.
        $this->editor()->changeSeasonal(['christmas-a', 'christmas-a-3'], ['enabled' => true]);
        self::assertTrue($this->editor()->setEnabled($copy['id'], true, $copy['token'])['used']);
        self::assertTrue($this->editor()->setEnabled($second['id'], true, $second['token'])['used']);
        self::assertSame(['Maligayang Pasko 2', 'Maligayang Pasko 2', 'christmas-a', 'christmas-a'], array_column($this->service()->getMenu(), 'group'));
        $this->editor()->delete($copy['id'], $this->editor()->get($copy['id'])['token']);
        self::assertCount(3, $this->idsOfToday());
    }

    public function testStaffSetTheDatesOfAnOwnDesign(): void
    {
        $this->addOwn('own');
        $entry = $this->editor()->setSeason('own', ['from' => '03-01', 'to' => '05-31'], $this->editor()->get('own')['token']);
        self::assertSame([true, false, false, ['from' => '03-01', 'to' => '05-31']], [$entry['enabled'], $entry['used'], $entry['isToday'], $entry['season']]);
        self::assertSame([], $this->idsOfToday());
        self::assertNotNull($entry['data']);
        self::assertSame($entry['season'], $entry['data']['season'] ?? null);
        // The editor keeps the dates.
        $entry = $this->editor()->save($entry['data'], $entry['token']);
        self::assertSame('03-01', $entry['season']['from'] ?? null);

        $entry = $this->editor()->setSeason('own', null, $entry['token']);
        self::assertNull($entry['season']);
        self::assertSame(['own'], $this->idsOfToday());
        $this->expectException(StripDesignException::class);
        $this->editor()->setSeason('own', self::CHRISTMAS, 'old');
    }

    public function testTheDesignsOfTheAppAreComplete(): void
    {
        $names = [
            'christmas-a' => 'Maligayang Pasko', 'christmas-b' => 'Mistletoe', 'christmas-c' => 'Silent Night',
            'halloween-a' => 'Happy Halloween', 'halloween-b' => 'Moonlight', 'halloween-c' => 'Star Web',
            'summer-a' => 'Sun', 'summer-b' => 'Surf', 'summer-c' => 'Beach',
        ];
        $seasons = [
            'christmas' => self::CHRISTMAS,
            'halloween' => ['from' => '10-01', 'to' => '11-02'],
            'summer' => ['from' => '03-01', 'to' => '05-31'],
        ];
        $folder = self::REPOSITORY . '/resources/strips';
        $expected = [];
        foreach ($names as $look => $name) {
            foreach ([$look => 4, $look . '-3' => 3] as $id => $shotCount) {
                $expected[] = $id;
                $data = json_decode((string) file_get_contents($folder . '/' . $id . '/strip.json'), true, flags: JSON_THROW_ON_ERROR);
                self::assertFalse($data['enabled'], $id);
                $design = $this->service()->validate($data, $id, $folder . '/' . $id);
                self::assertSame(
                    [$name, $look, $shotCount, $seasons[explode('-', $look)[0]], 'single-strip', 'overlay'],
                    [$design['name'], $design['group'], $design['shotCount'], $design['season'], $design['sheetMode'], $design['renderLayer']]
                );
                $picture = imagecreatefrompng($folder . '/' . $id . '/template.png');
                self::assertNotFalse($picture);
                self::assertSame([600, 1800], [imagesx($picture), imagesy($picture)], $id);
                foreach ($design['slots'] as $slot) {
                    self::assertGreaterThanOrEqual(36, min($slot['x'], $slot['y'], 600 - $slot['x'] - $slot['w'], 1800 - $slot['y'] - $slot['h']), $id);
                    // The photo shows in the middle and in the lower left corner.
                    foreach ([[0.5, 0.5], [0.02, 0.98]] as [$x, $y]) {
                        $alpha = imagecolorat($picture, (int) ($slot['x'] + $slot['w'] * $x), (int) ($slot['y'] + $slot['h'] * $y)) >> 24;
                        self::assertSame(127, $alpha, $id . ' covers photo ' . $slot['index']);
                    }
                }
            }
        }
        $folders = array_map(basename(...), glob($folder . '/*', GLOB_ONLYDIR) ?: []);
        self::assertSame($expected, $folders);
    }
}
