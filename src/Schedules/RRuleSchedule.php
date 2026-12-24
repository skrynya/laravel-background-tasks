<?php

namespace Skrynya\Laravel\BackgroundTasks\Schedules;

use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use InvalidArgumentException;
use RRule\RRule;
use Skrynya\Laravel\BackgroundTasks\Contracts\ScheduleExpression;
use Skrynya\Laravel\BackgroundTasks\Enums\ScheduleType;

final readonly class RRuleSchedule implements ScheduleExpression
{
    private const WALL_FORMAT = 'Ymd\THis';

    private DateTimeZone $zone;

    /** @var array<string, mixed> Floating local calendar expressed in UTC for recurrence expansion. */
    private array $parts;

    private ?int $count;

    private ?DateTimeImmutable $until;

    /** @var list<int> */
    private array $hours;

    /** @var list<int> */
    private array $minutes;

    public function __construct(string $expression)
    {
        if (strlen($expression) > 2048) {
            throw new InvalidArgumentException('RRULE is too long.');
        }
        $lines = preg_split('/\r?\n/', trim($expression));
        if (count($lines) !== 2 || ! preg_match('/^DTSTART(?:(?:;TZID=([A-Za-z0-9_+\/-]+)):([0-9]{8}T[0-9]{4}00)|:([0-9]{8}T[0-9]{4}00)Z)$/D', trim($lines[0]), $start)
            || ! preg_match('/^RRULE:(.+)$/D', trim($lines[1]), $rule)) {
            throw new InvalidArgumentException('Use DTSTART with an explicit TZID or UTC Z, and one RRULE line.');
        }

        $zoneName = $start[1] ?: 'UTC';
        if (! in_array($zoneName, DateTimeZone::listIdentifiers(DateTimeZone::ALL_WITH_BC), true) && $zoneName !== 'UTC') {
            throw new InvalidArgumentException('Invalid DTSTART timezone.');
        }
        $this->zone = new DateTimeZone($zoneName);
        $wall = self::parseWall($start[2] ?: $start[3]);
        if ((int) $wall->format('Y') < 1970 || $this->resolveWall($wall) === null) {
            throw new InvalidArgumentException('DTSTART must be a valid local minute from 1970 onwards.');
        }

        $parts = [];
        foreach (explode(';', strtoupper($rule[1])) as $pair) {
            if (! preg_match('/^([A-Z]+)=([A-Z0-9,+-]+)$/D', $pair, $matches) || array_key_exists($matches[1], $parts)) {
                throw new InvalidArgumentException('Malformed or duplicate RRULE part.');
            }
            $parts[$matches[1]] = $matches[2];
        }
        if (! in_array($parts['FREQ'] ?? null, ['DAILY', 'WEEKLY', 'MONTHLY', 'YEARLY'], true)
            || (isset($parts['BYSECOND']) && $parts['BYSECOND'] !== '0')
            || isset($parts['DTSTART'])
            || (isset($parts['COUNT']) && isset($parts['UNTIL']))) {
            throw new InvalidArgumentException('RRULE supports calendar frequencies, minute precision, and COUNT or UNTIL.');
        }

        $this->count = isset($parts['COUNT']) ? self::positive($parts['COUNT'], 100000) : null;
        $this->until = isset($parts['UNTIL']) ? self::parseUntil($parts['UNTIL']) : null;
        if ($this->until !== null && $this->until < $this->resolveWall($wall)) {
            throw new InvalidArgumentException('UNTIL must not precede DTSTART.');
        }
        if (isset($parts['INTERVAL'])) {
            self::positive($parts['INTERVAL'], 100);
        }
        $this->hours = self::timeValues($parts['BYHOUR'] ?? $wall->format('G'), 23);
        $this->minutes = self::timeValues($parts['BYMINUTE'] ?? (string) (int) $wall->format('i'), 59);
        if (count($this->hours) * count($this->minutes) > 4) {
            throw new InvalidArgumentException('Use at most four times per day in RRULE; use cron for high-frequency tasks.');
        }

        // Expand wall-clock dates in UTC, then resolve them in the real zone. This
        // avoids silently shifting a nonexistent DST minute or counting it toward COUNT.
        unset($parts['COUNT'], $parts['UNTIL']);
        $parts['DTSTART'] = $wall;
        $this->parts = $parts;
        $first = (new RRule($this->parts))->getOccurrences(1)[0] ?? null;
        if ($first === null || $first != $wall) {
            throw new InvalidArgumentException('DTSTART must match the recurrence rule.');
        }
    }

    public function type(): ScheduleType
    {
        return ScheduleType::RRule;
    }

    public function isDue(DateTimeInterface $at): bool
    {
        $minute = DateTimeImmutable::createFromInterface($at)->setTimezone(new DateTimeZone('UTC'));
        $minute = $minute->setTime((int) $minute->format('H'), (int) $minute->format('i'), 0);
        $wall = $minute->setTimezone($this->zone);
        if (! in_array((int) $wall->format('G'), $this->hours, true) || ! in_array((int) $wall->format('i'), $this->minutes, true)) {
            return false;
        }

        return $this->nextOccurrence($minute, true)?->getTimestamp() === $minute->getTimestamp();
    }

    public function nextAfter(DateTimeInterface $at): ?DateTimeImmutable
    {
        return $this->nextOccurrence(DateTimeImmutable::createFromInterface($at), false);
    }

    private function nextOccurrence(DateTimeImmutable $at, bool $inclusive): ?DateTimeImmutable
    {
        if ($this->until !== null && ($at > $this->until || (! $inclusive && $at == $this->until))) {
            return null;
        }

        $count = 0;
        $examined = 0;
        foreach (new RRule($this->parts) as $wall) {
            if (++$examined > 100000) {
                throw new InvalidArgumentException('RRULE expansion exceeded the supported occurrence limit.');
            }
            $instant = $this->resolveWall($wall);
            if ($instant === null) {
                continue;
            }
            if (($this->until !== null && $instant > $this->until) || ($this->count !== null && ++$count > $this->count)) {
                return null;
            }
            if ($instant > $at || ($inclusive && $instant == $at)) {
                return $instant;
            }
        }

        return null;
    }

    /** Skip nonexistent wall minutes; during an overlap choose the first instant. */
    private function resolveWall(DateTimeInterface $wall): ?DateTimeImmutable
    {
        if ($this->zone->getName() === 'UTC') {
            return DateTimeImmutable::createFromInterface($wall);
        }
        $timestamp = $wall->getTimestamp();
        $offsets = array_unique(array_column($this->zone->getTransitions($timestamp - 172800, $timestamp + 172800) ?: [], 'offset'));
        $first = null;
        foreach ($offsets as $offset) {
            $candidate = (new DateTimeImmutable('@'.($timestamp - $offset)))->setTimezone($this->zone);
            if ($candidate->format(self::WALL_FORMAT) === $wall->format(self::WALL_FORMAT) && ($first === null || $candidate < $first)) {
                $first = $candidate;
            }
        }

        return $first;
    }

    private static function parseWall(string $value): DateTimeImmutable
    {
        $parsed = DateTimeImmutable::createFromFormat('!'.self::WALL_FORMAT, $value, new DateTimeZone('UTC'));
        if ($parsed === false || $parsed->format(self::WALL_FORMAT) !== $value) {
            throw new InvalidArgumentException('Invalid RRULE date.');
        }

        return $parsed;
    }

    private static function parseUntil(string $value): DateTimeImmutable
    {
        if (! preg_match('/^[0-9]{8}T[0-9]{6}Z$/D', $value)) {
            throw new InvalidArgumentException('UNTIL must be a UTC date-time.');
        }

        return self::parseWall(substr($value, 0, -1));
    }

    private static function positive(string $value, int $max): int
    {
        $number = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => $max]]);
        if ($number === false) {
            throw new InvalidArgumentException('Invalid RRULE count or interval.');
        }

        return $number;
    }

    /** @return list<int> */
    private static function timeValues(string $value, int $max): array
    {
        $values = [];
        foreach (explode(',', $value) as $part) {
            if (! preg_match('/^[0-9]{1,2}$/D', $part) || (int) $part > $max) {
                throw new InvalidArgumentException('Invalid RRULE hour or minute.');
            }
            $values[] = (int) $part;
        }

        return array_values(array_unique($values));
    }
}
