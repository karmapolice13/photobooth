<?php

declare(strict_types=1);

namespace Photobooth\Tests\Unit\Service;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Photobooth\Exception\UsbCopyException;
use Photobooth\Service\ConfigurationService;
use Photobooth\Service\LoggerService;
use Photobooth\Service\UsbCopyService;
use Photobooth\Utility\PathUtility;
use Symfony\Component\Filesystem\Filesystem;

/**
 * Copies to a folder that stands for the stick.
 */
final class UsbCopyServiceTest extends TestCase
{
    private const FOLDER = '2027-02-14 Anna - Ben';

    private ?string $rootBefore;
    /** @var array<string, mixed> */
    private array $globalsBefore = [];
    private string $base;
    private string $stick;
    private string $images;
    /** @var array{strips: list<string>, photos: list<string>} */
    private array $photos = ['strips' => [], 'photos' => []];
    private ?string $serial = 'AAAA1111';
    private ?string $volume = '1';
    private bool $isReadOnly = false;
    private ?string $listReason = null;
    private ?string $activity = null;
    private int $free = 1_000_000_000;
    private bool $isMemoryBroken = false;
    /** @var list<array<string, mixed>> */
    private array $remembered = [];

    protected function setUp(): void
    {
        $this->rootBefore = PathUtility::$rootPathCache;
        foreach ([ConfigurationService::class, LoggerService::class] as $class) {
            $this->globalsBefore[$class] = $GLOBALS[$class] ?? null;
            unset($GLOBALS[$class]);
        }
        $this->base = sys_get_temp_dir() . '/pb-usb-copy-' . bin2hex(random_bytes(5));
        $this->images = $this->base . '/booth/data/images';
        $this->stick = $this->base . '/stick';
        foreach ([$this->images, $this->base . '/booth/var', $this->base . '/booth/config', $this->stick] as $folder) {
            mkdir($folder, 0775, true);
        }
        PathUtility::$rootPathCache = $this->base . '/booth/';
    }

    protected function tearDown(): void
    {
        PathUtility::$rootPathCache = $this->rootBefore;
        foreach ($this->globalsBefore as $class => $service) {
            $GLOBALS[$class] = $service;
        }
        (new Filesystem())->remove($this->base);
    }

    /**
     * @param class-string<UsbCopyService> $class
     */
    private function service(string $class = UsbCopyService::class, float $seconds = 5.0): UsbCopyService
    {
        return new $class(
            static fn (string $id): ?array => $id === 'abcd1234' ? ['name' => 'Anna / Ben', 'date' => '2027-02-14'] : null,
            fn (): array => $this->photos,
            function (string $id, array $what): void {
                if ($this->isMemoryBroken) {
                    throw new \RuntimeException('Broken');
                }
                $this->remembered[] = ['id' => $id] + $what;
            },
            fn (): array => $this->listReason !== null ? ['drives' => [], 'reason' => $this->listReason] : ['drives' => $this->serial === null ? [] : [[
                'letter' => 'E', 'label' => 'STICK', 'free' => 1, 'total' => 2, 'fileSystem' => 'FAT32',
                'readOnly' => $this->isReadOnly, 'serial' => $this->serial, 'path' => $this->stick,
            ]], 'reason' => null],
            fn (): ?string => $this->activity,
            fn (string $path): ?string => file_exists($path) ? $this->volume : null,
            fn (): int => $this->free,
            $seconds
        );
    }

    private function photo(string $kind, string $name, string $content): void
    {
        file_put_contents($this->images . '/' . $name, $content);
        $this->photos[$kind === 'strips' ? 'strips' : 'photos'][] = $name;
    }

    private function onStick(string $file): string
    {
        return $this->stick . '/' . self::FOLDER . '/' . $file;
    }

