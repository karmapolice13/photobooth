<?php

declare(strict_types=1);

namespace Photobooth\Utility;

use Photobooth\Environment;
use Photobooth\Enum\FolderEnum;

/**
 * Finds the USB drives of a Windows computer that photos may be copied to.
 *
 * Windows PowerShell is asked, which is part of Windows. The command is fixed and gets no input. The web server runs as
 * a Windows service (LocalSystem). It sees the same drive letters as the user, except network drives.
 *
 * Never offered: the drive of Windows, the disk with the booth or its photos, network drives, CDs, memory cards in a
 * built-in reader, and drives that are not formatted or still locked by BitLocker.
 *
 * @phpstan-type Drive array{letter: string, label: string, free: int, total: int, fileSystem: string, readOnly: bool, serial: string, path: string}
 * @phpstan-type Drives array{drives: list<Drive>, reason: string|null}
 */
final class UsbDrives
{
    /** Only Windows is supported. */
    public const PLATFORM = 'platform';
    /** No USB drive is plugged in. */
    public const NONE = 'none';
    /** Windows gave no answer, or none in time. */
    public const FAILED = 'drives_failed';

    /**
     * Without double quotes, so nothing has to be escaped. The answer is Base64, because the console of a service can
     * have any code page. USB is 7 in MSFT_Disk, and Win32_LogicalDisk has 2 for removable and 3 for hard disks. The
     * storage classes also know USB hard disks that Win32_DiskDrive lists as SCSI. If they fail, the bus is -1.
     */
    public const COMMAND = '$ErrorActionPreference = \'Stop\'; $ProgressPreference = \'SilentlyContinue\'; '
        . '$storage = \'root/Microsoft/Windows/Storage\'; $disks = @{}; $parts = @{}; '
        . 'try { '
        . 'foreach ($disk in @(Get-CimInstance -Namespace $storage -ClassName MSFT_Disk)) { $disks[[string]$disk.Number] = $disk }; '
        . 'foreach ($part in @(Get-CimInstance -Namespace $storage -ClassName MSFT_Partition)) { if ([int]$part.DriveLetter) { $parts[[string][char][int]$part.DriveLetter] = $part } } '
        . '} catch { }; '
        . '$drives = @(Get-CimInstance -ClassName Win32_LogicalDisk -Filter \'DriveType = 2 OR DriveType = 3\' | ForEach-Object { '
        . '$letter = ([string]$_.DeviceID).Substring(0, 1); $disk = $null; $number = -1; $bus = -1; '
        . 'if ($parts.ContainsKey($letter)) { $number = [int]$parts[$letter].DiskNumber; $disk = $disks[[string]$number] }; '
        . 'if ($disk) { $bus = [int]$disk.BusType }; '
        . '[pscustomobject]@{ letter = $letter; type = [int]$_.DriveType; label = [string]$_.VolumeName; serial = [string]$_.VolumeSerialNumber; '
        . 'fileSystem = [string]$_.FileSystem; free = [string]$_.FreeSpace; total = [string]$_.Size; disk = $number; bus = $bus; '
        . 'system = [bool]($disk -and ($disk.IsBoot -or $disk.IsSystem)); readOnly = [bool]($disk -and $disk.IsReadOnly) } }); '
        . '$json = ConvertTo-Json -InputObject @{ drives = $drives } -Compress -Depth 3; '
        . '[Console]::Out.Write([Convert]::ToBase64String([Text.Encoding]::UTF8.GetBytes($json)))';

    private const USB = 7;
    private const REMOVABLE = 2;
    private const TIMEOUT = 15.0;

    private readonly \Closure $run;
    private readonly bool $isWindows;
    private readonly string $cache;
    /** @var list<string> */
    private readonly array $blocked;

    /**
     * @param (\Closure(): (string|null))|null $run Only for tests, like the others
     * @param list<string>|null $blocked Letters of the drives that belong to the booth
     */
    public function __construct(?\Closure $run = null, ?bool $isWindows = null, ?array $blocked = null)
    {
        $this->run = $run ?? self::ask(...);
        $this->isWindows = $isWindows ?? Environment::isWindows();
        $this->blocked = $blocked ?? self::findBoothLetters();
        $this->cache = FolderEnum::VAR->absolute() . DIRECTORY_SEPARATOR . 'usb-copy' . DIRECTORY_SEPARATOR . 'drives.php';
    }

    /**
     * @param int $maxAge Seconds that an earlier answer may be old. 0 always asks Windows.
     * @return Drives
     */
    public function find(int $maxAge = 3): array
    {
        if (!$this->isWindows) {
            return ['drives' => [], 'reason' => self::PLATFORM];
        }
        $output = $maxAge > 0 ? $this->readCache($maxAge) : null;
        if ($output === null) {
            $output = ($this->run)();
            if ($output !== null && self::parse($output, $this->blocked) !== null) {
                $this->writeCache($output);
            }
        }
        $drives = $output === null ? null : self::parse($output, $this->blocked);
        if ($drives === null) {
            return ['drives' => [], 'reason' => self::FAILED];
        }

        return ['drives' => $drives, 'reason' => $drives === [] ? self::NONE : null];
    }

