<?php

namespace App\Support;

use RuntimeException;
use SimpleXMLElement;
use ZipArchive;

/**
 * Membaca satu lembar .xlsx tanpa paket tambahan. Berkas berasal dari luar, jadi ukuran setelah dibuka dibatasi (zip bomb), DOCTYPE
 * ditolak (entitas XML), dan tidak ada yang diekstrak ke disk. Hanya nilai yang dibaca; rumus tidak dijalankan.
 */
class XlsxReader
{
    private const MAX_PART_BYTES = 10 * 1024 * 1024;

    private const MAIN = 'http://schemas.openxmlformats.org/spreadsheetml/2006/main';

    private const REL = 'http://schemas.openxmlformats.org/officeDocument/2006/relationships';

    /**
     * Sel angka menjadi int atau float, sel lain menjadi string, supaya "144.000" yang diketik sebagai teks tidak terbaca 144.
     *
     * @return array<int, array<int, int|float|string>> nomor baris Excel => (nomor kolom mulai 0 => nilai); sel kosong tidak ikut
     *
     * @throws RuntimeException pesan untuk pengguna
     */
    public static function sheet(string $path, string $name, int $columns): array
    {
        $zip = new ZipArchive;
        if ($zip->open($path, ZipArchive::RDONLY) !== true) {
            throw new RuntimeException('Berkas tidak bisa dibuka. Simpan sebagai Excel (.xlsx) tanpa kata sandi, lalu unggah lagi.');
        }

        try {
            $sheet = self::part($zip, self::sheetPath($zip, $name));
            $strings = $zip->locateName('xl/sharedStrings.xml') === false ? [] : self::sharedStrings(self::part($zip, 'xl/sharedStrings.xml'));
        } finally {
            $zip->close();
        }

        $rows = [];
        $number = 0;
        foreach ($sheet->children(self::MAIN)->sheetData->children(self::MAIN)->row as $row) {
            $number = (int) ($row->attributes()['r'] ?? $number + 1);
            $column = -1;
            foreach ($row->children(self::MAIN)->c as $cell) {
                $ref = (string) ($cell->attributes()['r'] ?? '');
                $column = $ref === '' ? $column + 1 : self::columnIndex($ref);
                if ($column >= $columns) {
                    break;
                }
                $value = self::value($cell, $strings);
                if ($value !== '') {
                    $rows[$number][$column] = $value;
                }
            }
        }

        return $rows;
    }

    private static function sheetPath(ZipArchive $zip, string $name): string
    {
        foreach (self::part($zip, 'xl/workbook.xml')->children(self::MAIN)->sheets->children(self::MAIN)->sheet as $sheet) {
            if (mb_strtolower(trim((string) $sheet->attributes()['name'])) !== mb_strtolower($name)) {
                continue;
            }
            $id = (string) $sheet->attributes(self::REL)['id'];
            foreach (self::part($zip, 'xl/_rels/workbook.xml.rels')->children('http://schemas.openxmlformats.org/package/2006/relationships')->Relationship as $relation) {
                if ((string) $relation->attributes()['Id'] === $id) {
                    $target = (string) $relation->attributes()['Target'];

                    return str_starts_with($target, '/') ? ltrim($target, '/') : 'xl/'.$target;
                }
            }
        }

        throw new RuntimeException("Lembar \"{$name}\" tidak ditemukan di berkas ini.");
    }

    private static function part(ZipArchive $zip, string $entry): SimpleXMLElement
    {
        $stat = $zip->statName($entry);
        if ($stat === false) {
            throw new RuntimeException('Berkas ini bukan Excel (.xlsx) yang utuh.');
        }
        // Panjang baca dibatasi juga, karena ukuran di kepala zip bisa dipalsukan.
        $xml = $stat['size'] > self::MAX_PART_BYTES ? false : $zip->getFromName($entry, self::MAX_PART_BYTES + 1);
        if ($xml === false || strlen($xml) > self::MAX_PART_BYTES) {
            throw new RuntimeException('Isi berkas terlalu besar. Pakai berkas isian produk tanpa gambar atau lembar tambahan.');
        }
        if (stripos($xml, '<!DOCTYPE') !== false) {
            throw new RuntimeException('Berkas ini bukan Excel (.xlsx) yang utuh.');
        }

        $previous = libxml_use_internal_errors(true);
        $parsed = simplexml_load_string($xml, SimpleXMLElement::class, LIBXML_NONET);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        return $parsed ?: throw new RuntimeException('Berkas ini bukan Excel (.xlsx) yang utuh.');
    }

    /** @return list<string> */
    private static function sharedStrings(SimpleXMLElement $xml): array
    {
        $strings = [];
        foreach ($xml->children(self::MAIN)->si as $item) {
            $strings[] = self::text($item);
        }

        return $strings;
    }

    /** Teks polos, atau gabungan potongan bila sebagian hurufnya tebal atau berwarna. */
    private static function text(SimpleXMLElement $item): string
    {
        $parts = $item->children(self::MAIN);
        $text = (string) $parts->t;
        foreach ($parts->r as $run) {
            $text .= (string) $run->children(self::MAIN)->t;
        }

        return $text;
    }

    /** @param list<string> $strings */
    private static function value(SimpleXMLElement $cell, array $strings): int|float|string
    {
        $parts = $cell->children(self::MAIN);
        $raw = (string) $parts->v;

        switch ((string) ($cell->attributes()['t'] ?? 'n')) {
            case 's':
                return trim($strings[(int) $raw] ?? '');
            case 'inlineStr':
                return trim(self::text($parts->is));
            case 'n':
                return match (true) {
                    ! is_numeric($raw) => $raw,
                    (float) $raw === floor((float) $raw) && abs((float) $raw) < 1e15 => (int) (float) $raw,
                    default => (float) $raw,
                };
            default:
                return trim($raw);
        }
    }

    private static function columnIndex(string $ref): int
    {
        $index = 0;
        foreach (str_split(strtoupper(rtrim($ref, '0123456789'))) as $letter) {
            $index = $index * 26 + ord($letter) - 64;
        }

        return $index - 1;
    }
}
