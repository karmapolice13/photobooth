<?php

declare(strict_types=1);

namespace Photobooth\Exception;

/**
 * A strip design or one of its pictures cannot be used. The message is for staff, in English.
 */
class StripDesignException extends \InvalidArgumentException
{
    /** The content breaks a rule of docs/workflow.md. */
    public const INVALID = 'invalid';
    /** The design was changed since it was opened. */
    public const STALE = 'stale';
    /** Another design has this ID. */
    public const EXISTS = 'exists';
    public const NOT_FOUND = 'not_found';
    public const PICTURE_MISSING = 'picture_missing';
    /** Not a PNG or JPG. */
    public const PICTURE_TYPE = 'picture_type';
    public const PICTURE_DAMAGED = 'picture_damaged';
    /** Too many bytes or pixels. */
    public const PICTURE_TOO_LARGE = 'picture_too_large';
    public const PICTURE_TOO_SMALL = 'picture_too_small';
    /** Neither a strip nor a sheet, for example a poster. */
    public const PICTURE_SHAPE = 'picture_shape';
    /** A strip for a design that is a sheet, or the other way round. */
    public const PICTURE_FORMAT = 'picture_format';
    /** Nothing to cut out was found in a box. */
    public const NO_AREA = 'no_area';
    /** Reading, writing, or locking failed. */
    public const STORAGE = 'storage';

    public function __construct(public readonly string $reason, string $message, ?\Throwable $previous = null)
    {
        parent::__construct($message, 0, $previous);
    }
}
