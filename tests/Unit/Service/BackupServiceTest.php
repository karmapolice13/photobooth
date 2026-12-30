<?php

declare(strict_types=1);

namespace Photobooth\Tests\Unit\Service;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Photobooth\Exception\BackupException;
use Photobooth\Service\BackupService;
use Photobooth\Service\ConfigurationService;
use Photobooth\Service\LoggerService;
use Photobooth\Utility\PathUtility;
use Photobooth\Utility\UsbDrives;
use Symfony\Component\Filesystem\Filesystem;

/**
 * Copies to a folder that stands for the drive.
 */
final class BackupServiceTest extends TestCase
{
    private ?string $rootBefore;
    /** @var array<string, mixed> */
    private array $globalsBefore = [];
    private string $base;
    private string $booth;
    private string $drive;
    private ?string $serial = 'AAAA1111';
    private string $letter = 'E';
    private ?string $volume = '1';
    private bool $isReadOnly = false;
    private bool $isVisit = false;
    private ?string $listReason = null;
    private ?int $free = 1_000_000_000;
    private int $now;

    protected function setUp(): void
    {
        $this->rootBefore = PathUtility::$rootPathCache;
        foreach ([ConfigurationService::class, LoggerService::class] as $class) {
            $this->globalsBefore[$class] = $GLOBALS[$class] ?? null;
            unset($GLOBALS[$class]);
        }
        $this->base = sys_get_temp_dir() . '/pb-backup-' . bin2hex(random_bytes(5));
        $this->booth = $this->base . '/booth';
        $this->drive = $this->base . '/drive';
        foreach (['/booth/data/images', '/booth/var', '/booth/config', '/booth/private/strips/a', '/drive'] as $folder) {
            mkdir($this->base . $folder, 0775, true);
        }
        PathUtility::$rootPathCache = $this->booth . '/';
        file_put_contents($this->booth . '/package.json', '{"version": "1.10.0"}');
        file_put_contents($this->booth . '/config/my.config.inc.php', '<?php return [];');
        file_put_contents($this->booth . '/private/strips/a/strip.json', '{}');
        file_put_contents($this->booth . '/var/secret', 'not in it');
        $this->photo('a.jpg', 'AAA');
        $this->photo('b.jpg', 'BBB');
        $this->now = $this->at('2026-12-30 20:00');
    }

    protected function tearDown(): void
    {
        PathUtility::$rootPathCache = $this->rootBefore;
        foreach ($this->globalsBefore as $class => $service) {
            $GLOBALS[$class] = $service;
        }
        (new Filesystem())->remove($this->base);
    }

    private function at(string $time): int
    {
        return (int) strtotime($time);
    }

    private function service(float $seconds = 5.0): BackupService
    {
        return new BackupService(
            fn (): array => $this->listReason !== null ? ['drives' => [], 'reason' => $this->listReason] : ['drives' => $this->serial === null ? [] : [[
                'letter' => $this->letter, 'label' => 'BACKUP', 'free' => 1, 'total' => 2, 'fileSystem' => 'exFAT',
                'readOnly' => $this->isReadOnly, 'serial' => $this->serial, 'path' => $this->drive,
            ]], 'reason' => null],
            fn (): bool => $this->isVisit,
            fn (string $path): ?string => file_exists($path) ? $this->volume : null,
            fn (): ?int => $this->free,
            fn (): int => $this->now,
            $seconds
        );
    }

    private function turnOn(): BackupService
    {
        $service = $this->service();
        $service->turnOn('19:00', 'E');
        // The log is copied, too, but not wanted here.
        (new Filesystem())->remove($this->booth . '/data/activity');

        return $service;
    }

    private function photo(string $name, string $content): void
    {
        file_put_contents($this->booth . '/data/images/' . $name, $content);
        touch($this->booth . '/data/images/' . $name, $this->at('2026-12-01 12:00'));
    }

    /**
     * @return list<string> Folders on the drive
     */
    private function folders(): array
    {
        return array_values(array_diff(scandir($this->drive) ?: [], ['.', '..']));
    }

