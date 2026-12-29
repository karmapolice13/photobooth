<?php

namespace Photobooth\Tests\Unit\Configuration;

use Photobooth\Configuration\FrontendConfiguration;
use Photobooth\Service\ConfigurationService;
use PHPUnit\Framework\TestCase;

final class FrontendConfigurationTest extends TestCase
{
    public function testPrivateSettingsNeverReachTheBrowser(): void
    {
        $config = (new ConfigurationService())->getDefaultConfiguration();
        $secret = 'private-value';
        $config['login'] = ['username' => $secret, 'password' => $secret, 'pin' => $secret, 'rental_pin' => $secret, 'staff_panel' => true, 'staff_pin' => $secret];
        $config['ftp'] = array_merge($config['ftp'], ['baseURL' => $secret, 'username' => $secret, 'password' => $secret]);
        // Sections that only older versions used
        foreach (['mail', 'ai'] as $section) {
            $config[$section] = ['enabled' => true, 'password' => $secret];
        }
        $config['commands'] = ['take_picture' => $secret, 'preview' => $secret, 'post_photo' => ''];
        $config['protect'] = ['ip_whitelist' => [$secret]];
        $config['database'] = ['file' => $secret];
        $config['synctodrive'] = ['target' => $secret];
        $config['webserver']['wifi_password'] = $secret;
        $config['setting_added_later'] = ['token' => $secret];

        $public = FrontendConfiguration::create($config);

        self::assertStringNotContainsString($secret, (string)json_encode($public));
        self::assertTrue($public['print']['unlock_requires_pin']);
        self::assertTrue(FrontendConfiguration::create(array_replace_recursive($config, ['login' => ['rental_pin' => '']]))['print']['unlock_requires_pin'], 'Staff PIN');
        self::assertFalse(FrontendConfiguration::create(array_replace_recursive($config, ['login' => ['rental_pin' => '', 'staff_pin' => '']]))['print']['unlock_requires_pin']);
        self::assertTrue($public['staff_panel']);
        self::assertTrue($public['commands']['preview']);
        self::assertFalse($public['commands']['post_photo']);
        self::assertFalse($public['commands']['preview_kill']);
        self::assertSame([], array_intersect(['ftp', 'mail', 'ai'], array_keys($public)));
        self::assertSame($config['picture'], $public['picture']);
    }

    public function testOnlyTheDeviceCamTakesPhotosInTheBrowser(): void
    {
        $config = (new ConfigurationService())->getDefaultConfiguration();
        $config['preview']['camTakesPic'] = true;
        foreach (['none' => false, 'url' => false, 'device_cam' => true] as $mode => $expected) {
            $config['preview']['mode'] = $mode;
            self::assertSame($expected, FrontendConfiguration::create($config)['preview']['camTakesPic'], $mode);
        }
    }

    /**
     * Browser scripts fail on missing sections, so every setting they read has to be sent.
     */
    public function testSettingsReadByBrowserScriptsAreSent(): void
    {
        $config = (new ConfigurationService())->getDefaultConfiguration();
        $public = FrontendConfiguration::create($config);
        $root = dirname(__DIR__, 3);
        $serverScripts = ['remotebuzzer-server.js', 'sync-to-drive.js'];
        $checked = 0;

        foreach (array_merge(glob($root . '/assets/js/*.js') ?: [], glob($root . '/assets/js/admin/*.js') ?: []) as $file) {
            if (in_array(basename($file), $serverScripts, true)) {
                continue;
            }
            preg_match_all('/(?<![\w.$])config\??\.(\w+)\??\.(\w+)/', (string)file_get_contents($file), $matches, PREG_SET_ORDER);
            foreach ($matches as [, $section, $setting]) {
                if (isset($config[$section]) && array_key_exists($setting, $config[$section])) {
                    self::assertArrayHasKey($setting, $public[$section] ?? [], basename($file) . " reads $section.$setting");
                    $checked++;
                }
            }
        }
        self::assertGreaterThan(100, $checked);
    }
}
