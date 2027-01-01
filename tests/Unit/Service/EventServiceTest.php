<?php

declare(strict_types=1);

namespace Photobooth\Tests\Unit\Service;

use Photobooth\Exception\EventException;
use Photobooth\Service\ConfigurationService;
use Photobooth\Service\DatabaseManagerService;
use Photobooth\Service\DownloadService;
use Photobooth\Service\DownloadSettingsService;
use Photobooth\Service\EventCountService;
use Photobooth\Service\EventService;
use Photobooth\Service\OutboxService;
use Photobooth\Service\PhotoCleanupService;
use Photobooth\Service\PrintManagerService;
use Photobooth\Service\StripDesignService;
use Photobooth\Service\UnfinishedStripService;
use Photobooth\Utility\EventList;
use Photobooth\Utility\FileLock;
use Photobooth\Utility\PathUtility;
use Photobooth\Utility\StartPageUtility;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

/**
 * An event never changes the shop, and nothing of it gets lost or shown to the wrong people.
 */
final class EventServiceTest extends TestCase
{
    private const NAME = 'Annabell & Ben Müller';

    private string $folder;
    private string $root;
    private ?string $previousRoot;
    /** @var array<string, mixed> */
    private array $previousGlobals;
    private int $now;

    protected function setUp(): void
    {
        $this->previousRoot = PathUtility::$rootPathCache;
        $this->previousGlobals = self::getServices();
        $this->folder = sys_get_temp_dir() . '/pb events ä ' . bin2hex(random_bytes(6));
        // The keys of the online storage are next to the web folder.
        $this->root = $this->folder . '/web';
        foreach (['config', 'data/images', 'data/thumbs', 'data/print', 'data/tmp', 'var/run', 'resources/lang'] as $folder) {
            mkdir($this->root . '/' . $folder, 0700, true);
        }
        PathUtility::$rootPathCache = $this->root . DIRECTORY_SEPARATOR;
        copy(dirname(__DIR__, 3) . '/resources/lang/en.json', $this->root . '/resources/lang/en.json');
        foreach (['test-3', 'test-4'] as $design) {
            (new Filesystem())->mirror(dirname(__DIR__, 2) . '/fixtures/strips/' . $design, $this->root . '/private/strips/' . $design);
        }
        $this->now = time();
        $this->configure([]);
    }

    protected function tearDown(): void
    {
        $this->restart();
        foreach ($this->previousGlobals as $class => $service) {
            $GLOBALS[$class] = $service;
        }
        PathUtility::$rootPathCache = $this->previousRoot;
        (new Filesystem())->remove($this->folder);
    }

    /**
     * @return array<string, mixed>
     */
    private static function getServices(): array
    {
        return array_filter($GLOBALS, static fn (string $name): bool => str_starts_with($name, 'Photobooth\\'), ARRAY_FILTER_USE_KEY);
    }

    /** Everything starts again, like in a new request. */
    private function restart(): void
    {
        foreach (array_keys(self::getServices()) as $class) {
            unset($GLOBALS[$class]);
        }
    }

    private function configure(array $config): void
    {
        file_put_contents($this->root . '/config/my.config.inc.php', '<?php return ' . var_export($config, true) . ';');
        $this->restart();
    }

    private function events(): EventService
    {
        return new EventService(fn (): int => $this->now);
    }

    /**
     * @return array<string, mixed>
     */
    private function data(array $changes = []): array
    {
        return $changes + [
            'name' => self::NAME, 'kind' => 'wedding', 'date' => date('Y-m-d', $this->now), 'designs' => ['test-4', 'test-3'],
            'screen' => 'christmas-b', 'animations' => ['start' => 'none'], 'print_limit' => 40, 'guest_limit' => 3,
            'start_page' => ['strip' => true, 'photo' => false, 'gallery' => false, 'lock' => false], 'download' => false, 'host_line' => 'Welcome to our day!',
        ];
    }

    private function create(array $changes = []): string
    {
        return $this->events()->save($this->data($changes), null, null)['id'];
    }

    private function start(string $id): void
    {
        $this->events()->start($id, true);
        $this->restart();
    }

    private function end(): void
    {
        $this->events()->end();
        $this->restart();
    }

    private function createRunning(array $changes = []): string
    {
        $id = $this->create($changes);
        $this->start($id);

        return $id;
    }

    private function expectReason(string $reason, \Closure $job, ?string $field = null): EventException
    {
        try {
            $job();
        } catch (EventException $e) {
            self::assertSame($reason, $e->reason);
            if ($field !== null) {
                self::assertSame($field, $e->field);
            }
            self::assertStringNotContainsString('Annabell', $e->getMessage());

            return $e;
        }
        self::fail('Not refused: ' . $reason);
    }

    /**
     * @param int<1, max> $width
     * @param int<1, max> $height
     */
    private function savePhoto(string $name, int $width = 60, int $height = 40, string $folder = 'images'): string
    {
        $image = imagecreatetruecolor($width, $height);
        self::assertNotFalse($image);
        imagejpeg($image, $this->root . '/data/' . $folder . '/' . $name);

        return $name;
    }

