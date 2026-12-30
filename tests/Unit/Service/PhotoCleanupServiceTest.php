<?php

declare(strict_types=1);

namespace Photobooth\Tests\Unit\Service;

use Photobooth\Exception\PhotoCleanupException;
use Photobooth\Service\ConfigurationService;
use Photobooth\Service\DatabaseManagerService;
use Photobooth\Service\DownloadService;
use Photobooth\Service\ImageMetadataCacheService;
use Photobooth\Service\LoggerService;
use Photobooth\Service\OutboxService;
use Photobooth\Service\PhotoCleanupService;
use Photobooth\Service\PrintManagerService;
use Photobooth\Service\RemoteStorageService;
use Photobooth\Utility\FileLock;
use Photobooth\Utility\PathUtility;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

/**
 * No photo may be deleted too early or without the answer of the owner, whatever happens to the clock.
 *
 * The clock and the time since the start of the computer are both set by the test. The dates of the files are real.
 */
final class PhotoCleanupServiceTest extends TestCase
{
    private const DAY = 86400;
    private const HOUR = 3600;
    private const SERVICES = [
        ConfigurationService::class, DatabaseManagerService::class, DownloadService::class, ImageMetadataCacheService::class,
        LoggerService::class, OutboxService::class, PrintManagerService::class, RemoteStorageService::class,
    ];

    private string $root;
    private ?string $previousRoot;
    /** @var array<string, mixed> */
    private array $previousGlobals = [];
    /** What the clock of the computer says */
    private int $now;
    private int $uptime = 1000;
    private int $names = 0;

    protected function setUp(): void
    {
        $this->previousRoot = PathUtility::$rootPathCache;
        $this->root = sys_get_temp_dir() . '/pb cleanup ä ' . bin2hex(random_bytes(6));
        foreach (['config', 'data/images', 'data/thumbs', 'data/print', 'data/tmp/deleted', 'data/test', 'data/qrcodes', 'var/run'] as $folder) {
            mkdir($this->root . '/' . $folder, 0700, true);
        }
        $this->root = (string) realpath($this->root);
        PathUtility::$rootPathCache = $this->root . DIRECTORY_SEPARATOR;
        foreach (self::SERVICES as $class) {
            $this->previousGlobals[$class] = $GLOBALS[$class] ?? null;
        }
        // 12:00
        $this->now = 1798459200;
        $this->configure([]);
    }

    protected function tearDown(): void
    {
        foreach ($this->previousGlobals as $class => $instance) {
            if ($instance === null) {
                unset($GLOBALS[$class]);
            } else {
                $GLOBALS[$class] = $instance;
            }
        }
        PathUtility::$rootPathCache = $this->previousRoot;
        (new Filesystem())->remove($this->root);
    }

    /**
     * Writes the settings like a text editor or a backup, and starts with them like a new request.
     *
     * @param array<string, mixed> $config
     */
    private function configure(array $config): void
    {
        file_put_contents($this->root . '/config/my.config.inc.php', '<?php return ' . var_export($config, true) . ';');
        $this->restart();
    }

    private function restart(): void
    {
        foreach (self::SERVICES as $class) {
            unset($GLOBALS[$class]);
        }
    }

    private function cleanup(): PhotoCleanupService
    {
        return new PhotoCleanupService(fn (): int => $this->now, fn (): int => $this->uptime);
    }

    /**
     * @return list<string> Names that are gone
     */
    private function run1(bool $isWaiting = true): array
    {
        return $this->cleanup()->run($isWaiting)['deleted'];
    }

    /** Lets the booth wait until nothing is left to do. */
    private function runAll(): int
    {
        $count = 0;
        for ($i = 0; $i < 200; $i++) {
            $result = $this->cleanup()->run(true);
            $count += count($result['deleted']);
            if (!$result['more']) {
                return $count;
            }
            $this->pass(30);
        }
        self::fail('It never ends.');
    }

    /** The booth is on. */
    private function pass(int $seconds): void
    {
        $this->now += $seconds;
        $this->uptime += $seconds;
    }

    /** The booth is off, and its clock goes on. */
    private function off(int $seconds): void
    {
        $this->now += $seconds;
        $this->uptime = 60;
    }

