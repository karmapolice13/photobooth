<?php

declare(strict_types=1);

namespace Photobooth\Tests\Unit\Service;

use Photobooth\Configuration\PhotoboothConfiguration;
use Photobooth\Service\LoggerService;
use Photobooth\Service\SeasonLookService;
use Photobooth\Service\StripDesignService;
use Photobooth\Utility\PathUtility;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Config\Definition\Processor;
use Symfony\Component\Filesystem\Filesystem;

/**
 * Which seasonal look the screens wear, by the setting and the dates of the strip designs.
 */
final class SeasonLookTest extends TestCase
{
    private const REPOSITORY = __DIR__ . '/../../..';
    private const AUTO = ['season' => 'auto', 'season_christmas' => 'christmas-b', 'season_halloween' => 'halloween-c', 'season_summer' => 'summer-a'];

    private ?string $previousRoot;
    private mixed $previousLogger;
    private string $root;

    protected function setUp(): void
    {
        $this->previousRoot = PathUtility::$rootPathCache;
        $this->previousLogger = $GLOBALS[LoggerService::class] ?? null;
        $logger = $this->createStub(LoggerService::class);
        $GLOBALS[LoggerService::class] = $logger;
        $temp = sys_get_temp_dir();
        $this->root = (realpath($temp) ?: $temp) . DIRECTORY_SEPARATOR . 'photobooth-look-' . bin2hex(random_bytes(6));
        $files = new Filesystem();
        foreach (glob(self::REPOSITORY . '/resources/strips/*-[abc]*') ?: [] as $directory) {
            $files->mirror($directory, $this->root . '/resources/strips/' . basename($directory));
        }
        foreach (array_merge(...array_values(SeasonLookService::LOOKS)) as $look) {
            $files->dumpFile($this->root . '/' . SeasonLookService::getStylesheet($look), 'html{}');
        }
        $files->mkdir($this->root . '/private/strips', 0700);
        PathUtility::$rootPathCache = $this->root . DIRECTORY_SEPARATOR;
    }

    protected function tearDown(): void
    {
        PathUtility::$rootPathCache = $this->previousRoot;
        if ($this->previousLogger === null) {
            unset($GLOBALS[LoggerService::class]);
        } else {
            $GLOBALS[LoggerService::class] = $this->previousLogger;
        }
        (new Filesystem())->remove($this->root);
    }

    /** @param array<string, mixed> $ui */
    private function lookOn(string $day, array $ui = self::AUTO, bool $isCameraBehind = false): ?string
    {
        $clock = static fn (): \DateTimeImmutable => new \DateTimeImmutable($day, new \DateTimeZone('Asia/Manila'));
        $service = new SeasonLookService(new StripDesignService(new NullLogger(), $clock), $clock);

        return $service->getLook(['ui' => $ui, 'preview' => ['mode' => 'device_cam', 'asBackground' => $isCameraBehind]]);
    }

    /** @param array<string, mixed> $choices */
    private function choose(array $choices): void
    {
        file_put_contents($this->root . '/private/strips/' . StripDesignService::CHOICES, json_encode($choices, JSON_THROW_ON_ERROR));
    }

    /** @return array<string, array{string, string|null}> */
    public static function days(): array
    {
        return [
            'before Christmas' => ['2026-11-15 23:59', null],
            'first day of Christmas' => ['2026-11-16 00:00', 'christmas-b'],
            'last evening of the year' => ['2026-12-31 23:59', 'christmas-b'],
            'New Year' => ['2027-01-01 00:00', 'christmas-b'],
            'last day of Christmas' => ['2027-01-06 23:59', 'christmas-b'],
            'after Christmas' => ['2027-01-07 00:00', null],
            'last day of February' => ['2027-02-28 12:00', null],
            'first day of summer' => ['2027-03-01 00:00', 'summer-a'],
            'last day of summer' => ['2027-05-31 23:59', 'summer-a'],
            'rainy season' => ['2027-07-15 12:00', null],
            'first day of Halloween' => ['2026-10-01 00:00', 'halloween-c'],
            'last day of Halloween' => ['2026-11-02 23:59', 'halloween-c'],
            'after Halloween' => ['2026-11-03 00:00', null],
        ];
    }

    #[DataProvider('days')]
    public function testTheLookFollowsTheDatesOfTheShippedDesigns(string $day, ?string $expected): void
    {
        self::assertSame($expected, $this->lookOn($day));
    }

