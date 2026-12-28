<?php

declare(strict_types=1);

namespace Photobooth\Tests\Unit\Service;

use Photobooth\Collage;
use Photobooth\Configuration\PhotoboothConfiguration;
use Photobooth\Enum\ImageFilterEnum;
use Photobooth\Exception\StripDesignException;
use Photobooth\Factory\CollageConfigFactory;
use Photobooth\Service\LoggerService;
use Photobooth\Service\StripDesignEditorService;
use Photobooth\Service\StripDesignService;
use Photobooth\Utility\PathUtility;
use Photobooth\Utility\PrintSheetUtility;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Symfony\Component\Config\Definition\Processor;
use Symfony\Component\Filesystem\Filesystem;

/**
 * The date on a strip: its rules, its day, and how it is drawn.
 */
final class StripDateTest extends TestCase
{
    private const REPOSITORY = __DIR__ . '/../../..';
    private const DATE = ['x' => 60, 'y' => 1700, 'w' => 480, 'h' => 48, 'font' => 'dosis', 'color' => '#ff0000', 'align' => 'center', 'format' => 'long'];

    private ?string $previousRoot;
    private string $root;
    private string $now = '2026-12-28 12:00';
    /** @var list<string> */
    private array $errors = [];

    protected function setUp(): void
    {
        $this->previousRoot = PathUtility::$rootPathCache;
        $temp = sys_get_temp_dir();
        $this->root = (realpath($temp) ?: $temp) . DIRECTORY_SEPARATOR . 'photobooth-date-' . bin2hex(random_bytes(6));
        mkdir($this->root . '/private/strips', 0700, true);
        (new Filesystem())->mirror(self::REPOSITORY . '/resources/fonts', $this->root . '/resources/fonts');
        PathUtility::$rootPathCache = $this->root . DIRECTORY_SEPARATOR;
        unset($GLOBALS[LoggerService::class]);
    }

    protected function tearDown(): void
    {
        Collage::reset();
        PathUtility::$rootPathCache = $this->previousRoot;
        unset($GLOBALS[LoggerService::class]);
        (new Filesystem())->remove($this->root);
    }

    private function service(string $timeZone = 'Asia/Manila'): StripDesignService
    {
        $log = function (string $message): void {
            $this->errors[] = $message;
        };

        return new StripDesignService(
            new class ($log) extends AbstractLogger {
                public function __construct(private readonly \Closure $log)
                {
                }

                public function log($level, string|\Stringable $message, array $context = []): void
                {
                    if ($level === 'error') {
                        ($this->log)((string) $message);
                    }
                }
            },
            fn (): \DateTimeImmutable => (new \DateTimeImmutable($this->now, new \DateTimeZone('UTC')))->setTimezone(new \DateTimeZone($timeZone))
        );
    }

    /**
     * @param array<string, mixed> $changes
     * @return array<string, mixed>
     */
    private static function data(array $changes = [], bool $isSheet = false): array
    {
        $slot = ['index' => 1, 'x' => 60, 'y' => 60, 'w' => 480, 'h' => 700, 'fit' => 'cover'];

        return array_replace([
            'schemaVersion' => 2,
            'id' => 'a',
            'name' => 'A',
            'shotCount' => 1,
            'sheetMode' => $isSheet ? 'two-up-sheet' : 'single-strip',
            'renderLayer' => 'overlay',
            'canvas' => ['width' => $isSheet ? 1200 : 600, 'height' => 1800],
            'slots' => $isSheet ? [$slot, ['x' => 660] + $slot] : [$slot],
            'dates' => [self::DATE],
        ], $changes);
    }

    /**
     * @param array<string, mixed> $data
     */
    private function save(array $data): void
    {
        (new Filesystem())->dumpFile($this->root . '/private/strips/' . $data['id'] . '/strip.json', json_encode($data, JSON_THROW_ON_ERROR));
    }

    /**
     * @param array<string, mixed> $design
     */
    private function draw(array $design, ?ImageFilterEnum $filter = null): \GdImage
    {
        $config = (new Processor())->processConfiguration(new PhotoboothConfiguration(), [[]]);
        // @phpstan-ignore argument.type
        $config['collage'] = StripDesignService::applyTo($config['collage'], $design);
        $photo = imagecreatetruecolor(960, 640);
        imagefill($photo, 0, 0, 0x203060);
        $rendered = Collage::renderCollagePreview($config, array_fill(0, $design['shotCount'], $photo), $filter, CollageConfigFactory::fromConfig($config));
        self::assertNotFalse($rendered);

        return $rendered[0];
    }

