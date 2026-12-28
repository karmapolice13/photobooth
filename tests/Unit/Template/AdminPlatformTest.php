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

    public function testTheSearchKnowsWhatShowsAHiddenSetting(): void
    {
        require_once dirname(__DIR__, 3) . '/admin/helper/hiddenElement.php';
        $hadConfig = array_key_exists('config', $GLOBALS);
        $previous = $GLOBALS['config'] ?? null;
        $basic = ['view' => 'basic'];

        try {
            $GLOBALS['config'] = ['adminpanel' => ['view' => 'basic', 'experimental_settings' => false]];
            self::assertSame('', getMissingView($basic, $basic));
            self::assertSame('advanced', getMissingView($basic, ['view' => 'advanced']));
            self::assertSame('expert', getMissingView($basic, []));
            self::assertSame('expert', getMissingView(['view' => 'expert'], $basic));
            self::assertSame('experimental', getMissingView($basic, ['view' => 'experimental']));
            self::assertSame('advanced experimental', getMissingView(['view' => 'experimental'], ['view' => 'advanced']));
            self::assertSame('', getMissingView($basic, ['view' => 'expert', 'type' => 'hidden']));
            self::assertSame('', getMissingView(['view' => 'expert', 'platform' => 'linux'], $basic, 'windows'));

            $GLOBALS['config'] = ['adminpanel' => ['view' => 'expert', 'experimental_settings' => true]];
            self::assertSame('', getMissingView(['view' => 'experimental'], ['view' => 'expert']));
        } finally {
            if ($hadConfig) {
                $GLOBALS['config'] = $previous;
            } else {
                unset($GLOBALS['config']);
            }
        }
    }

    public function testOtherWordsOfTheSearchLeadToSettingsAndPages(): void
    {
        $root = dirname(__DIR__, 3);
        $script = (string) file_get_contents($root . '/assets/js/admin/search.js');
        $setup = (string) file_get_contents($root . '/lib/configsetup.inc.php');
        self::assertGreaterThan(50, preg_match_all("/'(\w+)([:\/])(\w+)'/", $script, $targets, PREG_SET_ORDER));

        foreach ($targets as [$target, $section, $sign, $name]) {
            if ($sign === '/') {
                self::assertFileExists($root . '/admin/' . $name . '/index.php');
                continue;
            }
            self::assertSame(1, preg_match("/^ {4}'" . $section . "'\s*=> \[\n(.*?)^ {4}\]/ms", $setup, $body), $target);
            self::assertMatchesRegularExpression("/^ {8}'" . $name . "'\s*=> \[/m", $body[1] ?? '', $target);
        }
    }
}