    /** Guests used the booth, but not in the last minutes. */
    private function endVisit(): void
    {
        foreach (['var/captures', 'data/printed.csv', ...array_map(fn (string $path): string => substr($path, strlen($this->root) + 1), glob($this->root . '/data/counts/*/printed.csv') ?: [])] as $path) {
            if (file_exists($this->root . '/' . $path)) {
                touch($this->root . '/' . $path, $this->now - 600);
            }
        }
        clearstatcache();
    }

    private function testDownload(bool $isEnabled = false): void
    {
        $settings = new DownloadSettingsService();
        $settings->save(str_repeat('a', 32), 'strips', str_repeat('b', 32), str_repeat('c', 64), '3');
        $settings->markTested($settings->get(), $this->now, 'ok', 3);
        $settings->setEnabled($isEnabled);
        $this->restart();
    }

    public function testEventIsSavedAndComesBack(): void
    {
        $event = $this->events()->save($this->data(['name' => "  Anna\u{A0}& Ben \u{A0}"]), null, null);

        self::assertMatchesRegularExpression('/^[0-9a-f]{8}$/D', $event['id']);
        self::assertSame("Anna\u{A0}& Ben", $event['name']);
        self::assertSame(['test-4', 'test-3'], $event['designs']);
        self::assertNull($event['started_at']);
        self::assertSame($event, $this->events()->get($event['id']));
        self::assertNull($this->events()->getRunning());
        self::assertStringContainsString('Require all denied', (string) file_get_contents($this->root . '/private/events/.htaccess'));
        self::assertSame([], glob($this->root . '/private/events/*/*.tmp'));

        $changed = $this->events()->save($this->data(['print_limit' => 0]), $event['id'], $event['token']);
        self::assertSame([$event['id'], 0], [$changed['id'], $changed['print_limit']]);
        $this->expectReason(EventException::STALE, fn () => $this->events()->save($this->data(), $event['id'], $event['token']));
        $this->expectReason(EventException::NOT_FOUND, fn () => $this->events()->save($this->data(), 'ffffffff', ''));
        $this->expectReason(EventException::NOT_FOUND, fn () => $this->events()->save($this->data(), '../config', ''));
    }

    public function testMissingFieldsComeFromTheShop(): void
    {
        $this->configure(['print' => ['session_limit' => 5], 'gallery' => ['enabled' => false], 'ui' => ['season' => 'christmas-b']]);

        $event = $this->events()->save(['name' => 'A', 'kind' => 'other', 'date' => '2027-05-01', 'designs' => ['test-3']], null, null);

        self::assertSame([5, 0, 'christmas-b', false], [$event['guest_limit'], $event['print_limit'], $event['screen'], $event['download']]);
        self::assertFalse($event['start_page']['gallery']);
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string, string}>
     */
    public static function invalidEvents(): iterable
    {
        $start = ['strip' => true, 'photo' => true, 'gallery' => true, 'lock' => true];
        yield 'no name' => [['name' => " \u{A0} "], EventException::INVALID, 'name'];
        yield 'long name' => [['name' => str_repeat('ü', 61)], EventException::TOO_LONG, 'name'];
        yield 'name with a line break' => [['name' => "Anna\nBen"], EventException::INVALID, 'name'];
        yield 'broken text' => [['name' => "Anna \xC3"], EventException::INVALID, 'name'];
        yield 'long line' => [['host_line' => str_repeat('a', 121)], EventException::TOO_LONG, 'host_line'];
        yield 'unknown kind' => [['kind' => 'party'], EventException::INVALID, 'kind'];
        yield 'no real date' => [['date' => '2027-02-30'], EventException::INVALID, 'date'];
        yield 'German date' => [['date' => '01.05.2027'], EventException::INVALID, 'date'];
        yield 'no designs' => [['designs' => []], EventException::INVALID, 'designs'];
        yield 'path as a design' => [['designs' => ['../test-3']], EventException::INVALID, 'designs'];
        yield 'missing design' => [['designs' => ['test-3', 'gone']], EventException::UNKNOWN, 'designs'];
        yield 'automatic screen' => [['screen' => 'auto'], EventException::INVALID, 'screen'];
        yield 'unknown screen' => [['screen' => 'nothing'], EventException::UNKNOWN, 'screen'];
        yield 'missing own screen' => [['screen' => 'own:gone'], EventException::UNKNOWN, 'screen'];
        yield 'unknown animation' => [['animations' => ['start' => 'explode']], EventException::INVALID, 'animations'];
        yield 'unknown moment' => [['animations' => ['season' => 'fade']], EventException::INVALID, 'animations'];
        yield 'negative limit' => [['print_limit' => -1], EventException::INVALID, 'print_limit'];
        yield 'high limit' => [['guest_limit' => 10000], EventException::INVALID, 'guest_limit'];
        yield 'limit as text' => [['guest_limit' => '3'], EventException::INVALID, 'guest_limit'];
        yield 'nothing to start' => [['start_page' => ['strip' => false, 'photo' => false] + $start], EventException::START_EMPTY, 'start_page'];
        yield 'start page as text' => [['start_page' => ['strip' => 'on'] + $start], EventException::INVALID, 'start_page'];
        yield 'download without a test' => [['download' => true], EventException::DOWNLOAD, 'download'];
        yield 'payment as text' => [['paid' => 'on'], EventException::INVALID, 'paid'];
        yield 'texts of the shop as text' => [['shop_texts' => 'on'], EventException::INVALID, 'shop_texts'];
        yield 'newer version' => [['version' => 2], EventException::INVALID, 'version'];
    }