    /**
     * Left, top, right, and bottom edge of everything that is different
     *
     * @return array{int, int, int, int}|null
     */
    private static function changedArea(\GdImage $a, \GdImage $b): ?array
    {
        $area = null;
        for ($y = 0; $y < imagesy($a); $y++) {
            for ($x = 0; $x < imagesx($a); $x++) {
                if (imagecolorat($a, $x, $y) !== imagecolorat($b, $x, $y)) {
                    $area = $area === null ? [$x, $y, $x, $y] : [min($area[0], $x), $area[1], max($area[2], $x), $y];
                }
            }
        }

        return $area;
    }

    /** @return array<string, array{array<string, mixed>|null, string, 2?: bool}> Changes of the date or of the design, and the reason */
    public static function brokenDates(): array
    {
        return [
            'half a pixel' => [['x' => 60.5], 'whole pixels'],
            'text as a number' => [['y' => '1700'], 'whole pixels'],
            'too narrow' => [['w' => 99], '100 px wide'],
            'too flat' => [['h' => 23], '24 px high'],
            'too high' => [['h' => 201, 'y' => 1000], '200 px high'],
            'left of the strip' => [['x' => -1], 'inside the canvas'],
            'right of the strip' => [['x' => 121], 'inside the canvas'],
            'below the strip' => [['y' => 1753], 'inside the canvas'],
            'across the cut' => [['x' => 121], 'cross the cut', true],
            'unknown font' => [['font' => 'arial'], 'dates.font'],
            'path as font' => [['font' => '../../x.ttf'], 'dates.font'],
            'font as a list' => [['font' => ['dosis']], 'dates.font'],
            'name of a color' => [['color' => 'red'], 'dates.color'],
            'short color' => [['color' => '#f00'], 'dates.color'],
            'line after the color' => [['color' => "#ff0000\n"], 'dates.color'],
            'no color' => [['color' => null], 'dates.color'],
            'justified' => [['align' => 'justify'], 'dates.align'],
            'format of PHP' => [['format' => 'd.m.Y'], 'dates.format'],
            'typing mistake' => [['colour' => '#ff0000'], 'Unknown field: dates.colour'],
        ];
    }

    /**
     * @param array<string, mixed> $changes
     */
    #[DataProvider('brokenDates')]
    public function testEveryRuleOfTheDate(array $changes, string $reason, bool $isSheet = false): void
    {
        $this->expectException(StripDesignException::class);
        $this->expectExceptionMessage($reason);
        $this->service()->validate(self::data(['dates' => [array_replace(self::DATE, $changes)]], $isSheet), 'a', $this->root);
    }

    public function testTheListOfDates(): void
    {
        $service = $this->service();
        $right = ['x' => 660] + self::DATE;
        self::assertSame([], $service->validate(array_diff_key(self::data(), ['dates' => 0]), 'a', $this->root)['dates']);
        self::assertSame([self::DATE], $service->validate(self::data(), 'a', $this->root)['dates']);
        self::assertSame([$right, self::DATE], $service->validate(self::data(['dates' => [$right, self::DATE]], true), 'a', $this->root)['dates']);
        // The smallest and the largest box
        foreach ([['x' => 500, 'y' => 1776, 'w' => 100, 'h' => 24], ['x' => 0, 'y' => 0, 'w' => 600, 'h' => 200]] as $box) {
            self::assertCount(1, $service->validate(self::data(['dates' => [array_replace(self::DATE, $box, ['color' => '#4B3420'])]]), 'a', $this->root)['dates']);
        }
        foreach ([null, [], 'long', self::DATE, [1], [self::DATE, self::DATE]] as $dates) {
            try {
                $service->validate(self::data(['dates' => $dates]), 'a', $this->root);
                self::fail('Refused: ' . json_encode($dates));
            } catch (StripDesignException $e) {
                self::assertStringContainsStringIgnoringCase('date', $e->getMessage());
            }
        }
        foreach (array_keys(self::DATE) as $field) {
            try {
                $service->validate(self::data(['dates' => [array_diff_key(self::DATE, [$field => 0])]]), 'a', $this->root);
                self::fail($field . ' is needed.');
            } catch (StripDesignException $e) {
                self::assertSame('dates.' . $field . ' is missing.', $e->getMessage());
            }
        }
        $this->expectExceptionMessage('1 or 2 entries');
        $service->validate(self::data(['dates' => [self::DATE, self::DATE, $right]], true), 'a', $this->root);
    }

