<?php

declare(strict_types=1);

namespace Photobooth\Tests\Unit\Service;

use Photobooth\Configuration\PhotoboothConfiguration;
use Photobooth\Service\EventService;
use Photobooth\Service\LoggerService;
use Photobooth\Service\RandomScreenService;
use Photobooth\Service\SeasonLookService;
use Photobooth\Service\StripDesignService;
use Photobooth\Utility\PathUtility;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Config\Definition\Processor;
use Symfony\Component\Filesystem\Filesystem;

/**
 * "Randomize theme": which screen comes next, and what moves it.
 */
final class RandomScreenTest extends TestCase
{
    private const REPOSITORY = __DIR__ . '/../../..';
    private const BOOTH = ['REMOTE_ADDR' => '127.0.0.1', 'SERVER_ADDR' => '127.0.0.1'];
    private const PHONE = ['REMOTE_ADDR' => '192.168.4.20', 'SERVER_ADDR' => '192.168.4.1'];
    private const SUMMER = ['summer-a', 'summer-b', 'summer-c'];

    private ?string $previousRoot;
    private mixed $previousLogger;
    private string $root;
    private \DateTimeImmutable $now;
    /** @var array<string, mixed> */
    private array $ui = ['season' => 'summer-b', 'season_random' => true];

    protected function setUp(): void
    {
        $this->previousRoot = PathUtility::$rootPathCache;
        $this->previousLogger = $GLOBALS[LoggerService::class] ?? null;
        $GLOBALS[LoggerService::class] = $this->createStub(LoggerService::class);
        $temp = sys_get_temp_dir();
        $this->root = (realpath($temp) ?: $temp) . DIRECTORY_SEPARATOR . 'photobooth-random-' . bin2hex(random_bytes(6));
        $files = new Filesystem();
        foreach (glob(self::REPOSITORY . '/resources/strips/*-[abc]*') ?: [] as $directory) {
            $files->mirror($directory, $this->root . '/resources/strips/' . basename($directory));
        }
        foreach (array_merge(...array_values(SeasonLookService::LOOKS)) as $look) {
            $files->dumpFile($this->root . '/' . SeasonLookService::getStylesheet($look), 'html{}');
        }
        $files->mkdir([$this->root . '/private/strips', $this->root . '/private/screens'], 0700);
        PathUtility::$rootPathCache = $this->root . DIRECTORY_SEPARATOR;
        $this->now = new \DateTimeImmutable('2026-12-28 12:00', new \DateTimeZone('Asia/Manila'));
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

    /** @return array<string, mixed> */
    private function getConfig(bool $isCameraBehind = false): array
    {
        return ['ui' => $this->ui, 'preview' => ['mode' => 'device_cam', 'asBackground' => $isCameraBehind], 'collage' => ['resume_minutes' => 5]];
    }

    /** @param (\Closure(int): int)|null $random The last one by default */
    private function getService(?\Closure $random = null): SeasonLookService
    {
        $clock = fn (): \DateTimeImmutable => $this->now;

        return new SeasonLookService(
            new StripDesignService(new NullLogger(), $clock),
            $clock,
            random: new RandomScreenService(fn (): int => $this->now->getTimestamp(), $random ?? static fn (int $max): int => $max)
        );
    }

    /**
     * The start page of the booth waits, or a phone opens it.
     *
     * @phpstan-impure
     * @param array<string, string> $server
     */
    private function open(array $server = self::BOOTH, ?\Closure $random = null): ?string
    {
        $service = $this->getService($random);
        $service->moveOn($this->getConfig(), $server);

        return $service->getLook($this->getConfig());
    }

    /** @param array<string, string> $server */
    private function takePhoto(array $server = self::BOOTH): void
    {
        $this->getService()->rememberVisit($this->getConfig(), $server);
    }

    /** @phpstan-impure */
    private function visit(?\Closure $random = null): ?string
    {
        $this->takePhoto();
        $this->takePhoto();
        $this->now = $this->now->modify('+2 minutes');

        return $this->open(random: $random);
    }

    private function addScreen(string $id, ?string $season, bool $isBroken = false): void
    {
        $colors = ['background' => '#111111', 'text' => '#ffffff', 'button' => '#ffffff', 'buttonText' => '#111111'];
        $data = ['schemaVersion' => $isBroken ? 9 : 1, 'id' => $id, 'name' => $id, 'colors' => $colors, 'logo' => 'cream'] + ($season === null ? [] : ['season' => $season]);
        (new Filesystem())->dumpFile($this->root . '/private/screens/' . $id . '/screen.json', json_encode($data, JSON_THROW_ON_ERROR));
    }

    public function testEachScreenComesOnceInEachRoundAndNeverTwiceInARow(): void
    {
        mt_srand(7);
        $random = static fn (int $max): int => mt_rand(0, $max);
        $this->addScreen('fiesta', 'summer');
        $seen = [$this->open()];
        self::assertSame(['summer-b'], $seen, 'It begins with the chosen screen.');
        for ($i = 1; $i < 200; $i++) {
            $seen[] = $this->visit($random);
        }
        $orders = [];
        foreach (array_chunk($seen, 4) as $round) {
            $orders[] = implode(' ', $round);
            sort($round);
            self::assertSame(['own:fiesta', ...self::SUMMER], $round);
        }
        for ($i = 1; $i < count($seen); $i++) {
            self::assertNotSame($seen[$i - 1], $seen[$i]);
        }
        self::assertGreaterThan(5, count(array_unique($orders)), 'The order changes.');
    }

    public function testOnlyAVisitOrTenMinutesMoveIt(): void
    {
        self::assertSame('summer-b', $this->open());
        self::assertSame('summer-b', $this->open(), 'a reload');
        $this->now = $this->now->modify('+599 seconds');
        self::assertSame('summer-b', $this->open());
        $this->now = $this->now->modify('+1 second');
        self::assertSame('summer-c', $this->open());
        self::assertSame('summer-c', $this->open());

        $this->takePhoto();
        self::assertSame('summer-c', $this->getService()->getLook($this->getConfig()), 'It stays during the visit.');
        $this->now = $this->now->modify('+9 minutes');
        self::assertSame('summer-a', $this->open());
        // The visit also starts the 10 minutes again.
        $this->now = $this->now->modify('+9 minutes');
        self::assertSame('summer-a', $this->open());

        // Without a photo, nothing changes, also if the clock goes back.
        $this->now = $this->now->modify('-1 day');
        self::assertSame('summer-a', $this->open());
        $this->now = $this->now->modify('+599 seconds');
        self::assertSame('summer-a', $this->open());
        $this->now = $this->now->modify('+1 second');
        self::assertNotSame('summer-a', $this->open());
    }

    public function testPhonesChangeNothing(): void
    {
        self::assertSame('summer-b', $this->open(self::PHONE));
        self::assertFileDoesNotExist($this->root . '/var/run/random_screen.php');
        self::assertSame('summer-b', $this->open());
        $this->takePhoto(self::PHONE);
        $this->takePhoto(['HTTP_X_FORWARDED_FOR' => '192.168.4.20'] + self::BOOTH);
        self::assertSame('summer-b', $this->open());
        $this->takePhoto();
        self::assertSame('summer-b', $this->open(self::PHONE));
        $this->now = $this->now->modify('+1 hour');
        self::assertSame('summer-b', $this->open(self::PHONE));
        self::assertSame('summer-c', $this->open());
        self::assertSame('summer-c', $this->open(self::PHONE), 'A phone sees the same.');
    }

    public function testAStripThatCanBeContinuedIsStillAVisit(): void
    {
        self::assertSame('summer-b', $this->open());
        $this->takePhoto();
        (new Filesystem())->dumpFile($this->root . '/var/run/unfinished_strip.php', "<?php exit; ?>\n" . json_encode([
            'file' => 'a.jpg', 'design' => null, 'layout' => '1x4-02', 'version' => 'x', 'shots' => 4, 'time' => time(), 'session' => 's', 'photos' => ['x'],
        ], JSON_THROW_ON_ERROR));
        self::assertSame('summer-b', $this->open());
        (new Filesystem())->remove($this->root . '/var/run/unfinished_strip.php');
        self::assertSame('summer-c', $this->open());
    }

    public function testOwnScreensComeAndGo(): void
    {
        $this->addScreen('broken', 'summer', true);
        $this->addScreen('party', null);
        $this->addScreen('snow', 'christmas');
        (new Filesystem())->copy(self::REPOSITORY . '/resources/lang/en.json', $this->root . '/resources/lang/en.json');
        $overview = $this->getService()->getOverview(array_replace_recursive((new Processor())->processConfiguration(new PhotoboothConfiguration(), []), $this->getConfig()));
        self::assertSame(['on' => true, 'theme' => 'summer'], array_slice($overview['random'], 0, 2));
        self::assertSame(self::SUMMER, $overview['random']['screens']['summer']);
        self::assertContains('own:snow', $overview['random']['screens']['christmas']);

        self::assertSame('summer-b', $this->open());
        self::assertSame('summer-c', $this->visit());
        // A new one takes part in this round, and a missing one is left out.
        $this->addScreen('fiesta', 'summer');
        self::assertSame('own:fiesta', $this->visit());
        $style = $this->root . '/' . SeasonLookService::getStylesheet('summer-a');
        unlink($style);
        self::assertSame('summer-c', $this->visit(), 'A new round begins, but not with the last screen.');
        // The one that is shown is deleted, so the chosen one takes its place at once.
        self::assertSame('own:fiesta', $this->visit());
        (new Filesystem())->remove($this->root . '/private/screens/fiesta');
        self::assertSame('summer-b', $this->getService()->getLook($this->getConfig()));
        self::assertSame('summer-b', $this->open());
        // One is left, so it is the chosen one.
        unlink($this->root . '/' . SeasonLookService::getStylesheet('summer-c'));
        self::assertSame(['summer-b', 'summer-b'], [$this->visit(), $this->visit()]);
    }

    /** @return array<string, array{array<string, mixed>, string|null}> */
    public static function singleScreens(): array
    {
        return [
            'switched off' => [['season_random' => false], 'summer-b'],
            'normal screens' => [['season' => 'off'], null],
            'own screen without a theme' => [['season' => 'own:party'], 'own:party'],
            'own screen that is broken' => [['season' => 'own:broken'], null],
            'own screen that is gone' => [['season' => 'own:gone'], null],
            'unknown look' => [['season' => 'easter-a'], null],
        ];
    }

    /** @param array<string, mixed> $ui */
    #[DataProvider('singleScreens')]
    public function testWithoutAThemeTheChosenScreenStays(array $ui, ?string $expected): void
    {
        $this->addScreen('party', null);
        $this->addScreen('broken', 'summer', true);
        $this->ui = $ui + $this->ui;
        self::assertSame([$expected, $expected], [$this->visit(), $this->visit()]);
        self::assertFileDoesNotExist($this->root . '/var/run/random_screen.php');
    }

    public function testAnOwnScreenWithAThemeBringsTheTheme(): void
    {
        $this->addScreen('fiesta', 'summer');
        $this->ui['season'] = 'own:fiesta';
        self::assertSame(['own:fiesta', 'summer-c', 'summer-b', 'summer-a', 'own:fiesta'], [$this->open(), $this->visit(), $this->visit(), $this->visit(), $this->visit()]);
    }

    public function testNothingMovesBehindTheCameraPicture(): void
    {
        $service = $this->getService();
        $service->moveOn($this->getConfig(true), self::BOOTH);
        self::assertNull($service->getLook($this->getConfig(true)));
        self::assertFileDoesNotExist($this->root . '/var/run/random_screen.php');
    }

    public function testMidnightChangesTheTheme(): void
    {
        $this->ui = ['season' => 'auto', 'season_christmas' => 'christmas-b', 'season_halloween' => 'halloween-c', 'season_random' => true];
        $this->now = $this->now->setDate(2026, 11, 2)->setTime(23, 50);
        self::assertSame('halloween-c', $this->open());
        self::assertSame('halloween-b', $this->visit());
        // 3 November has no season.
        $this->now = $this->now->modify('+10 minutes');
        self::assertNull($this->open());
        $this->now = $this->now->setDate(2026, 11, 15)->setTime(23, 59);
        self::assertNull($this->open());
        $this->now = $this->now->modify('+1 minute');
        self::assertSame('christmas-b', $this->open(self::PHONE));
        self::assertSame('christmas-b', $this->open());
        self::assertSame('christmas-c', $this->visit());

        // A visit over midnight: the last photo is of the next day.
        $this->ui['season'] = 'halloween-a';
        self::assertSame('halloween-c', $this->visit());
    }

    public function testAnEventShowsItsOneScreen(): void
    {
        self::assertSame('summer-b', $this->open());
        $config = (new Processor())->processConfiguration(new PhotoboothConfiguration(), [['ui' => $this->ui]]);
        self::assertTrue($config['ui']['season_random']);
        $event = [
            'id' => '0a1b2c3d', 'name' => 'Ana', 'screen' => 'summer-a', 'animations' => [], 'print_limit' => 0, 'guest_limit' => 0, 'shop_texts' => false, 'host_line' => '',
            'start_page' => array_fill_keys(EventService::START_PAGE, true),
        ];
        // @phpstan-ignore argument.type (only what is used here)
        $config = EventService::applyTo($config, $event);
        self::assertFalse($config['ui']['season_random']);
        $service = $this->getService();
        foreach ([1, 2] as $_) {
            $service->rememberVisit($config, self::BOOTH);
            $service->moveOn($config, self::BOOTH);
            self::assertSame('summer-a', $service->getLook($config));
        }
        self::assertSame('summer-b', $this->open(), 'The shop goes on as before.');
    }

    /** @return array<string, array{string}> */
    public static function damages(): array
    {
        return [
            'empty' => [''],
            'zeros after a power cut' => [str_repeat("\0", 120)],
            'half' => ["<?php exit; ?>\n{\"theme\":\"summer\",\"lo"],
            'wrong types' => ["<?php exit; ?>\n{\"theme\":\"summer\",\"look\":\"summer-a\",\"shown\":[1],\"since\":\"x\",\"visited\":false}"],
            'unknown screen' => ["<?php exit; ?>\n{\"theme\":\"summer\",\"look\":\"../x\",\"shown\":[],\"since\":1,\"visited\":false}"],
        ];
    }

    #[DataProvider('damages')]
    public function testADamagedRecordGivesTheChosenScreen(string $content): void
    {
        (new Filesystem())->dumpFile($this->root . '/var/run/random_screen.php', $content);
        self::assertSame('summer-b', $this->getService()->getLook($this->getConfig()));
        self::assertSame('summer-b', $this->open());
        self::assertSame('summer-c', $this->visit());
    }

    public function testAFolderThatCannotBeWrittenGivesTheChosenScreen(): void
    {
        (new Filesystem())->dumpFile($this->root . '/var/run', 'not a folder');
        self::assertSame(['summer-b', 'summer-b'], [$this->visit(), $this->visit()]);
    }

    public function testTurningItOnAgainBeginsWithTheChosenScreen(): void
    {
        self::assertSame('summer-c', $this->visit());
        $this->getService()->restartRandom();
        self::assertSame('summer-b', $this->open());
    }

    public function testRequestsAtTheSameTimeMoveItOnce(): void
    {
        self::assertSame('summer-b', $this->open());
        $this->takePhoto();
        $script = $this->root . '/move.php';
        file_put_contents($script, sprintf(
            <<<'PHP'
                <?php
                require %s . '/vendor/autoload.php';
                \Photobooth\Utility\PathUtility::$rootPathCache = %s;
                $GLOBALS[\Photobooth\Service\LoggerService::class] = new class () extends \Photobooth\Service\LoggerService { public function __construct() {} };
                while (microtime(true) < (float) $argv[1]) {
                    usleep(100);
                }
                (new \Photobooth\Service\RandomScreenService())->moveOn(['theme' => 'summer', 'screens' => ['summer-a', 'summer-b', 'summer-c'], 'chosen' => 'summer-b']);
                PHP,
            var_export((string) realpath(self::REPOSITORY), true),
            var_export($this->root . DIRECTORY_SEPARATOR, true)
        ));
        // The scripts use the real clock.
        $path = $this->root . '/var/run/random_screen.php';
        file_put_contents($path, preg_replace('/"since":\d+/', '"since":' . time(), (string) file_get_contents($path)));
        $start = (string) (microtime(true) + 0.7);
        $jobs = [];
        for ($i = 0; $i < 6; $i++) {
            $job = proc_open([PHP_BINARY, $script, $start], [], $pipes);
            self::assertIsResource($job);
            $jobs[] = $job;
        }
        foreach ($jobs as $job) {
            self::assertSame(0, proc_close($job));
        }
        $record = json_decode(substr((string) file_get_contents($path), strlen("<?php exit; ?>\n")), true, flags: JSON_THROW_ON_ERROR);
        self::assertCount(2, $record['shown']);
        self::assertFalse($record['visited']);
    }

    public function testItIsOffByDefault(): void
    {
        $read = static fn (array $ui): bool => (new Processor())->processConfiguration(new PhotoboothConfiguration(), [['ui' => $ui]])['ui']['season_random'];
        self::assertFalse($read([]));
        self::assertTrue($read(['season_random' => true]));
        self::assertContains('season_random', SeasonLookService::SETTINGS);
        self::assertSame([true, false, false], array_map(static fn (string $value): bool => SeasonLookService::isValue('season_random', $value), ['on', 'own:fiesta', 'true']));
    }
}
