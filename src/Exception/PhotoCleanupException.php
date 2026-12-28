<?php

declare(strict_types=1);

namespace Photobooth\Exception;

/**
 * Why the settings of the photo cleanup were not saved. Nothing was changed or deleted.
 */
final class PhotoCleanupException extends \RuntimeException
{
    public const DAYS = 'days';
    /** The owner has to see first how many photos will be deleted. */
    public const QUESTION = 'question';
    /** More photos would be deleted than the owner was told. */
    public const MORE = 'more';
    /** Someone else saved the settings at the same time. */
    public const CHANGED = 'changed';

    public function __construct(public readonly string $reason)
    {
        parent::__construct('Photo cleanup not saved: ' . $reason);
    }
}
