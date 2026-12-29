<?php

declare(strict_types=1);

namespace Photobooth\Tests\Unit;

use Photobooth\Configuration\PhotoboothConfiguration;
use Photobooth\Service\StripDesignService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Config\Definition\Processor;

/**
 * Compares docs/syscall.md with the code. If a test fails, correct the page or the code.
 */
final class SyscallReferenceTest extends TestCase
{
    private const ROOT = __DIR__ . '/../../';

    private static function page(): string
    {
        return self::read('docs/syscall.md');
    }

    private static function read(string $file): string
    {
        return str_replace("\r\n", "\n", (string) file_get_contents(self::ROOT . $file));
    }

    /**
     * @return list<string> Everything between backticks, without code blocks
     */
    private static function terms(string $text): array
    {
        preg_match_all('/`([^`\n]+)`/', (string) preg_replace('/^```.*?^```$/ms', '', $text), $matches);

        return array_values(array_unique($matches[1]));
    }

    /**
     * The list of endpoints at the end of the page.
     *
     * @return array<string, array{string, string, string, string, string}> File name, and the row
     */
    public static function endpoints(): array
    {
        preg_match_all('/^\| `api\/(\w+\.php)` \| ([^|]+) \| ([^|]+) \| ([^|]+) \| ([^|]*)\| \d \|$/m', self::page(), $rows, PREG_SET_ORDER);
        $endpoints = [];
        foreach ($rows as $row) {
            self::assertArrayNotHasKey($row[1], $endpoints, 'Listed twice');
            $endpoints[$row[1]] = array_slice($row, 1);
        }

        return $endpoints;
    }

    public function testEveryEndpointIsListed(): void
    {
        $files = array_map(basename(...), glob(self::ROOT . 'api/*.php') ?: []);
        $listed = array_keys(self::endpoints());
        sort($files);
        sort($listed);

        self::assertSame($files, $listed);
    }

    #[DataProvider('endpoints')]
    public function testTheRowOfAnEndpointIsTrue(string $file, string $method, string $access, string $token, string $actions): void
    {
        $code = self::read('api/' . $file);

        self::assertSame($token === 'Yes', preg_match('/checkCsrfOrFail\(|hash_equals\(/', $code) === 1, 'Token');
        self::assertContains($method, ['GET', 'POST', 'GET, POST']);
        // The newer endpoints check it, and tell the browser what is allowed.
        if (preg_match("/'Allow: ([A-Z, ]+)'/", $code, $allowed) === 1 && $file !== 'printDB.php') {
            self::assertSame($allowed[1], $method);
        }

        $hasLogin = str_contains($code, 'admin/admin_boot.php\';') || preg_match('/\(\$_SESSION\[\'auth\'\] \?\? false\) !== true/', $code) === 1;
        self::assertSame($hasLogin, str_starts_with($access, 'Admin') && $file !== 'shellCommand.php', 'Login');
        self::assertSame(str_contains($code, "'login_off'"), $access === 'Admin, always', 'Refused without a login');
        self::assertSame(str_contains($code, 'checkBoothAccessOrFail('), $access === 'Booth page', 'As the start page');
        self::assertSame(str_contains($code, 'UnfinishedStripService::isBooth('), $access === 'Booth PC', 'Only on the booth');

        $named = array_filter(self::terms($actions), static fn (string $term): bool => preg_match('/^[\w-]+$/', $term) === 1);
        if ($file !== 'previewCamera.php' && $file !== 'settings.php') {
            foreach ($named as $action) {
                self::assertMatchesRegularExpression("/'(?:[A-Z]+ )?" . preg_quote($action, '/') . "'/", $code, 'Does not exist: ' . $action);
            }
        }
        // Not all ways to write an action, but the usual ones
        preg_match_all('/\bcase \'([\w-]+)\':|\$(?:post)?action (?:===|!==) \'([\w-]+)\'/i', $code, $used, PREG_SET_ORDER);
        foreach ($used as $match) {
            self::assertContains(end($match), $named, 'Not on the page: ' . end($match));
        }
    }

    public function testEveryNamedFileExists(): void
    {
        $count = 0;
        foreach (self::terms(self::page()) as $term) {
            if (preg_match('#^(?:\.claude|admin|api|assets|docs|lib|resources|scripts|src|template|tests)/[\w./-]*$#', $term) === 1) {
                self::assertFileExists(self::ROOT . $term);
                $count++;
            }
        }
        self::assertGreaterThan(50, $count);
    }

    public function testEveryNamedSettingExists(): void
    {
        $config = (new Processor())->processConfiguration(new PhotoboothConfiguration(), []);
        $count = 0;
        foreach (self::terms(self::page()) as $term) {
            if (preg_match('/^([a-z_]+)\.(\w+)$/i', $term, $match) === 1 && isset($config[$match[1]]) && !in_array($match[2], ['js', 'json', 'php'], true)) {
                self::assertArrayHasKey($match[2], $config[$match[1]], $term);
                $count++;
            }
        }
        self::assertGreaterThan(25, $count);
    }

