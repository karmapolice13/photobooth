<?php

namespace Photobooth\Utility;

use Endroid\QrCode\Bacon\MatrixFactory;
use Endroid\QrCode\Builder\Builder;
use Endroid\QrCode\Encoding\Encoding;
use Endroid\QrCode\ErrorCorrectionLevel;
use Endroid\QrCode\Label\Margin\Margin;
use Endroid\QrCode\QrCode;
use Endroid\QrCode\RoundBlockSizeMode;
use Endroid\QrCode\Writer\PngWriter;
use Endroid\QrCode\Writer\Result\ResultInterface;

class QrCodeUtility
{
    public static function create(string $text, string $labelText = '', int $size = 300, int $margin = 15): ResultInterface
    {
        $builder = new Builder(
            writer: new PngWriter(),
            writerOptions: [],
            validateResult: false,
            data: $text,
            encoding: new Encoding('UTF-8'),
            errorCorrectionLevel: ErrorCorrectionLevel::Medium,
            size: $size - (2 * $margin),
            margin: $margin,
            roundBlockSizeMode: RoundBlockSizeMode::Margin,
            labelText: $labelText,
            labelMargin: new Margin(0, $margin, $margin, $margin)
        );

        $result = $builder->build();

        return $result;
    }

    /**
     * A code for a link of about 400 characters. Such a code is dense, so it uses the lowest error correction, which
     * is enough for a clean screen, and every module has the same whole number of pixels.
     */
    public static function createForLongLink(string $text, int $pixelsPerModule = 8): ResultInterface
    {
        $encoding = new Encoding('ISO-8859-1');
        $modules = (new MatrixFactory())->create(new QrCode($text, $encoding, ErrorCorrectionLevel::Low, 1000))->getBlockCount();

        return (new Builder(
            writer: new PngWriter(),
            // Fewer colors would turn white into a light gray.
            writerOptions: [PngWriter::WRITER_OPTION_NUMBER_OF_COLORS => null],
            data: $text,
            encoding: $encoding,
            errorCorrectionLevel: ErrorCorrectionLevel::Low,
            size: $modules * $pixelsPerModule,
            // The quiet zone of the standard
            margin: 4 * $pixelsPerModule,
            roundBlockSizeMode: RoundBlockSizeMode::Margin
        ))->build();
    }

    /**
     * The code without its quiet zone, for programs that draw it themselves.
     *
     * @return list<string> One text for each row, with "1" for dark
     */
    public static function getRows(string $text): array
    {
        $matrix = (new MatrixFactory())->create(new QrCode($text, new Encoding('UTF-8'), ErrorCorrectionLevel::Medium, 1000));
        $positions = range(0, $matrix->getBlockCount() - 1);

        return array_map(static fn (int $row): string => implode('', array_map(
            static fn (int $column): string => $matrix->getBlockValue($row, $column) === 1 ? '1' : '0',
            $positions
        )), $positions);
    }
}
