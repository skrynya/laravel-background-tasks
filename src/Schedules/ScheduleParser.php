<?php

namespace Skrynya\Laravel\BackgroundTasks\Schedules;

use Skrynya\Laravel\BackgroundTasks\Contracts\ScheduleExpression;

final class ScheduleParser
{
    public static function parse(?string $expression): ?ScheduleExpression
    {
        if ($expression === null) {
            return null;
        }

        if (str_contains($expression, "\n") || str_starts_with(trim($expression), 'DTSTART') || str_starts_with(trim($expression), 'RRULE:')) {
            return new RRuleSchedule($expression);
        }

        return new CronSchedule($expression, (string) (config('background_tasks.schedule.timezone') ?? config('app.timezone', 'UTC')));
    }
}