    /**
     * @param array<string, mixed> $changes
     */
    #[DataProvider('invalidEvents')]
    public function testInvalidEventIsRefusedAndNothingIsSaved(array $changes, string $reason, string $field): void
    {
        $this->expectReason($reason, fn () => $this->create($changes), $field);

        self::assertSame([], $this->events()->list());
    }

    public function testRunningEventCoversTheShopAndNothingElse(): void
    {
        $shop = ConfigurationService::getInstance()->getConfiguration();
        self::assertSame($shop, ConfigurationService::getInstance()->getShopConfiguration());
        $id = $this->createRunning();

        $configuration = ConfigurationService::getInstance();
        $config = $configuration->getConfiguration();

        self::assertSame($shop, $configuration->getShopConfiguration());
        self::assertSame($id, $config['running_event']['id']);
        self::assertSame('Welcome to our day!', $config['running_event']['host_line']);
        self::assertStringNotContainsString('Annabell', serialize($config));
        $changed = [];
        foreach ($config as $section => $values) {
            foreach (is_array($values) && isset($shop[$section]) ? $values : [] as $name => $value) {
                if (serialize($value) !== serialize($shop[$section][$name] ?? null)) {
                    $changed[$section . '.' . $name] = $value;
                }
            }
        }
        $expected = [
            'database.file' => 'event-' . $id, 'gallery.enabled' => false, 'picture.enabled' => false, 'print.limit' => 40,
            'print.session_limit' => 3, 'ui.motion_start' => 'none', 'ui.season' => 'christmas-b', 'ui.start_lock' => false,
        ];
        ksort($changed);
        self::assertSame(array_intersect_key($expected, $changed), $changed);
        foreach (['database.file', 'print.limit', 'ui.season', 'ui.start_lock'] as $name) {
            self::assertArrayHasKey($name, $changed);
        }

        $this->end();
        self::assertSame($shop, ConfigurationService::getInstance()->getConfiguration());
    }

    public function testGuestsOnlySeeTheTextsOfTheEvent(): void
    {
        $texts = ['title_visible' => true, 'subtitle_visible' => true, 'qr_visible' => true];
        $this->configure(['start_screen' => $texts, 'event' => ['enabled' => true]]);
        foreach ([[], ['shop_texts' => false], ['shop_texts' => true]] as $changes) {
            $this->createRunning($changes);
            $isShown = $changes['shop_texts'] ?? false;
            $config = ConfigurationService::getInstance()->getConfiguration();
            self::assertSame(array_fill_keys(array_keys($texts), $isShown), array_intersect_key($config['start_screen'], $texts));
            self::assertSame($isShown, $config['event']['enabled']);
            $this->end();
            self::assertTrue(ConfigurationService::getInstance()->getConfiguration()['start_screen']['title_visible']);
        }
    }

    public function testEventsAreFreeUnlessGuestsPay(): void
    {
        foreach ([[false, [], false], [true, [], false], [true, ['paid' => true], true], [false, ['paid' => true], false]] as [$shop, $changes, $isPaid]) {
            $this->configure(['cash' => ['enabled' => $shop, 'price' => 200]]);
            $this->createRunning($changes);
            $config = ConfigurationService::getInstance()->getConfiguration();
            self::assertSame([$isPaid, 200], [$config['cash']['enabled'], $config['cash']['price']]);
            $this->end();
        }
    }

    public function testStripsOfAnEventWorkWhenTheShopHasThemOff(): void
    {
        $this->configure(['collage' => ['enabled' => false, 'limit' => 0]]);
        $this->createRunning();

        $config = ConfigurationService::getInstance()->getConfiguration();

        self::assertTrue($config['collage']['enabled']);
        self::assertGreaterThan(0, $config['collage']['limit']);
        self::assertTrue(StartPageUtility::isOn($config, 'strip'));
    }

    public function testValuesOfAnEventCanNeverBeSaved(): void
    {
        $id = $this->createRunning();
        $file = $this->root . '/config/my.config.inc.php';
        $before = file_get_contents($file);
        $configuration = ConfigurationService::getInstance();

        $config = $configuration->getConfiguration();
        foreach ([$config, array_diff_key($config, ['running_event' => 1]), ['database' => ['file' => 'EVENT-' . $id]]] as $data) {
            try {
                $configuration->update($data);
                self::fail('Saved.');
            } catch (\LogicException) {
                self::assertSame($before, file_get_contents($file));
            }
        }
        $configuration->update($configuration->getShopConfiguration());
        $configuration->update($configuration->getProcessedConfiguration());
        $this->end();
        self::assertSame('db', ConfigurationService::getInstance()->getConfiguration()['database']['file']);
    }

    /**
     * @return iterable<string, array{string, string|null, string}>
     */
    public static function damagedFiles(): iterable
    {
        yield 'half of running.json' => ['running.json', '{"id": "', 'running_damaged'];
        yield 'empty running.json' => ['running.json', '', 'running_damaged'];
        yield 'path in running.json' => ['running.json', '{"id": "../../x", "since": 1}', 'running_damaged'];
        yield 'zeros after a power cut' => ['%s/event.json', str_repeat("\0", 300), 'event_damaged'];
        yield 'event of a newer version' => ['%s/event.json', '{"version": 2}', 'event_damaged'];
        yield 'missing event.json' => ['%s/event.json', null, 'event_damaged'];
        yield 'missing folder' => ['%s', null, 'event_missing'];
    }

