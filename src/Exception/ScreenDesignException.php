<?php

declare(strict_types=1);

namespace Photobooth\Exception;

/**
 * A booth screen or one of its pictures cannot be used. The message is for the log, in English.
 */
class ScreenDesignException extends \InvalidArgumentException
{
    /** The content breaks a rule of docs/workflow.md. */
    public const INVALID = 'invalid';
    /** The name is empty or too long. */
    public const NAME = 'name';
    /** The text cannot be read on the background. */
    public const CONTRAST_TEXT = 'contrast_text';
    /** The text of the buttons cannot be read. */
    public const CONTRAST_BUTTON = 'contrast_button';
    /** The screen was changed since it was opened. */
    public const STALE = 'stale';
    /** Another screen has this ID. */
    public const EXISTS = 'exists';
    public const NOT_FOUND = 'not_found';
    public const PICTURE_MISSING = 'picture_missing';
    /** A layer that is a JPG or has nothing see-through, so it would hide everything behind it. */
    public const LAYER_COVERS = 'layer_covers';
    /** Reading, writing, or locking failed. */
    public const STORAGE = 'storage';

    /**
     * @param string $detail Safe to show: a file, a field, or a contrast
     */
    public function __construct(public readonly string $reason, string $message, public readonly string $detail = '', ?\Throwable $previous = null)
    {
        parent::__construct($message, 0, $previous);
    }
}