    public function testEveryNamedFunctionExists(): void
    {
        $scripts = [
            'photoboothPreview' => self::read('assets/js/preview.js'),
            'photoBooth' => self::read('assets/js/core.js'),
            'photoboothTools' => self::read('assets/js/tools.js'),
        ];
        $count = 0;
        foreach (self::terms(self::page()) as $term) {
            if (preg_match('/^(\w+)\.(\w+)(?:\(\))?$/', $term, $match) === 1 && isset($scripts[$match[1]])) {
                self::assertStringContainsString('api.' . $match[2] . ' = ', $scripts[$match[1]], $term);
                $count++;
            } elseif (preg_match('/^([A-Z]\w+)::(\w+)(\(\))?$/', $term, $match) === 1) {
                $class = self::findClass($match[1]);
                self::assertTrue(isset($match[3]) ? method_exists($class, $match[2]) : defined($class . '::' . $match[2]), $term);
                $count++;
            } elseif (preg_match('/^[A-Z][a-z]\w+(?:Service|Utility|Exception|Store|File|Lock|Paper)$/', $term) === 1) {
                self::findClass($term);
                $count++;
            }
        }
        self::assertGreaterThan(40, $count);
    }

    /**
     * @return class-string
     */
    private static function findClass(string $name): string
    {
        foreach (['', 'Service\\', 'Utility\\', 'Exception\\'] as $namespace) {
            $class = 'Photobooth\\' . $namespace . $name;
            if (class_exists($class)) {
                return $class;
            }
        }
        self::fail('There is no class ' . $name);
    }

    public function testEveryErrorReasonIsListed(): void
    {
        $terms = self::terms(self::page());
        $files = glob(self::ROOT . 'src/Exception/*.php') ?: [];
        self::assertNotSame([], $files);
        foreach ($files as $file) {
            /** @var class-string $class */
            $class = 'Photobooth\\Exception\\' . basename($file, '.php');
            foreach ((new \ReflectionClass($class))->getReflectionConstants(\ReflectionClassConstant::IS_PUBLIC) as $constant) {
                if ($constant->getDeclaringClass()->getName() === $class) {
                    self::assertContains($constant->getValue(), $terms, $class . '::' . $constant->getName());
                }
            }
        }
    }

    public function testEveryFieldOfAStripDesignIsListed(): void
    {
        $fields = [
            ...array_keys(StripDesignService::SLOT_DEFAULTS + StripDesignService::SLOT_LINKS + StripDesignService::CUT_GUIDE + StripDesignService::PRINT_CALIBRATION),
            StripDesignService::SINGLE_STRIP, StripDesignService::TWO_UP_SHEET, StripDesignService::FULL_SHEET, StripDesignService::OVERLAY, StripDesignService::UNDERLAY,
        ];

        self::assertSame([], array_values(array_diff($fields, self::terms(self::page()))));
    }

    public function testEveryLauncherTaskAndShortcutIsListed(): void
    {
        $page = self::page();
        $terms = self::terms($page);
        foreach ([...(glob(self::ROOT . 'resources/windows/*.cmd') ?: []), ...(glob(self::ROOT . 'resources/windows/*.ps1') ?: [])] as $file) {
            self::assertContains(basename($file), $terms);
        }

        $setup = self::read('resources/windows/setup-sulyaptala.ps1');
        self::assertSame(1, preg_match("/ValidateSet\('([^)]+)'\)/", $setup, $tasks));
        foreach (explode("', '", $tasks[1] ?? '') as $task) {
            self::assertContains($task, $terms);
        }
        self::assertGreaterThan(5, preg_match_all('/\$folder\\\\([\w ]+)\.lnk/', $setup, $shortcuts));
        foreach ($shortcuts[1] as $shortcut) {
            self::assertStringContainsString('**' . $shortcut . '**', $page);
        }
    }

    public function testEveryLinkLeadsToAHeading(): void
    {
        self::assertGreaterThan(15, preg_match_all('/\]\((?!https?:)([^)#]*)(?:#([^)]+))?\)/', self::page(), $links, PREG_SET_ORDER));
        foreach ($links as $link) {
            $file = $link[1] === '' ? 'docs/syscall.md' : 'docs/' . $link[1];
            self::assertFileExists(self::ROOT . $file);
            if (isset($link[2])) {
                preg_match_all('/^#+ (.+)$/m', self::read($file), $headings);
                $anchors = array_map(static fn (string $heading): string => str_replace(' ', '-', (string) preg_replace('/[^\w\s-]/u', '', mb_strtolower($heading))), $headings[1]);
                self::assertContains($link[2], $anchors, $link[0]);
            }
        }
    }
}
