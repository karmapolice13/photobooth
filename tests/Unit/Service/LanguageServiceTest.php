<?php

declare(strict_types=1);

namespace Photobooth\Tests\Unit\Service;

use Photobooth\Service\LanguageService;
use PHPUnit\Framework\TestCase;

final class LanguageServiceTest extends TestCase
{
    public function testWholePrintsAreNotCalledStrips(): void
    {
        $service = new LanguageService();
        $texts = $service->all();
        self::assertSame('Choose your strip', $service->translate('strip_design_title'));

        $service->setForWholePrints(true);
        $changed = $service->all();
        foreach (LanguageService::STRIP_TEXTS as $id) {
            self::assertStringContainsStringIgnoringCase('strip', $texts[$id]);
            self::assertStringNotContainsStringIgnoringCase('strip', $changed[$id]);
            self::assertSame($changed[$id], $service->translate($id));
        }
        self::assertSame($texts, array_replace($changed, array_intersect_key($texts, array_flip(LanguageService::STRIP_TEXTS))), 'Everything else stays');
    }

    /**
     * Finds the names of texts in the scripts of the guests: whole names, also in lists, and the start of names that are put together.
     */
    public function testGuestPagesGetEveryTextOfTheirScripts(): void
    {
        $service = new LanguageService();
        $all = $service->all();
        $sent = $service->forGuests();
        self::assertSame($sent, array_intersect_key($all, $sent), 'The texts are the same');

        $root = dirname(__DIR__, 3);
        $scripts = $this->findGuestScripts($root);
        self::assertContains('core.js', $scripts);
        self::assertContains('staffpanel.js', $scripts);

        $needed = [];
        $starts = [];
        foreach ($scripts as $script) {
            $code = (string) file_get_contents($root . '/assets/js/' . $script);
            preg_match_all('/([\'"`])([\w:-]+)\1/', $code, $names);
            $needed += array_intersect_key($all, array_flip($names[2]));
            // 'camera_error_' + error, or `camera_error_${error}`
            preg_match_all('/[\'"`]([a-z][\w:-]*[_:-]|[a-z][\w-]*:[\w-]+)(?:[\'"`]\s*\+|\$\{)/i', $code, $parts);
            $starts = [...$starts, ...$parts[1]];
        }
        self::assertContains('qr_download:reason_', $starts);
        self::assertContains('camera_error_', $starts);
        foreach (array_unique($starts) as $start) {
            $needed += array_filter($all, static fn (string $id): bool => str_starts_with($id, $start), ARRAY_FILTER_USE_KEY);
        }

        self::assertGreaterThan(150, count($needed));
        self::assertSame([], array_keys(array_diff_key($needed, $sent)), 'A script of a guest page needs these texts, see LanguageService::ADMIN_GROUPS');
    }

    public function testGuestPagesDoNotGetTheTextsOfTheAdminPanel(): void
    {
        $service = new LanguageService();
        $service->setForWholePrints(true);
        $sent = $service->forGuests();

        self::assertSame('Choose your design', $sent['strip_design_title']);
        self::assertArrayNotHasKey('qr_download:title', $sent);
        // A new group for the admin panel belongs into LanguageService::ADMIN_GROUPS.
        self::assertLessThan(60000, strlen((string) json_encode($sent)));
    }

    /**
     * @return list<string> Scripts of all pages with the footer of the guest pages
     */
    private function findGuestScripts(string $root): array
    {
        $pages = array_filter(
            [$root . '/index.php', ...(glob($root . '/*/*.php') ?: [])],
            static fn (string $page): bool => str_contains((string) file_get_contents($page), 'main.footer.php')
        );
        // This part belongs to the test pages of the admin panel.
        $parts = array_diff(glob($root . '/template/components/*.php') ?: [], [$root . '/template/components/test-text-position.php']);
        $scripts = [];
        foreach ([...$pages, ...$parts] as $file) {
            preg_match_all('#resources/js/([\w-]+\.js)#', (string) file_get_contents($file), $matches);
            $scripts = [...$scripts, ...$matches[1]];
        }

        return array_values(array_unique($scripts));
    }
}