    /**
     * Normal days with 7 hours each. The start page calls every hour here.
     */
    private function days(int $days): int
    {
        $deleted = 0;
        for ($day = 0; $day < $days; $day++) {
            for ($hour = 0; $hour < 7; $hour++) {
                $deleted += $this->runAll();
                $this->pass(self::HOUR);
            }
            $deleted += $this->runAll();
            $this->off(17 * self::HOUR);
        }

        return $deleted;
    }

    private function turnOn(int $days = 30): int
    {
        $count = $this->cleanup()->preview($days)['count'];
        $this->cleanup()->turnOn($days, $count);
        $this->restart();

        return $count;
    }

    /**
     * A finished strip. The file system writes the date that the clock says.
     */
    private function strip(int $age = 0, string $prefix = '', bool $isListed = true): string
    {
        $name = $prefix . str_pad(dechex(++$this->names), 32, 'a', STR_PAD_LEFT);
        $this->file('data/images/' . $name . '.jpg', $age);
        $this->file('data/thumbs/' . $name . '.jpg', $age);
        if ($isListed) {
            DatabaseManagerService::getInstance()->appendContentToDB($name . '.jpg');
        }

        return $name;
    }

    private function file(string $file, int $age = 0): string
    {
        file_put_contents($this->root . '/' . $file, 'x');
        touch($this->root . '/' . $file, $this->now - $age);

        return $file;
    }

    private function has(string $name): bool
    {
        return is_file($this->root . '/data/images/' . $name . '.jpg');
    }

    /** @return list<string> */
    private function gallery(string $list = 'db'): array
    {
        return json_decode((string) file_get_contents($this->root . '/data/' . $list . '.txt'), true);
    }

    private static function assertRefused(string $reason, callable $save): void
    {
        try {
            $save();
        } catch (PhotoCleanupException $e) {
            self::assertSame($reason, $e->reason);

            return;
        }
        self::fail('It was saved.');
    }

    // ---------------------------------------------------------------- the answer of the owner

    public function testItIsOffAndDeletesNothingUntilTheOwnerAnswered(): void
    {
        $name = $this->strip(400 * self::DAY);
        self::assertSame(0, $this->days(2));
        self::assertDirectoryDoesNotExist($this->root . '/var/cleanup');
        $status = $this->cleanup()->getStatus();
        self::assertSame([false, 30, false, 1, null], [$status['enabled'], $status['days'], $status['confirmed'], $status['photos'], $status['due']]);

        self::assertRefused(PhotoCleanupException::QUESTION, fn () => $this->cleanup()->turnOn(30, null));
        self::assertRefused(PhotoCleanupException::MORE, fn () => $this->cleanup()->turnOn(30, 0));
        self::assertRefused(PhotoCleanupException::DAYS, fn () => $this->cleanup()->turnOn(0, 1));
        self::assertRefused(PhotoCleanupException::DAYS, fn () => $this->cleanup()->turnOn(366, 1));
        $this->restart();
        self::assertSame(0, $this->runAll());
        self::assertTrue($this->has($name));

        self::assertSame(1, $this->turnOn());
        self::assertSame([$name . '.jpg'], $this->run1());
    }

    public function testThePreviewSaysHowManyAndFromWhichDays(): void
    {
        $this->strip(100 * self::DAY);
        $this->strip(31 * self::DAY);
        $this->strip(30 * self::DAY - 60);
        $this->strip();

        $preview = $this->cleanup()->preview(30);

        self::assertSame(['days' => 30, 'now' => $this->now, 'count' => 2, 'from' => $this->now - 100 * self::DAY, 'to' => $this->now - 31 * self::DAY, 'unsure' => 0, 'waiting' => 0, 'ftp' => false], $preview);
        self::assertSame(3, $this->cleanup()->preview(29)['count']);
        self::assertSame(0, $this->cleanup()->preview(365)['count']);
        self::assertDirectoryDoesNotExist($this->root . '/var/cleanup', 'Looking changes nothing');
    }

    public function testASmallerNumberNeedsANewAnswerAndALargerOneDoesNot(): void
    {
        $name = $this->strip(20 * self::DAY);
        $this->turnOn(30);
        self::assertRefused(PhotoCleanupException::QUESTION, fn () => $this->cleanup()->turnOn(10, null));
        $this->cleanup()->turnOn(60, null);
        $this->restart();
        self::assertTrue($this->cleanup()->getStatus()['confirmed']);
        self::assertRefused(PhotoCleanupException::QUESTION, fn () => $this->cleanup()->turnOn(30, null));
        self::assertSame(0, $this->days(3));
        self::assertTrue($this->has($name));
    }

