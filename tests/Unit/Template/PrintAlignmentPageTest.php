<?php

declare(strict_types=1);

namespace Photobooth\Tests\Unit\Template;

use PHPUnit\Framework\TestCase;

final class PrintAlignmentPageTest extends TestCase
{
    public function testEveryTextOfThePageExistsAndIsUsed(): void
    {
        $texts = json_decode($this->read('resources/lang/en.json'), true, 512, JSON_THROW_ON_ERROR);
        $page = $this->read('admin/print/index.php');
        $script = $this->read('assets/js/admin/printAlignment.js');
        $known = array_filter(array_map(strval(...), array_keys($texts)), static fn (string $key): bool => str_starts_with($key, 'print_alignment:'));
        $known = array_map(static fn (string $key): string => substr($key, strlen('print_alignment:')), $known);

        preg_match_all('/\\$t\\(\'(\\w+[a-z0-9])\'\\)/', $page, $inPage);
        preg_match_all('/\\btext\\(\\s*\'(\\w+[a-z])\'[,)]/', $script, $inScript);
        self::assertSame([], array_values(array_diff([...$inPage[1], ...$inScript[1]], $known)));

        // The parts of the names that are put together in the script
        $built = ['edge_left', 'edge_right', 'edge_top', 'edge_bottom', 'moved_left', 'moved_right', 'moved_up', 'moved_down', 'open'];
        foreach ($known as $key) {
            $word = str_starts_with($key, 'error_') ? substr($key, 6) : $key;
            self::assertTrue(
                in_array($key, $built, true) || preg_match('/[\':](?:error_)?' . $word . '\'/', $page . $script) === 1 || str_contains($script, $word . ':'),
                $key . ' is not used.'
            );
        }
    }

    public function testThePageIsInTheMenuAndNextToTheSettings(): void
    {
        self::assertStringContainsString("'print_alignment:title' => 'print'", $this->read('admin/components/sidebar.php'));
        self::assertStringContainsString("'alignment' => ['print_alignment', 'print_offset_x'", $this->read('lib/settingsgroups.inc.php'));
        self::assertStringContainsString("window.open('../admin/print')", $this->read('assets/js/admin/buttons.js'));
        self::assertStringContainsString("'page/print'", $this->read('assets/js/admin/search.js'));
    }

    private function read(string $path): string
    {
        return (string) file_get_contents(dirname(__DIR__, 3) . '/' . $path);
    }
}
