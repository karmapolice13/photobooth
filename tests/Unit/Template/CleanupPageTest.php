<?php

declare(strict_types=1);

namespace Photobooth\Tests\Unit\Template;

use PHPUnit\Framework\TestCase;

final class CleanupPageTest extends TestCase
{
    public function testEveryTextOfThePageExistsAndIsUsed(): void
    {
        $root = dirname(__DIR__, 3);
        $texts = json_decode((string) file_get_contents($root . '/resources/lang/en.json'), true, 512, JSON_THROW_ON_ERROR);
        $page = (string) file_get_contents($root . '/admin/cleanup/index.php');
        $script = (string) file_get_contents($root . '/assets/js/admin/cleanup.js');
        preg_match_all('/\\$t\\(\'(\\w+)\'\\)/', $page, $inPage);
        preg_match_all('/\'((?:goes|stays)_\\w+)\'/', $page, $inLists);
        preg_match_all('/\\btext\\(\\s*\'(\\w+[a-z])\'[,)]/', $script, $inScript);
        preg_match_all('/\\bamount\\(\'(\\w+)\',/', $script, $amounts);
        $keys = [
            ...$inPage[1], ...$inLists[1], ...$inScript[1], 'title', 'back_to_settings', 'on', 'off', 'state_on', 'state_off', 'state_asks',
            'state_off_text', 'state_asks_text', 'error_offline', 'error_server', 'error_changed', 'problem_file', 'problem_link', 'problem_gallery',
        ];
        foreach ($amounts[1] as $key) {
            array_push($keys, $key . '_one', $key . '_some');
        }
        $keys = array_unique(array_map(static fn (string $key): string => 'cleanup:' . $key, $keys));
        $known = array_filter(array_map(strval(...), array_keys($texts)), static fn (string $key): bool => str_starts_with($key, 'cleanup:'));

        self::assertGreaterThan(70, count($keys));
        self::assertEqualsCanonicalizing($known, $keys);
    }
}
