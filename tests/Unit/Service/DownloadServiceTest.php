<?php

declare(strict_types=1);

namespace Photobooth\Tests\Unit\Service;

use Photobooth\Enum\FolderEnum;
use Photobooth\Exception\DownloadStorageException;
use Photobooth\Service\ConfigurationService;
use Photobooth\Service\DownloadClient;
use Photobooth\Service\DownloadService;
use Photobooth\Service\DownloadSettingsService;
use Photobooth\Service\LoggerService;
use Photobooth\Service\OutboxService;
use Photobooth\Service\RemoteStorageService;
use Photobooth\Tests\Unit\Utility\AnimatedGifTest;
use Photobooth\Utility\PathUtility;
use Photobooth\Utility\PrivateJsonFile;
use Photobooth\Utility\QrCodeUtility;
use Photobooth\Utility\QrLinkUtility;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

/**
 * The QR download from the finished strip to the phone, with tests/fixtures/storage/server.php instead of R2.
 */
final class DownloadServiceTest extends TestCase
{
    private const ACCOUNT = 'abcdefabcdefabcdefabcdefabcdefab';
    private const KEY_ID = '0123456789abcdef0123456789abcdef';
    private const SECRET = 'invented0invented0invented0invented0invented0invented0invented00';

    private string $root;
    private ?string $previousRoot;
    private array $previousGlobals = [];
    private string $origin = '';
    /** @var resource|null */
    private $server = null;
    private int $time;
    private DownloadSettingsService $settings;
    private DownloadService $downloads;
    private OutboxService $outbox;

    protected function setUp(): void
    {
        $this->previousRoot = PathUtility::$rootPathCache;
        $this->root = sys_get_temp_dir() . '/pb-download-' . bin2hex(random_bytes(6));
        PathUtility::$rootPathCache = $this->root . '/web/';
        foreach ([FolderEnum::IMAGES, FolderEnum::THUMBS, FolderEnum::TEMP, FolderEnum::VAR] as $folder) {
            mkdir($folder->absolute(), 0700, true);
        }
        mkdir($this->root . '/cloud/objects', 0700, true);
        foreach ([ConfigurationService::class, LoggerService::class, OutboxService::class, DownloadService::class, DownloadSettingsService::class] as $class) {
            $this->previousGlobals[$class] = $GLOBALS[$class] ?? null;
            unset($GLOBALS[$class]);
        }
        $configuration = $this->createStub(ConfigurationService::class);
        $configuration->method('getConfiguration')->willReturn([
            'dev' => ['loglevel' => 2],
            'ftp' => ['enabled' => false, 'useForQr' => false],
            'qr' => ['url' => 'view.php?image=', 'append_filename' => true, 'address' => '192.168.8.10'],
        ]);
        $GLOBALS[ConfigurationService::class] = $configuration;
        $GLOBALS[LoggerService::class] = new LoggerService();

        $this->startServer();
        $this->time = time();
        $this->settings = new DownloadSettingsService();
        $this->downloads = new DownloadService($this->settings, $this->origin, fn (): int => $this->time);
        $this->outbox = new OutboxService($this->createStub(RemoteStorageService::class), $this->downloads);
        $GLOBALS[DownloadSettingsService::class] = $this->settings;
        $GLOBALS[DownloadService::class] = $this->downloads;
        $GLOBALS[OutboxService::class] = $this->outbox;
        file_put_contents(FolderEnum::IMAGES->absolute() . '/a.jpg', 'first strip');
        file_put_contents(FolderEnum::IMAGES->absolute() . '/b.jpg', 'second strip');
    }

