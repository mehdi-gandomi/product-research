<?php

namespace App;

use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;
use SimpleXMLElement;
use ZipArchive;

final class Spreadsheet
{
    private static function invalid(): never
    {
        throw ValidationException::withMessages(['csv' => 'فایل معتبر نیست. صفحه اول اکسل باید حداکثر ۱۰۰۰ ردیف داده، ۶۴ ستون و مقادیر بدون فرمول داشته باشد.']);
    }

    private static function xml(ZipArchive $archive, string $name): SimpleXMLElement
    {
        $stat = $archive->statName($name);
        if (! $stat || $stat['size'] > 4 * 1024 * 1024) {
            self::invalid();
        }
        $data = $archive->getFromName($name);
        if (! $data || stripos($data, '<!DOCTYPE') !== false || str_contains($data, "\0")) {
            self::invalid();
        }
        $xml = @simplexml_load_string($data, SimpleXMLElement::class, LIBXML_NONET | LIBXML_COMPACT);
        if ($xml === false) {
            self::invalid();
        }

        return $xml;
    }

    private static function text(SimpleXMLElement $node): string
    {
        $text = (string) $node->t;
        foreach ($node->r as $run) {
            $text .= (string) $run->t;
        }

        return $text;
    }

    public static function open(UploadedFile $upload)
    {
        if (strtolower($upload->getClientOriginalExtension()) !== 'xlsx') {
            return fopen($upload->getRealPath(), 'rb');
        }
        $zip = new ZipArchive;
        if ($zip->open($upload->getRealPath(), ZipArchive::RDONLY) !== true) {
            self::invalid();
        }
        $strings = [];
        if ($zip->locateName('xl/sharedStrings.xml') !== false) {
            foreach (self::xml($zip, 'xl/sharedStrings.xml')->si as $item) {
                $strings[] = self::text($item);
            }
        }
        $book = self::xml($zip, 'xl/workbook.xml');
        $id = (string) $book->sheets->sheet[0]->attributes('http://schemas.openxmlformats.org/officeDocument/2006/relationships')['id'];
        $sheet = null;
        foreach (self::xml($zip, 'xl/_rels/workbook.xml.rels')->Relationship as $rel) {
            if ((string) $rel['Id'] !== $id) {
                continue;
            }
            $target = (string) $rel['Target'];
            if (! preg_match('~^(?:/xl/)?worksheets/[^/]+\.xml$~D', $target)) {
                self::invalid();
            }
            $sheet = self::xml($zip, str_starts_with($target, '/') ? substr($target, 1) : 'xl/'.$target);
            break;
        }
        $zip->close();
        if (! $sheet || count($sheet->sheetData->row) > 1001) {
            self::invalid();
        }
        $file = fopen('php://temp', 'w+b');
        $width = 0;
        $bytes = 0;
        foreach ($sheet->sheetData->row as $row) {
            $values = [];
            foreach ($row->c as $cell) {
                if (isset($cell->f) || ! preg_match('/^([A-Z]{1,2})[0-9]+$/', (string) $cell['r'], $matches)) {
                    self::invalid();
                }
                $index = 0;
                foreach (str_split($matches[1]) as $letter) {
                    $index = $index * 26 + ord($letter) - 64;
                }
                if ($index > 64) {
                    self::invalid();
                }
                $value = (string) $cell->v;
                $value = match ((string) $cell['t']) {
                    's' => $strings[(int) $value] ?? self::invalid(),
                    'inlineStr' => self::text($cell->is),
                    'e' => self::invalid(),
                    default => $value,
                };
                $bytes += strlen($value);
                if ($bytes > 4194304) {
                    self::invalid();
                }
                if ($value !== '') {
                    $values[$index - 1] = $value;
                }
            }
            if (! $values) {
                continue;
            }
            $width = max($width, max(array_keys($values)) + 1);
            $values += array_fill(0, $width, '');
            ksort($values);
            fputcsv($file, $values, ',', '"', '');
        }
        rewind($file);

        return $file;
    }
}
