<?php

declare(strict_types=1);

namespace EnrolmentSync\Validation;

final class Normaliser
{
    /** Trim, including non-breaking and zero-width spaces that exports sometimes carry. */
    public static function trim(string $s): string
    {
        $s = preg_replace('/^[\s\x{00A0}\x{FEFF}\x{200B}]+|[\s\x{00A0}\x{FEFF}\x{200B}]+$/u', '', $s);

        return $s ?? '';
    }

    public static function nfc(string $s): string
    {
        if (class_exists(\Normalizer::class)) {
            $n = \Normalizer::normalize($s, \Normalizer::FORM_C);
            if ($n !== false) {
                return $n;
            }
        }

        return $s;
    }

    /** Returns the normalised address (lowercase, trimmed) or null when it is not a usable address. */
    public static function email(string $raw): ?string
    {
        $e = strtolower(self::trim($raw));
        if ($e === '' || strlen($e) > 254 || substr_count($e, '@') !== 1) {
            return null;
        }
        [$local, $domain] = explode('@', $e);
        if ($local === '' || strlen($local) > 64 || str_starts_with($local, '.') || str_ends_with($local, '.') || str_contains($local, '..')) {
            return null;
        }
        if (!preg_match('/^[a-z0-9.!#$%&\'*+\/=?^_`{|}~-]+$/', $local)) {
            return null;
        }
        $label = '[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?';
        if (!preg_match('/^' . $label . '(?:\.' . $label . ')+$/', $domain)) {
            return null;
        }

        return $e;
    }

    /**
     * Display-name clean-up: NFC, single spaces, no control characters. A name that is ALL CAPS or
     * all lowercase is re-cased word by word (O'BRIEN -> O'Brien); mixed case is trusted as written.
     */
    public static function name(string $raw): string
    {
        $s = self::nfc(self::trim($raw));
        $s = preg_replace('/[\p{Cc}\p{Cf}]/u', '', $s) ?? $s;
        $s = preg_replace('/\s+/u', ' ', $s) ?? $s;
        $s = self::trim($s);
        if ($s === '') {
            return '';
        }
        $lower = mb_strtolower($s);
        $upper = mb_strtoupper($s);
        if ($s === $lower || $s === $upper) {
            $s = preg_replace_callback(
                '/(^|[\s\-\'’.])(\p{L})/u',
                static fn(array $m): string => $m[1] . mb_strtoupper($m[2]),
                $lower,
            ) ?? $lower;
        }

        return $s;
    }

    public static function course(string $raw): string
    {
        $s = self::nfc(self::trim($raw));
        $s = preg_replace('/\s+/u', ' ', $s) ?? $s;

        return mb_strtoupper($s);
    }

    public static function validCourse(string $course): bool
    {
        return (bool) preg_match('/^[\p{L}\p{N}][\p{L}\p{N}._\-\/ ]{0,49}$/u', $course);
    }
}
