<?php

declare(strict_types=1);

namespace Photobooth\Utility;

/**
 * Which of the two saved printers of Windows the booth uses: the one that cuts 4x6 inch paper into two strips, or the
 * one that does not cut it. The desktop icon "Switch Printer Paper" changes the printer and writes the file, see
 * resources/windows/setup-sulyaptala.ps1. The booth cannot ask the printer itself.
 */
final class PrinterPaper
{
    public const STRIPS = 'strips';
    public const FULL = 'full';
    public const FILE = 'var/paper.json';

    /**
     * Null if nobody has used the icon on this PC.
     */
    public static function get(): ?string
    {
        $content = @file_get_contents(PathUtility::getAbsolutePath(self::FILE), false, null, 0, 1024);
        $data = $content === false ? null : json_decode($content, true, 4);
        $paper = is_array($data) ? $data['paper'] ?? null : null;

        return in_array($paper, [self::STRIPS, self::FULL], true) ? $paper : null;
    }
}