    public function testTheVersionChangesOnlyWithADate(): void
    {
        $service = $this->service();
        $plain = $service->validate(array_diff_key(self::data(), ['dates' => 0]), 'a', $this->root);
        $dated = $service->validate(self::data(), 'a', $this->root);
        $moved = $service->validate(self::data(['dates' => [['y' => 1600] + self::DATE]]), 'a', $this->root);
        // Known to strips from before the date came
        $slots = array_map(static fn (array $slot): array => array_diff_key($slot, StripDesignService::SLOT_LINKS), $plain['slots']);
        self::assertSame(substr(hash('sha256', (string) json_encode([$slots, null, 1, 'single-strip', 'overlay'])), 0, 16), $plain['version']);
        self::assertCount(3, array_unique([$plain['version'], $dated['version'], $moved['version']]));
        self::assertArrayNotHasKey('dates', StripDesignService::toData($plain, true));
        self::assertArrayNotHasKey('dates', StripDesignService::toLayout($plain));
        self::assertSame([self::DATE], StripDesignService::toData($dated, true)['dates']);
    }

    public function testFormatsAreEnglishOnEveryComputer(): void
    {
        $previous = setlocale(LC_ALL, '0');
        setlocale(LC_ALL, 'de_DE.UTF-8', 'de_DE', 'German');
        $day = new \DateTimeImmutable('2026-12-28');
        try {
            self::assertSame(
                ['December 28, 2026', '12.28.2026', '28 Dec 2026'],
                array_map(static fn (string $format): string => StripDesignService::formatDate($format, $day), ['long', 'short', 'day'])
            );
        } finally {
            setlocale(LC_ALL, (string) $previous);
        }
    }

    public function testTheDayOfTheFirstPhotoStays(): void
    {
        $this->save(self::data());
        $this->now = '2026-12-28 15:59:58';
        $first = $this->service()->forStrip('a.jpg', 'a', true);
        self::assertSame('2026-12-28', $first['day'] ?? null, 'Two seconds before midnight in Manila');
        $picture = $this->draw($first);

        // The second photo, the finished strip, and a filter come after midnight, and the design was changed.
        $this->now = '2026-12-28 16:00:05';
        $this->save(self::data(['dates' => [['format' => 'short'] + self::DATE]]));
        self::assertSame($first, $this->service()->forStrip('a.jpg', 'a'));
        self::assertSame($first, $this->service()->recall('a.jpg'));
        self::assertNull(self::changedArea($picture, $this->draw($this->service()->forStrip('a.jpg', 'a') ?? [])));
        self::assertSame('2026-12-29', $this->service()->forStrip('b.jpg', 'a', true)['day'] ?? null, 'The next strip');
        $this->now = '2027-06-01 00:00';
        self::assertSame($first, $this->service()->forStrip('a.jpg', 'a'), 'Months later');
    }

    public function testTheDayFollowsTheTimeZoneOfTheBooth(): void
    {
        $this->save(self::data());
        $this->now = '2026-12-31 20:00';
        self::assertSame('2027-01-01', $this->service('Asia/Manila')->forStrip('a.jpg', 'a', true)['day'] ?? null);
        self::assertSame('2026-12-31', $this->service('America/New_York')->forStrip('b.jpg', 'a', true)['day'] ?? null);
        self::assertSame('2027-01-01', $this->service('America/New_York')->forStrip('a.jpg', 'a')['day'] ?? null, 'Another time zone later');
    }

    public function testADamagedDateNeverStopsAStrip(): void
    {
        $this->save(self::data());
        $file = $this->root . '/var/strips/' . hash('sha256', 'a.jpg') . '.php';
        $this->service()->forStrip('a.jpg', 'a', true);
        $content = (string) file_get_contents($file);
        foreach (['"day":"2026-12-28"' => '"day":"soon"', '"font":"dosis"' => '"font":"arial"'] as $from => $to) {
            $this->errors = [];
            self::assertStringContainsString($from, $content);
            file_put_contents($file, str_replace($from, $to, $content));
            $design = $this->service()->forStrip('a.jpg', 'a');
            self::assertSame(['a', [], null], [$design['id'] ?? '', $design['dates'] ?? null, $design['day'] ?? null]);
            self::assertSame(['A strip comes without its date.'], $this->errors);
            $this->draw($design ?? []);
        }
    }

