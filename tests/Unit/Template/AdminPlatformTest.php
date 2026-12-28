<?php

declare(strict_types=1);

namespace Photobooth\Tests\Unit\Template;

use Photobooth\Service\ConfigurationService;
use PHPUnit\Framework\TestCase;

final class AdminPlatformTest extends TestCase
{
    public function testSettingsForLinuxAreHiddenOnWindows(): void
    {
        $root = dirname(__DIR__, 3);
        require_once $root . '/admin/helper/hiddenElement.php';
        $hadConfig = array_key_exists('config', $GLOBALS);
        $previous = $GLOBALS['config'] ?? null;
        $GLOBALS['config'] = (new ConfigurationService())->getDefaultConfiguration();
        $GLOBALS['config']['adminpanel'] = ['view' => 'expert', 'experimental_settings' => true] + $GLOBALS['config']['adminpanel'];

        try {
            $sections = [
                'general' => ['view' => 'basic'],
                'power' => ['view' => 'basic', 'platform' => 'linux'],
                'everywhere' => ['view' => 'basic', 'platform' => 'all'],
            ];
            $hidden = static fn (string $system): array => array_keys(array_filter(
                $sections,
                static fn (array $section): bool => isElementHidden('', $section, $system) === 'hidden'
            ));
            self::assertSame(['power'], $hidden('windows'));
            self::assertSame([], $hidden('linux'));
        } finally {
            if ($hadConfig) {
                $GLOBALS['config'] = $previous;
            } else {
                unset($GLOBALS['config']);
            }
        }

        $setup = (string) file_get_contents($root . '/lib/configsetup.inc.php');
        foreach (['remotebuzzer', 'synctodrive', 'power', 'nodebin_cmd', 'reboot_cmd', 'shutdown_cmd', 'preview_bsm', 'preview_simpleExec'] as $key) {
            self::assertMatchesRegularExpression('/\'' . $key . '\' => \[\n(?:\s+\'view\' => \'\w+\',\n)?\s+\'platform\' => \'linux\'/', $setup, $key);
        }
    }
}
