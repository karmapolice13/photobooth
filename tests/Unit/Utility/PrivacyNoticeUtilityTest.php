<?php

declare(strict_types=1);

namespace Photobooth\Tests\Unit\Utility;

use Photobooth\Configuration\PhotoboothConfiguration;
use Photobooth\Service\ConfigurationService;
use Photobooth\Service\DatabaseManagerService;
use Photobooth\Service\DownloadService;
use Photobooth\Service\DownloadSettingsService;
use Photobooth\Service\EventService;
use Photobooth\Service\LoggerService;
use Photobooth\Service\OutboxService;
use Photobooth\Service\PhotoCleanupService;
use Photobooth\Service\RemoteStorageService;
use Photobooth\Utility\PathUtility;
use Photobooth\Utility\PrivacyNoticeUtility;
use Photobooth\Utility\StartPageUtility;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Config\Definition\Processor;
use Symfony\Component\Filesystem\Filesystem;

/**
 * The notice may only say what the booth really does with the photos.
 *
 * @phpstan-import-type Facts from PrivacyNoticeUtility
 */
final class PrivacyNoticeUtilityTest extends TestCase
{
    private const FACTS = ['prints' => true, 'days' => null, 'backup' => false, 'onlineDays' => null, 'ftp' => false, 'hosts' => ''];
    private const SERVICES = [
        ConfigurationService::class, DatabaseManagerService::class, DownloadService::class, DownloadSettingsService::class,
        EventService::class, LoggerService::class, OutboxService::class, RemoteStorageService::class,
    ];

    private ?string $root = null;
    private ?string $previousRoot = null;
    /** @var array<string, mixed> */
    private array $previousGlobals = [];

    protected function tearDown(): void
    {
        if ($this->root === null) {
            return;
        }
        foreach ($this->previousGlobals as $class => $instance) {
            unset($GLOBALS[$class]);
            if ($instance !== null) {
                $GLOBALS[$class] = $instance;
            }
        }
        PathUtility::$rootPathCache = $this->previousRoot;
        (new Filesystem())->remove($this->root);
    }

    /** A booth of its own, because the facts come from its services */
    private function createBooth(): void
    {
        $this->previousRoot = PathUtility::$rootPathCache;
        $this->root = sys_get_temp_dir() . '/pb privacy ' . bin2hex(random_bytes(6));
        foreach (['config', 'data/images', 'var/run'] as $folder) {
            mkdir($this->root . '/' . $folder, 0700, true);
        }
        PathUtility::$rootPathCache = $this->root . DIRECTORY_SEPARATOR;
        foreach (self::SERVICES as $class) {
            $this->previousGlobals[$class] = $GLOBALS[$class] ?? null;
        }
        $this->restart();
    }

    private function restart(): void
    {
        foreach (self::SERVICES as $class) {
            unset($GLOBALS[$class]);
        }
    }

    /**
     * @param array<string, mixed> $settings
     * @return array<string, mixed>
     */
    private function config(array $settings = []): array
    {
        return (new Processor())->processConfiguration(new PhotoboothConfiguration(), [array_replace_recursive(['ui' => ['privacy_notice' => true]], $settings)]);
    }

    public function testItIsOffUntilTheOwnerTurnsItOn(): void
    {
        $config = (new Processor())->processConfiguration(new PhotoboothConfiguration(), [[]]);
        self::assertFalse(PrivacyNoticeUtility::isOn($config));
        self::assertSame('', PrivacyNoticeUtility::getVersion($config));
        self::assertStringNotContainsString('privacy', StartPageUtility::getVersion($config));

        self::assertTrue(PrivacyNoticeUtility::isOn($this->config()));
        self::assertFalse(PrivacyNoticeUtility::isOn($this->config(['ui' => ['selfie_mode' => true]])));
    }

    /**
     * @param array<string, mixed> $facts
     * @param list<string> $expected
     */
    #[DataProvider('provideFacts')]
    public function testSaysWhatTheBoothDoes(array $facts, array $expected): void
    {
        /** @var Facts $all */
        $all = array_replace(self::FACTS, $facts);

        self::assertSame($expected, PrivacyNoticeUtility::getTexts($this->config(), $all)['facts']);
    }