    /**
     * @param list<string> $blocked
     * @return list<Drive>|null Null if this is no answer of the command
     */
    public static function parse(string $output, array $blocked): ?array
    {
        $json = base64_decode(trim($output), true);
        $data = $json === false ? null : json_decode($json, true);
        if (!is_array($data) || !is_array($data['drives'] ?? null)) {
            return null;
        }
        $rows = [];
        $blockedDisks = [];
        foreach ($data['drives'] as $row) {
            if (!is_array($row) || !is_string($row['letter'] ?? null) || preg_match('/^[A-Za-z]$/D', $row['letter']) !== 1) {
                continue;
            }
            $letter = strtoupper($row['letter']);
            $rows[$letter] = $row;
            if (in_array($letter, $blocked, true) && is_int($row['disk'] ?? null) && $row['disk'] >= 0) {
                $blockedDisks[] = $row['disk'];
            }
        }
        ksort($rows);
        $drives = [];
        foreach ($rows as $letter => $row) {
            $bus = $row['bus'] ?? -1;
            // A removable drive without a known bus is a stick, too. A hard disk has to be on USB for sure.
            $isUsb = $bus === self::USB || ($bus === -1 && ($row['type'] ?? 0) === self::REMOVABLE);
            $serial = is_string($row['serial'] ?? null) ? $row['serial'] : '';
            $total = self::toBytes($row['total'] ?? null);
            if (!$isUsb || $serial === '' || $total === 0 || ($row['system'] ?? true) !== false
                || in_array($letter, $blocked, true) || in_array($row['disk'] ?? -1, $blockedDisks, true)) {
                continue;
            }
            $drives[] = [
                'letter' => $letter,
                'label' => is_string($row['label'] ?? null) ? $row['label'] : '',
                'free' => self::toBytes($row['free'] ?? null),
                'total' => $total,
                'fileSystem' => is_string($row['fileSystem'] ?? null) ? $row['fileSystem'] : '',
                'readOnly' => ($row['readOnly'] ?? false) === true,
                'serial' => $serial,
                'path' => $letter . ':\\',
            ];
        }

        return $drives;
    }

    private static function toBytes(mixed $value): int
    {
        return is_string($value) && preg_match('/^\d{1,18}$/D', $value) === 1 ? (int) $value : 0;
    }

    /**
     * @return list<string>
     */
    private static function findBoothLetters(): array
    {
        $letters = [];
        // The photo folder can be a link to another drive.
        $paths = [(string) getenv('SystemDrive'), PathUtility::getRootPath(), FolderEnum::DATA->absolute(), FolderEnum::IMAGES->absolute()];
        foreach ([...$paths, ...array_map(static fn (string $path): string => (string) realpath($path), array_filter($paths))] as $path) {
            if (preg_match('/^([A-Za-z]):/', $path, $match) === 1) {
                $letters[strtoupper($match[1])] = true;
            }
        }

        return array_keys($letters);
    }

    /**
     * A program that hangs is ended. Its answer goes into a file, because PHP cannot read a pipe on Windows without
     * waiting for it.
     */
    private static function ask(): ?string
    {
        $answer = tmpfile();
        if ($answer === false) {
            return null;
        }
        $windows = getenv('SystemRoot') ?: 'C:\\Windows';
        $program = $windows . '\\System32\\WindowsPowerShell\\v1.0\\powershell.exe';
        $process = @proc_open(
            [$program, '-NoLogo', '-NoProfile', '-NonInteractive', '-Command', self::COMMAND],
            [['file', 'NUL', 'r'], $answer, ['file', 'NUL', 'w']],
            $pipes
        );
        if ($process === false) {
            return null;
        }
        $end = microtime(true) + self::TIMEOUT;
        while (($isRunning = proc_get_status($process)['running']) && microtime(true) < $end) {
            usleep(20000);
        }
        if ($isRunning) {
            proc_terminate($process);
        }
        proc_close($process);
        rewind($answer);

        return $isRunning ? null : (string) stream_get_contents($answer);
    }

    private function readCache(int $maxAge): ?string
    {
        try {
            $data = PrivateJsonFile::read($this->cache);
        } catch (\RuntimeException) {
            return null;
        }
        $isFresh = is_int($data['at'] ?? null) && abs(time() - $data['at']) < $maxAge;

        return $isFresh && is_string($data['output'] ?? null) ? $data['output'] : null;
    }

    private function writeCache(string $output): void
    {
        try {
            PrivateJsonFile::write($this->cache, ['at' => time(), 'output' => $output]);
        } catch (\RuntimeException) {
            // The next request asks Windows again.
        }
    }
}