    /**
     * @param array<string, mixed> $cleanup
     */
    #[DataProvider('provideOtherWays')]
    public function testAChangeWithoutThePageDeletesNothing(array $cleanup): void
    {
        $name = $this->strip(20 * self::DAY);
        $old = $this->strip(40 * self::DAY);
        $this->turnOn(60);

        $this->configure(['cleanup' => $cleanup]);
        self::assertSame(0, $this->days(3));

        self::assertTrue($this->has($name) && $this->has($old));
        self::assertFalse($this->cleanup()->getStatus()['confirmed']);
        self::assertRefused(PhotoCleanupException::QUESTION, fn () => $this->cleanup()->runNow(true));
    }

    public static function provideOtherWays(): array
    {
        return [
            'fewer days' => [['enabled' => true, 'days' => 7]],
            'more days than agreed' => [['enabled' => true, 'days' => 61]],
            'typing mistake' => [['enabled' => true, 'days' => 'sixty']],
            'zero' => [['enabled' => true, 'days' => 0]],
            'negative' => [['enabled' => true, 'days' => -5]],
            'off' => [['enabled' => false, 'days' => 60]],
        ];
    }

    public function testTurningOffAndOnInTheFileNeedsANewAnswer(): void
    {
        $name = $this->strip(40 * self::DAY);
        $on = ['cleanup' => ['enabled' => true, 'days' => 60]];
        $this->turnOn(60);
        $this->configure(['cleanup' => ['enabled' => false, 'days' => 60]]);
        $this->run1(false);
        $this->configure($on);
        self::assertSame(0, $this->days(30));

        $this->turnOn(200);
        $this->cleanup()->turnOff();
        $this->configure(['cleanup' => ['enabled' => true, 'days' => 200]]);
        self::assertSame(0, $this->days(160));
        self::assertTrue($this->has($name));
    }

    public function testABackupDoesNotHoldTheAnswer(): void
    {
        $this->strip(40 * self::DAY);
        $this->turnOn(30);
        // Backup Booth copies data, config, and private. This is another computer.
        (new Filesystem())->remove($this->root . '/var');
        mkdir($this->root . '/var/run', 0700, true);
        $this->restart();
        self::assertSame(0, $this->days(3));
        self::assertTrue($this->cleanup()->getStatus()['enabled']);
        self::assertFalse($this->cleanup()->getStatus()['confirmed']);
    }

    public function testADamagedAnswerDeletesNothing(): void
    {
        $this->strip(40 * self::DAY);
        $this->turnOn();
        file_put_contents($this->root . '/var/cleanup/state.php', 'broken');
        self::assertSame(0, $this->days(2));
        self::assertFalse($this->cleanup()->getStatus()['confirmed']);
        self::assertSame(1, $this->turnOn());
        self::assertSame(1, $this->runAll());
    }

    public function testOtherSettingsStay(): void
    {
        $this->configure(['ui' => ['branding' => 'x'], 'gallery' => ['enabled' => false]]);
        $before = ConfigurationService::getInstance()->getConfiguration();
        $this->turnOn(45);
        $after = ConfigurationService::getInstance()->getConfiguration();
        self::assertSame(['enabled' => true, 'days' => 45], $after['cleanup']);
        self::assertEquals($before, ['cleanup' => $before['cleanup']] + $after);
    }

    // ---------------------------------------------------------------- what goes and what stays