    #[DataProvider('damagedFiles')]
    public function testDamagedFilesBringBackTheShopAndSayWhy(string $file, ?string $content, string $problem): void
    {
        $id = $this->createRunning();
        $path = $this->root . '/private/events/' . sprintf($file, $id);
        if ($content === null) {
            (new Filesystem())->remove($path);
        } else {
            file_put_contents($path, $content);
        }
        $this->restart();

        self::assertNull($this->events()->getRunning());
        self::assertSame($problem, $this->events()->getRunningProblem());
        self::assertArrayNotHasKey('running_event', ConfigurationService::getInstance()->getConfiguration());

        $this->end();
        self::assertNull($this->events()->getRunningProblem());
        $this->start($this->create());
        self::assertNotNull($this->events()->getRunning());
    }

    public function testDamagedEventIsListedAndCanBeRepaired(): void
    {
        $id = $this->create();
        file_put_contents($this->root . '/private/events/' . $id . '/event.json', '{');

        [$entry] = $this->events()->list();
        self::assertSame([$id, 'damaged', false], [$entry['id'], $entry['reason'], $entry['running']]);
        $this->expectReason(EventException::DAMAGED, fn () => $this->events()->start($id, true));
        $this->events()->save($this->data(), $id, $entry['token']);
        self::assertNull($this->events()->list()[0]['reason']);
    }

    public function testProblemsAreNamedBeforeTheStart(): void
    {
        $id = $this->create(['date' => '2020-01-01', 'designs' => ['test-3', 'test-4']]);
        (new Filesystem())->remove($this->root . '/private/strips/test-3');

        $problems = [
            ['reason' => 'design_missing', 'field' => 'designs', 'detail' => 'test-3'],
            ['reason' => 'date', 'field' => 'date', 'detail' => '2020-01-01'],
        ];
        self::assertSame($problems, $this->events()->getProblems($id));
        $e = $this->expectReason(EventException::CONFIRM, fn () => $this->events()->start($id, false));
        self::assertSame($problems, $e->data['problems']);
        self::assertNull($this->events()->getRunning());

        $this->start($id);
        self::assertSame(['test-4'], array_keys(StripDesignService::getInstance()->getDesigns()));
        $this->end();

        file_put_contents($this->root . '/private/strips/test-4/strip.json', '{');
        self::assertSame('design_broken', $this->events()->getProblems($id)[1]['reason']);
        $this->expectReason(EventException::NO_DESIGN, fn () => $this->events()->start($id, true));
    }

    /** A design for the whole paper without a cut */
    private function addWholeSheet(): void
    {
        $folder = $this->root . '/private/strips/whole';
        (new Filesystem())->mirror($this->root . '/private/strips/test-3', $folder);
        $data = json_decode((string) file_get_contents($folder . '/strip.json'), true);
        $data = array_replace($data, [
            'schemaVersion' => 3, 'id' => 'whole', 'name' => 'Whole', 'sheetMode' => 'full-sheet', 'renderLayer' => 'underlay', 'enabled' => false,
            'canvas' => ['width' => 1200, 'height' => 1800], 'templateImage' => 'template.png',
        ]);
        unset($data['overlayPng']);
        file_put_contents($folder . '/strip.json', json_encode($data, JSON_THROW_ON_ERROR));
        imagepng(imagecreatetruecolor(1200, 1800), $folder . '/template.png');
    }

    public function testStaffLearnWhenThePaperHasToChange(): void
    {
        $this->addWholeSheet();
        $this->expectReason(EventException::MIXED_PAPER, fn () => $this->create(['designs' => ['test-3', 'whole']]), 'designs');
        $strips = $this->create();
        $whole = $this->create(['designs' => ['whole']]);
        $getReasons = fn (string $id): array => array_column($this->events()->getProblems($id), 'reason');
        $setPaper = fn (string $paper) => (new Filesystem())->dumpFile($this->root . '/var/paper.json', '{"paper":"' . $paper . '"}');

        // Nobody has used the desktop icon yet, so only the new kind of event says something.
        self::assertSame([[], ['paper_unknown']], [$getReasons($strips), $getReasons($whole)]);
        self::assertNull($this->events()->getPaperToSwitchTo());

        $setPaper('strips');
        self::assertSame([[], ['paper_full']], [$getReasons($strips), $getReasons($whole)]);
        self::assertNull($this->events()->getPaperToSwitchTo());
        $this->start($whole);
        self::assertSame('full', $this->events()->getPaperToSwitchTo());
        self::assertSame(['whole'], array_keys(StripDesignService::getInstance()->getDesigns()), 'Guests can start all the same');

        $setPaper('full');
        self::assertNull($this->events()->getPaperToSwitchTo());
        $this->end();
        self::assertSame('strips', $this->events()->getPaperToSwitchTo());
        self::assertSame([['paper_strips'], []], [$getReasons($strips), $getReasons($whole)]);
    }

