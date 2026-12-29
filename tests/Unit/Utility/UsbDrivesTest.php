<?php

declare(strict_types=1);

namespace Photobooth\Tests\Unit\Utility;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Photobooth\Utility\PathUtility;
use Photobooth\Utility\UsbDrives;
use Symfony\Component\Filesystem\Filesystem;

final class UsbDrivesTest extends TestCase
{
    private const STICK = [
        'letter' => 'E', 'type' => 2, 'label' => 'HOCHZEIT ♥', 'serial' => '1A2B3C4D', 'fileSystem' => 'FAT32',
        'free' => '15000000000', 'total' => '16000000000', 'disk' => 1, 'bus' => 7, 'system' => false, 'readOnly' => false,
    ];

    private ?string $rootBefore;
    private string $root;

    protected function setUp(): void
    {
        $this->rootBefore = PathUtility::$rootPathCache;
        $this->root = sys_get_temp_dir() . '/pb-usb-drives-' . bin2hex(random_bytes(5));
        mkdir($this->root . '/var', 0775, true);
        PathUtility::$rootPathCache = $this->root . '/';
    }

    protected function tearDown(): void
    {
        PathUtility::$rootPathCache = $this->rootBefore;
        (new Filesystem())->remove($this->root);
    }

    /**
     * @param array<string, mixed> ...$drives
     */
    private static function answer(array ...$drives): string
    {
        return base64_encode(json_encode(['drives' => $drives], JSON_THROW_ON_ERROR));
    }

    public function testAStickHasWhatThePageShows(): void
    {
        self::assertSame([[
            'letter' => 'E', 'label' => 'HOCHZEIT ♥', 'free' => 15000000000, 'total' => 16000000000,
            'fileSystem' => 'FAT32', 'readOnly' => false, 'serial' => '1A2B3C4D', 'path' => 'E:\\',
        ]], UsbDrives::parse(self::answer(self::STICK) . "\r\n", ['C']));
    }

    /**
     * @return array<string, array{bool, array<string, mixed>}>
     */
    public static function provideDrives(): array
    {
        return [
            'USB hard disk' => [true, ['type' => 3]],
            'stick without a known bus' => [true, ['bus' => -1, 'disk' => -1]],
            'hard disk without a known bus' => [false, ['type' => 3, 'bus' => -1, 'disk' => -1]],
            'built-in disk' => [false, ['type' => 3, 'bus' => 17]],
            'card in a built-in reader' => [false, ['bus' => 12]],
            'network drive' => [false, ['type' => 4, 'bus' => -1, 'disk' => -1]],
            'disk of Windows on USB' => [false, ['system' => true]],
            'not formatted or locked' => [false, ['total' => '', 'free' => '', 'serial' => '']],
            'drive of the booth' => [false, ['letter' => 'D']],
            'other drive on the disk of the booth' => [false, ['disk' => 5]],
            'no letter' => [false, ['letter' => '..']],
        ];
    }

    /**
     * @param array<string, mixed> $change
     */
    #[DataProvider('provideDrives')]
    public function testOnlyUsbDrivesThatAreNotOfTheBooth(bool $isOffered, array $change): void
    {
        $booth = ['letter' => 'D', 'disk' => 5, 'type' => 3] + self::STICK;

        self::assertCount($isOffered ? 1 : 0, UsbDrives::parse(self::answer($change + self::STICK, $booth), ['C', 'D']) ?? []);
    }

    public function testReasonsForAnEmptyList(): void
    {
        $find = static fn (?string $answer, bool $isWindows = true): array => (new UsbDrives(static fn (): ?string => $answer, $isWindows, ['C']))->find(0);

        self::assertSame(['drives' => [], 'reason' => 'platform'], $find(self::answer(self::STICK), false));
        self::assertSame(['drives' => [], 'reason' => 'none'], $find(self::answer()));
        foreach ([null, '', 'Get-CimInstance : Access denied', base64_encode('[]'), base64_encode('{"drives":1}')] as $answer) {
            self::assertSame(['drives' => [], 'reason' => 'drives_failed'], $find($answer));
        }
    }

    public function testWindowsIsNotAskedAgainAtOnce(): void
    {
        $asked = 0;
        $drives = new UsbDrives(static function () use (&$asked): string {
            $asked++;

            return self::answer(...($asked === 1 ? [self::STICK] : []));
        }, true, ['C']);

        self::assertCount(1, $drives->find(20)['drives']);
        self::assertCount(1, $drives->find(20)['drives']);
        self::assertSame(1, $asked);
        self::assertSame([], $drives->find(0)['drives'], 'A start needs a new answer.');
        self::assertSame([], $drives->find(20)['drives']);
        self::assertSame(2, $asked);
    }

