<?php

declare(strict_types=1);

namespace EnrolmentSync\Validation;

final class RowValidator
{
    public const REQUIRED_COLUMNS = [
        'email', 'first_name', 'last_name', 'course_code', 'role',
        'starts_at', 'ends_at', 'status', 'source_updated_at',
    ];
    public const ROLES = ['student', 'teacher', 'assistant'];
    public const STATUSES = ['active', 'suspended'];

    private readonly DateParser $dates;

    public function __construct(string $timezone = 'Pacific/Auckland')
    {
        $this->dates = new DateParser($timezone);
    }

    /**
     * Checks run in a fixed order and the first failure wins:
     * missing_field, invalid_email, (invalid role/status -> missing_field), bad_date, ends_before_start.
     *
     * @param array<string,string> $record
     */
    public function validate(array $record): ValidatedRow
    {
        $v = static fn(string $k): string => Normaliser::trim($record[$k] ?? '');

        $emailRaw = $v('email');
        $email = $emailRaw === '' ? null : Normaliser::email($emailRaw);
        $course = Normaliser::course($v('course_code'));
        $courseOk = $course !== '' && Normaliser::validCourse($course);
        $first = Normaliser::name($v('first_name'));
        $last = Normaliser::name($v('last_name'));
        $role = strtolower($v('role'));
        $status = strtolower($v('status'));

        // Keys we managed to establish, carried on failure rows.
        $keyEmail = $email;
        $keyCourse = $courseOk ? $course : null;
        $fail = static fn(string $reason, string $detail): ValidatedRow => new ValidatedRow(
            email: $keyEmail,
            courseCode: $keyCourse,
            reason: $reason,
            detail: $detail,
        );

        $missing = [];
        foreach (self::REQUIRED_COLUMNS as $col) {
            $value = match ($col) {
                'first_name' => $first,
                'last_name' => $last,
                'course_code' => $course,
                default => $v($col),
            };
            if ($value === '') {
                $missing[] = $col;
            }
        }
        if ($missing !== []) {
            return $fail('missing_field', 'missing required field(s): ' . implode(', ', $missing));
        }
        if ($email === null) {
            return $fail('invalid_email', sprintf('"%s" is not a valid email address', $emailRaw));
        }
        if (!$courseOk) {
            return $fail('missing_field', sprintf('course_code "%s" is not a valid course code', $course));
        }
        if (mb_strlen($first) > 100 || mb_strlen($last) > 100) {
            return $fail('missing_field', 'first_name/last_name longer than 100 characters');
        }
        if (!in_array($role, self::ROLES, true)) {
            return $fail('missing_field', sprintf('role "%s" must be one of: %s', $v('role'), implode(', ', self::ROLES)));
        }
        if (!in_array($status, self::STATUSES, true)) {
            return $fail('missing_field', sprintf('status "%s" must be one of: %s', $v('status'), implode(', ', self::STATUSES)));
        }

        $parsed = [];
        foreach (['starts_at', 'ends_at', 'source_updated_at'] as $col) {
            try {
                $parsed[$col] = $this->dates->parse($v($col));
            } catch (\InvalidArgumentException $e) {
                return $fail('bad_date', $col . ': ' . $e->getMessage());
            }
        }
        if ($parsed['ends_at'] < $parsed['starts_at']) {
            return $fail('ends_before_start', sprintf('ends_at (%s) is before starts_at (%s)', $v('ends_at'), $v('starts_at')));
        }

        return new ValidatedRow(
            $email,
            $first,
            $last,
            $course,
            $role,
            $status,
            DateParser::toDb($parsed['starts_at']),
            DateParser::toDb($parsed['ends_at']),
            DateParser::toDb($parsed['source_updated_at']),
        );
    }
}