    public function testDatesThatStaffChangedCount(): void
    {
        $this->choose([
            'christmas-a' => ['enabled' => true, 'season' => ['from' => '12-10', 'to' => '12-20']],
            'christmas-b-3' => ['enabled' => true, 'season' => ['from' => '12-24', 'to' => '12-31']],
            // Offered all year, so it has no dates.
            'christmas-c' => ['enabled' => true, 'season' => null],
            'halloween-a' => ['enabled' => false, 'season' => ['from' => '08-01', 'to' => '08-02']],
        ]);
        $days = ['2026-11-20', '2026-12-10', '2026-12-20', '2026-12-22', '2026-12-31', '2027-01-01', '2026-08-01', '2026-10-31', '2026-07-01'];
        self::assertSame(
            [null, 'christmas-b', 'christmas-b', null, 'christmas-b', null, 'halloween-c', 'halloween-c', null],
            array_map($this->lookOn(...), $days)
        );
    }

    public function testTheSeasonThatBeganLastWins(): void
    {
        $this->choose([
            'halloween-a' => ['enabled' => true, 'season' => ['from' => '10-01', 'to' => '12-05']],
            'christmas-a' => ['enabled' => true],
            'summer-a' => ['enabled' => true, 'season' => ['from' => '01-01', 'to' => '05-31']],
        ]);
        self::assertSame(
            ['halloween-c', 'christmas-b', 'christmas-b', 'summer-a'],
            array_map($this->lookOn(...), ['2026-11-15', '2026-11-16', '2026-12-31', '2027-01-03'])
        );
    }

    public function testAnOwnDesignDoesNotChangeTheDates(): void
    {
        $directory = $this->root . '/private/strips/summer-party';
        (new Filesystem())->mirror(self::REPOSITORY . '/tests/fixtures/strips/test-3', $directory);
        $data = json_decode((string) file_get_contents($directory . '/strip.json'), true, flags: JSON_THROW_ON_ERROR);
        file_put_contents($directory . '/strip.json', json_encode(['id' => 'summer-party', 'season' => ['from' => '08-01', 'to' => '08-31']] + $data, JSON_THROW_ON_ERROR));

        self::assertNull($this->lookOn('2026-08-10'));
    }

    public function testOffAndOneLookIgnoreTheDates(): void
    {
        self::assertNull($this->lookOn('2026-12-24', ['season' => 'off'] + self::AUTO));
        self::assertNull($this->lookOn('2026-12-24', []));
        self::assertSame('summer-c', $this->lookOn('2026-12-24', ['season' => 'summer-c'] + self::AUTO));
        self::assertSame('christmas-a', $this->lookOn('2026-12-24', ['season' => 'auto']));
    }

    public function testNothingCoversTheCameraPictureBehindTheStartPage(): void
    {
        self::assertNull($this->lookOn('2026-12-24', self::AUTO, true));
        self::assertNull($this->lookOn('2026-12-24', ['season' => 'summer-c'], true));
    }

    public function testAMissingLookGivesTheNormalScreens(): void
    {
        self::assertNull($this->lookOn('2026-12-24', ['season' => 'easter-a']));
        self::assertNull($this->lookOn('2026-12-24', ['season' => '../../config']));
        unlink($this->root . '/' . SeasonLookService::getStylesheet('christmas-b'));
        self::assertNull($this->lookOn('2026-12-24'));
        self::assertSame('christmas-a', $this->lookOn('2026-12-24', ['season_christmas' => 'christmas-a'] + self::AUTO));
    }

    public function testUnknownSettingsBecomeTheDefault(): void
    {
        $read = static fn (array $ui): array => array_intersect_key(
            (new Processor())->processConfiguration(new PhotoboothConfiguration(), [['ui' => $ui]])['ui'],
            self::AUTO
        );
        $default = ['season' => 'off', 'season_christmas' => 'christmas-a', 'season_halloween' => 'halloween-a', 'season_summer' => 'summer-a'];
        self::assertEquals($default, $read([]));
        self::assertEquals($default, $read(['season' => 'easter-a', 'season_christmas' => 'summer-a', 'season_halloween' => null, 'season_summer' => '']));
        self::assertEquals(self::AUTO, $read(self::AUTO));
    }

    public function testEveryLookHasItsFiles(): void
    {
        foreach (SeasonLookService::LOOKS as $season => $looks) {
            foreach ($looks as $look) {
                self::assertStringStartsWith($season . '-', $look);
                self::assertFileExists(self::REPOSITORY . '/assets/sass/season-' . $look . '.scss');
                self::assertFileExists(self::REPOSITORY . '/' . SeasonLookService::getPicture($look));
                self::assertFileExists(self::REPOSITORY . '/resources/strips/' . $look . '/strip.json');
            }
        }
    }
}
