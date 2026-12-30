<?php

declare(strict_types=1);

namespace Photobooth\Tests\Unit\Service;

use Photobooth\Exception\StripDesignException;
use Photobooth\Service\EventService;
use Photobooth\Service\StripDesignEditorService;
use Photobooth\Service\StripDesignService;
use Photobooth\Service\StripFolderService;
use Photobooth\Utility\PathUtility;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Psr\Log\NullLogger;
use Symfony\Component\Filesystem\Filesystem;

/**
 * The folders in which guests find the strip designs.
 */
final class StripFolderServiceTest extends TestCase
{
    private const REPOSITORY = __DIR__ . '/../../..';

    private ?string $previousRoot;
    private mixed $previousDocumentRoot;
    /** @var array<string, mixed> */
    private array $previousServices = [];
    private string $root;
    private string $now = '2026-12-24 12:00';
    /** @var list<string> */
    private array $errors = [];

    protected function setUp(): void
    {
        $this->previousRoot = PathUtility::$rootPathCache;
        $this->previousDocumentRoot = $_SERVER['DOCUMENT_ROOT'] ?? null;
        $temp = sys_get_temp_dir();
        $this->root = (realpath($temp) ?: $temp) . DIRECTORY_SEPARATOR . 'photobooth-folders-' . bin2hex(random_bytes(6));
        mkdir($this->root . '/private/strips', 0700, true);
        PathUtility::$rootPathCache = $this->root . DIRECTORY_SEPARATOR;
        $_SERVER['DOCUMENT_ROOT'] = $this->root;
        foreach ([StripFolderService::class, EventService::class] as $service) {
            $this->previousServices[$service] = $GLOBALS[$service] ?? null;
            unset($GLOBALS[$service]);
        }
        $GLOBALS[StripFolderService::class] = $this->folders();
    }

    protected function tearDown(): void
    {
        PathUtility::$rootPathCache = $this->previousRoot;
        $_SERVER['DOCUMENT_ROOT'] = $this->previousDocumentRoot;
        foreach ($this->previousServices as $name => $service) {
            if ($service === null) {
                unset($GLOBALS[$name]);
            } else {
                $GLOBALS[$name] = $service;
            }
        }
        (new Filesystem())->remove($this->root);
    }

    private function folders(): StripFolderService
    {
        return new StripFolderService(new class ($this->errors) extends AbstractLogger {
            /** @param list<string> $errors */
            public function __construct(private array &$errors)
            {
            }

            public function log($level, string|\Stringable $message, array $context = []): void
            {
                $this->errors[] = (string) $message;
            }
        });
    }

    private function designs(): StripDesignService
    {
        return new StripDesignService(new NullLogger(), fn (): \DateTimeImmutable => new \DateTimeImmutable($this->now));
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
        unset($data['group']);
        file_put_contents($directory . '/strip.json', json_encode(array_replace($data, ['id' => $id], $changes), JSON_THROW_ON_ERROR));
    }

    private function ship(string $id): void
    {
        (new Filesystem())->mirror(self::REPOSITORY . '/resources/strips/' . $id, $this->root . '/resources/strips/' . $id);
    }

    /**
     * @param list<array<string, mixed>> $folders
     * @return array<string, string> IDs by name
     */
    private function save(array $folders): array
    {
        return array_column($this->folders()->save($folders, $this->folders()->list()['foldersToken'])['folders'], 'id', 'name');
    }

    private function getFile(): string
    {
        return $this->root . '/private/strips/folders.json';
    }

    private function assertRefused(string $reason, mixed $folders, ?string $token = null): void
    {
        try {
            $this->folders()->save($folders, $token ?? $this->folders()->list()['foldersToken']);
        } catch (StripDesignException $e) {
            self::assertSame($reason, $e->reason, $e->getMessage());

            return;
        }
        self::fail('Not refused: ' . json_encode($folders));
    }