    public function testAllCopiesGoAndEverythingElseStays(): void
    {
        $age = 40 * self::DAY;
        $strip = $this->strip($age);
        $dated = '20261101_120000_2';
        $sheet = str_repeat('b', 32);
        $go = [
            'data/images/' . $strip . '.jpg', 'data/thumbs/' . $strip . '.jpg', 'data/images/' . $strip . '-0.jpg', 'data/thumbs/' . $strip . '-0.jpg',
            'data/images/' . $strip . '.gif', 'data/tmp/' . $strip . '.jpg', 'data/tmp/' . $strip . '-0.jpg', 'data/tmp/' . $strip . '-11.jpg',
            'data/tmp/deleted/' . $strip . '-0.jpg', 'data/tmp/deleted/' . $strip . '-0-6950f1c2a1b2c.jpg', 'data/print/' . $strip . '-' . $sheet . '.jpg',
            'data/print/' . $strip . '-0-' . $sheet . '.jpg', 'data/images/' . $strip . '_ai_pop-art.jpg',
            'data/images/' . $dated . '.jpg', 'data/tmp/' . $dated . '-1.jpg', 'data/images/' . $sheet . '.mp4', 'data/images/' . $sheet . '.mp4-01.jpg',
            'data/images/' . $sheet . '.mp4-collage.jpg',
            // Left over: an upload of a phone that stopped, a sheet of a deleted strip, and a test photo
            'data/tmp/' . str_repeat('c', 32) . '.PNG', 'data/print/' . str_repeat('d', 32) . '-' . $sheet . '.jpg', 'data/test/20261101_120000_0123456789ab.jpg',
        ];
        $stay = [
            'data/images/.htaccess', 'data/images/demo.jpg', 'data/images/Müller Hochzeit 2025.jpg', 'data/images/20261101_120000-edited.jpg',
            'data/images/20261101_120000 - Copy.jpg', 'data/images/IMG_20261101_120000.jpg', 'data/images/' . $strip . '.txt',
            'data/images/' . $strip . '.jpg.bak', 'data/images/x' . $strip . '.jpg', 'data/tmp/1.jpg', 'data/thumbs/index.html', 'data/printed.csv', 'data/print.count',
            'data/' . $sheet . '.jpg', 'private/images/demo/' . $sheet . '.jpg', 'private/strips/own/template.png', 'data/counts/paper.php',
            'data/images/album/' . $sheet . '.jpg', 'var/log/main.log.php',
        ];
        foreach ([...$go, ...$stay] as $file) {
            @mkdir(dirname($this->root . '/' . $file), 0700, true);
            $this->file($file, $age);
        }
        $new = $this->strip(self::DAY);

        self::assertSame(6, $this->turnOn());
        $this->runAll();

        self::assertSame([], array_values(array_filter($go, fn (string $file): bool => file_exists($this->root . '/' . $file))));
        self::assertSame([], array_values(array_filter($stay, fn (string $file): bool => !file_exists($this->root . '/' . $file))));
        self::assertTrue($this->has($new));
        self::assertSame([$new . '.jpg'], $this->gallery());
        self::assertSame(6, $this->cleanup()->getStatus()['last']['photos'] ?? null);
    }

    public function testNamesWithUmlautsAndSpacesAndListsOfEarlierEvents(): void
    {
        $this->configure(['database' => ['file' => 'Müller & Söhne (1)']]);
        $old = $this->strip(40 * self::DAY, 'Müller & Söhne (1)_');
        $own = $this->file('data/images/Müller & Söhne (1)_group.jpg', 40 * self::DAY);
        $this->configure(['database' => ['file' => 'ärzte 2026']]);
        $other = $this->strip(40 * self::DAY, 'ärzte 2026_');
        $unknown = $this->file('data/images/Someone_' . str_repeat('e', 32) . '.jpg', 40 * self::DAY);

        self::assertSame(2, $this->turnOn());
        self::assertEqualsCanonicalizing([$old . '.jpg', $other . '.jpg'], $this->run1());
        self::assertFalse($this->has($old) || $this->has($other));
        self::assertFileExists($this->root . '/' . $own);
        self::assertFileExists($this->root . '/' . $unknown);
        self::assertSame([[], []], [$this->gallery('Müller & Söhne (1)'), $this->gallery('ärzte 2026')]);
    }

    public function testLinksAreNeitherFollowedNorDeleted(): void
    {
        if (PHP_OS_FAMILY === 'Windows') {
            self::markTestSkipped('Links need special rights on Windows.');
        }
        $age = 40 * self::DAY;
        mkdir($this->root . '/usb');
        $name = str_repeat('f', 32) . '.jpg';
        $target = $this->file('usb/' . $name, $age);
        symlink($this->root . '/' . $target, $this->root . '/data/images/' . $name);
        symlink($this->root . '/usb', $this->root . '/data/images/' . str_repeat('e', 32) . '.jpg');
        rmdir($this->root . '/data/tmp/deleted');
        symlink($this->root . '/usb', $this->root . '/data/tmp/deleted');

        self::assertSame(0, $this->turnOn());
        $this->runAll();

        self::assertFileExists($this->root . '/' . $target);
        self::assertTrue(is_link($this->root . '/data/images/' . $name));
        $problem = $this->cleanup()->getStatus()['problem'];
        self::assertSame(['link', 'data/tmp/deleted'], [$problem['reason'] ?? '', $problem['file'] ?? '']);
    }

