<?php

declare(strict_types=1);

namespace Tests;

use EnrolmentSync\Validation\DateParser;
use EnrolmentSync\Validation\Normaliser;
use EnrolmentSync\Validation\RowValidator;

function validate(array $override): \EnrolmentSync\Validation\ValidatedRow
{
    $cols = explode(',', HEADER);
    $values = explode(',', row($override));

    return (new RowValidator())->validate(array_combine($cols, $values));
}

test('email: lowercased, trimmed, and bad shapes rejected', function () {
    assertSame('john@example.com', Normaliser::email('  John@Example.COM '));
    assertSame(null, Normaliser::email('john@example.com@example.com'));
    assertSame(null, Normaliser::email('john@localhost'));
    assertSame(null, Normaliser::email('a..b@example.com'));
    assertSame(null, Normaliser::email('no-at-sign'));
    assertSame(null, Normaliser::email('sp ace@example.com'));
});

test('names: shouting and lowercase fixed, mixed case and apostrophes respected', function () {
    assertSame("O'Brien", Normaliser::name("O'BRIEN"));
    assertSame('Mary-Jane', Normaliser::name('  mary-jane '));
    assertSame('McDonald', Normaliser::name('McDonald'));
    assertSame('Anne Marie', Normaliser::name("anne \t marie"));
    assertSame('Élodie', Normaliser::name('ÉLODIE'));
    // decomposed e + combining acute is composed to one code point (NFC), then re-cased
    assertSame("\u{00C9}", Normaliser::name("e\u{0301}"));
});

test('dates: local Auckland time converts to UTC (summer and winter offsets)', function () {
    $p = new DateParser();
    assertSame('2026-03-10 20:00:00.000000+00', DateParser::toDb($p->parse('2026-03-11T09:00:00')), 'NZDT is UTC+13');
    assertSame('2026-06-30 21:00:00.000000+00', DateParser::toDb($p->parse('2026-07-01T09:00:00')), 'NZST is UTC+12');
});

test('dates: explicit offsets and Z are honoured', function () {
    $p = new DateParser();
    assertSame('2026-03-11 09:00:00.000000+00', DateParser::toDb($p->parse('2026-03-11T09:00:00Z')));
    assertSame('2026-03-10 20:00:00.000000+00', DateParser::toDb($p->parse('2026-03-11T09:00:00+13:00')));
});

test('dates: impossible dates and the DST gap are rejected, the repeated hour takes the first instant', function () {
    $p = new DateParser();
    assertThrows(\InvalidArgumentException::class, fn() => $p->parse('2026-02-30T09:00:00'));
    assertThrows(\InvalidArgumentException::class, fn() => $p->parse('2026-13-01T09:00:00'));
    assertThrows(\InvalidArgumentException::class, fn() => $p->parse('2026-03-01T25:00:00'));
    assertThrows(\InvalidArgumentException::class, fn() => $p->parse('not a date'));
    assertThrows(\InvalidArgumentException::class, fn() => $p->parse('2026-09-27T02:30:00'), 'does not exist');
    assertSame('2026-04-04 13:30:00.000000+00', DateParser::toDb($p->parse('2026-04-05T02:30:00')));
});

test('validator: each failure maps to its reason code', function () {
    assertSame(null, validate([])->reason);
    assertSame('missing_field', validate(['last_name' => ''])->reason);
    assertSame('missing_field', validate(['email' => ''])->reason);
    assertSame('invalid_email', validate(['email' => 'john@example.com@example.com'])->reason);
    assertSame('bad_date', validate(['starts_at' => '2026-02-30T09:00:00'])->reason);
    assertSame('bad_date', validate(['source_updated_at' => 'yesterday'])->reason);
    assertSame('ends_before_start', validate(['starts_at' => '2026-05-01T09:00:00', 'ends_at' => '2026-04-01T09:00:00'])->reason);
    assertSame('missing_field', validate(['role' => 'principal'])->reason);
});

test('validator: normalises values and equal start/end is allowed', function () {
    $r = validate(['email' => ' A@EXAMPLE.com ', 'course_code' => 'cs101', 'role' => 'Student', 'status' => 'ACTIVE',
        'ends_at' => '2026-03-01T09:00:00']);
    assertSame(null, $r->reason);
    assertSame('a@example.com', $r->email);
    assertSame('CS101', $r->courseCode);
    assertSame('student', $r->role);
    assertSame('active', $r->status);
});

test('validator: failed rows keep their email/course so existing enrolments are not pruned', function () {
    $r = validate(['starts_at' => 'bad']);
    assertSame('a@example.com', $r->email);
    assertSame('CS101', $r->courseCode);
    $r = validate(['email' => 'nope']);
    assertSame(null, $r->email);
});