    public function testWithoutFoldersNothingChanges(): void
    {
        $this->addOwn('plain');
        $menu = $this->designs()->getMenu();
        self::assertSame([null], array_column($menu, 'folder'));
        self::assertCount(1, $menu);
        self::assertArrayHasKey('folder', $menu[0]);
        self::assertSame([], $this->folders()->getMenuFolders($menu));
        self::assertSame([], $this->folders()->list()['folders']);
        self::assertSame([], $this->errors);
        self::assertFileDoesNotExist($this->getFile());
    }

    public function testFoldersAreSavedSortedAndRenamed(): void
    {
        $this->addOwn('plain');
        // PHP makes an integer of this ID when it is a key.
        $this->addOwn('2026');
        $this->ship('christmas-a');
        $ids = $this->save([
            ['name' => ' Año & Fiesta ', 'designs' => ['2026']],
            ['name' => 'Christmas', 'designs' => ['christmas-a']],
        ]);
        self::assertSame(['Año & Fiesta', 'Christmas'], array_keys($ids));
        self::assertMatchesRegularExpression('/^[0-9a-f]{8}$/D', $ids['Christmas']);
        self::assertSame(['2026' => $ids['Año & Fiesta'], 'plain' => null], array_column($this->designs()->getMenu(), 'folder', 'id'));

        $saved = $this->save([
            ['id' => $ids['Christmas'], 'name' => 'Pasko', 'designs' => ['christmas-a', 'plain']],
            ['id' => $ids['Año & Fiesta'], 'name' => 'New Year', 'designs' => ['2026']],
        ]);
        self::assertSame(['Pasko' => $ids['Christmas'], 'New Year' => $ids['Año & Fiesta']], $saved);
        self::assertSame(
            [['id' => $ids['Christmas'], 'name' => 'Pasko'], ['id' => $ids['Año & Fiesta'], 'name' => 'New Year']],
            $this->folders()->getMenuFolders($this->designs()->getMenu()),
            'In the order of the owner, not of the designs'
        );
        self::assertSame(['folders'], array_keys(json_decode((string) file_get_contents($this->getFile()), true)));
        self::assertSame([], glob($this->root . '/private/strips/*.tmp'));
    }

    /** @return array<string, array{mixed}> */
    public static function wrongFolders(): array
    {
        $folder = ['name' => 'A', 'designs' => []];

        return [
            'no list' => ['x'],
            'an object' => [['a' => $folder]],
            'no folder' => [['x']],
            'too many' => [array_fill(0, 21, $folder)],
            'no name' => [[['designs' => []]]],
            'only spaces' => [[['name' => " \u{00A0} "] + $folder]],
            'too long' => [[['name' => str_repeat('ñ', 41)] + $folder]],
            'two lines' => [[['name' => "A\nB"] + $folder]],
            'name is a list' => [[['name' => ['A']] + $folder]],
            'no designs' => [[['name' => 'A']]],
            'designs are no list' => [[['designs' => ['a' => 'plain']] + $folder]],
            'a path' => [[['designs' => ['../plain']] + $folder]],
            'a number' => [[['designs' => [1]] + $folder]],
            'twice in a folder' => [[['designs' => ['plain', 'plain']] + $folder]],
            'in two folders' => [[['designs' => ['plain']] + $folder, ['designs' => ['plain']] + $folder]],
            'own ID' => [[['id' => '0a1b2c3d'] + $folder]],
            'wrong ID' => [[['id' => ['x']] + $folder]],
        ];
    }

    #[DataProvider('wrongFolders')]
    public function testWrongFoldersChangeNothing(mixed $folders): void
    {
        $this->addOwn('plain');
        $this->save([['name' => 'Old', 'designs' => ['plain']]]);
        $before = file_get_contents($this->getFile());
        $this->assertRefused(StripDesignException::INVALID, $folders);
        self::assertStringEqualsFile($this->getFile(), (string) $before);
    }

    public function testTheLimitsThemselvesAreAllowedAndAnIdIsUsedOnce(): void
    {
        $name = str_repeat('ñ', 40);
        $folders = array_map(static fn (int $i): array => ['name' => $i === 0 ? $name : 'Folder ' . $i, 'designs' => []], range(0, 19));
        $ids = $this->save($folders);
        self::assertCount(20, array_unique($ids));
        self::assertArrayHasKey($name, $ids);
        $same = ['id' => $ids[$name], 'name' => 'A', 'designs' => []];
        $this->assertRefused(StripDesignException::INVALID, [$same, $same]);
        self::assertSame([], $this->save([]));
    }

