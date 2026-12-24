<?php

namespace Skrynya\Laravel\BackgroundTasks\Schedules;

use Cron\CronExpression;
use DateTimeImmutable;
use DateTimeInterface;
use Skrynya\Laravel\BackgroundTasks\Contracts\ScheduleExpression;
use Skrynya\Laravel\BackgroundTasks\Enums\ScheduleType;

final readonly class CronSchedule implements ScheduleExpression
{
    private CronExpression $cron;

    public function __construct(string $expression, private string $timezone)
    {
        $this->cron = new CronExpression($expression);
    }

    public function type(): ScheduleType
    {
        return ScheduleType::Cron;
    }

    public function isDue(DateTimeInterface $at): bool
    {
        return $this->cron->isDue(DateTimeImmutable::createFromInterface($at), $this->timezone);
    }

    public function nextAfter(DateTimeInterface $at): ?DateTimeImmutable
    {
        return DateTimeImmutable::createFromInterface($this->cron->getNextRunDate(
            DateTimeImmutable::createFromInterface($at), 0, false, $this->timezone,
        ));
    }
}
