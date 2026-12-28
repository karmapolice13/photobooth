<?php

declare(strict_types=1);

namespace Photobooth\Tests\Unit\Utility;

use Photobooth\Configuration\PhotoboothConfiguration;
use Photobooth\Utility\AdminSettingsCheck;
use Photobooth\Utility\StartPageUtility;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Config\Definition\Processor;

final class StartPageUtilityTest extends TestCase
{
    private const STAFF = ['staff_panel' => true, 'staff_pin' => '$2y$10$abcdefghijklmnopqrstuuJ1mF0zS0Wq5pQnYlqk1bq0bq0bq0bq0'];

    /**
     * @param array<string, mixed> $settings
     * @return array<string, mixed>
     */
    private function config(array $settings = []): array
    {
        return (new Processor())->processConfiguration(new PhotoboothConfiguration(), [$settings]);
    }

    public function testTheLockIsOnAndTheCameraIsOffByDefault(): void
    {
        self::assertTrue(StartPageUtility::isOn($this->config(), 'lock'));
        self::assertTrue(StartPageUtility::isOn([], 'lock'));
        self::assertFalse(StartPageUtility::isOn($this->config(), 'camera'));
        self::assertTrue(StartPageUtility::canStart($this->config()));
    }

    public function testEverySwitchThatGuestsSeeChangesTheVersion(): void
    {
        $base = ['picture' => ['enabled' => true], 'preview' => ['mode' => 'device_cam']];
        $versions = [StartPageUtility::getVersion($this->config($base))];
        foreach (StartPageUtility::SWITCHES as $switch => [$section, $name]) {
            $isOn = StartPageUtility::isOn($this->config($base), $switch);
            $versions[] = StartPageUtility::getVersion($this->config(array_replace_recursive($base, [$section => [$name => !$isOn]])));
        }
        self::assertCount(6, array_unique($versions), implode(', ', $versions));

        // Without a webcam, guests see no difference.
        $other = ['preview' => ['mode' => 'none']];
        self::assertSame(StartPageUtility::getVersion($this->config($other)), StartPageUtility::getVersion($this->config(array_replace_recursive($other, ['preview' => ['asBackground' => true]]))));
    }

    public function testTheHiddenCornerReplacesTheLock(): void
    {
        $off = ['admin_shortcut' => false, 'admin_shortcut_position' => 'top-left'];
        self::assertNull(StartPageUtility::getHiddenCorner($this->config(['ui' => $off, 'login' => self::STAFF])));
        self::assertSame('top-left', StartPageUtility::getHiddenCorner($this->config(['ui' => $off + ['start_lock' => false], 'login' => self::STAFF])));
        self::assertNull(StartPageUtility::getHiddenCorner($this->config(['ui' => $off + ['start_lock' => false]])));
        self::assertSame('top-left', StartPageUtility::getHiddenCorner($this->config(['ui' => ['admin_shortcut' => true] + $off])));
    }

    public function testTheSettingsFormKeepsOneButtonToStart(): void
    {
        $setup = static fn (bool $strip, bool $photo): array => ['collage' => ['enabled' => $strip], 'picture' => ['enabled' => $photo]];
        self::assertSame(['collage[enabled]', 'settings_check:start'], AdminSettingsCheck::findStartProblem($setup(false, false), $setup(true, false)));
        self::assertSame(['picture[enabled]', 'settings_check:start'], AdminSettingsCheck::findStartProblem($setup(false, false), $setup(false, true)));
        self::assertNull(AdminSettingsCheck::findStartProblem($setup(false, true), $setup(true, false)));
        // A booth that only takes videos can still save other settings.
        self::assertNull(AdminSettingsCheck::findStartProblem($setup(false, false), $setup(false, false)));
    }
}
