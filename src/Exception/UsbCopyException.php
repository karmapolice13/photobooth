<?php

declare(strict_types=1);

namespace Photobooth\Exception;

/**
 * Why a copy to a USB stick was not started. Nothing was written to the stick.
 */
final class UsbCopyException extends \RuntimeException
{
    /** Neither strips nor single photos are chosen. */
    public const CHOICE = 'choice';
    public const EVENT = 'event';
    /** The event has no photos of the chosen kind. */
    public const NOTHING = 'nothing';
    /** The drive is not there, or it is none that the booth may write to. */
    public const DRIVE = 'drive';
    /** Windows did not answer which drives there are. */
    public const DRIVES_FAILED = 'drives_failed';
    public const READ_ONLY = 'read_only';
    /** Not enough free space. "needed" and "free" are in bytes. */
    public const FULL = 'full';

    public function __construct(public readonly string $reason, public readonly ?int $needed = null, public readonly ?int $free = null)
    {
        parent::__construct('USB copy not started: ' . $reason);
    }
}