    public function testAFolderThatBecomesALinkLaterIsLeftAlone(): void
    {
        if (PHP_OS_FAMILY === 'Windows') {
            self::markTestSkipped('Links need special rights on Windows.');
        }
        for ($i = 0; $i < 12; $i++) {
            $this->strip(40 * self::DAY);
        }
        $this->turnOn();
        self::assertCount(10, $this->run1());
        rename($this->root . '/data/images', $this->root . '/usb');
        symlink($this->root . '/usb', $this->root . '/data/images');
        $this->pass(30);
        $this->run1();
        self::assertCount(2, glob($this->root . '/usb/*.jpg') ?: []);
    }

    public function testAPhotoThatTheSettingsUseStays(): void
    {
        $used = $this->strip(40 * self::DAY);
        $other = $this->strip(40 * self::DAY);
        $this->configure(['background' => ['defaults' => 'data/images/' . $used . '.jpg']]);
        self::assertSame(1, $this->turnOn());
        $this->runAll();
        self::assertTrue($this->has($used));
        self::assertFalse($this->has($other));
    }

    public function testAGalleryListThatNamesMissingFiles(): void
    {
        $list = DatabaseManagerService::getInstance();
        $list->appendContentToDB(str_repeat('0', 32) . '.jpg');
        $old = $this->strip(40 * self::DAY);
        $list->appendContentToDB('missing.jpg');
        self::assertSame(1, $this->turnOn(), 'Only files count');
        self::assertSame([$old . '.jpg'], $this->run1());
        self::assertSame([str_repeat('0', 32) . '.jpg', 'missing.jpg'], $this->gallery());
    }

    // ---------------------------------------------------------------- the clock

    public function testAPhotoIsDeletedAfterItsDaysInNormalUse(): void
    {
        $this->turnOn(30);
        $name = $this->strip();
        self::assertSame(0, $this->days(30));
        self::assertTrue($this->has($name));
        self::assertSame(1, $this->days(1), 'Exactly on time, also with nights, and with a restart every day');
    }

    #[DataProvider('provideJumps')]
    public function testAClockThatJumpsAheadDeletesNothingEarly(int $jump, bool $isOff): void
    {
        $this->turnOn(30);
        $names = [$this->strip(), $this->strip(29 * self::DAY, '', false)];
        $this->days(1);
        $wrong = $this->strip();
        $this->now += $jump;
        if ($isOff) {
            $this->uptime = 60;
        }
        self::assertSame(1, $this->days(3), 'Only the one that is 31 days old');
        $after = $this->strip();
        self::assertSame(0, $this->days(5));
        // Windows corrects the clock while the booth is open.
        $this->now -= $jump;
        $corrected = $this->strip();
        self::assertSame(0, $this->days(15));
        self::assertTrue($this->has($names[0]) && $this->has($wrong) && $this->has($after) && $this->has($corrected));
        self::assertSame(4, $this->days(35), 'But they do not stay forever');
    }

    public static function provideJumps(): array
    {
        return [
            'a month, off' => [31 * self::DAY, true],
            'a month, on' => [31 * self::DAY, false],
            'nine years, off' => [9 * 365 * self::DAY, true],
            'nine years, on' => [9 * 365 * self::DAY, false],
        ];
    }

    public function testAnEmptyBatterySetsTheClockBackEveryMorning(): void
    {
        $this->turnOn(10);
        $names = [];
        $true = $this->now;
        for ($day = 0; $day < 9; $day++) {
            // 2019 until Windows has asked the internet
            $this->now = 1546300800;
            $this->uptime = 60;
            $this->run1(false);
            $this->pass(120);
            $names[] = $this->strip();
            $this->pass(120);
            $this->run1();
            $this->now = $true;
            self::assertSame(0, $this->runAll());
            $this->pass(self::HOUR);
            $names[] = $this->strip();
            self::assertSame(0, $this->runAll());
            $this->pass(6 * self::HOUR);
            self::assertSame(0, $this->runAll());
            $true += self::DAY;
        }
        self::assertSame($names, array_values(array_filter($names, $this->has(...))));
        $this->now = $true;
        $this->uptime = 60;
        self::assertSame(0, $this->runAll(), 'The first one is 9 days old');
        self::assertSame(18, $this->days(21));
    }

