<?php

declare(strict_types=1);

namespace MuLink\Standalone\Accounts;

use chillerlan\QRCode\Common\EccLevel;
use chillerlan\QRCode\QRCode as Generator;
use chillerlan\QRCode\QROptions;

/**
 * QR-Code als PNG. Die Grafikerweiterung von PHP ist dafür nicht nötig.
 */
final class QrCode
{
    public static function dataUri(string $text, int $scale = 6): string
    {
        $options = new QROptions(['eccLevel' => EccLevel::M, 'addQuietzone' => true, 'quietzoneSize' => 4]);
        $matrix = (new Generator($options))->addByteSegment($text)->getQRMatrix()->getMatrix(true);
        $rows = '';
        foreach ($matrix as $row) {
            $line = '';
            foreach ($row as $dark) {
                $line .= \str_repeat($dark ? "\0" : "\xff", $scale);
            }
            $rows .= \str_repeat("\0" . $line, $scale);
        }
        $size = \count($matrix) * $scale;
        // Ein Byte je Bildpunkt in Graustufen, ohne Filter.
        $png = "\x89PNG\r\n\x1a\n" . self::chunk('IHDR', \pack('NNCCCCC', $size, $size, 8, 0, 0, 0, 0)) . self::chunk('IDAT', (string)\gzcompress($rows, 9)) . self::chunk('IEND', '');

        return 'data:image/png;base64,' . \base64_encode($png);
    }

    private static function chunk(string $type, string $data): string
    {
        return \pack('N', \strlen($data)) . $type . $data . \pack('N', \crc32($type . $data));
    }
}