    /**
     * @return array<string, string> Content by path
     */
    private function listStick(): array
    {
        $files = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->stick, \FilesystemIterator::SKIP_DOTS)) as $file) {
            self::assertInstanceOf(\SplFileInfo::class, $file);
            $files[str_replace('\\', '/', substr($file->getPathname(), strlen($this->stick) + 1))] = (string) file_get_contents($file->getPathname());
        }
        ksort($files);

        return $files;
    }

    /**
     * @return array<string, mixed>
     */
    private function runToEnd(UsbCopyService $service, bool $withPhotos = true): array
    {
        $service->start('abcd1234', 'E', true, $withPhotos);
        for ($i = 0; $i < 500; $i++) {
            $status = $service->step();
            if ($status['state'] !== UsbCopyService::COPYING) {
                return $status;
            }
        }
        self::fail('The copy does not end.');
    }

    private function assertRefused(string $reason, bool $strips = true, string $event = 'abcd1234', string $drive = 'E'): UsbCopyException
    {
        try {
            $this->service()->start($event, $drive, $strips, false);
        } catch (UsbCopyException $e) {
            self::assertSame($reason, $e->reason);
            self::assertSame(['state' => 'none'], $this->service()->getStatus());

            return $e;
        }
        self::fail('The copy started.');
    }

    public function testStripsAndPhotosArriveAndTheEventRemembersIt(): void
    {
        $this->photo('strips', 'event-abcd1234_a.jpg', random_bytes(700_000));
        $this->photo('photos', 'event-abcd1234_a-0.jpg', 'one');
        $this->photo('photos', 'event-abcd1234_a-1.jpg', '');
        file_put_contents($this->stick . '/own.txt', 'keep');
        touch($this->images . '/event-abcd1234_a.jpg', 1_800_000_000);

        $status = $this->runToEnd($this->service());

        self::assertSame(['done', 3, 3, 0, 0, true], [$status['state'], $status['files'], $status['copied'], $status['skipped'], $status['missing'], $status['remembered']]);
        self::assertSame($status['bytes'], $status['bytesDone']);
        self::assertSame([
            self::FOLDER . '/Photos/event-abcd1234_a-0.jpg' => 'one',
            self::FOLDER . '/Photos/event-abcd1234_a-1.jpg' => '',
            self::FOLDER . '/Strips/event-abcd1234_a.jpg' => file_get_contents($this->images . '/event-abcd1234_a.jpg'),
            'own.txt' => 'keep',
        ], $this->listStick());
        self::assertSame(1_800_000_000, filemtime($this->onStick('Strips/event-abcd1234_a.jpg')));
        self::assertSame([['id' => 'abcd1234'] + $this->photos], $this->remembered);
        self::assertSame('done', $this->service()->step()['state']);
        self::assertCount(1, $this->remembered);
    }

    public function testSinglePhotosThatAreOnlyInTheFolderForCaptures(): void
    {
        $this->photo('strips', 'a.jpg', 'strip');
        mkdir($this->base . '/booth/data/tmp');
        file_put_contents($this->base . '/booth/data/tmp/a-0.jpg', 'single');
        $this->photos['photos'] = ['a-0.jpg'];

        self::assertSame(2, $this->runToEnd($this->service())['copied']);
        self::assertSame(['single', 'strip'], array_values($this->listStick()));
    }

    public function testOnlyTheChosenKind(): void
    {
        $this->photo('strips', 'a.jpg', 'strip');
        $this->photo('photos', 'b.jpg', 'photo');

        self::assertSame(1, $this->runToEnd($this->service(), false)['files']);
        self::assertSame([self::FOLDER . '/Strips/a.jpg' => 'strip'], $this->listStick());
    }

    public function testTheSameContentIsSkippedAndOtherContentGetsANumber(): void
    {
        $this->photo('strips', 'a.jpg', 'new a');
        $this->photo('strips', 'b.jpg', 'same');
        $this->photo('strips', 'c.jpg', 'longer than before');
        mkdir($this->onStick('Strips'), 0775, true);
        file_put_contents($this->onStick('Strips/a.jpg'), 'old a');
        file_put_contents($this->onStick('Strips/b.jpg'), 'same');
        file_put_contents($this->onStick('Strips/c.jpg'), 'short');

        $status = $this->runToEnd($this->service());
        self::assertSame([2, 1], [$status['copied'], $status['skipped']]);
        $files = $this->listStick();
        self::assertSame(['new a', 'old a', 'same', 'longer than before', 'short'], array_values($files));
        self::assertArrayHasKey(self::FOLDER . '/Strips/a (2).jpg', $files);

        $status = $this->runToEnd($this->service());
        self::assertSame([0, 3], [$status['copied'], $status['skipped']], 'The next copy finds the numbered files.');
        self::assertSame($files, $this->listStick());
    }

    public function testALargeFileContinuesInTheNextRequest(): void
    {
        $this->photo('strips', 'a.jpg', random_bytes(1_000_000));
        $this->service(seconds: 0.0)->start('abcd1234', 'E', true, false);
        $steps = 0;
        do {
            // Each time like after a restart
            $status = $this->service(seconds: 0.0)->step();
            if ($status['state'] === 'copying') {
                self::assertFileDoesNotExist($this->onStick('Strips/a.jpg'), 'Not finished yet');
            }
            $steps++;
        } while ($status['state'] === 'copying' && $steps < 50);

        self::assertSame('done', $status['state']);
        self::assertGreaterThan(8, $steps);
        self::assertSame([self::FOLDER . '/Strips/a.jpg' => file_get_contents($this->images . '/a.jpg')], $this->listStick());
    }

    public function testARequestThatEndedInTheMiddleLeavesNothing(): void
    {
        $this->photo('strips', 'a.jpg', random_bytes(1_000_000));
        $service = $this->service(seconds: 0.0);
        $service->start('abcd1234', 'E', true, false);
        $service->step();
        $state = (string) file_get_contents($this->base . '/booth/var/usb-copy/copy.php');
        $service->step();
        $service->step();
        // The computer went off before the last state was saved, and the stick lost the end of the file.
        file_put_contents($this->base . '/booth/var/usb-copy/copy.php', $state);
        $temporary = glob($this->onStick('Strips/booth-copy-*.tmp')) ?: [];
        self::assertCount(1, $temporary);
        file_put_contents($temporary[0], 'half');

        self::assertSame('done', $this->service()->step()['state']);
        self::assertSame([self::FOLDER . '/Strips/a.jpg' => file_get_contents($this->images . '/a.jpg')], $this->listStick());
    }

    public function testTheCopyWaitsForGuests(): void
    {
        $this->photo('strips', 'a.jpg', random_bytes(1_000_000));
        $service = $this->service(seconds: 0.0);
        $service->start('abcd1234', 'E', true, false);
        $service->step();
        $service->step();
        $before = $this->listStick();
        foreach (['visit', 'print'] as $activity) {
            $this->activity = $activity;
            $status = $service->step();
            self::assertSame(['waiting', $activity], [$status['state'], $status['waiting']]);
            self::assertSame('waiting', $service->getStatus()['state']);
        }
        self::assertSame($before, $this->listStick());

        $this->activity = null;
        self::assertSame(['copying', null], array_values(array_intersect_key($service->getStatus(), ['state' => 1, 'waiting' => 1])));
        self::assertSame('done', $this->service()->step()['state']);
    }

    /**
     * @return array<string, array{string, \Closure(self): mixed}>
     */
    public static function provideLostDrives(): array
    {
        return [
            'pulled out, Windows knows' => ['gone', static fn (self $test) => $test->serial = null],
            'pulled out just now' => ['gone', static fn (self $test) => $test->volume = null],
            'another stick, Windows knows' => ['changed', static fn (self $test) => $test->serial = 'BBBB2222'],
            'another stick just now' => ['changed', static fn (self $test) => $test->volume = '2'],
            'no answer of Windows' => ['drives_failed', static fn (self $test) => $test->listReason = 'drives_failed'],
        ];
    }

    /**
     * @param \Closure(self): mixed $pull
     */
    #[DataProvider('provideLostDrives')]
    public function testAStickThatIsPulledOutContinuesLater(string $reason, \Closure $pull): void
    {
        $this->photo('strips', 'a.jpg', 'a');
        $this->photo('strips', 'b.jpg', random_bytes(600_000));
        $service = $this->service(seconds: 0.0);
        $service->start('abcd1234', 'E', true, false);
        while ($service->getStatus()['copied'] === 0) {
            $service->step();
        }
        $service->step();
        $service->step();
        $before = $this->listStick();
        self::assertCount(2, $before, 'One photo and one temporary file');
        $pull($this);

        $status = $service->step();
        self::assertSame(['stopped', $reason, 1], [$status['state'], $status['reason'], $status['copied']]);
        self::assertSame('stopped', $service->step()['state'], 'Only a new start goes on.');
        self::assertSame([], $this->remembered);
        if ($reason !== 'drives_failed') {
            self::assertSame($before, $this->listStick(), 'Another stick is not touched.');
        }

        [$this->serial, $this->volume, $this->listReason] = ['AAAA1111', '7', null];
        $status = $this->runToEnd($this->service());
        self::assertSame(['done', 1, 1], [$status['state'], $status['copied'], $status['skipped']]);
        self::assertSame([self::FOLDER . '/Strips/a.jpg', self::FOLDER . '/Strips/b.jpg'], array_keys($this->listStick()));
    }

    /**
     * @return array<string, array{string, class-string<UsbCopyService>, int}>
     */
    public static function provideFailures(): array
    {
        $noFolder = new class (static fn () => null, static fn () => ['strips' => [], 'photos' => []], static fn () => null) extends UsbCopyService {
            protected function makeFolder(string $path): bool
            {
                return false;
            }
        };
        $noFile = new class (static fn () => null, static fn () => ['strips' => [], 'photos' => []], static fn () => null) extends UsbCopyService {
            protected function open(string $path, string $mode)
            {
                return false;
            }
        };
        $halfWrite = new class (static fn () => null, static fn () => ['strips' => [], 'photos' => []], static fn () => null) extends UsbCopyService {
            protected function put($handle, string $data): bool
            {
                fwrite($handle, substr($data, 0, 1));

                return false;
            }
        };
        $damaged = new class (static fn () => null, static fn () => ['strips' => [], 'photos' => []], static fn () => null) extends UsbCopyService {
            protected function put($handle, string $data): bool
            {
                return fwrite($handle, strrev($data)) !== false;
            }
        };
        $noRename = new class (static fn () => null, static fn () => ['strips' => [], 'photos' => []], static fn () => null) extends UsbCopyService {
            protected function rename(string $from, string $to): bool
            {
                return false;
            }
        };

        return [
            'write protection' => ['read_only', $noFolder::class, 1_000_000_000],
            'no rights for a file' => ['read_only', $noFile::class, 1_000_000_000],
            'no space for a folder' => ['full', $noFolder::class, 1000],
            'full while writing' => ['full', $halfWrite::class, 1000],
            'writing fails' => ['write_failed', $halfWrite::class, 1_000_000_000],
            'broken stick' => ['verify_failed', $damaged::class, 1_000_000_000],
            'rename fails' => ['write_failed', $noRename::class, 1_000_000_000],
        ];
    }

    /**
     * @param class-string<UsbCopyService> $class
     */
    #[DataProvider('provideFailures')]
    public function testFailuresHaveAReasonAndLeaveNothing(string $reason, string $class, int $free): void
    {
        $this->photo('strips', 'a.jpg', 'photo');
        $service = $this->service($class);
        $service->start('abcd1234', 'E', true, false);
        $this->free = $free;

        $status = $service->step();
        self::assertSame(['stopped', $reason], [$status['state'], $status['reason']]);
        self::assertSame([], $this->listStick());

        $log = implode('', array_map(static fn (string $file): string => (string) file_get_contents($file), glob($this->base . '/booth/var/log/*') ?: []));
        self::assertStringContainsString($reason, $log);
        self::assertStringNotContainsString('Anna', $log);
        self::assertStringNotContainsString($this->base, $log);

        $this->free = 1_000_000_000;
        self::assertSame('done', $this->runToEnd($this->service())['state']);
        self::assertSame([self::FOLDER . '/Strips/a.jpg' => 'photo'], $this->listStick());
    }

    public function testTheStickGetsFullOnTheWay(): void
    {
        $this->photo('strips', 'a.jpg', 'photo');
        $service = $this->service();
        $service->start('abcd1234', 'E', true, false);
        $this->free = 4;
        self::assertSame('full', $service->step()['reason']);
    }

    public function testFreeSpaceIsCheckedFirst(): void
    {
        $this->photo('strips', 'a.jpg', 'photo');
        $this->photo('strips', 'b.jpg', 'other');
        $this->free = 200_000;
        $e = $this->assertRefused('full');
        self::assertSame([262_144, 200_000], [$e->needed, $e->free]);
        self::assertSame([], $this->listStick());

        mkdir($this->onStick('Strips'), 0775, true);
        file_put_contents($this->onStick('Strips/a.jpg'), 'photo');
        self::assertSame('done', $this->runToEnd($this->service())['state'], 'Photos that are there need no space.');
    }

    public function testStartRefusesWhatCannotWork(): void
    {
        $this->assertRefused('nothing');
        $this->photo('strips', 'a.jpg', 'a');
        $this->assertRefused('choice', false);
        $this->assertRefused('event', event: '../../x');
        foreach (['C', '', 'E:\\Windows', '..'] as $drive) {
            $this->assertRefused('drive', drive: $drive);
        }
        $this->isReadOnly = true;
        $this->assertRefused('read_only');
        $this->listReason = 'drives_failed';
        $this->assertRefused('drives_failed');
        $this->listReason = 'platform';
        $this->assertRefused('drive');
        self::assertSame([], $this->listStick());
    }

    /**
     * @return array<string, array{string}>
     */
    public static function provideLinks(): array
    {
        return ['folder of the event' => [self::FOLDER], 'folder inside' => [self::FOLDER . '/Strips']];
    }

    #[DataProvider('provideLinks')]
    public function testLinksOnTheStickAreRefused(string $link): void
    {
        $this->photo('strips', 'a.jpg', 'a');
        $outside = $this->base . '/outside';
        mkdir($outside . '/Strips', 0775, true);
        file_put_contents($outside . '/booth-copy-0123456789abcdef.tmp', 'keep');
        @mkdir(dirname($this->stick . '/' . $link), 0775, true);
        if (!@symlink($outside, $this->stick . '/' . $link)) {
            self::markTestSkipped('No rights for links.');
        }

        self::assertSame('folder', $this->runToEnd($this->service())['reason']);
        self::assertSame(['.', '..', 'Strips', 'booth-copy-0123456789abcdef.tmp'], scandir($outside));
        self::assertSame(['.', '..'], scandir($outside . '/Strips'));
    }

    public function testALinkWithTheNameOfAPhotoIsNotFollowed(): void
    {
        $this->photo('strips', 'a.jpg', 'a');
        mkdir($this->onStick('Strips'), 0775, true);
        if (!@symlink($this->base . '/target', $this->onStick('Strips/a.jpg'))) {
            self::markTestSkipped('No rights for links.');
        }

        self::assertSame('done', $this->runToEnd($this->service())['state']);
        self::assertFileDoesNotExist($this->base . '/target');
        self::assertSame('a', file_get_contents($this->onStick('Strips/a (2).jpg')));
    }

    public function testOnlyOwnTemporaryFilesAreRemoved(): void
    {
        $this->photo('strips', 'a.jpg', 'a');
        mkdir($this->onStick('Strips'), 0775, true);
        $own = ['booth-copy-1.tmp', 'booth-copy-0123456789abcdef.tmp.jpg', 'x-booth-copy-0123456789abcdef.tmp', 'b.tmp'];
        foreach ([...$own, 'booth-copy-0123456789abcdef.tmp'] as $name) {
            file_put_contents($this->onStick('Strips/' . $name), 'x');
        }
        file_put_contents($this->onStick('booth-copy-0123456789abcdef.tmp'), 'x');

        $this->runToEnd($this->service());
        self::assertFileDoesNotExist($this->onStick('Strips/booth-copy-0123456789abcdef.tmp'));
        self::assertFileExists($this->onStick('booth-copy-0123456789abcdef.tmp'), 'Not a folder that the copy writes to');
        foreach ($own as $name) {
            self::assertFileExists($this->onStick('Strips/' . $name));
        }
    }

    public function testPhotosThatAreGoneAndNamesOutsideAreNotCopied(): void
    {
        file_put_contents($this->base . '/booth/config/my.config.inc.php', '<?php $config = [];');
        $this->photo('strips', 'a.jpg', 'a');
        $this->photo('strips', 'b.jpg', 'b');
        $this->photos['strips'] = [...$this->photos['strips'], '../../config/my.config.inc.php', '..\\..\\x', 'gone.jpg', '.htaccess', 'a.jpg:stream', ''];
        $service = $this->service();
        self::assertSame(8, $service->start('abcd1234', 'E', true, false)['files']);
        unlink($this->images . '/a.jpg');

        $status = $service->step();
        self::assertSame(['done', 1, 7], [$status['state'], $status['copied'], $status['missing']]);
        self::assertSame([self::FOLDER . '/Strips/b.jpg' => 'b'], $this->listStick());
        self::assertSame([['id' => 'abcd1234', 'strips' => ['b.jpg'], 'photos' => []]], $this->remembered, 'Only what is on the stick');
    }

    public function testCancelRemovesOnlyTheTemporaryFile(): void
    {
        $this->photo('strips', 'a.jpg', 'a');
        $this->photo('strips', 'b.jpg', random_bytes(600_000));
        $service = $this->service(seconds: 0.0);
        $service->start('abcd1234', 'E', true, false);
        while ($service->getStatus()['copied'] === 0) {
            $service->step();
        }
        $service->step();
        $service->step();
        self::assertCount(2, $this->listStick());

        self::assertSame(['state' => 'none'], $service->cancel());
        self::assertSame(['state' => 'none'], $service->step());
        self::assertSame([self::FOLDER . '/Strips/a.jpg' => 'a'], $this->listStick());
        self::assertSame(['state' => 'none'], $service->cancel());
    }

    public function testADamagedStateIsLikeNoCopy(): void
    {
        $this->photo('strips', 'a.jpg', 'a');
        $service = $this->service();
        $service->start('abcd1234', 'E', true, false);
        file_put_contents($this->base . '/booth/var/usb-copy/copy.php', 'x');

        self::assertSame(['state' => 'none'], $service->step());
        self::assertSame('done', $this->runToEnd($service)['state']);
    }

    public function testTheCopyIsDoneEvenIfTheEventCannotRememberIt(): void
    {
        $this->photo('strips', 'a.jpg', 'a');
        $this->isMemoryBroken = true;
        $status = $this->runToEnd($this->service());
        self::assertSame(['done', false], [$status['state'], $status['remembered']]);
    }

    public function testThePageGetsNoPaths(): void
    {
        $this->photo('strips', 'a.jpg', 'a');
        self::assertSame(['letter', 'label', 'free', 'total', 'fileSystem', 'readOnly'], array_keys($this->service()->getDrives()['drives'][0]));
        self::assertStringNotContainsString($this->base, json_encode($this->runToEnd($this->service()), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
    }

    /**
     * @return array<string, array{string, string, string}>
     */
    public static function provideNames(): array
    {
        return [
            'plain' => ['2027-02-14 Anna & Ben', '2027-02-14', 'Anna & Ben'],
            'forbidden characters' => ['2027-02-14 a-b-c-d-e-f-g-h-i-j', '2027-02-14', 'a<b>c:d"e/f\\g|h?i*j'],
            'way out' => ['2027-02-14 ..-..-Windows', '2027-02-14', '../../Windows'],
            'dots and spaces at the end' => ['2027-02-14 Ben jr', '2027-02-14', "Ben jr. . \t"],
            'only dots' => ['2027-02-14', '2027-02-14', '...'],
            'control characters' => ['2027-02-14 A B C', '2027-02-14', "A\0B\r\n\u{202E}C"],
            'other languages' => ['2027-02-14 Zoë und 写真 👩‍❤️‍👨', '2027-02-14', 'Zoë und 写真 👩‍❤️‍👨'],
            'not UTF-8' => ['2027-02-14 A-', '2027-02-14', "A\xFF"],
            'reserved' => ['_CON', '', 'con'],
            'reserved with an ending' => ['_nul.jpg', '', 'nul.jpg'],
            'reserved with a space' => ['_LPT1 .x', '', 'LPT1 .x'],
            'reserved with a superscript' => ['_COM¹', '', 'COM¹'],
            'not reserved' => ['Conny', '', 'Conny'],
            'nothing left' => ['Photos', '', ' .'],
        ];
    }

    #[DataProvider('provideNames')]
    public function testFolderNamesWorkOnWindows(string $expected, string $date, string $name): void
    {
        self::assertSame(strtolower($expected), strtolower(UsbCopyService::getFolderName($date, $name)));
    }

    public function testLongNamesAreCutBetweenCharacters(): void
    {
        $name = UsbCopyService::getFolderName('2027-02-14', str_repeat('👩‍❤️‍👨', 60));
        self::assertSame(1, preg_match('/^2027-02-14 (?:👩‍❤️‍👨)+$/uD', $name));
        self::assertLessThanOrEqual(200, strlen(mb_convert_encoding($name, 'UTF-16LE', 'UTF-8')));
    }
}
