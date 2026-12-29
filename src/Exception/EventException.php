<?php

declare(strict_types=1);

namespace Photobooth\Exception;

/**
 * An event was not saved, started, ended, or deleted. Nothing was changed. The message is for the log, in English,
 * and never holds the names of the hosts.
 */
final class EventException extends \RuntimeException
{
    /** A field is missing, empty, or has a value that is not allowed. */
    public const INVALID = 'invalid';
    public const TOO_LONG = 'too_long';
    /** A strip design or a booth screen that is not there */
    public const UNKNOWN = 'unknown';
    /** Strips and full sheets need different paper, so one event cannot have both. */
    public const MIXED_PAPER = 'mixed_paper';
    /** Neither the strip nor the single photo is on, so guests could not start. */
    public const START_EMPTY = 'start_empty';
    /** The QR download has no working connection test. */
    public const DOWNLOAD = 'download_not_ready';
    public const NOT_FOUND = 'not_found';
    /** The file of the event cannot be read. */
    public const DAMAGED = 'damaged';
    /** The event was changed since it was opened. */
    public const STALE = 'stale';
    /** This is not possible while the event runs. */
    public const RUNNING = 'running';
    /** Another event runs and has to be ended first. */
    public const OTHER_RUNNING = 'other_running';
    /** Staff have to agree first. "data" has what they need to know. */
    public const CONFIRM = 'confirm';
    /** None of the strip designs can be used. */
    public const NO_DESIGN = 'no_design';
    /** Guests took or printed a photo a moment ago. "data" has the seconds until the next try. */
    public const VISIT = 'visit';
    public const PRINTING = 'printing';
    /** The event still has photos. */
    public const PHOTOS = 'photos';
    /** Reading, writing, or locking failed. */
    public const STORAGE = 'storage';

    /**
     * @param string $field The field of the event that is the problem
     * @param array<string, mixed> $data Safe to show to staff
     */
    public function __construct(public readonly string $reason, public readonly string $field = '', public readonly array $data = [], ?\Throwable $previous = null)
    {
        parent::__construct('Event: ' . $reason . ($field === '' ? '' : ' (' . $field . ')'), 0, $previous);
    }
}
