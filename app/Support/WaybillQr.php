<?php

namespace App\Support;

use BaconQrCode\Common\ErrorCorrectionLevel;
use BaconQrCode\Encoder\Encoder;

/** QR nomor resi sebagai baris "1" dan "0"; halaman label menggambarnya sebagai kotak hitam putih untuk dipindai kurir. */
class WaybillQr
{
    /** @return list<string> */
    public static function rows(string $content): array
    {
        $matrix = Encoder::encode($content, ErrorCorrectionLevel::M(), 'UTF-8')->getMatrix();

        return array_map(
            fn (int $y) => implode('', array_map(fn (int $x) => $matrix->get($x, $y) ? '1' : '0', range(0, $matrix->getWidth() - 1))),
            range(0, $matrix->getHeight() - 1),
        );
    }
}
