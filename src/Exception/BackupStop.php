<?php

declare(strict_types=1);

namespace Photobooth\Exception;

/**
 * Ends a backup that is running. BackupService remembers why, for the page.
 */
final class BackupStop extends \RuntimeException
{
    /**
     * @param array{reason: string, needed?: int, free?: int, file?: string} $problem
     */
    public function __construct(public readonly array $problem)
    {
        parent::__construct('Automatic backup stopped: ' . $problem['reason']);
    }
}
