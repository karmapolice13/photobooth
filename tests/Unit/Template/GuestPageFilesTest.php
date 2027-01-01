<?php

declare(strict_types=1);

namespace Photobooth\Tests\Unit\Template;

use Photobooth\Configuration\PhotoboothConfiguration;
use Photobooth\Service\AssetService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Config\Definition\Processor;

/**
 * Which files the pages of the guests load.
 */
final class GuestPageFilesTest extends TestCase
{
    protected function setUp(): void
    {
        $assets = $this->createStub(AssetService::class);
        $assets->method('getUrl')->willReturnCallback(static fn (string $path): string => '/' . $path . '?v=1');
        $GLOBALS[AssetService::class] = $assets;
    }

    protected function tearDown(): void
    {
        unset($GLOBALS[AssetService::class]);
    }

    /**
     * @param array<string,mixed> $settings
     */
    #[DataProvider('provideIconSettings')]
    public function testMaterialIconsLoadOnlyWhereTheyAreUsed(array $settings, bool $isLoaded): void
    {
        $html = $this->render('main.head.php', $settings);

        self::assertStringContainsString('/fontawesome-free/css/all.min.css', $html);
        self::assertSame($isLoaded ? 2 : 0, substr_count($html, 'node_modules/material-icons/'));
    }

    /**
     * @return iterable<string,array{array<string,mixed>,bool}>
     */
    public static function provideIconSettings(): iterable
    {
        yield 'defaults' => [[], false];
        yield 'other words' => [['start_screen' => ['title' => 'Mi casa, semi-final']], false];
        yield 'icon' => [['icons' => ['take_custom' => 'material-icons-outlined']], true];
        yield 'icon with a short name' => [['icons' => ['take_custom' => 'mi mi-face']], true];
        yield 'text with HTML' => [['start_screen' => ['title' => '<i class="material-icons">face</i>']], true];
        yield 'own CSS' => [['ui' => ['custom_css' => '.a::before { font-family: "Material Icons"; }']], true];
    }

    public function testSocketIoLoadsOnlyWithRemoteButtons(): void
    {
        $html = $this->render('main.footer.php', []);
        self::assertStringContainsString('tools.js?v=1" data-texts="guests"></script>', $html);
        self::assertStringContainsString('remotebuzzer-client.js', $html);
        self::assertStringNotContainsString('socket.io', $html);

        foreach (['usebuttons', 'userotary'] as $setting) {
            self::assertStringContainsString('socket.io.min.js', $this->render('main.footer.php', ['remotebuzzer' => [$setting => true]]));
        }
    }

    public function testGalleryFilesLoadOnlyWithTheGallery(): void
    {
        foreach (['main.head.php', 'main.footer.php'] as $template) {
            self::assertStringNotContainsString('photoswipe', $this->render($template, []));
            self::assertStringContainsString('photoswipe', $this->render($template, [], true));
        }
        $page = (string) file_get_contents(dirname(__DIR__, 3) . '/index.php');
        self::assertStringContainsString("\$photoswipe = (bool) \$config['gallery']['enabled'];", $page);
    }

    public function testLogoOfTheBoothHasAVersionInItsAddress(): void
    {
        $logo = static fn (string $path): array => ['logo' => ['enabled' => true, 'path' => $path]];

        self::assertStringContainsString('src="/resources/img/brand/logo.png?v=1"', $this->render('start.logo.php', $logo('resources/img/brand/logo.png')));
        self::assertStringContainsString('src="/private/logo.png?v=1"', $this->render('start.logo.php', $logo('/private/logo.png')));
        self::assertStringContainsString('src="/private/logo.png?v=1"', $this->render('start.logo.php', $logo(dirname(__DIR__, 3) . '/private/logo.png')));
        self::assertStringContainsString('src="https://example.com/logo.png"', $this->render('start.logo.php', $logo('https://example.com/logo.png')));
        self::assertSame('', $this->render('start.logo.php', ['logo' => ['enabled' => false]]));
    }

    /**
     * @param array<string,mixed> $settings
     */
    private function render(string $template, array $settings, bool $photoswipe = false): string
    {
        $config = (new Processor())->processConfiguration(new PhotoboothConfiguration(), [$settings]);
        $pageTitle = 'Booth';
        $remoteBuzzer = true;
        ob_start();
        try {
            include dirname(__DIR__, 3) . '/template/components/' . $template;

            return (string) ob_get_contents();
        } finally {
            ob_end_clean();
        }
    }
}