    /**
     * Runs the real command in PowerShell with made-up answers of Windows.
     */
    public function testTheCommandReadsTheAnswersOfWindows(): void
    {
        $names = PHP_OS_FAMILY === 'Windows' ? ['WindowsPowerShell/v1.0/powershell.exe', 'powershell.exe', 'pwsh.exe'] : ['pwsh'];
        $shell = null;
        foreach (explode(PATH_SEPARATOR, (string) getenv('PATH')) as $folder) {
            foreach ($names as $name) {
                $shell ??= is_file($folder . '/' . $name) ? $folder . '/' . $name : null;
            }
        }
        if ($shell === null) {
            self::markTestSkipped('PowerShell is not installed.');
        }
        $fake = <<<'PS'
            function Get-CimInstance($Namespace, $ClassName, $Filter) {
                if ($ClassName -eq 'MSFT_Disk') {
                    if ($env:NO_STORAGE) { throw 'Invalid namespace' }
                    [pscustomobject]@{ Number = [uint32]0; BusType = [uint16]17; IsBoot = $true; IsSystem = $true; IsReadOnly = $false }
                    [pscustomobject]@{ Number = [uint32]1; BusType = [uint16]7; IsBoot = $false; IsSystem = $false; IsReadOnly = $true }
                    [pscustomobject]@{ Number = [uint32]2; BusType = [uint16]7; IsBoot = $false; IsSystem = $false; IsReadOnly = $false }
                } elseif ($ClassName -eq 'MSFT_Partition') {
                    [pscustomobject]@{ DiskNumber = [uint32]0; DriveLetter = [char]0 }
                    [pscustomobject]@{ DiskNumber = [uint32]0; DriveLetter = [char]'C' }
                    [pscustomobject]@{ DiskNumber = [uint32]1; DriveLetter = [char]'E' }
                    [pscustomobject]@{ DiskNumber = [uint32]2; DriveLetter = [char]'F' }
                } elseif ($Filter -eq 'DriveType = 2 OR DriveType = 3') {
                    [pscustomobject]@{ DeviceID = 'C:'; DriveType = [uint32]3; VolumeName = 'Windows'; VolumeSerialNumber = 'AAAA0000'; FileSystem = 'NTFS'; FreeSpace = [uint64]5; Size = [uint64]9 }
                    [pscustomobject]@{ DeviceID = 'E:'; DriveType = [uint32]2; VolumeName = 'Größe 写真'; VolumeSerialNumber = '1A2B3C4D'; FileSystem = 'FAT32'; FreeSpace = [uint64]15000000000; Size = [uint64]16000000000 }
                    [pscustomobject]@{ DeviceID = 'F:'; DriveType = [uint32]3; VolumeName = $null; VolumeSerialNumber = '99887766'; FileSystem = 'exFAT'; FreeSpace = [uint64]2000000000000; Size = [uint64]2000000000001 }
                    [pscustomobject]@{ DeviceID = 'G:'; DriveType = [uint32]2; VolumeName = $null; VolumeSerialNumber = $null; FileSystem = $null; FreeSpace = $null; Size = $null }
                }
            }
            PS;
        $run = static function (array $environment) use ($shell, $fake): string {
            $process = proc_open([$shell, '-NoProfile', '-NonInteractive', '-Command', $fake . "\n" . UsbDrives::COMMAND], [1 => ['pipe', 'w']], $pipes, null, $environment + getenv());
            self::assertIsResource($process);
            $output = (string) stream_get_contents($pipes[1]);
            proc_close($process);

            return $output;
        };

        $drives = UsbDrives::parse($run([]), ['C']) ?? [];
        self::assertSame(['E', 'F'], array_column($drives, 'letter'));
        self::assertSame(['Größe 写真', ''], array_column($drives, 'label'));
        self::assertSame([15000000000, 2000000000000], array_column($drives, 'free'));
        self::assertSame([true, false], array_column($drives, 'readOnly'));
        self::assertSame(['1A2B3C4D', '99887766'], array_column($drives, 'serial'));
        // Without the storage classes, only the removable drive is safe to offer.
        self::assertSame(['E'], array_column(UsbDrives::parse($run(['NO_STORAGE' => '1']), ['C']) ?? [], 'letter'));
    }

    public function testTheCommandNeedsNoEscaping(): void
    {
        self::assertDoesNotMatchRegularExpression('/["%\r\n]|\\\\/', UsbDrives::COMMAND);
    }
}