    /**
     * @return array<string, array{array<string, mixed>, list<string>}>
     */
    public static function provideFacts(): array
    {
        $use = 'We take your photos to make and print your pictures.';
        $staff = 'They stay on this booth until our staff delete them.';

        return [
            'nothing else is on' => [[], [$use, $staff]],
            'no printing' => [['prints' => false], ['We take your photos to make your pictures.', $staff]],
            'cleanup' => [['days' => 30], [$use, 'They stay on this booth for about 30 days. Then the booth deletes them by itself.']],
            'cleanup after a day' => [['days' => 1], [$use, 'They stay on this booth for about one day. Then the booth deletes them by itself.']],
            'QR download' => [['onlineDays' => 3], [$use, $staff, 'A copy of your finished pictures goes online for your QR code. Its link is random and private, and it works for 3 days.']],
            'backup' => [['backup' => true], [$use, $staff, 'A copy also goes to the backup drive of this booth. After your photos are deleted here, they are gone from it some days later.']],
            'FTP' => [['ftp' => true], [$use, $staff, 'A copy of your pictures also goes to our own web server.']],
            'event' => [['hosts' => 'The hosts receive a copy of all photos'], [$use, $staff, 'The hosts receive a copy of all photos']],
        ];
    }

    public function testOwnTextsArePlainAndNotTooLong(): void
    {
        $config = $this->config(['ui' => ['privacy_text' => " One\r\nTwo ", 'privacy_contact' => " privacy@example.com\n"]]);
        $texts = PrivacyNoticeUtility::getTexts($config, self::FACTS);
        self::assertSame(["One\nTwo", 'privacy@example.com'], [$texts['text'], $texts['contact']]);

        $long = $this->config(['ui' => ['privacy_text' => str_repeat('ä', 400), 'privacy_contact' => str_repeat('ä', 100)]])['ui'];
        self::assertSame([300, 80], [mb_strlen($long['privacy_text']), mb_strlen($long['privacy_contact'])]);
    }

    public function testTheFactsComeFromTheBooth(): void
    {
        $this->createBooth();
        $config = $this->config(['print' => ['from_result' => true]]);
        self::assertSame(self::FACTS, PrivacyNoticeUtility::getFacts($config));
        $version = StartPageUtility::getVersion($config);

        // Only the switch in the settings, without the answer of the owner, deletes nothing.
        file_put_contents($this->root . '/config/my.config.inc.php', '<?php return ' . var_export(['cleanup' => ['enabled' => true, 'days' => 20]], true) . ';');
        $this->restart();
        self::assertSame(self::FACTS, PrivacyNoticeUtility::getFacts($config));

        (new PhotoCleanupService())->turnOn(20, 0);
        $this->restart();
        self::assertSame(20, PrivacyNoticeUtility::getFacts($config)['days']);
        self::assertNotSame($version, StartPageUtility::getVersion($config), 'An open start page loads the new text');

        // The cleanup leaves the photos of events alone.
        $event = [EventService::SECTION => ['id' => 'a', 'version' => 'b', 'host_line' => ' The hosts receive a copy ']] + $config;
        self::assertSame(['days' => null, 'hosts' => 'The hosts receive a copy'], array_intersect_key(PrivacyNoticeUtility::getFacts($event), ['days' => 1, 'hosts' => 1]));

        (new PhotoCleanupService())->turnOff();
        $this->restart();
        self::assertSame($version, StartPageUtility::getVersion($config));
    }

    public function testEveryOwnTextChangesTheVersion(): void
    {
        $this->createBooth();
        $versions = [];
        foreach ([[], ['ui' => ['privacy_text' => 'Hi']], ['ui' => ['privacy_contact' => 'Hi']], ['ftp' => ['enabled' => true]], ['print' => ['auto' => true]]] as $settings) {
            $versions[] = PrivacyNoticeUtility::getVersion($this->config(array_replace_recursive(['print' => ['from_result' => false]], $settings)));
        }

        self::assertSame($versions, array_values(array_unique($versions)));
    }
}
