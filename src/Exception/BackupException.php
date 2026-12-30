<?php

declare(strict_types=1);

namespace Photobooth\Exception;

/**
 * Why the settings of the automatic backup were not saved. Nothing was changed.
 */
final class BackupException extends \RuntimeException
{
    public const TIME = 'time';
    /** No drive was chosen, or it is not there any more. */
    public const DRIVE = 'drive';
    public const DRIVES_FAILED = 'drives_failed';
    public const READ_ONLY = 'read_only';
    /** The backup is off, so there is no drive to copy to. */
    public const OFF = 'off';

    public function __construct(public readonly string $reason)
    {
        parent::__construct('Automatic backup: ' . $reason);
    }
}