    public function testWithoutItsFontTheStripComesWithoutTheDate(): void
    {
        $design = $this->service()->validate(self::data(), 'a', $this->root);
        $plain = $this->draw(array_replace($design, ['dates' => []]));
        $font = $this->root . '/resources/fonts/dosis/Dosis-SemiBold.ttf';
        foreach (['damaged', null] as $content) {
            $content === null ? unlink($font) : file_put_contents($font, $content);
            self::assertNull(self::changedArea($plain, $this->draw($design)));
        }
        $log = (string) file_get_contents($this->root . '/var/log/main.log.php');
        self::assertSame(2, substr_count($log, '[ERROR] A strip comes without its date.'), $log);
    }

    /** @return \Generator<string, array{string, string, positive-int, positive-int}> */
    public static function boxes(): \Generator
    {
        foreach (['dosis', 'script'] as $font) {
            foreach (['long', 'short', 'day'] as $format) {
                foreach ([[100, 24], [480, 48], [600, 200]] as [$width, $height]) {
                    yield "$font, $format, $width x $height" => [$font, $format, $width, $height];
                }
            }
        }
    }

    /**
     * As large as the box allows and never cut off, in every month
     *
     * @param positive-int $width
     * @param positive-int $height
     */
    #[DataProvider('boxes')]
    public function testTheDateFillsItsBoxAndNeverLeavesIt(string $font, string $format, int $width, int $height): void
    {
        $draw = new \ReflectionMethod(Collage::class, 'drawDates');
        $service = $this->service();
        [$highest, $lowest] = [PHP_INT_MAX, 0];
        foreach (range(1, 12) as $month) {
            foreach (['left', 'center', 'right'] as $align) {
                $date = ['x' => 0, 'y' => 100, 'w' => $width, 'h' => $height, 'font' => $font, 'color' => '#ffffff', 'align' => $align, 'format' => $format];
                $design = ['day' => sprintf('2026-%02d-28', $month)] + $service->validate(self::data(['dates' => [$date]]), 'a', $this->root);
                $dates = StripDesignService::toLayout($design)['dates'];
                self::assertIsArray($dates);
                // Space around the box, so a letter outside of it is seen
                $dates[0]['x'] += 50;
                $canvas = imagecreatetruecolor($width + 100, $height + 200);
                $draw->invoke(null, $canvas, $dates);
                $area = self::changedArea(imagecreatetruecolor($width + 100, $height + 200), $canvas);
                self::assertNotNull($area);
                [$left, $top, $right, $bottom] = $area;
                $name = $dates[0]['text'] . ', ' . $align . ': ' . implode(' ', $area);
                self::assertTrue($left >= 50 && $right < 50 + $width && $top >= 100 && $bottom < 100 + $height, 'Outside: ' . $name);
                $space = max(8, $width * 0.03);
                self::assertTrue($align === 'left' ? $left < 50 + $space : ($align === 'right' ? $right >= 50 + $width - $space : abs($left + $right - 99 - $width) <= 2 * $space), 'Alignment: ' . $name);
                [$highest, $lowest] = [min($highest, $top), max($lowest, $bottom)];
                self::assertTrue($right - $left > $width - 2 * $space || $lowest - $highest > $height * 0.45, 'Too small: ' . $name);
            }
        }
    }

    public function testTheDateIsOnTopAndInItsColor(): void
    {
        $template = imagecreatetruecolor(600, 1800);
        imagesavealpha($template, true);
        imagealphablending($template, false);
        imagefill($template, 0, 0, 0x00FFFF);
        imagefilledrectangle($template, 60, 60, 539, 759, 127 << 24);
        imagepng($template, $this->root . '/template.png');
        // Half on the photo and half on the template
        $data = self::data(['templateImage' => 'template.png', 'dates' => [['y' => 700, 'h' => 120, 'x' => 0, 'w' => 600] + self::DATE]]);
        $image = $this->draw($this->service()->validate($data, 'a', $this->root));
        $hasRed = static function (int $from, int $to) use ($image): bool {
            for ($y = $from; $y < $to; $y++) {
                for ($x = 0; $x < 600; $x++) {
                    if (imagecolorat($image, $x, $y) === 0xFF0000) {
                        return true;
                    }
                }
            }

            return false;
        };
        self::assertTrue($hasRed(700, 755), 'Over the photo');
        self::assertTrue($hasRed(765, 820), 'Over the template');
        // A filter for the photos does not change it.
        $gray = $this->draw($this->service()->validate($data, 'a', $this->root), ImageFilterEnum::GRAYSCALE);
        self::assertSame(0xFF0000, imagecolorat($gray, ...self::findRed($image)));
    }

    /** @return array{int, int} */
    private static function findRed(\GdImage $image): array
    {
        for ($y = 0; $y < imagesy($image); $y++) {
            for ($x = 0; $x < imagesx($image); $x++) {
                if (imagecolorat($image, $x, $y) === 0xFF0000) {
                    return [$x, $y];
                }
            }
        }
        self::fail('No date');
    }

