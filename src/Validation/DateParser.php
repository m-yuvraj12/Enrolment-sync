<?php

declare(strict_types=1);

namespace EnrolmentSync\Validation;

/**
 * Parses ISO-8601 timestamps from the SIS.
 *
 * Without an offset the value is local institution time (Pacific/Auckland) and is converted to UTC.
 * An explicit offset or Z is honoured, because some exporting systems send them.
 * Nonexistent local times (the spring-forward gap) and impossible dates are rejected;
 * ambiguous local times (the autumn repeat hour) resolve to the first occurrence.
 */
final class DateParser
{
    private const PATTERN = '/^(\d{4})-(\d{2})-(\d{2})(?:[T ](\d{2}):(\d{2})(?::(\d{2})(?:[.,](\d{1,6}))?)?)?\s*(Z|[+-]\d{2}:?\d{2})?$/i';

    private \DateTimeZone $local;
    private \DateTimeZone $utc;

    public function __construct(string $timezone = 'Pacific/Auckland')
    {
        $this->local = new \DateTimeZone($timezone);
        $this->utc = new \DateTimeZone('UTC');
    }

    /** @throws \InvalidArgumentException with a human readable reason */
    public function parse(string $value): \DateTimeImmutable
    {
        if (!preg_match(self::PATTERN, $value, $m)) {
            throw new \InvalidArgumentException(sprintf('"%s" is not an ISO-8601 date/time', $value));
        }
        [$y, $mo, $d] = [(int) $m[1], (int) $m[2], (int) $m[3]];
        $h = (int) ($m[4] ?? 0);
        $mi = (int) ($m[5] ?? 0);
        $s = (int) ($m[6] ?? 0);
        $frac = isset($m[7]) && $m[7] !== '' ? str_pad($m[7], 6, '0') : '000000';
        $offset = $m[8] ?? '';

        if ($y < 1900 || $y > 2100 || !checkdate($mo, $d, $y) || $h > 23 || $mi > 59 || $s > 59) {
            throw new \InvalidArgumentException(sprintf('"%s" is not a real calendar date/time', $value));
        }
        if ($offset !== '' && !isset($m[4])) {
            throw new \InvalidArgumentException(sprintf('"%s" has an offset but no time', $value));
        }

        $wall = sprintf('%04d-%02d-%02d %02d:%02d:%02d', $y, $mo, $d, $h, $mi, $s);

        if ($offset !== '') {
            $tz = strtoupper($offset) === 'Z' ? $this->utc : new \DateTimeZone(strlen($offset) === 5 ? substr($offset, 0, 3) . ':' . substr($offset, 3) : $offset);
            $dt = new \DateTimeImmutable($wall . '.' . $frac, $tz);
        } else {
            $dt = new \DateTimeImmutable($wall . '.' . $frac, $this->local);
            if ($dt->format('Y-m-d H:i:s') !== $wall) {
                throw new \InvalidArgumentException(sprintf(
                    '"%s" does not exist in %s (clocks skip this hour)',
                    $value,
                    $this->local->getName(),
                ));
            }
            // Repeated hour at the end of daylight saving: PHP's pick is version dependent, so choose the earliest instant ourselves.
            foreach ([-3600, 3600] as $shift) {
                $alt = $dt->setTimestamp($dt->getTimestamp() + $shift);
                if ($alt->format('Y-m-d H:i:s') === $wall && $alt < $dt) {
                    $dt = $alt;
                }
            }
        }

        return $dt->setTimezone($this->utc);
    }

    /** Format for binding to a timestamptz column. */
    public static function toDb(\DateTimeImmutable $dt): string
    {
        return $dt->format('Y-m-d H:i:s.u') . '+00';
    }
}