    public function testOnlyOneEventRunsAndStartingAgainDoesNoHarm(): void
    {
        $first = $this->create();
        $second = $this->create();
        self::assertSame($this->now, $this->events()->start($first, false)['since']);
        $started = $this->now;
        $this->now += 60;

        self::assertSame($started, $this->events()->start($first, false)['since']);
        $this->expectReason(EventException::OTHER_RUNNING, fn () => $this->events()->start($second, true));
        $this->expectReason(EventException::RUNNING, fn () => $this->events()->delete($first));

        $this->now += 86400;
        $this->end();
        self::assertSame([$started, $this->now], [$this->events()->get($first)['started_at'] ?? null, $this->events()->get($first)['ended_at'] ?? null]);
        $this->now += 60;
        $this->start($first);
        self::assertSame($started, $this->events()->get($first)['started_at'] ?? null, 'The first start stays');
        self::assertNull($this->events()->get($first)['ended_at'] ?? null);
    }

    public function testAVisitAndAPrintStopTheChange(): void
    {
        $id = $this->create();
        mkdir($this->root . '/var/captures');
        touch($this->root . '/var/captures', $this->now - 30);
        $e = $this->expectReason(EventException::VISIT, fn () => $this->events()->start($id, true));
        self::assertSame(90, $e->data['seconds']);
        $this->endVisit();

        $lock = FileLock::acquire(PrintManagerService::LOCK);
        $this->expectReason(EventException::PRINTING, fn () => $this->events()->start($id, true));
        $lock->release();
        self::assertNull($this->events()->getRunning());
        $this->start($id);

        // A print of the event, whose list is in another place
        PrintManagerService::getInstance()->recordPrint('photo.jpg', 'print.jpg', 1, 0, 'session', true);
        $this->expectReason(EventException::VISIT, fn () => $this->events()->end());
        self::assertNotNull($this->events()->getRunning());
        $this->endVisit();
        $this->end();
        self::assertNull($this->events()->getRunning());
    }

    public function testUnfinishedStripEndsWithTheChange(): void
    {
        $id = $this->create();
        $config = ConfigurationService::getInstance()->getConfiguration();
        $strips = new UnfinishedStripService($config);
        $photo = $this->savePhoto('strip-0.jpg', folder: 'tmp');
        $strips->addPhoto('strip.jpg', 0, $this->root . '/data/tmp/' . $photo, true, ['design' => null, 'layout' => null, 'shots' => 4, 'session' => 's']);
        self::assertNotNull($strips->getOffer());

        $this->endVisit();
        $this->start($id);

        self::assertNull((new UnfinishedStripService(ConfigurationService::getInstance()->getConfiguration()))->getOffer());
    }

    public function testStripOfAnEventIsOfferedOnlyWhileItRuns(): void
    {
        $id = $this->createRunning();
        $prefix = EventList::getPrefix($id);
        $config = ConfigurationService::getInstance()->getConfiguration();
        $photo = $this->savePhoto($prefix . 'a-0.jpg', folder: 'tmp');
        $strips = new UnfinishedStripService($config);
        $strips->addPhoto($prefix . 'a.jpg', 0, $this->root . '/data/tmp/' . $photo, true, ['design' => null, 'layout' => null, 'shots' => 4, 'session' => 's']);
        self::assertSame($prefix . 'a.jpg', $strips->getOffer()['file'] ?? null);

        // For example after a backup came back
        unlink($this->root . '/private/events/running.json');
        $this->restart();
        self::assertNull((new UnfinishedStripService(ConfigurationService::getInstance()->getConfiguration()))->getOffer());
    }

    public function testDesignsOfTheEventIgnoreSeasonAndSwitches(): void
    {
        $file = $this->root . '/private/strips/test-3/strip.json';
        $design = json_decode((string) file_get_contents($file), true);
        $day = date('m-d', $this->now + 100 * 86400);
        file_put_contents($file, json_encode(['schemaVersion' => 2, 'sheetMode' => 'single-strip', 'renderLayer' => 'overlay', 'templateImage' => 'overlay.png', 'enabled' => false, 'season' => ['from' => $day, 'to' => $day]] + array_diff_key($design, ['overlayPng' => 1])));
        self::assertSame(['test-4'], array_keys(StripDesignService::getInstance()->getDesigns()));
        self::assertNull(StripDesignService::getInstance()->inspectOne('test-3')['reason'] ?? null);
        $other = $this->create(['designs' => ['test-3']]);
        $this->start($other);

        $designs = StripDesignService::getInstance();
        self::assertSame(['test-3'], array_keys($designs->getDesigns()));
        self::assertSame('test-3', $designs->resolve('test-4')['id'] ?? null, 'A page from before the start');
        self::assertCount(2, $designs->inspect(), 'The editor still has all');
    }

    public function testChosenDesignsKeepTheirOrderAndAreAllShown(): void
    {
        (new Filesystem())->mirror($this->root . '/private/strips/test-3', $this->root . '/private/strips/test-3b');
        foreach (glob($this->root . '/private/strips/test-3b/*.json') ?: [] as $file) {
            file_put_contents($file, str_replace('"test-3"', '"test-3b"', (string) file_get_contents($file)));
        }
        $this->createRunning(['designs' => ['test-4', 'test-3b', 'test-3']]);

        $designs = StripDesignService::getInstance()->getDesigns();

        self::assertSame(['test-4', 'test-3b', 'test-3'], array_keys($designs));
        self::assertSame(['test', 'test', null], array_column($designs, 'group'));
        self::assertSame('test-4', StripDesignService::getInstance()->resolve('gone')['id'] ?? null);
    }

