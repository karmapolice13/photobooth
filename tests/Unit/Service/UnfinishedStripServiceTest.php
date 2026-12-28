<?php

declare(strict_types=1);

namespace Photobooth\Tests\Unit\Service;

use Photobooth\Service\PrintManagerService;
use Photobooth\Service\StripDesignService;
use Photobooth\Service\UnfinishedStripService;
use Photobooth\Utility\PathUtility;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Filesystem\Filesystem;

final class UnfinishedStripServiceTest extends TestCase
{
    private const FILE = '20261228_120000.jpg';
    private const RECORD = '/var/run/unfinished_strip.php';

    private string $root;
    private ?string $previousRoot;
    /** @var array<string, mixed> */
    private array $previousGlobals = [];
    private int $now = 1_800_000_000;
    private string $day = '2026-12-31 23:58:00';
    /** @var array<string, mixed> */
    private array $collage = ['enabled' => true, 'layout' => '1x4-02', 'orientation' => 'landscape', 'limit' => 4, 'resume_minutes' => 5];
    private bool $keepOriginal = false;

    protected function setUp(): void
    {
        $this->previousRoot = PathUtility::$rootPathCache;
        $this->root = sys_get_temp_dir() . '/pb-unfinished-' . bin2hex(random_bytes(6));
        $files = new Filesystem();
        $files->mkdir([$this->root . '/data/tmp', $this->root . '/var/run']);
        $files->copy(dirname(__DIR__, 3) . '/template/collage/community/1x4-02.json', $this->root . '/private/collage/1x4-02.json');
        PathUtility::$rootPathCache = $this->root . DIRECTORY_SEPARATOR;
        foreach ([StripDesignService::class, PrintManagerService::class] as $class) {
            $this->previousGlobals[$class] = $GLOBALS[$class] ?? null;
        }
        $GLOBALS[StripDesignService::class] = new StripDesignService(new NullLogger(), fn (): \DateTimeImmutable => new \DateTimeImmutable($this->day));
        $GLOBALS[PrintManagerService::class] = new PrintManagerService();
        $this->addDesign('test-3');
        $this->addDesign('test-4');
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
     * @param array<string, mixed> $changes
     */
    private function addDesign(string $id, array $changes = []): void
    {
        $directory = $this->root . '/private/strips/' . $id;
        (new Filesystem())->mirror(dirname(__DIR__, 2) . '/fixtures/strips/' . $id, $directory);
        $data = json_decode((string) file_get_contents($directory . '/strip.json'), true, 512, JSON_THROW_ON_ERROR);
        file_put_contents($directory . '/strip.json', json_encode(array_replace_recursive($data, $changes), JSON_THROW_ON_ERROR));
    }

    /** Every request makes its own one. */
    private function service(): UnfinishedStripService
    {
        return new UnfinishedStripService(['collage' => $this->collage, 'picture' => ['keep_original' => $this->keepOriginal]], new NullLogger(), fn (): int => $this->now);
    }

    private function photo(int $number): string
    {
        return $this->root . '/data/tmp/' . substr(self::FILE, 0, -4) . '-' . $number . '.jpg';
    }

    private function take(int $number, ?string $design = 'test-3', bool $isNew = false): void
    {
        file_put_contents($this->photo($number), random_bytes(200));
        $this->service()->addPhoto(self::FILE, $number, $this->photo($number), $isNew, [
            'design' => $design === null ? null : StripDesignService::getInstance()->resolve($design),
            'layout' => null,
            'shots' => $design === 'test-3' ? 3 : 4,
            'session' => 'first',
        ]);
    }

    private function assertIsOver(): void
    {
        self::assertNull($this->service()->getOffer());
        self::assertSame([], glob($this->root . '/data/tmp/*.jpg'), 'The photos of an old strip are deleted.');
        self::assertNull($this->service()->continue(self::FILE, 'first'));
    }

    public function testAStripCanBeContinuedAsOftenAsNeeded(): void
    {
        self::assertNull($this->service()->getOffer());
        $this->take(0, isNew: true);
        $this->now += 60;
        $this->take(1);
        $this->now += 100;

        $offer = ['file' => self::FILE, 'taken' => 2, 'shots' => 3, 'seconds' => 200];
        // Two reloads in a row, and a crash right after the tap
        self::assertSame($offer, $this->service()->getOffer());
        self::assertSame($offer, $this->service()->getOffer());
        self::assertSame(
            ['file' => self::FILE, 'shots' => 3, 'photos' => [0, 1], 'design' => 'test-3', 'layout' => '1x4-02'],
            $this->service()->continue(self::FILE, 'first')
        );
        self::assertSame($offer, $this->service()->getOffer());
        self::assertNull($this->service()->continue('another.jpg', 'first'));

        $this->take(2);
        self::assertSame(3, $this->service()->getOffer()['taken'] ?? null);
        $this->service()->forget('another.jpg');
        self::assertNotNull($this->service()->getOffer());
        $this->service()->forget(self::FILE);
        self::assertNull($this->service()->getOffer());
        self::assertFileExists($this->photo(0), 'A finished strip deletes its photos by itself.');
    }

    public function testPhotosThatAPowerCutDamagedDoNotCount(): void
    {
        foreach ([0, 1, 2, 3] as $number) {
            $this->take($number, 'test-4', $number === 0);
        }
        file_put_contents($this->photo(0), '');
        $size = (int) filesize($this->photo(1));
        file_put_contents($this->photo(1), str_repeat("\0", $size));
        unlink($this->photo(2));

        self::assertSame(1, $this->service()->getOffer()['taken'] ?? null);
        self::assertSame([3], $this->service()->continue(self::FILE, 'first')['photos'] ?? null);

        // Taken again, it counts again.
        $this->take(1, 'test-4');
        self::assertSame([1, 3], $this->service()->continue(self::FILE, 'first')['photos'] ?? null);
        file_put_contents($this->photo(1), 'half');
        file_put_contents($this->photo(3), 'half');
        $this->assertIsOver();
    }

    /**
     * @return array<string, array{string}>
     */
    public static function damagedRecords(): array
    {
        $guard = "<?php exit; ?>\n";

        return [
            'empty' => [''],
            'zeros' => [str_repeat("\0", 300)],
            'half' => [$guard . '{"file":"20261228_12'],
            'no object' => [$guard . '5'],
            'fields missing' => [$guard . '{"file":"20261228_120000.jpg","photos":[]}'],
            'wrong types' => [$guard . '{"file":"../config/x.jpg","design":null,"layout":"","version":"","shots":4,"time":1,"session":"","photos":{"a":1}}'],
        ];
    }

    #[DataProvider('damagedRecords')]
    public function testADamagedRecordDoesNotStopTheBooth(string $content): void
    {
        file_put_contents($this->root . self::RECORD, $content);
        self::assertNull($this->service()->getOffer());
        self::assertNull($this->service()->continue(self::FILE, 'first'));
        $this->service()->discard();

        file_put_contents($this->root . self::RECORD, $content);
        $this->take(0, isNew: true);
        self::assertSame(1, $this->service()->getOffer()['taken'] ?? null);

        file_put_contents($this->root . self::RECORD, $content);
        // The rest of the strip is taken without a record.
        $this->take(1);
        self::assertNull($this->service()->getOffer());
        $this->service()->forget();
        self::assertFileExists($this->photo(0));
    }

    /**
     * @return array<string, array{int, bool}>
     */
    public static function ages(): array
    {
        return ['now' => [0, true], 'last second' => [299, true], 'over' => [300, false], 'next day' => [86400, false], 'clock went back' => [-1, false]];
    }

    #[DataProvider('ages')]
    public function testTheOfferEndsAfterItsTime(int $seconds, bool $isOffered): void
    {
        $this->take(0, isNew: true);
        $this->now += $seconds;
        if ($isOffered) {
            self::assertSame(300 - $seconds, $this->service()->getOffer()['seconds'] ?? null);
        } else {
            $this->assertIsOver();
        }
    }

    public function testZeroMinutesTurnItOff(): void
    {
        $this->collage['resume_minutes'] = 0;
        $this->take(0, isNew: true);
        self::assertFileDoesNotExist($this->root . self::RECORD);

        $this->collage['resume_minutes'] = 5;
        $this->take(0, isNew: true);
        $this->collage['resume_minutes'] = 0;
        $this->assertIsOver();
    }

    /**
     * @return array<string, array{array<string, mixed>|null}>
     */
    public static function designChanges(): array
    {
        return [
            'moved photo' => [['slots' => [['x' => 50]]]],
            'turned off' => [['enabled' => false]],
            'broken' => [['shotCount' => 9]],
            'deleted' => [null],
        ];
    }

    /**
     * @param array<string, mixed>|null $changes
     */
    #[DataProvider('designChanges')]
    public function testAChangedDesignEndsTheOffer(?array $changes): void
    {
        $this->take(0, isNew: true);
        if ($changes === null) {
            (new Filesystem())->remove($this->root . '/private/strips/test-3');
        } else {
            $this->addDesign('test-3', $changes);
        }
        $this->assertIsOver();
    }

    public function testTheEndOfTheSeasonAtMidnightDoesNotEndTheOffer(): void
    {
        $this->addDesign('test-3', ['season' => ['from' => '12-01', 'to' => '12-31']]);
        $this->take(0, isNew: true);
        $this->day = '2027-01-01 00:01:00';
        self::assertSame(['test-4'], array_keys(StripDesignService::getInstance()->getDesigns()));
        self::assertSame('test-3', $this->service()->continue(self::FILE, 'first')['design'] ?? null);
    }

    public function testAStripWithoutADesignNeedsTheSameLayout(): void
    {
        $this->take(0, null, true);
        self::assertSame('', $this->service()->continue(self::FILE, 'first')['design'] ?? null);

        $this->collage['enabled'] = false;
        $this->assertIsOver();

        $this->collage['enabled'] = true;
        $this->take(0, null, true);
        $this->collage['layout'] = '2+2-2';
        $this->assertIsOver();
    }

    public function testStartAgainDeletesOnlyThePhotosOfThisStrip(): void
    {
        $other = $this->root . '/data/tmp/20261228_120000_2-0.jpg';
        file_put_contents($other, 'other');
        $this->take(0, isNew: true);
        $this->service()->discard('another.jpg');
        self::assertFileExists($this->photo(0));
        $leftover = str_replace('-0.jpg', '-0-edit.jpg', $this->photo(0));
        file_put_contents($leftover, 'from a strip that was not made');
        $this->service()->discard(self::FILE);
        self::assertFileDoesNotExist($this->photo(0));
        self::assertFileDoesNotExist($leftover);
        self::assertNull($this->service()->getOffer());
        self::assertFileExists($other);

        $this->keepOriginal = true;
        $this->take(0, isNew: true);
        $this->service()->discard();
        self::assertFileDoesNotExist($this->photo(0));
        self::assertCount(1, glob($this->root . '/data/tmp/deleted/*.jpg') ?: [], 'As for other deleted photos');
    }

    public function testALatePhotoOfALeftStripIsNotOffered(): void
    {
        $this->take(0, isNew: true);
        $this->service()->forget();
        $this->take(1);
        self::assertNull($this->service()->getOffer());
    }

    public function testThePrintsOfTheGuestStillCountInANewSession(): void
    {
        $this->take(0, isNew: true);
        $prints = PrintManagerService::getInstance();
        $prints->recordPrint('a.jpg', 'a', 2, 0, 'first', true);

        self::assertNotNull($this->service()->continue(self::FILE, 'second'));
        self::assertSame([0, 2], [$prints->getSessionCount('first'), $prints->getSessionCount('second')]);
        // A second crash does not count them twice.
        self::assertNotNull($this->service()->continue(self::FILE, 'second'));
        self::assertNotNull($this->service()->continue(self::FILE, 'third'));
        self::assertSame(2, $prints->getSessionCount('third'));
    }

    /**
     * @return array<string, array{array<string, string>, bool}>
     */
    public static function visitors(): array
    {
        return [
            'localhost' => [['REMOTE_ADDR' => '127.0.0.1', 'SERVER_ADDR' => '127.0.0.1'], true],
            'IPv6' => [['REMOTE_ADDR' => '::1'], true],
            'own network address' => [['REMOTE_ADDR' => '192.168.1.5', 'SERVER_ADDR' => '192.168.1.5'], true],
            'phone' => [['REMOTE_ADDR' => '192.168.1.20', 'SERVER_ADDR' => '192.168.1.5'], false],
            'phone behind a proxy' => [['REMOTE_ADDR' => '127.0.0.1', 'HTTP_X_FORWARDED_FOR' => '192.168.1.20'], false],
            'unknown' => [[], false],
        ];
    }

    /**
     * @param array<string, string> $server
     */
    #[DataProvider('visitors')]
    public function testOnlyTheBoothItselfGetsTheOffer(array $server, bool $isBooth): void
    {
        self::assertSame($isBooth, UnfinishedStripService::isBooth($server));
    }
}
