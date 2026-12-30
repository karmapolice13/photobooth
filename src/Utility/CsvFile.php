<?php

declare(strict_types=1);

namespace Photobooth\Utility;

/**
 * CSV for Excel. It needs the byte order mark for names like "Talâ".
 */
final class CsvFile
{
    /**
     * @param list<list<string|int>> $rows
     */
    public static function create(array $rows): string
    {
        $handle = fopen('php://temp', 'w+b');
        if ($handle === false) {
            throw new \RuntimeException('Failed to write the CSV.');
        }
        fwrite($handle, "\u{FEFF}");
        foreach ($rows as $row) {
            fputcsv($handle, $row, ',', '"', '', "\r\n");
        }
        rewind($handle);
        $csv = (string) stream_get_contents($handle);
        fclose($handle);

        return $csv;
    }

    /**
     * Excel runs text that starts like a formula, also after spaces and with the wide signs of Asian keyboards.
     */
    public static function toCell(string $text): string
    {
        $text = (string) preg_replace('/\p{Cc}+/u', ' ', $text);

        return preg_match('/^[\s\p{Z}\p{Cf}]*[=+\-@\x{FF1D}\x{FF0B}\x{FF0D}\x{FF20}]/u', $text) === 1 ? "'" . $text : $text;
    }
}