    public function testListsFollowTheNameOfThePhoto(): void
    {
        $this->savePhoto('shop.jpg');
        DatabaseManagerService::getInstance()->appendContentToDB('shop.jpg');
        $id = $this->createRunning();
        $photo = $this->savePhoto(EventList::getPrefix($id) . 'a.jpg');

        $list = DatabaseManagerService::getInstance();
        $list->appendContentToDB($photo);
        $list->appendContentToDB('late.jpg');
        self::assertSame([$photo], $list->getContentFromDB());
        self::assertSame([$photo], array_values($list->getFilesFromDirectory()));
        self::assertSame([$photo], array_column($list->getLatestPhotos(8, false), 'name'));

        $this->end();
        $list = DatabaseManagerService::getInstance();
        $list->appendContentToDB(EventList::getPrefix($id) . 'late.jpg');
        self::assertSame(['shop.jpg', 'late.jpg'], $list->getContentFromDB());
        self::assertSame(['shop.jpg'], array_values($list->getFilesFromDirectory()));
        self::assertSame([$photo, EventList::getPrefix($id) . 'late.jpg'], DatabaseManagerService::forEvent($id)->getContentFromDB());
        $list->deleteContentFromDB($photo);
        self::assertSame([EventList::getPrefix($id) . 'late.jpg'], DatabaseManagerService::forEvent($id)->getContentFromDB());

        self::assertSame('success', $list->rebuildDB());
        self::assertSame('success', DatabaseManagerService::forEvent($id)->rebuildDB());
        self::assertSame(['shop.jpg'], $list->getContentFromDB());
        self::assertSame([$photo], DatabaseManagerService::forEvent($id)->getContentFromDB());
    }

    public function testPrintsCountForTheEventOnly(): void
    {
        $shop = PrintManagerService::getInstance();
        $shop->recordPrint('a.jpg', 'a', 2, 0, 'guest', true);
        $shop->lockPrint();
        $this->endVisit();
        $id = $this->createRunning(['guest_limit' => 0]);
        $usage = static fn (): array => PrintManagerService::getInstance()->getUsage(ConfigurationService::getInstance()->getConfiguration()['print'], 'guest');

        self::assertSame([0, false], [$usage()['count'], $usage()['locked']]);
        PrintManagerService::getInstance()->recordPrint('b.jpg', 'b', 3, 0, 'guest', true);
        self::assertSame(3, $usage()['count']);
        self::assertSame(37, $usage()['remaining']);
        PrintManagerService::getInstance()->recordPrint('c.jpg', 'c', 1, 0, 'guest', true);
        self::assertTrue(PrintManagerService::getInstance()->undoPrint('c', 'guest'));
        self::assertSame(3, (new EventCountService())->get($id)['sheets']);
        PrintManagerService::getInstance()->resetCounter();
        PrintManagerService::getInstance()->recordPrint('d.jpg', 'd', 1, 0, 'guest', true);
        self::assertSame(4, (new EventCountService())->get($id)['sheets'], 'Resetting the counter does not change what was printed');

        $this->endVisit();
        $this->end();
        self::assertSame([2, true], [$usage()['count'], $usage()['locked']]);
        self::assertTrue(PrintManagerService::getInstance()->undoPrint('d', 'guest'), 'The browser is late');
        self::assertSame(3, (new EventCountService())->get($id)['sheets']);
        self::assertSame(2, $usage()['count']);

        $this->endVisit();
        $this->start($id);
        self::assertFalse($usage()['locked']);
    }

    public function testPrintLimitIsRaisedForTheEvent(): void
    {
        $id = $this->createRunning(['print_limit' => 9995]);
        $this->events()->addToPrintLimit($id, 10);
        self::assertSame(9999, $this->events()->get($id)['print_limit'] ?? null);

        $other = $this->create(['print_limit' => 0]);
        $this->events()->addToPrintLimit($other, 10);
        self::assertSame(0, $this->events()->get($other)['print_limit'] ?? null, 'Still no limit');
    }

    public function testCountsSurviveADamagedFile(): void
    {
        $counts = new EventCountService();
        $counts->addStrip('0123abcd', ['id' => 'test-3', 'name' => 'Test 3']);
        $counts->addStrip('0123abcd', null);
        $counts->addRetake('0123abcd');
        self::assertSame(
            ['strips' => 2, 'sheets' => 0, 'retakes' => 1, 'designs' => [['id' => 'test-3', 'name' => 'Test 3', 'strips' => 1]], 'incomplete' => false],
            $counts->get('0123abcd')
        );

        file_put_contents($this->root . '/data/counts/event-0123abcd.php', 'broken');
        self::assertTrue($counts->get('0123abcd')['incomplete']);
        $counts->addStrip('0123abcd', null);
        self::assertSame([1, true], [$counts->get('0123abcd')['strips'], $counts->get('0123abcd')['incomplete']]);
        self::assertCount(1, glob($this->root . '/data/counts/event-0123abcd.damaged-*') ?: []);
        $counts->delete('0123abcd');
        self::assertSame([], glob($this->root . '/data/counts/event-*'));
    }

