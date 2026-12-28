<?php

declare(strict_types=1);

namespace Photobooth\Tests\Unit\Template;

use Photobooth\Service\ApplicationService;
use Photobooth\Service\LanguageService;
use PHPUnit\Framework\TestCase;

final class AdminVersionTest extends TestCase
{
    /** @var array<string, mixed> */
    private array $previous = [];

    protected function setUp(): void
    {
        require_once dirname(__DIR__, 3) . '/admin/helper/brand.php';
        foreach ([LanguageService::class, ApplicationService::class] as $class) {
            $this->previous[$class] = $GLOBALS[$class] ?? null;
        }
        $texts = ['admin_version' => 'Version %s', 'admin_test_build_of' => 'Test build of %s', 'admin_test_build' => 'Test build'];
        $language = $this->createStub(LanguageService::class);
        $language->method('translate')->willReturnCallback(static fn (string $id): string => $texts[$id] ?? $id);
        $GLOBALS[LanguageService::class] = $language;
    }

    protected function tearDown(): void
    {
        foreach ($this->previous as $class => $instance) {
            if ($instance === null) {
                unset($GLOBALS[$class]);
            } else {
                $GLOBALS[$class] = $instance;
            }
        }
    }

    public function testVersionIsShort(): void
    {
        self::assertSame('Version 1.3.0', getVersionLabel('1.3.0'));
        self::assertSame('Test build of 1.1.1', getVersionLabel('1.1.1-HEAD-SNAPSHOT.20261228031839855'));
        self::assertSame('Test build', getVersionLabel('3f2a1bc-dev 2026-12-28'));
        self::assertSame('Test build', getVersionLabel('unknown'));
    }

    public function testFullTextOfATestBuildIsOneTapAway(): void
    {
        $this->useVersion('1.1.1-HEAD-SNAPSHOT.20261228031839855');
        $html = getVersionInfo();
        self::assertSame(1, preg_match('~<button type="button" class="adminVersion" popovertarget="([^"]+)" title="1\.1\.1-HEAD-SNAPSHOT\.20261228031839855">Test build of 1\.1\.1</button>~', $html, $matches), $html);
        self::assertMatchesRegularExpression('~<div id="' . ($matches[1] ?? '') . '" [^>]*popover>.*SNAPSHOT~s', $html);
        self::assertStringNotContainsString('id="' . ($matches[1] ?? '') . '"', getVersionInfo());

        $this->useVersion('1.3.0');
        self::assertSame('<p class="adminVersion">Version 1.3.0</p>', getVersionInfo());
    }

    private function useVersion(string $version): void
    {
        $application = $this->createStub(ApplicationService::class);
        $application->method('getVersion')->willReturn($version);
        $GLOBALS[ApplicationService::class] = $application;
    }
}