    public function testAnOldPageDoesNotOverwriteNewerFolders(): void
    {
        $token = $this->folders()->list()['foldersToken'];
        $this->save([['name' => 'New', 'designs' => []]]);
        $this->assertRefused(StripDesignException::STALE, [], $token);
        $this->assertRefused(StripDesignException::STALE, [], '');
        self::assertSame(['New'], array_column($this->folders()->list()['folders'], 'name'));
    }

    /** @return array<string, array{string}> */
    public static function brokenFiles(): array
    {
        return [
            'empty after a power cut' => [''],
            'cut off' => ['{"folders": [{"id": "0a1b2c3d", "na'],
            'no folders' => ['[]'],
            'wrong ID' => ['{"folders": [{"id": "x", "name": "A", "designs": []}]}'],
            'design twice' => ['{"folders": [{"id": "0a1b2c3d", "name": "A", "designs": ["plain"]}, {"id": "0a1b2c3e", "name": "B", "designs": ["plain"]}]}'],
            'too large' => ['{"folders": []' . str_repeat(' ', StripDesignService::MAX_JSON_BYTES) . '}'],
        ];
    }

    #[DataProvider('brokenFiles')]
    public function testABrokenFileMeansNoFoldersAndCanBeReplaced(string $content): void
    {
        $this->addOwn('plain');
        file_put_contents($this->getFile(), $content);
        self::assertSame(['plain' => null], array_column($this->designs()->getMenu(), 'folder', 'id'));
        self::assertStringContainsString('folders.json', $this->errors[0] ?? '');
        self::assertSame([], $this->folders()->list()['folders']);
        $this->save([['name' => 'A', 'designs' => ['plain']]]);
        self::assertNotNull($this->designs()->getMenu()[0]['folder']);
    }

    public function testFoldersFollowTheDatesOfTheDesigns(): void
    {
        $this->addOwn('plain');
        $this->addOwn('beach', ['season' => ['from' => '03-01', 'to' => '05-31']]);
        $this->addOwn('off', ['enabled' => false]);
        $this->save([
            ['name' => 'Summer', 'designs' => ['beach']],
            ['name' => 'Plain', 'designs' => ['plain']],
            ['name' => 'Later', 'designs' => ['off']],
            ['name' => 'Empty', 'designs' => []],
        ]);
        $names = fn (): array => array_column($this->folders()->getMenuFolders($this->designs()->getMenu()), 'name');
        self::assertSame(['Plain'], $names());
        $this->now = '2027-03-01 00:00';
        self::assertSame(['Summer', 'Plain'], $names());
    }

    public function testADeletedDesignLeavesItsFolderAndANewOneStartsWithout(): void
    {
        $this->addOwn('plain', ['name' => 'Plain']);
        $this->addOwn('other');
        $id = $this->save([['name' => 'A', 'designs' => ['plain', 'other']]])['A'];
        $editor = new StripDesignEditorService($this->designs());
        $editor->delete('plain', $editor->get('plain')['token']);
        self::assertSame(['other'], $this->folders()->list()['folders'][0]['designs']);

        // The new design gets the old ID, because its name is the same.
        self::assertSame('plain', $editor->duplicate('other', 'Plain')['id']);
        self::assertSame([['id' => $id, 'name' => 'A', 'designs' => ['other']]], $this->folders()->list()['folders']);

        // Changing a design keeps its folder.
        $editor->setEnabled('other', false, $editor->get('other')['token']);
        self::assertSame(['other'], $this->folders()->list()['folders'][0]['designs']);
    }

    public function testDesignsThatAreGoneAreDroppedWhenSaving(): void
    {
        $this->addOwn('plain');
        $this->save([['name' => 'A', 'designs' => ['gone', 'plain']]]);
        self::assertStringNotContainsString('gone', (string) file_get_contents($this->getFile()));
        self::assertStringContainsString('plain', (string) file_get_contents($this->getFile()));
    }
}