    public function testBothStripsOfASheetAreTheSame(): void
    {
        $service = $this->service();
        $sheets = [
            $this->draw($service->validate(self::data(['dates' => [self::DATE, ['x' => 660] + self::DATE]], true), 'a', $this->root)),
            PrintSheetUtility::create($this->draw($service->validate(self::data(), 'a', $this->root))),
        ];
        foreach ($sheets as $sheet) {
            self::assertSame([1200, 1800], [imagesx($sheet), imagesy($sheet)]);
            $halves = array_map(static function (int $x) use ($sheet): \GdImage {
                $half = imagecreatetruecolor(600, 1800);
                imagecopy($half, $sheet, 0, 0, $x, 0, 600, 1800);

                return $half;
            }, [0, 600]);
            self::assertNull(self::changedArea(...$halves));
            self::findRed($halves[1]);
        }
    }

    /**
     * The drawing of a design is never changed by the date of another one, and everything outside of the box stays.
     */
    public function testOnlyTheBoxChanges(): void
    {
        $directory = self::REPOSITORY . '/tests/fixtures/strips/test-3';
        $data = json_decode((string) file_get_contents($directory . '/strip.json'), true, flags: JSON_THROW_ON_ERROR);
        $service = $this->service();
        $before = $this->draw($service->validate($data, 'test-3', $directory));
        $after = $this->draw($service->validate(['dates' => [self::DATE]] + $data, 'test-3', $directory));
        $area = self::changedArea($before, $after);
        self::assertNotNull($area, 'Designs with version 1 can have a date, too');
        self::assertTrue($area[0] >= 60 && $area[1] >= 1700 && $area[2] < 540 && $area[3] < 1748, implode(' ', $area));
        self::assertNull(self::changedArea($before, $this->draw($service->validate($data, 'test-3', $directory))));
    }

    public function testTheEditorKeepsTheDateAndSeasonalDesignsHaveNone(): void
    {
        (new Filesystem())->mirror(self::REPOSITORY . '/resources/strips', $this->root . '/resources/strips');
        $service = $this->service();
        $editor = new StripDesignEditorService($service);
        foreach ($editor->list() as $entry) {
            self::assertArrayNotHasKey('dates', $entry['data'] ?? [], $entry['id']);
        }

        $copy = $editor->duplicate('christmas-a');
        $dates = [self::DATE];
        $saved = $editor->save(['dates' => $dates] + ($copy['data'] ?? []), $copy['token']);
        self::assertSame($dates, $saved['data']['dates'] ?? null);
        $on = $editor->setEnabled($saved['id'], true, $saved['token']);
        self::assertSame($dates, $editor->setSeason($on['id'], null, $on['token'])['data']['dates'] ?? null);
        self::assertSame($dates, $editor->duplicate($saved['id'])['data']['dates'] ?? null);
        $current = $editor->get($saved['id']);
        self::assertArrayNotHasKey('dates', $editor->save(array_diff_key($current['data'] ?? [], ['dates' => 0]), $current['token'])['data'] ?? []);
        self::assertStringNotContainsString('dates', (string) file_get_contents($this->root . '/resources/strips/christmas-a/strip.json'));
    }

    public function testBothFontsComeWithAllLettersAndTheirLicense(): void
    {
        foreach (StripDesignService::DATE_FONTS as $font) {
            $file = $this->root . '/' . $font;
            $picture = static function (string $letter) use ($file): string {
                $image = imagecreatetruecolor(80, 80);
                imagettftext($image, 30, 0, 20, 50, 0xFFFFFF, $file, $letter);
                ob_start();
                imagepng($image);

                return (string) ob_get_clean();
            };
            // Drawn for every letter that a font does not have
            $missing = $picture("\u{4E2D}");
            foreach (array_keys(StripDesignService::DATE_FORMATS) as $format) {
                foreach (mb_str_split(StripDesignService::getDateLetters($format)) as $letter) {
                    $drawn = $picture($letter);
                    self::assertTrue($letter === ' ' || ($drawn !== $missing && $drawn !== $picture(' ')), $font . ': ' . $letter);
                }
            }
        }
        self::assertStringContainsString('The Dosis Project Authors', (string) file_get_contents($this->root . '/resources/fonts/dosis/OFL.txt'));
        self::assertStringContainsString('Great Vibes', (string) file_get_contents($this->root . '/resources/fonts/OFL.txt'));
    }
}