    public function testPhotosFromBeforeWithAWrongDateAreFoundByTheirPlaceInTheGallery(): void
    {
        $first = $this->strip(20 * self::DAY);
        $wrong = $this->strip(7 * 365 * self::DAY);
        $future = $this->strip(-400 * self::DAY);
        $last = $this->strip(10 * self::DAY);
        $old = $this->strip(9 * 365 * self::DAY, '', false);

        $preview = $this->cleanup()->preview(30);
        self::assertSame([1, 2], [$preview['count'], $preview['unsure']]);
        $this->turnOn(30);
        self::assertSame(1, $this->days(1));
        self::assertFalse($this->has($old));
        $this->days(28);
        self::assertSame([false, true, true, false], array_map($this->has(...), [$first, $wrong, $future, $last]));
        $this->days(2);
        self::assertFalse($this->has($wrong) || $this->has($future), '30 days after the booth found them');
    }

    public function testThreeWeeksClosed(): void
    {
        $this->turnOn(30);
        $name = $this->strip();
        $this->days(10);
        $this->off(21 * self::DAY);
        self::assertSame(0, $this->days(2), 'Nobody knows yet if the clock is right');
        $status = $this->cleanup()->getStatus();
        self::assertSame([22, true, 0], [$status['longer'], $status['confirmed'], $status['due']]);

        $new = $this->strip();
        // The owner says that the date is right.
        $preview = $this->cleanup()->preview(30);
        self::assertSame(1, $preview['count']);
        $this->turnOn(30);
        self::assertNull($this->cleanup()->getStatus()['longer']);
        self::assertSame([$name . '.jpg'], $this->run1());
        self::assertSame(0, $this->days(29));
        self::assertTrue($this->has($new));
    }

    public function testThreeWeeksClosedWithoutAnAnswerOnlyTakesLonger(): void
    {
        $this->turnOn(30);
        $name = $this->strip();
        $this->days(10);
        $this->off(21 * self::DAY);
        self::assertSame(0, $this->days(19));
        self::assertTrue($this->has($name));
        self::assertSame(1, $this->days(3));
    }

    public function testClosedOnMondayDoesNotTakeLonger(): void
    {
        $this->turnOn(7);
        $this->strip();
        $this->days(5);
        // From 7PM on Sunday until 12PM on Tuesday
        $this->off(self::DAY);
        $this->days(1);
        self::assertSame(1, $this->days(1));
        self::assertNull($this->cleanup()->getStatus()['longer']);
    }

    public function testPhotosFromABackupDoNotGoAtOnce(): void
    {
        $this->strip(40 * self::DAY);
        $this->turnOn(30);
        self::assertSame(1, $this->days(2));

        $restored = $this->strip(100 * self::DAY, '', false);
        self::assertSame(0, $this->days(29));
        self::assertTrue($this->has($restored));
        self::assertSame(1, $this->days(2), '30 days after they came back');
    }

    // ---------------------------------------------------------------- the work

    public function testAFewAtATimeAndTheOldestFirstAlsoAfterARestart(): void
    {
        $names = [];
        for ($i = 0; $i < 25; $i++) {
            $names[] = $this->strip((40 + $i) * self::DAY, '', false) . '.jpg';
        }
        $names = array_reverse($names);
        $this->turnOn();
        self::assertSame([], $this->run1(false), 'Not during a visit');
        self::assertSame(array_slice($names, 0, 10), $this->run1());
        $this->off(300);
        $this->restart();
        self::assertSame(array_slice($names, 10, 10), $this->run1());
        $result = $this->cleanup()->run(true);
        self::assertSame([false, array_slice($names, 20)], [$result['more'], $result['deleted']]);
        self::assertSame(25, $this->cleanup()->getStatus()['last']['photos'] ?? null);
        self::assertSame([['cleanup_deleted', 'booth', 25]], $this->logged('cleanup_deleted'), 'One entry for the whole run');
    }