    /**
     * @return array<string, string> Content by path
     */
    private function files(string $folder): array
    {
        $files = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($folder, \FilesystemIterator::SKIP_DOTS)) as $file) {
            self::assertInstanceOf(\SplFileInfo::class, $file);
            $files[str_replace('\\', '/', substr($file->getPathname(), strlen($folder) + 1))] = (string) file_get_contents($file->getPathname());
        }
        ksort($files);

        return $files;
    }

    /** @return array<string, mixed>|null */
    private function problem(): ?array
    {
        return $this->service()->getStatus()['problem'];
    }

    private function nextDay(string $time = '20:00'): void
    {
        $this->now = $this->at(date('Y-m-d', $this->now + 86400) . ' ' . $time);
    }

    public function testNothingHappensUntilTheOwnerTurnsItOn(): void
    {
        self::assertSame(['more' => false, 'waiting' => null], $this->service()->step());
        self::assertSame(['more' => false, 'waiting' => null], $this->service()->step(true));
        self::assertSame([], $this->folders());
        self::assertSame('off', $this->service()->getStatus()['state']);
        self::assertFalse($this->service()->isOld());
    }

    public function testTheBackupHasTheSameFormAsThatOfBackupBooth(): void
    {
        $service = $this->turnOn();
        self::assertTrue($service->getStatus()['due'], 'The first one does not wait for the evening');
        self::assertSame(['more' => false, 'waiting' => null], $service->step());

        self::assertSame(['booth-backup-2026-12-30_200000'], $this->folders());
        $folder = $this->drive . '/booth-backup-2026-12-30_200000';
        $files = $this->files($folder);
        unset($files['booth-auto-backup.json']);
        self::assertSame([
            'booth-version.json' => '{"version": "1.10.0"}',
            'config/my.config.inc.php' => '<?php return [];',
            'data/images/a.jpg' => 'AAA',
            'data/images/b.jpg' => 'BBB',
            'private/strips/a/strip.json' => '{}',
        ], $files);
        self::assertSame($this->at('2026-12-01 12:00'), filemtime($folder . '/data/images/a.jpg'));
        $status = $service->getStatus();
        self::assertSame('ready', $status['state']);
        self::assertFalse($status['due']);
        self::assertSame(['at' => $this->now, 'files' => 4, 'bytes' => 24, 'folder' => 'booth-backup-2026-12-30_200000', 'count' => 1], $status['last']);
        self::assertStringContainsString('"backup_done","by":"booth","count":4}', (string) file_get_contents($this->booth . '/data/activity/' . date('Y-m') . '.php'));
    }

    /**
     * @return array<string, array{string, bool}>
     */
    public static function times(): array
    {
        return [
            'the same evening' => ['2026-12-30 23:59', false],
            'the next day before the time' => ['2026-12-31 18:59', false],
            'the next day after the time' => ['2026-12-31 19:00', true],
            'the day after, if the PC was off' => ['2027-01-01 11:00', true],
            'after a clock that was years ahead' => ['2025-01-01 11:00', true],
        ];
    }

    #[DataProvider('times')]
    public function testItIsDueOnceADay(string $time, bool $isDue): void
    {
        $service = $this->turnOn();
        $service->step();
        $this->now = $this->at($time);

        self::assertSame($isDue, $service->getStatus()['due']);
        $service->step();
        self::assertCount($isDue ? 2 : 1, $this->folders());
    }

    public function testThreeBackupsStayAndTheOldestIsUsedAgain(): void
    {
        $service = $this->turnOn();
        for ($i = 0; $i < 3; $i++) {
            $service->step();
            $this->nextDay();
        }
        $before = $this->folders();
        self::assertCount(3, $before);
        $inode = fileinode($this->drive . '/' . $before[0] . '/data/images/a.jpg');
        (new Filesystem())->remove($this->booth . '/data/activity');
        unlink($this->booth . '/data/images/b.jpg');
        unlink($this->booth . '/private/strips/a/strip.json');
        rmdir($this->booth . '/private/strips/a');
        $this->photo('c.jpg', 'CCC');
        file_put_contents($this->booth . '/config/my.config.inc.php', '<?php return [ ];');
        touch($this->booth . '/config/my.config.inc.php', time() + 100);
        $service->step();

        $after = $this->folders();
        self::assertSame([$before[1], $before[2], 'booth-backup-2027-01-02_200000'], $after);
        $files = $this->files($this->drive . '/' . $after[2]);
        self::assertSame(['booth-auto-backup.json', 'booth-version.json', 'config/my.config.inc.php', 'data/images/a.jpg', 'data/images/c.jpg'], array_keys($files));
        self::assertSame('<?php return [ ];', $files['config/my.config.inc.php']);
        self::assertDirectoryDoesNotExist($this->drive . '/' . $after[2] . '/private/strips/a');
        self::assertSame($inode, fileinode($this->drive . '/' . $after[2] . '/data/images/a.jpg'), 'Not copied again');
        self::assertSame(3, $service->getStatus()['last']['count'] ?? null);
    }

    public function testFoldersOfOthersAreNeverTouched(): void
    {
        $service = $this->turnOn();
        $others = [
            'booth-backup-2020-01-01_000000' => null,
            'booth-backup-2020-01-02_000000' => '{"booth": "0123456789abcdef"}',
            'booth-backup-2020-01-03_000000' => 'broken',
            'Holiday' => null,
        ];
        foreach ($others as $name => $mark) {
            mkdir($this->drive . '/' . $name);
            file_put_contents($this->drive . '/' . $name . '/mine.txt', 'mine');
            if ($mark !== null) {
                file_put_contents($this->drive . '/' . $name . '/booth-auto-backup.json', $mark);
            }
        }
        for ($i = 0; $i < 5; $i++) {
            $service->step();
            $this->nextDay();
        }

        self::assertCount(7, $this->folders());
        foreach ($others as $name => $mark) {
            self::assertStringEqualsFile($this->drive . '/' . $name . '/mine.txt', 'mine');
        }
    }

    public function testItGoesOnInSmallStepsAndIsNeverOfferedUnfinished(): void
    {
        $this->turnOn();
        for ($steps = 1; $this->service(0.0)->step()['more']; $steps++) {
            self::assertCount(1, $this->folders());
            self::assertStringStartsWith('booth-unfinished-', $this->folders()[0]);
            self::assertSame('running', $this->service()->getStatus()['state']);
            self::assertLessThan(20, $steps);
        }

        self::assertGreaterThan(2, $steps);
        self::assertSame(['booth-backup-2026-12-30_200000'], $this->folders());
    }

    public function testGuestsComeFirst(): void
    {
        $service = $this->turnOn();
        $this->isVisit = true;

        self::assertSame(['more' => true, 'waiting' => 'visit'], $service->step());
        self::assertSame([], $this->folders());
    }

    public function testAPhotoThatIsTakenInTheMeantimeIsInIt(): void
    {
        $this->turnOn();
        $this->service(0.0)->step();
        $this->photo('new.jpg', 'NEW');
        unlink($this->booth . '/data/images/a.jpg');
        $this->service()->step();

        $files = $this->files($this->drive . '/' . $this->folders()[0]);
        self::assertArrayHasKey('data/images/new.jpg', $files);
        self::assertArrayNotHasKey('data/images/a.jpg', $files);
    }

    public function testADriveThatWasPulledOutGoesOnLater(): void
    {
        $this->turnOn();
        $this->service(0.0)->step();
        $this->volume = '2';
        self::assertFalse($this->service()->step()['more']);
        self::assertSame('gone', $this->problem()['reason'] ?? null);
        $this->volume = '1';

        self::assertFalse($this->service()->step()['more']);
        self::assertNotNull($this->problem(), 'Not at once');
        $this->now += 900;
        $this->service()->step();
        self::assertNull($this->problem());
        self::assertCount(1, $this->folders());
        self::assertStringStartsWith('booth-backup-', $this->folders()[0]);
    }

    public function testAnotherDriveWithTheSameLetterIsNotUsed(): void
    {
        $service = $this->turnOn();
        $this->serial = 'BBBB2222';
        $service->step();

        self::assertSame('gone', $this->problem()['reason'] ?? null);
        self::assertSame([], $this->folders());
        self::assertFalse($service->getDrives()['drives'][0]['chosen']);
    }

    public function testTheSameDriveWithAnotherLetterIsUsed(): void
    {
        $service = $this->turnOn();
        $this->letter = 'G';
        $service->step();

        self::assertNull($this->problem());
        self::assertCount(1, $this->folders());
    }

    public function testWithoutSpaceTheOldBackupsStay(): void
    {
        $service = $this->turnOn();
        $service->step();
        $before = $this->folders();
        $this->nextDay();
        $this->free = 1000;
        $service->step();

        self::assertSame($before, $this->folders());
        $problem = $this->problem();
        self::assertSame('full', $problem['reason'] ?? null);
        self::assertSame(1000, $problem['free'] ?? null);
        self::assertGreaterThan(1000, $problem['needed'] ?? 0);
    }

    public function testASmallDriveKeepsTwo(): void
    {
        $service = $this->turnOn();
        $service->step();
        $this->nextDay();
        $service->step();
        $this->nextDay();
        // Not enough for a third one, but for what is new
        $this->free = 1_000_000;
        $service->step();

        self::assertSame(['booth-backup-2026-12-31_200000', 'booth-backup-2027-01-01_200000'], $this->folders());
    }

    public function testAFolderThatCannotBeReadIsNotTakenForEmpty(): void
    {
        $service = $this->turnOn();
        $service->step();
        $this->nextDay();
        rename($this->booth . '/data/images', $this->base . '/other');
        symlink($this->base . '/missing', $this->booth . '/data/images');
        rename($this->booth . '/data', $this->base . '/data');
        symlink($this->base . '/gone', $this->booth . '/data');
        $service->step();

        self::assertSame('read_failed', $this->problem()['reason'] ?? null);
        self::assertCount(1, $this->folders());
        self::assertStringEqualsFile($this->drive . '/' . $this->folders()[0] . '/data/images/a.jpg', 'AAA');
    }

    public function testAPhotoFolderOnAnotherDriveIsCopiedAndLinksOnTheDriveAreNotFollowed(): void
    {
        rename($this->booth . '/data/images', $this->base . '/photos');
        symlink($this->base . '/photos', $this->booth . '/data/images');
        symlink($this->booth . '/data', $this->base . '/photos/loop');
        $service = $this->turnOn();
        for ($i = 0; $i < 3; $i++) {
            $service->step();
            $this->nextDay();
        }
        $oldest = $this->drive . '/' . $this->folders()[0];
        self::assertStringEqualsFile($oldest . '/data/images/a.jpg', 'AAA');
        (new Filesystem())->remove($oldest . '/private');
        mkdir($this->base . '/mine/strips', 0775, true);
        file_put_contents($this->base . '/mine/strips/mine.txt', 'mine');
        symlink($this->base . '/mine', $oldest . '/private');
        $service->step();

        self::assertStringEqualsFile($this->base . '/mine/strips/mine.txt', 'mine');
        self::assertFileDoesNotExist($this->base . '/mine/strips/a');
        self::assertFileExists($this->drive . '/' . $this->folders()[2] . '/private/strips/a/strip.json');
    }

    public function testADriveWithoutDatesDoesNotGoOnForever(): void
    {
        $service = $this->turnOn();
        $service->step();
        foreach (['a.jpg', 'b.jpg'] as $name) {
            touch($this->drive . '/' . $this->folders()[0] . '/data/images/' . $name, 1);
        }
        for ($i = 0; $i < 3; $i++) {
            $this->nextDay();
            $service->step();
        }

        self::assertNull($this->problem());
        self::assertCount(3, $this->folders());
    }

    public function testTheOwnerIsToldAfterThreeDays(): void
    {
        $service = $this->turnOn();
        $this->serial = null;
        $this->now += BackupService::OLD_SECONDS;
        self::assertFalse($service->isOld());
        $this->now++;
        self::assertTrue($service->isOld(), 'Also if there was never one');
        $this->serial = 'AAAA1111';
        $service->step();
        self::assertFalse($service->isOld());
        $this->now += BackupService::OLD_SECONDS + 1;
        self::assertTrue($service->isOld());
        $service->turnOff();
        self::assertFalse($service->isOld());
    }

    public function testAnotherDriveStartsAtOnceAndTheSameOneDoesNot(): void
    {
        $service = $this->turnOn();
        $service->step();
        $service->turnOn('18:00', '');
        self::assertFalse($service->getStatus()['due']);
        $service->turnOff();
        $service->turnOn('18:00', 'E');
        self::assertFalse($service->getStatus()['due']);
        $this->serial = 'BBBB2222';
        $service->turnOn('18:00', 'E');
        self::assertTrue($service->getStatus()['due']);
        self::assertNull($service->getStatus()['last']);
    }

    public function testWrongChoicesAreRefused(): void
    {
        $service = $this->service();
        $reasons = [];
        foreach ([['24:00', 'E'], ['7:00', 'E'], ['19:00', ''], ['19:00', 'Z']] as [$time, $letter]) {
            try {
                $service->turnOn($time, $letter);
            } catch (BackupException $e) {
                $reasons[] = $e->reason;
            }
        }
        $this->isReadOnly = true;
        try {
            $service->turnOn('19:00', 'E');
        } catch (BackupException $e) {
            $reasons[] = $e->reason;
        }
        $this->listReason = UsbDrives::FAILED;
        try {
            $service->turnOn('19:00', 'E');
        } catch (BackupException $e) {
            $reasons[] = $e->reason;
        }

        self::assertSame(['time', 'time', 'drive', 'drive', 'read_only', 'drives_failed'], $reasons);
        self::assertSame('off', $service->getStatus()['state']);
    }
}