    public function testStripsAndPhotosAreToldApart(): void
    {
        $id = $this->create();
        $prefix = EventList::getPrefix($id);
        $strips = [
            $this->savePhoto($prefix . 'tmp.jpg'),
            $this->savePhoto($prefix . 'kept.jpg'),
            $this->savePhoto($prefix . 'record.jpg'),
            $this->savePhoto($prefix . '20270501_120000_2.jpg', 60, 180),
        ];
        $photos = [
            $this->savePhoto($prefix . 'tmp-0.jpg', folder: 'tmp'),
            $this->savePhoto($prefix . 'kept-0.jpg'),
            $this->savePhoto($prefix . 'kept-1.jpg'),
            $this->savePhoto($prefix . 'kept-1.jpg', folder: 'tmp'),
            $this->savePhoto($prefix . 'single.jpg'),
        ];
        file_put_contents($this->root . '/data/images/' . ($photos[] = $prefix . 'clip.mp4'), 'x');
        // Never finished, and the photos of others
        $this->savePhoto($prefix . 'open-0.jpg', folder: 'tmp');
        $this->savePhoto($prefix . 'single.jpg', folder: 'tmp');
        $this->savePhoto('shop.jpg');
        $this->savePhoto('event-ffffffff_a.jpg');
        StripDesignService::getInstance()->forStrip($prefix . 'record.jpg', null, true);

        $result = $this->events()->getPhotos($id);

        sort($strips);
        $photos = array_values(array_unique($photos));
        sort($photos);
        self::assertSame(['strips' => $strips, 'photos' => $photos], $result);
        foreach ([...$strips, ...$photos] as $name) {
            self::assertFileExists((string) $this->events()->getPhotoPath($name));
        }
        self::assertStringContainsString('images', (string) $this->events()->getPhotoPath($prefix . 'kept-1.jpg'));
        foreach (['shop.jpg', $prefix . 'gone.jpg', $prefix . '/../../images/shop.jpg', ''] as $name) {
            self::assertNull($this->events()->getPhotoPath($name));
        }
    }

    public function testCopiesAreRememberedAndNewPhotosAreMissing(): void
    {
        $id = $this->create();
        $prefix = EventList::getPrefix($id);
        self::assertNull($this->events()->getSummary($id)['copied']);
        $a = $this->savePhoto($prefix . 'a.jpg', 60, 180);
        $this->savePhoto($prefix . 'b.jpg');

        $this->events()->rememberCopy($id, ['strips' => [$a, 'never.jpg'], 'photos' => []]);
        self::assertSame(['at' => $this->now, 'strips' => 1, 'photos' => 0, 'missing_strips' => 0, 'missing_photos' => 1], $this->events()->getSummary($id)['copied']);
        $this->events()->rememberCopy($id, ['photos' => true]);
        self::assertSame(0, $this->events()->getSummary($id)['copied']['missing_photos'] ?? null);
        $this->savePhoto($prefix . 'c.jpg', 60, 180);
        $copied = $this->events()->getSummary($id)['copied'];
        self::assertSame([1, 1], [$copied['strips'] ?? null, $copied['missing_strips'] ?? null]);

        file_put_contents($this->root . '/private/events/' . $id . '/copied.json', '{');
        self::assertNull($this->events()->getSummary($id)['copied'], 'Rather ask to copy again');
    }

    public function testReminderComesAfterThirtyDaysWithPhotos(): void
    {
        $id = $this->createRunning();
        $photo = $this->savePhoto(EventList::getPrefix($id) . 'a.jpg');
        $this->now += 40 * 86400;
        self::assertFalse($this->events()->getSummary($id)['remind'], 'It still runs');
        $this->end();
        $this->now += 30 * 86400 - 1;
        self::assertFalse($this->events()->getSummary($id)['remind']);
        $this->now++;
        self::assertTrue($this->events()->getSummary($id)['remind']);
        unlink($this->root . '/data/images/' . $photo);
        self::assertFalse($this->events()->getSummary($id)['remind']);
    }

    public function testPhotosAreDeletedOnlyAfterAQuestion(): void
    {
        $this->savePhoto('shop.jpg');
        $id = $this->createRunning();
        $prefix = EventList::getPrefix($id);
        $names = [$this->savePhoto($prefix . md5('a') . '.jpg', 60, 180), $this->savePhoto($prefix . md5('b') . '.jpg'), $this->savePhoto($prefix . md5('c') . '.jpg')];
        $this->savePhoto($prefix . md5('a') . '.jpg', folder: 'thumbs');
        $this->savePhoto($prefix . md5('a') . '.jpg', folder: 'print');
        $this->savePhoto($prefix . md5('a') . '-0.jpg', folder: 'tmp');
        $other = $this->savePhoto('event-ffffffff_a.jpg');
        foreach ($names as $name) {
            DatabaseManagerService::getInstance()->appendContentToDB($name);
        }
        (new EventCountService())->addStrip($id, null);
        OutboxService::getInstance()->addUpload($names[2]);

        $e = $this->expectReason(EventException::CONFIRM, fn () => $this->events()->deletePhotos($id, false));
        self::assertSame(['photos' => ['strips' => 1, 'photos' => 3], 'copied' => null], $e->data);
        self::assertFileExists($this->root . '/data/images/' . $names[0]);
        $this->end();
        $this->expectReason(EventException::PHOTOS, fn () => $this->events()->delete($id));

        self::assertSame(['deleted' => 2, 'waiting' => 1, 'left' => 0], $this->events()->deletePhotos($id, true));
        self::assertSame([$names[2]], DatabaseManagerService::forEvent($id)->getContentFromDB());
        self::assertSame([], array_merge(...array_map(fn (string $folder): array => glob($this->root . '/data/' . $folder . '/' . $prefix . md5('a') . '*') ?: [], ['images', 'thumbs', 'print', 'tmp'])));
        self::assertFileExists($this->root . '/data/images/shop.jpg');
        self::assertFileExists($this->root . '/data/images/' . $other);

        OutboxService::getInstance()->clearUploads();
        self::assertSame([$names[2]], OutboxService::getInstance()->getWaitingFiles(), 'A reset of the shop leaves uploads of events');
        (new Filesystem())->remove($this->root . '/var/outbox');
        $this->restart();
        self::assertSame(1, $this->events()->deletePhotos($id, true)['deleted']);
        self::assertSame(1, $this->events()->getSummary($id)['strips'], 'The counts stay');
        $this->events()->delete($id);
        self::assertNull($this->events()->get($id));
        self::assertSame([], glob($this->root . '/data/*' . $id . '*'));
        self::assertSame([], glob($this->root . '/data/counts/*' . $id . '*'));
    }

