<?php

namespace Photobooth\Tests\Unit\Service;

use Photobooth\Service\ConfigurationService;
use Photobooth\Utility\PathUtility;
use PHPUnit\Framework\TestCase;

final class ConfigurationServiceTest extends TestCase
{
    public function testCustomCssCanBeSavedAndCleared(): void
    {
        $oldRoot = PathUtility::$rootPathCache;
        $root = sys_get_temp_dir() . '/photobooth-config-' . bin2hex(random_bytes(6));
        mkdir($root . '/config', 0700, true);
        $file = $root . '/config/my.config.inc.php';
        PathUtility::$rootPathCache = $root . DIRECTORY_SEPARATOR;

        try {
            file_put_contents($file, "<?php return ['ui' => ['scale' => 125]];");
            $service = new ConfigurationService();
            $config = $service->getProcessedConfiguration();
            self::assertSame('', $config['ui']['custom_css']);

            $css = <<<'CSS'
                body::after {
                    content: 'Grüße \2605 & "</style>"';
                }
                CSS;
            $config['ui']['custom_css'] = str_replace("\n", "\r\n", $css);
            self::assertTrue($service->update($config, $service->getConfigurationRevision()));

            $service = new ConfigurationService();
            $config = $service->getProcessedConfiguration();
            self::assertSame($css, $config['ui']['custom_css']);
            $config['ui']['custom_css'] = '';
            self::assertTrue($service->update($config, $service->getConfigurationRevision()));
            self::assertSame('', (new ConfigurationService())->getConfiguration()['ui']['custom_css']);
        } finally {
            PathUtility::$rootPathCache = $oldRoot;
            unlink($file);
            rmdir($root . '/config');
            rmdir($root);
        }
    }

    public function testBrandDefaultsUseBundledFilesAndKeepSavedValues(): void
    {
        $oldRoot = PathUtility::$rootPathCache;
        $root = sys_get_temp_dir() . '/photobooth-config-' . bin2hex(random_bytes(6));
        mkdir($root . '/config', 0700, true);
        $file = $root . '/config/my.config.inc.php';
        PathUtility::$rootPathCache = $root . DIRECTORY_SEPARATOR;

        try {
            file_put_contents($file, "<?php return ['colors' => ['primary' => '#123456'], 'screensaver' => ['enabled' => false]];");
            $config = (new ConfigurationService())->getConfiguration();

            self::assertSame('#123456', $config['colors']['primary']);
            self::assertFalse($config['screensaver']['enabled']);
            self::assertSame('#3c4c03', $config['colors']['panel']);
            $brandFiles = [
                $config['logo']['path'],
                $config['background']['defaults'],
                $config['screensaver']['image_source'],
            ];
            foreach ($brandFiles as $path) {
                self::assertStringStartsWith('resources/img/brand/', ltrim($path, '/'));
                self::assertFileExists(dirname(__DIR__, 3) . '/' . ltrim($path, '/'));
            }
        } finally {
            PathUtility::$rootPathCache = $oldRoot;
            unlink($file);
            rmdir($root . '/config');
            rmdir($root);
        }
    }

    public function testStaleFormCannotOverwriteAChangeWithTheSameTimestamp(): void
    {
        $oldRoot = PathUtility::$rootPathCache;
        $root = sys_get_temp_dir() . '/photobooth-config-' . bin2hex(random_bytes(6));
        mkdir($root . '/config', 0700, true);
        $file = $root . '/config/my.config.inc.php';
        PathUtility::$rootPathCache = $root . DIRECTORY_SEPARATOR;

        try {
            $timestamp = 1700000000;
            file_put_contents($file, "<?php return ['textonpicture' => ['rotation' => 15]];");
            touch($file, $timestamp);
            $opened = new ConfigurationService();
            $draft = $opened->getProcessedConfiguration();
            $draft['textonpicture']['rotation'] = 30;

            $changed = "<?php return ['textonpicture' => ['rotation' => 45]];";
            file_put_contents($file, $changed);
            touch($file, $timestamp);

            $this->assertFalse($opened->update($draft, $opened->getConfigurationRevision()));
            $this->assertSame($changed, file_get_contents($file));

            $reloaded = new ConfigurationService();
            $revision = $reloaded->updateWithRevision($draft, $reloaded->getConfigurationRevision());
            $saved = new ConfigurationService();
            $this->assertSame($saved->getConfigurationRevision(), $revision);
            $this->assertSame(30, $saved->getConfiguration()['textonpicture']['rotation']);
        } finally {
            PathUtility::$rootPathCache = $oldRoot;
            unlink($file);
            rmdir($root . '/config');
            rmdir($root);
        }
    }

    public function testSettingsOfRemovedFeaturesAreIgnoredButStayInTheFile(): void
    {
        $oldRoot = PathUtility::$rootPathCache;
        $root = sys_get_temp_dir() . '/photobooth-config-' . bin2hex(random_bytes(6));
        mkdir($root . '/config', 0777, true);
        $file = $root . '/config/my.config.inc.php';
        PathUtility::$rootPathCache = $root . DIRECTORY_SEPARATOR;
        $removed = [
            'ai' => ['enabled' => true, 'api_key' => 'key', 'active_themes' => ['comic']],
            'chromaCapture' => ['enabled' => true],
            'keying' => ['enabled' => true, 'variant' => 'marvinj'],
            'mail' => ['enabled' => true, 'secure' => 'ssl', 'host' => 'smtp.example.com'],
            'rembg' => ['enabled' => true],
        ];
        $kept = ['ftp' => ['enabled' => true, 'type' => 'sftp', 'password' => 'secret'], 'print' => ['time' => 7000, 'from_result' => true], 'event' => ['textLeft' => 'Ana']];
        $old = array_replace_recursive($removed, $kept, [
            'print' => ['from_chromakeying' => true],
            'background' => ['chroma' => 'private/images/background/old.jpg'],
            'icons' => ['mail' => 'fa fa-mine'],
            'jpeg_quality' => ['chroma' => 80],
        ]);

        try {
            file_put_contents($file, '<?php return ' . var_export($old, true) . ';');
            $service = new ConfigurationService();
            $config = $service->getConfiguration();
            $this->assertSame([], array_intersect_key($config, $removed));
            $this->assertSame(7000, $config['print']['time']);
            $this->assertArrayNotHasKey('from_chromakeying', $config['print']);

            for ($i = 0; $i < 2; $i++) {
                $draft = $service->getProcessedConfiguration();
                $draft['event']['textRight'] = 'Ben ' . $i;
                $this->assertTrue($service->update($draft, $service->getConfigurationRevision()));
                $saved = require $file;
                $this->assertSame($removed, array_intersect_key($saved, $removed));
                $this->assertSame(['Ana', 'Ben ' . $i], [$saved['event']['textLeft'], $saved['event']['textRight']]);
                $this->assertSame($kept['ftp'], $saved['ftp']);
                $this->assertSame([7000, true], [$saved['print']['time'], $saved['print']['from_result']]);
                $service = new ConfigurationService();
            }
        } finally {
            PathUtility::$rootPathCache = $oldRoot;
            unlink($file);
            rmdir($root . '/config');
            rmdir($root);
        }
    }
}