    protected function tearDown(): void
    {
        $this->stopServer();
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

    private function startServer(): void
    {
        if ($this->origin === '') {
            $socket = stream_socket_server('tcp://127.0.0.1:0');
            self::assertIsResource($socket);
            $this->origin = 'http://' . stream_socket_get_name($socket, false);
            fclose($socket);
        }
        $null = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
        $server = proc_open(
            [PHP_BINARY, '-S', substr($this->origin, 7), dirname(__DIR__, 2) . '/fixtures/storage/server.php'],
            [['file', $null, 'r'], ['file', $null, 'w'], ['file', $null, 'w']],
            $pipes,
            null,
            ['S3_FOLDER' => $this->root . '/cloud'] + getenv()
        );
        self::assertIsResource($server);
        $this->server = $server;
        for ($i = 0; $i < 100; $i++) {
            $connection = @stream_socket_client('tcp://' . substr($this->origin, 7), $code, $message, 1);
            if ($connection !== false) {
                fclose($connection);

                return;
            }
            usleep(50000);
        }
        self::fail('The storage did not start.');
    }

    private function stopServer(): void
    {
        if (is_resource($this->server)) {
            proc_terminate($this->server);
            proc_close($this->server);
        }
        $this->server = null;
    }

    private function setMode(array $mode): void
    {
        file_put_contents($this->root . '/cloud/mode.json', json_encode($mode));
    }

    /**
     * @return list<string>
     */
    private function takeLog(): array
    {
        $file = $this->root . '/cloud/log.txt';
        $lines = is_file($file) ? array_values(array_filter(explode("\n", (string) file_get_contents($file)))) : [];
        @unlink($file);

        return $lines;
    }

    /**
     * @return list<string> Names without the folder
     */
    private function getOnlineFiles(): array
    {
        $names = array_map(static fn (string $path): string => basename(rawurldecode(basename($path))), glob($this->root . '/cloud/objects/*[!n]') ?: []);
        sort($names);

        return array_values(array_filter($names, static fn (string $name): bool => !str_ends_with($name, '.json')));
    }

    private function save(string $bucket = 'strips', string $secret = self::SECRET, string $keyId = self::KEY_ID, string $days = '7'): void
    {
        $this->settings->save(self::ACCOUNT, $bucket, $keyId, $secret, $days);
    }

    private function setUpStorage(): void
    {
        $this->save();
        $result = $this->downloads->test();
        self::assertTrue($result['success'], json_encode($result) ?: '');
        $this->takeLog();
    }

    private function makeEverythingDue(): void
    {
        self::assertTrue($this->outbox->makeDue());
    }

    /**
     * @return array{status: int, headers: array<string, string>, body: string}
     */
    private function openLikeAPhone(string $link): array
    {
        return (new DownloadClient($this->settings->get(), $this->origin))->open($link);
    }

    private function getState(string $file = 'a.jpg'): string
    {
        return $this->downloads->getStatus($file)['state'];
    }

    public function testGuestOpensThePageAndDownloadsTheStrip(): void
    {
        $this->setUpStorage();
        $this->downloads->register('a.jpg');

        self::assertSame(['state' => 'queued', 'ends' => $this->time - 600 + 604800], $this->downloads->getStatus('a.jpg'));
        self::assertSame([], $this->takeLog(), 'Nothing that a guest waits for contacts the storage');
        $link = (string) $this->downloads->getLink('a.jpg');
        self::assertMatchesRegularExpression('#^' . preg_quote($this->origin) . '/strips/[A-Za-z0-9_-]{22}/index\.html\?X-Amz-#', $link);

        $this->outbox->process();
        self::assertSame('synced', $this->getState());
        self::assertSame(0, $this->outbox->countPending());
        $folder = explode('/', $link)[4];
        self::assertSame(['PUT ' . $folder . '/strip.jpg', 'PUT ' . $folder . '/index.html'], $this->takeLog(), 'The page comes last');
        self::assertSame($link, $this->downloads->getLink('a.jpg'), 'The code from before the upload is still right');

        $page = $this->openLikeAPhone($link);
        self::assertSame(200, $page['status']);
        self::assertSame('text/html; charset=utf-8', $page['headers']['content-type']);
        self::assertStringContainsString('noindex', $page['body']);
        self::assertStringContainsString('Available until <strong>' . date('F j, Y, g:i A', $this->time - 600 + 604800), $page['body']);
        self::assertStringNotContainsString('<script', $page['body']);
        preg_match_all('/(?:src|href)="([^"]+)"/', $page['body'], $matches);
        self::assertCount(1, array_unique($matches[1]), 'Only the strip');
        $picture = $this->openLikeAPhone(html_entity_decode($matches[1][0]));
        self::assertSame('first strip', $picture['body']);
        self::assertSame('attachment; filename="sulyap-tala-' . date('Y-m-d', $this->time) . '.jpg"', $picture['headers']['content-disposition']);

        self::assertSame(403, $this->openLikeAPhone(str_replace('X-Amz-Expires=604800', 'X-Amz-Expires=604801', $link))['status']);
        self::assertSame(403, $this->openLikeAPhone(strtok($link, '?') ?: '')['status']);
    }

    public function testNothingHappensBeforeATestSucceeded(): void
    {
        $this->downloads->register('a.jpg');
        $this->save();
        $this->downloads->register('a.jpg');

        self::assertSame(['state' => 'off', 'ends' => null], $this->downloads->getStatus('a.jpg'));
        self::assertNull($this->downloads->getLink('a.jpg'));
        self::assertSame(0, $this->outbox->countPending());
        $config = ConfigurationService::getInstance()->getConfiguration();
        self::assertSame(['url' => QrLinkUtility::forPhoto($config, 'a.jpg'), 'online' => false], QrLinkUtility::forGuest($config, 'a.jpg'));
    }

    public function testUploadWaitsForTheInternetAndKeepsItsLink(): void
    {
        $this->setUpStorage();
        $this->stopServer();
        $this->downloads->register('a.jpg');
        $link = $this->downloads->getLink('a.jpg');
        $this->outbox->process();
        self::assertSame('delayed', $this->getState());
        $this->downloads->register('b.jpg');
        self::assertSame('delayed', $this->getState('b.jpg'), 'The page does not promise "in a moment" without a connection');
        self::assertSame('offline', $this->downloads->getSummary()['error']['reason'] ?? null);
        self::assertSame(2, $this->downloads->getSummary()['pending']);

        // A restart of the booth: only the files are left.
        $this->settings = new DownloadSettingsService();
        $this->downloads = new DownloadService($this->settings, $this->origin, fn (): int => $this->time);
        $this->outbox = new OutboxService($this->createStub(RemoteStorageService::class), $this->downloads);
        $this->startServer();
        $this->makeEverythingDue();
        $this->outbox->process();

        self::assertSame(['synced', 'synced'], [$this->getState(), $this->getState('b.jpg')]);
        self::assertSame($link, $this->downloads->getLink('a.jpg'));
        self::assertNull($this->downloads->getSummary()['error']);
    }

    public function testPageIsNeverOnlineWithoutTheStrip(): void
    {
        $this->setUpStorage();
        $this->setMode(['fail' => 'PUT */strip.jpg']);
        $this->downloads->register('a.jpg');
        $this->outbox->process();
        self::assertSame([], $this->getOnlineFiles());
        self::assertSame('server', $this->downloads->getSummary()['error']['reason'] ?? null);

        $this->setMode(['fail' => 'PUT */index.html']);
        $this->makeEverythingDue();
        $this->outbox->process();
        self::assertSame(['strip.jpg'], $this->getOnlineFiles());
        self::assertSame('delayed', $this->getState());

        $this->setMode([]);
        $this->makeEverythingDue();
        $this->outbox->process();
        self::assertSame(['index.html', 'strip.jpg'], $this->getOnlineFiles());
    }

    public function testDeletedStripIsNotUploadedOrDeletedAgain(): void
    {
        $this->setUpStorage();
        $this->downloads->register('a.jpg');
        $this->downloads->cancel('a.jpg');
        $this->outbox->process();
        self::assertSame([], $this->takeLog());
        self::assertSame(['state' => 'canceled', 'ends' => null], $this->downloads->getStatus('a.jpg'));
        self::assertNull(QrLinkUtility::forGuest(ConfigurationService::getInstance()->getConfiguration(), 'a.jpg'));

        $this->downloads->register('b.jpg');
        $this->outbox->process();
        self::assertSame(['index.html', 'strip.jpg'], $this->getOnlineFiles());
        $this->downloads->cancel('b.jpg');
        $this->downloads->cancel('b.jpg');
        self::assertSame(1, $this->outbox->countPending());
        $this->outbox->process();
        self::assertSame([], $this->getOnlineFiles());
        self::assertSame(0, $this->outbox->countPending());
    }

    /**
     * @return array<string, array{string}>
     */
    public static function uploadedFiles(): array
    {
        return ['picture' => ['strip.jpg'], 'page' => ['index.html']];
    }

    #[DataProvider('uploadedFiles')]
    public function testStripThatIsDeletedDuringTheUploadIsDeletedOnlineToo(string $name): void
    {
        $this->setUpStorage();
        $this->setMode(['sleep' => 'PUT */' . $name]);
        $this->downloads->register('a.jpg');
        $this->runInParallel(<<<'PHP'
            for ($i = 0; $i < 100 && $downloads->getStatus('a.jpg')['state'] !== 'uploading'; $i++) {
                usleep(10000);
            }
            usleep(500000);
            $downloads->cancel('a.jpg');
            PHP);
        $this->outbox->process();

        $log = implode("\n", $this->takeLog());
        self::assertStringContainsString('/strip.jpg', $log);
        self::assertSame($name === 'index.html', str_contains($log, 'PUT ' . explode('/', explode(' ', $log)[1])[0] . '/index.html'));
        self::assertSame([], $this->getOnlineFiles());
        self::assertSame('canceled', $this->getState());
        self::assertSame(0, $this->outbox->countPending());
    }

    public function testStripThatIsChangedDuringTheUploadIsSentAgain(): void
    {
        $this->setUpStorage();
        $this->setMode(['sleep' => 'PUT */index.html']);
        $this->downloads->register('a.jpg');
        $link = $this->downloads->getLink('a.jpg');
        $this->runInParallel(<<<'PHP'
            for ($i = 0; $i < 100 && $downloads->getStatus('a.jpg')['state'] !== 'uploading'; $i++) {
                usleep(10000);
            }
            usleep(500000);
            file_put_contents(\Photobooth\Enum\FolderEnum::IMAGES->absolute() . '/a.jpg', 'with a filter');
            $downloads->register('a.jpg');
            PHP);
        $this->outbox->process();

        self::assertSame('synced', $this->getState());
        self::assertSame($link, $this->downloads->getLink('a.jpg'));
        $pictures = glob($this->root . '/cloud/objects/*strip.jpg') ?: [];
        self::assertCount(1, $pictures);
        self::assertSame('with a filter', file_get_contents($pictures[0]));
    }

    public function testChangedStripReplacesTheOneThatIsOnline(): void
    {
        $this->setUpStorage();
        $this->downloads->register('a.jpg');
        $this->outbox->process();
        $link = $this->downloads->getLink('a.jpg');
        file_put_contents(FolderEnum::IMAGES->absolute() . '/a.jpg', 'with a filter');
        $this->downloads->register('a.jpg');
        self::assertSame('queued', $this->getState());
        $this->outbox->process();

        self::assertSame('synced', $this->getState());
        self::assertSame($link, $this->downloads->getLink('a.jpg'));
        self::assertSame('with a filter', file_get_contents((glob($this->root . '/cloud/objects/*strip.jpg') ?: [''])[0]));
    }

    public function testTwoWorkersSendOnce(): void
    {
        $this->setUpStorage();
        $this->setMode(['sleep' => 'PUT */strip.jpg']);
        $this->downloads->register('a.jpg');
        $process = $this->runInParallel('$outbox->process();');
        usleep(300000);
        $start = microtime(true);
        $this->outbox->process();
        self::assertLessThan(0.5, microtime(true) - $start, 'The second one does not wait');
        proc_close($process);

        self::assertCount(2, $this->takeLog());
        self::assertSame('synced', $this->getState());
    }

    public function testInterruptedUploadIsSentAgainAfterARestart(): void
    {
        $this->setUpStorage();
        $this->setMode(['sleep' => 'PUT */index.html']);
        $this->downloads->register('a.jpg');
        $process = $this->runInParallel('$outbox->process();');
        for ($i = 0; $i < 100 && $this->getOnlineFiles() === []; $i++) {
            usleep(20000);
        }
        proc_terminate($process, 9);
        proc_close($process);
        self::assertSame('uploading', $this->getState());
        self::assertSame(1, $this->outbox->countPending());

        $this->setMode([]);
        $this->outbox->process();
        self::assertSame('synced', $this->getState());
        self::assertSame(['index.html', 'strip.jpg'], $this->getOnlineFiles());
    }

    public function testUploadThatComesTooLateIsDroppedAndCounted(): void
    {
        $this->setUpStorage();
        $this->downloads->register('a.jpg');
        $this->time += 7 * 86400;
        self::assertSame('off', $this->getState());

        // The storage has another date, so the clock of the booth is wrong.
        $this->outbox->process();
        self::assertSame(1, $this->outbox->countPending());
        self::assertSame('clock', $this->downloads->getSummary()['error']['reason'] ?? null);

        $this->setMode(['offset' => 7 * 86400]);
        $this->makeEverythingDue();
        $this->outbox->process();
        self::assertSame(0, $this->outbox->countPending());
        self::assertSame(1, $this->downloads->getSummary()['month']['dropped']);
        self::assertSame([], $this->takeLog());
    }

    public function testMissingPictureEndsTheUpload(): void
    {
        $this->setUpStorage();
        $this->downloads->register('a.jpg');
        unlink(FolderEnum::IMAGES->absolute() . '/a.jpg');
        $this->outbox->process();

        self::assertSame('canceled', $this->getState());
        self::assertSame(0, $this->outbox->countPending());
    }

    public function testResetOfThePhotosEndsWaitingUploads(): void
    {
        $this->setUpStorage();
        $this->downloads->register('a.jpg');
        $this->outbox->clearUploads();

        self::assertSame('canceled', $this->getState());
        self::assertSame(0, $this->outbox->countPending());
    }

    public function testResetOfThePhotosDeletesOnlineStripsLaterWithoutInternet(): void
    {
        $this->setUpStorage();
        $this->downloads->register('a.jpg');
        $this->outbox->process();
        $this->downloads->register('b.jpg');
        file_put_contents(FolderEnum::VAR->absolute() . '/downloads/strip-broken.php', 'broken');
        $this->stopServer();
        $this->outbox->clearUploads();
        $this->outbox->clearUploads();

        self::assertSame(['canceled', 'canceled'], [$this->getState(), $this->getState('b.jpg')]);
        self::assertSame(['online_delete'], array_column($this->outbox->getJobs(), 'type'), 'Only once, and nothing for a strip that was never online');
        $this->outbox->process();
        self::assertSame(1, $this->outbox->countPending());
        self::assertSame(['index.html', 'strip.jpg'], $this->getOnlineFiles());

        $this->startServer();
        $this->makeEverythingDue();
        $this->outbox->process();
        self::assertSame([], $this->getOnlineFiles());
        self::assertSame(0, $this->outbox->countPending());
    }

    #[DataProvider('uploadedFiles')]
    public function testResetDuringAnUploadLeavesNothingOnline(string $name): void
    {
        $this->setUpStorage();
        $this->setMode(['sleep' => 'PUT */' . $name]);
        $this->downloads->register('a.jpg');
        $process = $this->runInParallel(<<<'PHP'
            for ($i = 0; $i < 100 && $downloads->getStatus('a.jpg')['state'] !== 'uploading'; $i++) {
                usleep(10000);
            }
            usleep(500000);
            $outbox->clearUploads();
            PHP);
        $this->outbox->process();
        proc_close($process);
        $this->outbox->process();

        self::assertStringContainsString('/strip.jpg', implode("\n", $this->takeLog()));
        self::assertSame([], $this->getOnlineFiles());
        self::assertSame('canceled', $this->getState());
        self::assertSame(0, $this->outbox->countPending());
    }

    public function testResetThatCannotBeSavedCanBeRepeated(): void
    {
        $this->setUpStorage();
        $this->downloads->register('a.jpg');
        $this->outbox->process();
        $folder = FolderEnum::VAR->absolute() . '/outbox';
        (new Filesystem())->remove($folder);
        file_put_contents($folder, 'Nothing can be saved here.');
        try {
            $this->outbox->clearUploads();
            self::fail('The strip was forgotten.');
        } catch (\RuntimeException) {
            self::assertSame('synced', $this->getState());
        }

        unlink($folder);
        $this->outbox->clearUploads();
        $this->outbox->process();
        self::assertSame([], $this->getOnlineFiles());
    }

    public function testDeletionWithoutKeysWaitsForThemAndEndsAfterSomeDays(): void
    {
        $this->setUpStorage();
        $this->downloads->register('a.jpg');
        $this->outbox->process();
        $this->settings->forget();
        $this->outbox->clearUploads();
        $this->outbox->process();
        self::assertSame(1, $this->outbox->countPending(), 'The keys may come back');

        $this->time += 11 * 86400;
        $this->makeEverythingDue();
        $this->outbox->process();
        self::assertSame(0, $this->outbox->countPending());
    }

    /**
     * @return array<string, array{int, int}>
     */
    public static function clocksAhead(): array
    {
        return ['corrected since' => [86400, 0], 'still some minutes ahead' => [720, 720]];
    }

    /**
     * @param int $before Seconds that the clock was ahead when the strip was made
     * @param int $after Seconds that it is ahead during the upload
     */
    #[DataProvider('clocksAhead')]
    public function testStripFromAClockThatWasAheadIsReadyOnlyWhenItsLinkWorks(int $before, int $after): void
    {
        $this->setUpStorage();
        $this->time += $before;
        $this->downloads->register('a.jpg');
        $link = (string) $this->downloads->getLink('a.jpg');
        $this->time -= $before;
        $this->downloads->register('b.jpg');
        $this->time += $after;
        $this->outbox->process();

        self::assertSame('delayed', $this->getState());
        self::assertSame('synced', $this->getState('b.jpg'), 'Other strips do not wait');
        self::assertSame(403, $this->openLikeAPhone($link)['status']);
        self::assertSame($link, $this->downloads->getLink('a.jpg'), 'A guest may have scanned it already');
    }

    public function testUploadWaitsUntilTheLinkStarts(): void
    {
        $this->setUpStorage();
        // The link starts in five minutes.
        $this->time += 900;
        $this->downloads->register('a.jpg');
        $link = (string) $this->downloads->getLink('a.jpg');
        $this->time -= 900;
        $this->outbox->process();
        self::assertSame('delayed', $this->getState());
        self::assertSame('clock', $this->downloads->getSummary()['error']['reason'] ?? null);

        $this->setMode(['offset' => 400]);
        $this->time += 400;
        $this->makeEverythingDue();
        $this->outbox->process();
        self::assertSame('synced', $this->getState());
        self::assertSame($link, $this->downloads->getLink('a.jpg'));
        self::assertSame(200, $this->openLikeAPhone($link)['status']);
        self::assertNull($this->downloads->getSummary()['error']);
    }

    public function testStripFromAFarFutureIsDroppedAndCounted(): void
    {
        $this->setUpStorage();
        $this->time += 400 * 86400;
        $this->downloads->register('a.jpg');
        $this->time -= 400 * 86400;
        $this->outbox->process();

        self::assertSame(0, $this->outbox->countPending());
        self::assertSame(1, $this->downloads->getSummary()['month']['dropped']);
        self::assertSame([], $this->takeLog());
    }

    private function getRecordFile(string $file = 'a.jpg'): string
    {
        return FolderEnum::VAR->absolute() . '/downloads/strip-' . hash('sha256', $file) . '.php';
    }

    /** As if the strip was made earlier, because the signatures of the storage need the real time. */
    private function makeOlder(int $seconds, string $file = 'a.jpg'): void
    {
        $record = PrivateJsonFile::read($this->getRecordFile($file));
        PrivateJsonFile::write($this->getRecordFile($file), ['signed_at' => $record['signed_at'] - $seconds] + $record);
    }

    private function uploadStrip(string $file = 'a.jpg'): void
    {
        $this->downloads->register($file);
        $this->outbox->process();
        self::assertSame('synced', $this->getState($file));
        $this->takeLog();
    }

    public function testDaysOfNewLinksAreOnlyThereWhileStripsGetOne(): void
    {
        self::assertNull($this->downloads->getDaysOfNewLinks());
        $this->save(days: '5');
        self::assertNull($this->downloads->getDaysOfNewLinks(), 'The test is missing');
        self::assertTrue($this->downloads->test()['success']);
        self::assertSame(5, $this->downloads->getDaysOfNewLinks());
        $this->settings->setEnabled(false);
        self::assertNull($this->downloads->getDaysOfNewLinks());
    }

    public function testNewSetupsKeepStripsForThreeDays(): void
    {
        self::assertSame(3, $this->downloads->getSummary()['days']);
        $this->setUpStorage();
        self::assertSame(7, (new DownloadSettingsService())->get()['days'], 'A saved number stays');
    }

    /**
     * @return array<string, array{int}>
     */
    public static function timesAfterTheEnd(): array
    {
        return ['at the end' => [0], 'booth was off for a week' => [7 * 86400], 'booth was off for a month' => [30 * 86400]];
    }

    #[DataProvider('timesAfterTheEnd')]
    public function testStripIsDeletedOnlineWhenItsLinkHasEnded(int $late): void
    {
        $this->setUpStorage();
        $this->uploadStrip();
        $this->uploadStrip('b.jpg');
        file_put_contents($this->root . '/cloud/objects/' . rawurlencode('other/photo.jpg'), 'of someone else');
        $folder = PrivateJsonFile::read($this->getRecordFile())['folder'];
        self::assertSame(['count' => 2, 'next' => $this->time - 600 + 7 * 86400], $this->downloads->getOnline());

        $this->makeOlder(7 * 86400 - 600 - 60);
        $this->outbox->process();
        self::assertSame([], $this->takeLog(), 'One minute before the end, nothing happens');

        $this->makeOlder(60 + $late);
        $this->outbox->process();
        self::assertSame(['DELETE ' . $folder . '/index.html', 'DELETE ' . $folder . '/strip.gif', 'DELETE ' . $folder . '/strip.jpg'], $this->takeLog());
        self::assertFileDoesNotExist($this->getRecordFile());
        self::assertSame(['index.html', 'photo.jpg', 'strip.jpg'], $this->getOnlineFiles());
        self::assertSame(['count' => 1, 'next' => $this->time - 600 + 7 * 86400], $this->downloads->getOnline());
        $this->outbox->process();
        self::assertSame([], $this->takeLog(), 'Only once');
        self::assertSame(0, $this->outbox->countPending());
    }

    public function testEndWithoutInternetIsDoneAtTheNextChance(): void
    {
        $this->setUpStorage();
        $this->uploadStrip();
        $this->makeOlder(8 * 86400);
        $this->stopServer();
        $this->outbox->process();
        self::assertFileExists($this->getRecordFile());
        self::assertSame(0, $this->outbox->countPending(), 'Nothing is reported as waiting for guests');

        $this->startServer();
        $this->setMode(['fail' => 'DELETE */strip.jpg']);
        $this->outbox->process();
        $this->outbox->process();
        self::assertSame(1, $this->outbox->countPending());
        self::assertSame('ended', PrivateJsonFile::read($this->getRecordFile())['state']);
        self::assertSame('off', $this->getState());

        $this->setMode([]);
        $this->makeEverythingDue();
        $this->outbox->process();
        self::assertSame([], $this->getOnlineFiles());
        self::assertFileDoesNotExist($this->getRecordFile());
    }

    public function testUploadsGoBeforeDeletions(): void
    {
        $this->setUpStorage();
        $this->uploadStrip();
        $this->downloads->cancel('a.jpg');
        $this->downloads->register('b.jpg');
        $this->outbox->process();

        self::assertSame(['PUT', 'PUT', 'DELETE', 'DELETE', 'DELETE'], array_map(static fn (string $line): string => explode(' ', $line)[0], $this->takeLog()));
    }

    public function testClockThatIsAheadDeletesNothingBeforeTheEnd(): void
    {
        $this->setUpStorage();
        $this->uploadStrip();
        $link = (string) $this->downloads->getLink('a.jpg');
        $this->time += 20 * 86400;
        $this->outbox->process();
        self::assertSame([0, []], [$this->outbox->countPending(), $this->takeLog()]);

        // The strip gets a filter while the clock is wrong, and with it a new link.
        $this->downloads->register('a.jpg');
        $this->outbox->process();
        self::assertSame(200, $this->openLikeAPhone($link)['status'], 'The code of the guest still works');
    }

    public function testClockThatIsBehindDeletesLater(): void
    {
        $this->setUpStorage();
        $this->uploadStrip();
        $this->makeOlder(8 * 86400);
        $this->time -= 2 * 86400;
        $this->outbox->process();
        self::assertSame(['index.html', 'strip.jpg'], $this->getOnlineFiles());

        $this->time += 2 * 86400;
        $this->outbox->process();
        self::assertSame([], $this->getOnlineFiles());
    }

    public function testChangedStripAfterTheEndDeletesTheOldFiles(): void
    {
        $this->setUpStorage();
        $this->uploadStrip();
        $folder = PrivateJsonFile::read($this->getRecordFile())['folder'];
        $this->makeOlder(8 * 86400);
        $this->downloads->register('a.jpg');
        $this->outbox->process();

        self::assertSame('synced', $this->getState());
        self::assertSame(['index.html', 'strip.jpg'], $this->getOnlineFiles());
        self::assertNotSame($folder, PrivateJsonFile::read($this->getRecordFile())['folder']);
        self::assertSame([], glob($this->root . '/cloud/objects/' . $folder . '*'));
    }

    public function testRecordsOfAnotherBucketAreOnlyForgotten(): void
    {
        $this->setUpStorage();
        $this->uploadStrip();
        $this->save('another');
        self::assertSame(['count' => 0, 'next' => null], $this->downloads->getOnline());
        $this->outbox->process();
        self::assertFileExists($this->getRecordFile());

        $this->makeOlder(8 * 86400);
        $this->outbox->process();
        self::assertFileDoesNotExist($this->getRecordFile());
        self::assertSame([], $this->takeLog());
        self::assertSame(0, $this->outbox->countPending());
    }

    public function testRecordsWaitForMissingKeys(): void
    {
        $this->setUpStorage();
        $this->uploadStrip();
        $this->makeOlder(8 * 86400);
        $this->settings->forget();
        $this->outbox->process();
        self::assertFileExists($this->getRecordFile(), 'The keys may come back');
        $this->makeOlder(10 * 86400);
        $this->outbox->process();
        self::assertFileDoesNotExist($this->getRecordFile());
    }

    public function testStripThatTheGuestDeletedIsNotDeletedAgainAtItsEnd(): void
    {
        $this->setUpStorage();
        $this->uploadStrip();
        $this->downloads->cancel('a.jpg');
        $this->outbox->process();
        self::assertCount(3, $this->takeLog());
        self::assertSame('canceled', $this->getState(), 'The page still knows it');
        self::assertSame(['count' => 0, 'next' => null], $this->downloads->getOnline());

        $this->makeOlder(8 * 86400);
        $this->outbox->process();
        self::assertSame([], $this->takeLog());
        self::assertFileDoesNotExist($this->getRecordFile());
    }

    public function testManyStripsEndAtOnce(): void
    {
        $this->setUpStorage();
        $this->uploadStrip();
        $record = PrivateJsonFile::read($this->getRecordFile());
        for ($i = 0; $i < 12; $i++) {
            $old = ['file' => 'old-' . $i . '.jpg', 'folder' => 'old' . $i, 'signed_at' => $record['signed_at'] - 8 * 86400] + $record;
            PrivateJsonFile::write($this->getRecordFile($old['file']), $old);
        }
        $this->outbox->process();

        self::assertCount(36, $this->takeLog());
        self::assertSame(0, $this->outbox->countPending());
        self::assertCount(1, glob(dirname($this->getRecordFile()) . '/strip-*') ?: []);
    }

    public function testWaitingUploadsContinueWhileTheDownloadIsOff(): void
    {
        $this->setUpStorage();
        $this->downloads->register('a.jpg');
        $this->settings->setEnabled(false);
        $this->downloads->register('b.jpg');
        $this->outbox->process();

        self::assertSame(['synced', 'off'], [$this->getState(), $this->getState('b.jpg')]);
        self::assertFalse($this->downloads->getSummary()['ready']);
    }

    public function testAnotherBucketGetsNoOldStrips(): void
    {
        $this->setUpStorage();
        $this->downloads->register('a.jpg');
        $this->downloads->register('b.jpg');
        $this->save('another');
        self::assertSame('off', $this->getState());
        $this->outbox->process();

        self::assertSame([], $this->takeLog());
        self::assertSame(0, $this->outbox->countPending());
        self::assertSame(2, $this->downloads->getSummary()['month']['dropped']);
    }

    public function testMonthlyCounter(): void
    {
        $this->setUpStorage();
        file_put_contents(FolderEnum::IMAGES->absolute() . '/a.jpg', str_repeat('x', 100000));
        $this->downloads->register('a.jpg');
        $this->outbox->process();

        $month = $this->downloads->getSummary()['month'];
        self::assertSame(date('Y-m', $this->time), $month['name']);
        $page = (glob($this->root . '/cloud/objects/*index.html') ?: [''])[0];
        self::assertSame(100000 + filesize($page), $month['bytes']);
        self::assertFalse($month['warning']);

        $file = FolderEnum::VAR->absolute() . '/downloads/health.php';
        PrivateJsonFile::write($file, ['bytes' => 8_000_000_000] + PrivateJsonFile::read($file));
        self::assertTrue($this->downloads->getSummary()['month']['warning']);
        $this->time += 32 * 86400;
        self::assertSame(0, $this->downloads->getSummary()['month']['bytes']);
    }

    /**
     * @return array<string, array{array<string, mixed>, array{state: string, days: ?int}}>
     */
    public static function rules(): array
    {
        return [
            'key may not read it' => [[], ['state' => 'unknown', 'days' => null]],
            'told with the file' => [['expiration' => 7], ['state' => 'ok', 'days' => 7]],
            'too short, told with the file' => [['expiration' => 3], ['state' => 'short', 'days' => 3]],
            'missing' => [['lifecycle' => 'none'], ['state' => 'missing', 'days' => null]],
            'right' => [['lifecycle' => 7], ['state' => 'ok', 'days' => 7]],
            'too short' => [['lifecycle' => 6], ['state' => 'short', 'days' => 6]],
            'too long' => [['lifecycle' => 30], ['state' => 'long', 'days' => 30]],
        ];
    }

    #[DataProvider('rules')]
    public function testTestChecksTheRuleOfTheBucket(array $mode, array $rule): void
    {
        $this->setMode($mode);
        $this->save();
        $result = $this->downloads->test();

        self::assertTrue($result['success'], json_encode($result) ?: '');
        self::assertSame('done', $result['step']);
        self::assertLessThanOrEqual(2, abs((int) $result['clock_offset']));
        self::assertSame($rule, $result['rule']);
        self::assertSame($rule, $this->downloads->getSummary()['rule']);
        self::assertTrue($this->downloads->getSummary()['ready']);
        self::assertSame([], $this->getOnlineFiles(), 'The test cleans up');
    }

    /**
     * @return array<string, array{array<string, mixed>, array<string, string>, string, string}>
     */
    public static function failures(): array
    {
        return [
            'wrong secret' => [[], ['secret' => str_repeat('0', 64)], 'upload', 'key'],
            'wrong key ID' => [[], ['keyId' => str_repeat('0', 32)], 'upload', 'key'],
            'wrong bucket' => [[], ['bucket' => 'another'], 'upload', 'bucket'],
            'key may only read' => [['readonly' => true], [], 'upload', 'access'],
            'clock is an hour slow' => [['offset' => 3600], [], 'upload', 'clock'],
            'clock is an hour fast' => [['offset' => -3600], [], 'upload', 'clock'],
            'clock is ten minutes slow' => [['offset' => 600], [], 'clock', 'clock'],
            'storage has a problem' => [['fail' => 'PUT *'], [], 'upload', 'server'],
            'page is sent as a file' => [['plain' => true], [], 'open', 'page'],
            'files cannot be deleted' => [['fail' => 'DELETE *'], [], 'delete', 'server'],
        ];
    }

    #[DataProvider('failures')]
    public function testFailedTestNamesTheReasonAndTurnsTheDownloadOff(array $mode, array $settings, string $step, string $reason): void
    {
        $this->setUpStorage();
        $this->setMode($mode);
        $this->save(...$settings);
        $result = $this->downloads->test();

        self::assertSame([false, $step, $reason], [$result['success'], $result['step'], $result['reason']]);
        self::assertFalse($this->downloads->getSummary()['ready']);
        if ($reason === 'clock') {
            self::assertEqualsWithDelta(-$mode['offset'], $result['clock_offset'], 2, 'Positive when the booth is fast');
        }
    }

    public function testCodeOfARealLinkIsAsSmallAsPossible(): void
    {
        $this->save('sulyap-tala-strips');
        $link = (new DownloadClient($this->settings->get()))->createLink('AAAAAAAAAAAAAAAAAAAAAA/index.html', $this->time, 604800);
        $matrix = QrCodeUtility::createForLongLink($link)->getMatrix();

        self::assertSame(69, $matrix->getBlockCount(), 'Version 13');
        self::assertSame(8.0, $matrix->getBlockSize());
        self::assertSame(77 * 8, $matrix->getOuterSize(), 'With a quiet zone of 4 modules');
    }

    public function testKeysAndLinksStayPrivate(): void
    {
        $this->setUpStorage();
        $this->downloads->register('a.jpg');
        $link = (string) $this->downloads->getLink('a.jpg');
        $this->setMode(['fail' => 'PUT *']);
        $this->outbox->process();
        $this->stopServer();
        $this->makeEverythingDue();
        $this->outbox->process();
        $this->downloads->test();

        $file = $this->root . '/photobooth-private/download-storage.php';
        self::assertFileExists($file, 'Next to the web folder');
        if (PHP_OS_FAMILY !== 'Windows') {
            self::assertSame('0600', substr(sprintf('%o', fileperms($file)), -4));
        }
        $texts = [(string) json_encode([$this->downloads->getSummary(), $this->outbox->getJobs()])];
        /** @var \SplFileInfo $entry */
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->root . '/web', \FilesystemIterator::SKIP_DOTS)) as $entry) {
            $texts[] = (string) file_get_contents($entry->getPathname());
        }
        $log = (string) file_get_contents($this->root . '/web/var/log/outbox.log.php');
        self::assertStringContainsString('Online storage: server (HTTP 503 ServiceUnavailable)', $log);
        self::assertStringContainsString('Online storage: offline', $log);
        self::assertStringNotContainsString(explode('/', $link)[4], $log, 'The random folder');
        self::assertStringNotContainsString(self::ACCOUNT, $log);
        foreach ($texts as $text) {
            self::assertStringNotContainsString(self::SECRET, $text);
            self::assertStringNotContainsString(self::KEY_ID, $text);
            self::assertStringNotContainsString('X-Amz-', $text);
        }
    }

    public function testForgottenKeysLeaveNothingBehind(): void
    {
        $this->setUpStorage();
        $this->downloads->register('a.jpg');
        $this->downloads->forget();

        self::assertFileDoesNotExist($this->root . '/photobooth-private/download-storage.php');
        self::assertSame([false, 0, ''], [$this->downloads->getSummary()['key_stored'], $this->outbox->countPending(), $this->downloads->getSummary()['account']]);
        self::assertSame('off', $this->getState());
    }

    /**
     * @return array<string, array{array<string, string>, string}>
     */
    public static function invalidSettings(): array
    {
        return [
            'address instead of an account' => [['account' => 'evil.example.com/' . self::ACCOUNT], 'account'],
            'other host' => [['account' => 'evil.example.com#'], 'account'],
            'bucket with a path' => [['bucket' => 'strips/../other'], 'bucket'],
            'bucket with a line break' => [['bucket' => "strips\nx"], 'bucket'],
            'key with a line break' => [['keyId' => self::KEY_ID . "\r\nX: y"], 'key'],
            'no secret' => [['secret' => ''], 'key'],
            'eight days' => [['days' => '8'], 'days'],
            'no days' => [['days' => ''], 'days'],
        ];
    }

    #[DataProvider('invalidSettings')]
    public function testInvalidSettingsAreRefused(array $changes, string $reason): void
    {
        $values = $changes + ['account' => self::ACCOUNT, 'bucket' => 'strips', 'keyId' => self::KEY_ID, 'secret' => self::SECRET, 'days' => '7'];
        try {
            $this->settings->save(...$values);
            self::fail('Accepted');
        } catch (DownloadStorageException $e) {
            self::assertSame($reason, $e->reason);
        }
        self::assertDirectoryDoesNotExist($this->root . '/photobooth-private');
    }

    public function testEmptyKeysKeepTheStoredOnesAndOtherDaysNeedNoNewTest(): void
    {
        $this->setUpStorage();
        $this->settings->save(self::ACCOUNT, 'strips', '', '', '3');
        self::assertSame(self::SECRET, $this->settings->get()['secret']);
        self::assertTrue($this->downloads->getSummary()['ready']);
        $this->downloads->register('a.jpg');
        self::assertSame($this->time - 600 + 3 * 86400, $this->downloads->getStatus('a.jpg')['ends']);

        $this->settings->save(self::ACCOUNT, 'another', '', '', '3');
        self::assertFalse($this->downloads->getSummary()['ready'], 'Another bucket has to be tested');
    }

    public function testKeysAreNeverStoredInsideTheWebFolder(): void
    {
        $previous = $_SERVER['DOCUMENT_ROOT'] ?? null;
        try {
            $_SERVER['DOCUMENT_ROOT'] = $this->root;
            self::assertSame(dirname($this->root) . '/photobooth-private', $this->settings->getDirectory(), 'The booth is in a subfolder');
            $_SERVER['DOCUMENT_ROOT'] = $this->root . '/web';
            self::assertSame($this->root . '/photobooth-private', $this->settings->getDirectory());
        } finally {
            $_SERVER['DOCUMENT_ROOT'] = $previous;
        }
    }

    public function testRealStorageIsOnlyR2WithCheckedHttps(): void
    {
        $this->save();
        $link = (new DownloadClient($this->settings->get()))->createLink('x/index.html', $this->time, 60);
        self::assertStringStartsWith('https://' . self::ACCOUNT . '.r2.cloudflarestorage.com/strips/x/index.html?', $link);

        if (!extension_loaded('pcntl')) {
            self::markTestSkipped('The server for the certificate needs pcntl.');
        }
        // A certificate that nobody trusts
        $key = openssl_pkey_new(['private_key_bits' => 2048]);
        self::assertNotFalse($key);
        $request = openssl_csr_new(['commonName' => 'localhost'], $key);
        self::assertInstanceOf(\OpenSSLCertificateSigningRequest::class, $request);
        $certificate = openssl_csr_sign($request, null, $key, 2);
        self::assertNotFalse($certificate);
        openssl_x509_export($certificate, $certificateText);
        openssl_pkey_export($key, $keyText);
        file_put_contents($this->root . '/server.pem', $certificateText . $keyText);
        $socket = stream_socket_server('ssl://127.0.0.1:0', $code, $message, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN, stream_context_create(['ssl' => ['local_cert' => $this->root . '/server.pem']]));
        self::assertIsResource($socket);
        $port = (int) substr((string) strrchr((string) stream_socket_get_name($socket, false), ':'), 1);
        $child = pcntl_fork();
        if ($child === 0) {
            @stream_socket_accept($socket, 5);
            posix_kill((int) getmypid(), 9);
        }
        try {
            (new DownloadClient($this->settings->get(), 'https://localhost:' . $port))->put('x', 'photo', []);
            self::fail('The certificate was accepted.');
        } catch (DownloadStorageException $e) {
            self::assertSame('certificate', $e->reason);
        } finally {
            pcntl_waitpid($child, $status);
        }
    }

    /**
     * Takes three photos and notes them for the GIF, as api/applyEffects.php does.
     */
    private function registerWithGif(string $file = 'a.jpg', int $color = 0xE0AC69, bool $isAgain = false): void
    {
        $photos = [];
        for ($i = 0; $i < 3; $i++) {
            $name = basename($file, '.jpg') . '-' . $i . '.jpg';
            $path = FolderEnum::TEMP->absolute() . '/' . $name;
            if (!$isAgain) {
                $photo = imagecreatetruecolor(600, 400);
                imagefill($photo, 0, 0, $color + $i * 0x10);
                imagejpeg($photo, $path);
            }
            clearstatcache();
            $photos[] = [
                'folder' => 'tmp',
                'file' => $name,
                'version' => filesize($path) . '-' . filemtime($path),
                'slot' => ['w' => 540, 'h' => 360, 'fit' => 'cover', 'zoom' => 1, 'panX' => 0, 'panY' => 0, 'rotation' => 0, 'flip' => 'none', 'filter' => null],
            ];
        }
        $this->downloads->register($file, ['filter' => $isAgain ? 'negate' : null, 'flip' => 'off', 'rotation' => 0, 'photos' => $photos]);
    }

    private function openPage(string $file = 'a.jpg'): string
    {
        $page = $this->openLikeAPhone((string) $this->downloads->getLink($file));
        self::assertSame(200, $page['status']);

        return $page['body'];
    }

    /**
     * Opens the GIF from the page of the guest.
     */
    private function getGifColor(string $file = 'a.jpg'): string
    {
        self::assertSame(1, preg_match('/<img class="gif" src="([^"]+)"/', $this->openPage($file), $matches));
        $answer = $this->openLikeAPhone(html_entity_decode($matches[1] ?? ''));
        self::assertSame(200, $answer['status'], 'The page never shows a broken picture');
        self::assertSame('image/gif', $answer['headers']['content-type']);
        self::assertSame('attachment; filename="sulyap-tala-' . date('Y-m-d', $this->time) . '.gif"', $answer['headers']['content-disposition']);
        $gif = AnimatedGifTest::read($answer['body']);
        self::assertSame([480, 320, 0, 3], [$gif['width'], $gif['height'], $gif['loop'], count($gif['pictures'])]);
        $picture = imagecreatefromstring($gif['pictures'][0]['gif']);
        self::assertInstanceOf(\GdImage::class, $picture);

        return imagecolorsforindex($picture, (int) imagecolorat($picture, 240, 160))['red'] > 128 ? 'light' : 'dark';
    }

    /**
     * @return list<string> Without the random folder
     */
    private function takeShortLog(): array
    {
        return array_map(static fn (string $line): string => (string) preg_replace('# \S+/#', ' ', $line), $this->takeLog());
    }

    public function testGifComesAfterThePageAndThenIsOnIt(): void
    {
        $this->setUpStorage();
        $this->registerWithGif();
        self::assertSame([], $this->takeLog());
        $this->outbox->process();

        self::assertSame(['PUT strip.jpg', 'PUT index.html', 'PUT strip.gif', 'PUT index.html'], $this->takeShortLog());
        self::assertSame('light', $this->getGifColor());
        self::assertSame(['synced', 0], [$this->getState(), $this->outbox->countPending()]);
        $objects = array_filter(glob($this->root . '/cloud/objects/*') ?: [], static fn (string $file): bool => !str_ends_with($file, '.json'));
        self::assertGreaterThan(array_sum(array_map(filesize(...), $objects)), $this->downloads->getSummary()['month']['bytes'], 'The GIF and both pages count');

        $this->downloads->register('b.jpg');
        $this->outbox->process();
        self::assertStringNotContainsString('strip.gif', $this->openPage('b.jpg'), 'A strip with one photo');
        self::assertStringNotContainsString('moving', $this->openPage('b.jpg'));
    }

    public function testStripsOfOtherGuestsGoBeforeGifs(): void
    {
        $this->setUpStorage();
        $this->registerWithGif();
        $this->registerWithGif('b.jpg');
        $this->outbox->process();

        self::assertSame(['PUT strip.jpg', 'PUT index.html', 'PUT strip.jpg', 'PUT index.html', 'PUT strip.gif', 'PUT index.html', 'PUT strip.gif', 'PUT index.html'], $this->takeShortLog());
    }

    public function testFilterThatIsChosenLaterChangesTheGifToo(): void
    {
        $this->setUpStorage();
        $this->registerWithGif();
        $this->outbox->process();
        $this->takeLog();
        file_put_contents(FolderEnum::IMAGES->absolute() . '/a.jpg', 'with a filter');
        $this->registerWithGif(isAgain: true);

        // The first step: the old GIF leaves the page before the new strip is online.
        $this->setMode(['fail' => 'PUT */strip.jpg']);
        $this->outbox->process();
        self::assertStringNotContainsString('strip.gif', $this->openPage());
        $this->setMode(['fail' => 'PUT */strip.gif']);
        $this->makeEverythingDue();
        $this->outbox->process();
        self::assertSame('synced', $this->getState(), 'The strip does not need the GIF');
        self::assertStringNotContainsString('strip.gif', $this->openPage());
        $this->setMode([]);
        $this->makeEverythingDue();
        $this->takeLog();
        $this->outbox->process();
        self::assertSame(['PUT strip.gif', 'PUT index.html'], array_values(array_diff($this->takeShortLog(), ['GET ?'])));
        self::assertSame('dark', $this->getGifColor());
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function changesDuringTheGif(): array
    {
        return [
            'deleted while the GIF is uploaded' => ['PUT */strip.gif', 'cancel'],
            'deleted while the page is changed' => ['PUT */index.html', 'cancel'],
            'reset while the GIF is uploaded' => ['PUT */strip.gif', 'reset'],
            'filter while the GIF is uploaded' => ['PUT */strip.gif', 'filter'],
            'filter while the page is changed' => ['PUT */index.html', 'filter'],
        ];
    }

    #[DataProvider('changesDuringTheGif')]
    public function testChangeDuringTheGif(string $slow, string $change): void
    {
        $this->setUpStorage();
        $this->registerWithGif();
        // Only the strip
        $this->setMode(['fail' => 'PUT */strip.gif']);
        $this->outbox->process();
        $this->makeEverythingDue();
        $this->setMode(['sleep' => $slow]);
        $record = (string) json_encode(PrivateJsonFile::read($this->getRecordFile())['gif']);
        $this->runInParallel('usleep(700000);' . match ($change) {
            'cancel' => '$downloads->cancel("a.jpg");',
            'reset' => '$outbox->clearUploads();',
            default => '$downloads->register("a.jpg", [\'filter\' => \'negate\'] + json_decode(' . var_export($record, true) . ', true));',
        });
        $this->outbox->process();
        // A deletion can arrive after the last look at the list. The booth looks again soon.
        usleep(300000);
        $this->outbox->process();

        self::assertSame(0, $this->outbox->countPending());
        if ($change === 'filter') {
            self::assertSame('dark', $this->getGifColor());
        } else {
            self::assertSame([], $this->getOnlineFiles());
            self::assertSame('canceled', $this->getState());
        }
    }

    /**
     * @return array<string, array{string, bool}>
     */
    public static function interruptedSteps(): array
    {
        return ['GIF' => ['PUT */strip.gif', false], 'page' => ['PUT */index.html', true]];
    }

    #[DataProvider('interruptedSteps')]
    public function testGifContinuesAfterARestart(string $slow, bool $isGifOnline): void
    {
        $this->setUpStorage();
        $this->registerWithGif();
        $this->setMode(['fail' => 'PUT */strip.gif']);
        $this->outbox->process();
        $this->makeEverythingDue();
        $this->setMode(['sleep' => $slow]);
        $this->takeLog();
        $process = $this->runInParallel('$outbox->process();');
        for ($i = 0; $i < 200 && !str_contains((string) @file_get_contents($this->root . '/cloud/log.txt'), substr($slow, 5)); $i++) {
            usleep(20000);
        }
        proc_terminate($process, 9);
        proc_close($process);
        usleep(1200000);
        self::assertSame(['synced', 1], [$this->getState(), $this->outbox->countPending()]);
        self::assertSame($isGifOnline, in_array('strip.gif', $this->getOnlineFiles(), true) && str_contains($this->openPage(), 'strip.gif'));

        $this->setMode([]);
        $this->outbox->process();
        self::assertSame('light', $this->getGifColor());
        self::assertSame(0, $this->outbox->countPending());
    }

    public function testWithoutThePhotosTheStripStaysOnlineWithoutAGif(): void
    {
        $this->setUpStorage();
        $this->registerWithGif();
        unlink(FolderEnum::TEMP->absolute() . '/a-1.jpg');
        $this->outbox->process();

        self::assertSame(['index.html', 'strip.jpg'], $this->getOnlineFiles());
        self::assertSame(['synced', 0], [$this->getState(), $this->outbox->countPending()]);
        self::assertNull($this->downloads->getSummary()['error']);
        self::assertStringContainsString('A photo was deleted or changed.', $this->readLogs());
    }

    public function testOldGifIsDeletedWhenTheChangedStripGetsNone(): void
    {
        $this->setUpStorage();
        $this->registerWithGif();
        $this->outbox->process();
        $this->registerWithGif(isAgain: true);
        unlink(FolderEnum::TEMP->absolute() . '/a-1.jpg');
        $this->outbox->process();
        self::assertSame(['index.html', 'strip.jpg'], $this->getOnlineFiles());
        self::assertStringNotContainsString('strip.gif', $this->openPage());

        $this->registerWithGif();
        $this->outbox->process();
        self::assertContains('strip.gif', $this->getOnlineFiles());
        $this->downloads->register('a.jpg');
        $this->outbox->process();
        self::assertSame(['index.html', 'strip.jpg'], $this->getOnlineFiles(), 'The switch was turned off in between');
    }

    public function testSwitchAlsoStopsWaitingGifs(): void
    {
        $this->setUpStorage();
        $this->registerWithGif();
        $configuration = $this->createStub(ConfigurationService::class);
        $configuration->method('getConfiguration')->willReturn(['download' => ['gif' => false]] + ConfigurationService::getInstance()->getConfiguration());
        $GLOBALS[ConfigurationService::class] = $configuration;
        $this->outbox->process();

        self::assertSame(['index.html', 'strip.jpg'], $this->getOnlineFiles());
        self::assertSame(0, $this->outbox->countPending());
    }

    public function testPhotoThatStopsPhpIsNotTriedForever(): void
    {
        $this->setUpStorage();
        $this->registerWithGif();
        $file = $this->getRecordFile();
        PrivateJsonFile::write($file, ['gif_tries' => 3] + PrivateJsonFile::read($file));
        $this->outbox->process();

        self::assertSame(['index.html', 'strip.jpg'], $this->getOnlineFiles());
        self::assertSame(0, $this->outbox->countPending());
    }

    public function testWaitingUploadOfAnOlderVersionHasNoGif(): void
    {
        $this->setUpStorage();
        $this->downloads->register('a.jpg');
        $file = $this->getRecordFile();
        PrivateJsonFile::write($file, array_diff_key(PrivateJsonFile::read($file), ['gif' => 0, 'gif_tries' => 0]));
        $this->outbox->process();
        self::assertSame(['PUT strip.jpg', 'PUT index.html'], $this->takeShortLog());

        // A filter is chosen after the update.
        $this->registerWithGif();
        $this->outbox->process();
        self::assertSame('light', $this->getGifColor());
    }

    public function testGifIsDeletedWithItsStripAtTheEnd(): void
    {
        $this->setUpStorage();
        $this->registerWithGif();
        $this->outbox->process();
        $this->registerWithGif('b.jpg');
        $this->setMode(['fail' => 'PUT */strip.gif']);
        $this->outbox->process();
        self::assertSame(1, $this->outbox->countPending());

        $this->makeOlder(7 * 86400);
        $this->makeOlder(7 * 86400, 'b.jpg');
        $this->makeEverythingDue();
        $this->outbox->process();
        self::assertSame([], $this->getOnlineFiles(), 'Also with a GIF that still waits');
        self::assertSame(0, $this->outbox->countPending());
        self::assertSame(0, $this->downloads->getSummary()['month']['dropped']);
    }

    private function readLogs(): string
    {
        return implode('', array_map(file_get_contents(...), glob(FolderEnum::VAR->absolute() . '/log/*') ?: []));
    }

    /**
     * Runs code in a second PHP, like another request.
     *
     * @return resource
     */
    private function runInParallel(string $code)
    {
        $file = $this->root . '/parallel.php';
        file_put_contents($file, sprintf(
            <<<'PHP'
                <?php
                require %s . '/vendor/autoload.php';
                \Photobooth\Utility\PathUtility::$rootPathCache = %s;
                $settings = new \Photobooth\Service\DownloadSettingsService();
                $downloads = new \Photobooth\Service\DownloadService($settings, %s);
                $GLOBALS[\Photobooth\Service\DownloadService::class] = $downloads;
                $outbox = \Photobooth\Service\OutboxService::getInstance();
                %s
                PHP,
            var_export(dirname(__DIR__, 3), true),
            var_export($this->root . '/web/', true),
            var_export($this->origin, true),
            $code
        ));
        $process = proc_open([PHP_BINARY, $file], [['file', '/dev/null', 'r'], ['file', $this->root . '/parallel.log', 'w'], ['file', $this->root . '/parallel.log', 'a']], $pipes);
        self::assertIsResource($process);

        return $process;
    }
}