    public function testDeletedPhotosAreLoggedIfTheOwnerTurnsItOff(): void
    {
        for ($i = 0; $i < 12; $i++) {
            $this->strip(40 * self::DAY, '', false);
        }
        $this->turnOn();
        $this->run1();
        self::assertSame([], $this->logged('cleanup_deleted'));
        $this->cleanup()->turnOff();
        self::assertSame([['cleanup_deleted', 'booth', 10]], $this->logged('cleanup_deleted'));
    }

    /**
     * @return list<array{string, string, int|null}>
     */
    private function logged(string $action): array
    {
        $lines = array_slice(file($this->root . '/data/activity/' . date('Y-m') . '.php') ?: [], 1);
        $entries = array_map(static fn (string $line): array => (array) json_decode($line, true), $lines);

        return array_values(array_map(
            static fn (array $entry): array => [$entry['action'], $entry['by'], $entry['count'] ?? null],
            array_filter($entries, static fn (array $entry): bool => $entry['action'] === $action)
        ));
    }

    public function testAPowerCutBetweenThePhotoAndTheGallery(): void
    {
        for ($i = 0; $i < 12; $i++) {
            $this->strip(40 * self::DAY);
        }
        $this->turnOn();
        $this->run1();
        $left = $this->gallery();
        self::assertCount(2, $left);
        // The photos of the next run are gone, but nothing else was saved.
        array_map(fn (string $name): bool => unlink($this->root . '/data/images/' . $name), $left);
        $this->off(600);
        $this->restart();
        $this->run1();
        self::assertSame([], $this->gallery());
        self::assertSame([], glob($this->root . '/data/thumbs/*.jpg'));
        self::assertNull($this->cleanup()->getStatus()['problem']);
    }

    public function testAPhotoInUseWaits(): void
    {
        $filtered = $this->strip(40 * self::DAY);
        $printed = $this->strip(40 * self::DAY);
        $this->file('data/print/' . $printed . '-' . str_repeat('b', 32) . '.jpg', self::HOUR);
        $uploaded = $this->strip(40 * self::DAY);
        self::assertTrue(OutboxService::getInstance()->addOnlineUpload($uploaded . '.jpg', 'folder', 1));
        $other = $this->strip(40 * self::DAY);

        $preview = $this->cleanup()->preview(30);
        self::assertSame([3, 1], [$preview['count'], $preview['waiting']]);
        $this->turnOn();
        $lock = FileLock::acquireForPhoto($filtered . '.jpg');
        self::assertSame([$other . '.jpg'], $this->run1());
        self::assertTrue($this->has($filtered) && $this->has($printed) && $this->has($uploaded));
        $lock->release();

        $this->pass(self::HOUR);
        self::assertSame([$filtered . '.jpg'], $this->run1());
        array_map(unlink(...), glob($this->root . '/var/outbox/job-*.php') ?: []);
        $this->pass(self::DAY);
        self::assertSame(2, $this->runAll());
        self::assertSame([], glob($this->root . '/data/print/*.jpg'));
    }

    public function testNothingDuringAPrintOrAVisit(): void
    {
        $this->strip(40 * self::DAY);
        $this->turnOn();
        $print = FileLock::acquire(PrintManagerService::LOCK);
        self::assertSame([], $this->run1());
        $print->release();
        mkdir($this->root . '/var/captures');
        touch($this->root . '/var/captures', $this->now - 30);
        self::assertSame([], $this->run1());
        self::assertSame('busy', $this->cleanup()->runNow(true)['state']);
        touch($this->root . '/var/captures', $this->now - 300);
        $this->file('data/printed.csv', 30);
        self::assertSame([], $this->run1());
        $this->file('data/printed.csv', 300);
        self::assertCount(1, $this->run1());
    }

    public function testLeftOversOfAnUnfinishedStripStayForADayAtLeast(): void
    {
        $this->turnOn(1);
        $name = str_repeat('9', 32);
        $this->file('data/tmp/' . $name . '-0.jpg');
        $this->pass(23 * self::HOUR);
        $this->file('data/tmp/' . $name . '-1.jpg');
        for ($hour = 0; $hour < 23; $hour++) {
            self::assertSame(0, $this->runAll());
            $this->pass(self::HOUR);
        }
        self::assertCount(2, glob($this->root . '/data/tmp/*.jpg') ?: []);
        $this->pass(2 * self::HOUR);
        $this->runAll();
        self::assertSame([], glob($this->root . '/data/tmp/*.jpg'));
    }

