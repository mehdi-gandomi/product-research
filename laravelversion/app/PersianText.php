<?php

namespace App;

/**
 * Persian/Arabic text normalization for search: Arabic ي/ك/ة, hamza forms,
 * ZWNJ, tatweel, diacritics and Persian/Arabic digits all fold to one form
 * so «شيرآلات ۱۲» and «شیرآلات 12» find each other.
 */
final class PersianText
{
    public static function normalize(string $value): string
    {
        $value = strtr($value, [
            'ي' => 'ی', 'ك' => 'ک', 'ة' => 'ه', 'ۀ' => 'ه', 'ؤ' => 'و',
            'إ' => 'ا', 'أ' => 'ا', 'آ' => 'ا', 'ٱ' => 'ا', 'ى' => 'ی',
            '‌' => ' ', 'ـ' => '', 'ٰ' => '',
        ]);
        $value = preg_replace('/[\x{064B}-\x{0652}]/u', '', $value) ?? $value;
        $value = strtr($value, array_combine(
            mb_str_split('۰۱۲۳۴۵۶۷۸۹٠١٢٣٤٥٦٧٨٩'),
            str_split('01234567890123456789')
        ));
        $value = preg_replace('/[^\p{L}\p{N}]+/u', ' ', mb_strtolower($value)) ?? '';

        return trim(preg_replace('/\s+/u', ' ', $value) ?? '');
    }

    /** Codes compare without separators: «SH-102», «sh 102» and «SH102» match. */
    public static function normalizeCode(string $value): string
    {
        return str_replace(' ', '', self::normalize($value));
    }

    /** Digits of a money/qty cell: Persian digits, thousand separators, تومان suffix. */
    public static function parseInteger(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value;
        }
        if (! is_string($value) && ! is_float($value)) {
            return null;
        }
        $text = strtr(trim((string) $value), array_combine(
            mb_str_split('۰۱۲۳۴۵۶۷۸۹٠١٢٣٤٥٦٧٨٩'),
            str_split('01234567890123456789')
        ));
        $text = trim(str_replace([',', '٬', '،', ' '], '', $text));
        $text = preg_replace('/(تومان|تومن|ریال)$/u', '', $text) ?? $text;
        if (preg_match('/^-?\d+$/', $text)) {
            return (int) $text;
        }
        // Excel numeric cells arrive as e.g. "125000.0".
        if (preg_match('/^(-?\d+)\.0+$/', $text, $match)) {
            return (int) $match[1];
        }

        return null;
    }

    public static function faDigits(string|int $value): string
    {
        if (app()->getLocale() !== 'fa') {
            return (string) $value;
        }

        return strtr((string) $value, array_combine(range(0, 9), mb_str_split('۰۱۲۳۴۵۶۷۸۹')) + [',' => '٬']);
    }
}