    public function testDeletingAnEventRemovesPhotosOfUnfinishedStrips(): void
    {
        $id = $this->create();
        $this->savePhoto(EventList::getPrefix($id) . md5('a') . '-0.jpg', folder: 'tmp');

        $this->events()->delete($id);

        self::assertSame([], glob($this->root . '/data/tmp/*'));
    }

    public function testCopyHasTheSameChoicesButNoHistory(): void
    {
        $id = $this->createRunning(['name' => str_repeat('ü', 60)]);
        $copy = $this->events()->copy($id);

        self::assertNotSame($id, $copy['id']);
        self::assertSame(str_repeat('ü', 56) . ' (2)', $copy['name']);
        self::assertNull($copy['started_at']);
        self::assertSame($this->events()->get($id)['designs'] ?? null, $copy['designs']);
        self::assertSame($id, $this->events()->getRunning()['id'] ?? null);
    }

    public function testPhotoCleanupNeverFindsPhotosOfEvents(): void
    {
        $this->configure(['cleanup' => ['enabled' => true, 'days' => 1]]);
        $id = $this->create();
        $photo = $this->savePhoto(EventList::getPrefix($id) . md5('a') . '.jpg');
        $old = $this->savePhoto(md5('old') . '.jpg');
        foreach ([$photo, $old] as $name) {
            touch($this->root . '/data/images/' . $name, $this->now - 90 * 86400);
        }
        DatabaseManagerService::getInstance()->appendContentToDB($photo);

        foreach ([false, true] as $isRunning) {
            if ($isRunning) {
                $this->start($id);
            }
            $cleanup = new PhotoCleanupService(fn (): int => $this->now, static fn (): int => 1000);
            $method = new \ReflectionMethod($cleanup, 'createPhotos');
            $found = $method->invoke($cleanup)->findAll();
            self::assertSame([md5('old')], array_map(strval(...), array_keys($found)));
        }
    }

    public function testDownloadFollowsTheEventOfTheStrip(): void
    {
        $this->testDownload();
        $id = $this->createRunning(['download' => true]);
        $silent = $this->create();
        $ready = new \ReflectionMethod(DownloadService::class, 'isReadyFor');
        $isReady = static fn (string $event): bool => $ready->invoke(DownloadService::getInstance(), $event === '' ? 'a.jpg' : EventList::getPrefix($event) . 'a.jpg');

        self::assertFalse($isReady(''), 'The shop has it off');
        self::assertTrue($isReady($id));
        self::assertFalse($isReady($silent));
        $this->end();
        $this->testDownload(true);
        self::assertTrue($isReady(''));
        self::assertTrue($isReady($id), 'A strip that is late');
        self::assertFalse($isReady($silent));

        (new DownloadSettingsService())->markFailed();
        $this->restart();
        self::assertFalse($isReady($id));
        self::assertContains('download_not_ready', array_column($this->events()->getProblems($id), 'reason'));
    }

    public function testOpenStartPageLearnsAboutEveryChangeButNotAboutNames(): void
    {
        $version = static fn (): string => StartPageUtility::getVersion(ConfigurationService::getInstance()->getConfiguration());
        $shop = $version();
        $id = $this->createRunning();
        $first = $version();
        self::assertNotSame($shop, $first);

        $save = function (array $changes) use ($id): void {
            $this->events()->save($this->data($changes), $id, $this->events()->get($id)['token'] ?? '');
            $this->restart();
        };
        $save(['name' => 'Other']);
        self::assertSame($first, $version());
        foreach ([['host_line' => 'Hello'], ['guest_limit' => 9], ['designs' => ['test-3']]] as $change) {
            $save($change);
            self::assertNotSame($first, $version());
        }
        $this->end();
        self::assertSame($shop, $version());
    }

    public function testNamesOfHostsAreInNoOtherFile(): void
    {
        $this->configure(['dev' => ['loglevel' => 2]]);
        $id = $this->createRunning();
        $this->events()->copy($id);
        $this->end();

        $found = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->folder, \FilesystemIterator::SKIP_DOTS)) as $file) {
            if (str_contains($file->getPathname() . file_get_contents($file->getPathname()), 'Annabell')) {
                $found[$file->getFilename()] = true;
            }
        }
        self::assertSame(['event.json' => true], $found);
    }
}