    public function testTwoPagesAtTheSameTime(): void
    {
        $this->strip(40 * self::DAY);
        $this->turnOn();
        $other = FileLock::acquire('cleanup');
        self::assertSame(['more' => false, 'deleted' => []], $this->cleanup()->run(true));
        $other->release();
        self::assertCount(1, $this->run1());
    }

    public function testAFileThatCannotBeDeletedIsTriedAgain(): void
    {
        if (PHP_OS_FAMILY === 'Windows' || posix_getuid() === 0) {
            self::markTestSkipped('The administrator can delete everything.');
        }
        $name = $this->strip(40 * self::DAY);
        $this->turnOn();
        chmod($this->root . '/data/images', 0500);
        self::assertSame(0, $this->runAll());
        $status = $this->cleanup()->getStatus();
        self::assertSame(['file', 'data/images/' . $name . '.jpg', 1], [$status['problem']['reason'] ?? '', $status['problem']['file'] ?? '', $status['due']]);
        self::assertFileExists($this->root . '/data/thumbs/' . $name . '.jpg', 'The photo stays complete');
        self::assertCount(1, $this->gallery());
        chmod($this->root . '/data/images', 0700);
        self::assertSame([], $this->run1(), 'Not at once');
        $this->pass(self::HOUR);
        self::assertCount(1, $this->run1());
        $this->pass(self::HOUR);
        $this->run1();
        self::assertNull($this->cleanup()->getStatus()['problem']);
    }

    public function testDeletionsOnTheFtpServerFollowItsSetting(): void
    {
        $this->configure(['ftp' => ['enabled' => true, 'delete' => true]]);
        $name = $this->strip(40 * self::DAY);
        $this->file('data/tmp/' . $name . '-0.jpg', 40 * self::DAY);
        self::assertTrue($this->cleanup()->preview(30)['ftp']);
        $this->turnOn();
        $this->run1();
        self::assertSame([['delete', $name . '.jpg']], array_values(array_map(static fn (array $job): array => [$job['type'], $job['file']], OutboxService::getInstance()->getJobs())));
    }

    public function testDeleteNow(): void
    {
        for ($i = 0; $i < 15; $i++) {
            $this->strip(40 * self::DAY, '', false);
        }
        $this->turnOn();
        $this->runAll();
        $this->pass(60);
        $this->strip(35 * self::DAY, '', false);
        self::assertSame([], $this->run1(), 'The next look at all photos comes later');
        self::assertSame(['state' => 'done', 'deleted' => 1, 'left' => 0], $this->cleanup()->runNow(true));
        self::assertSame(['state' => 'done', 'deleted' => 0, 'left' => 0], $this->cleanup()->runNow(false));
    }

    public function testTwentyThousandPhotos(): void
    {
        $names = [];
        for ($i = 0; $i < 20000; $i++) {
            $names[] = $name = str_pad(dechex($i), 32, '0', STR_PAD_LEFT) . '.jpg';
            touch($this->root . '/data/images/' . $name, $this->now - (50 * self::DAY - $i * 60));
            touch($this->root . '/data/thumbs/' . $name, $this->now);
            touch($this->root . '/data/tmp/' . $name, $this->now - 50 * self::DAY);
        }
        file_put_contents($this->root . '/data/db.txt', json_encode($names));
        $start = microtime(true);
        self::assertSame(20000, $this->cleanup()->preview(30)['count']);
        self::assertLessThan(5, microtime(true) - $start);
        $this->cleanup()->turnOn(30, 20000);
        $this->restart();
        // New thumbnails: all of them are in use, so nothing is deleted, and it is not tried again and again.
        self::assertSame(0, count($this->run1()));
        self::assertLessThan(500000, filesize($this->root . '/var/cleanup/state.php'));
        $this->pass(2 * self::DAY);
        $this->run1();
        $start = microtime(true);
        self::assertCount(10, $this->run1());
        self::assertLessThan(1.5, microtime(true) - $start, 'A run without a look at all photos is short');
    }
}
