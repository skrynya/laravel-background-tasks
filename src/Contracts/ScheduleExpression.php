<?php

namespace Skrynya\Laravel\BackgroundTasks\Contracts;

use DateTimeImmutable;
use DateTimeInterface;
use Skrynya\Laravel\BackgroundTasks\Enums\ScheduleType;

interface ScheduleExpression
{
    public function type(): ScheduleType;

    public function isDue(DateTimeInterface $at): bool;

    /** The first occurrence strictly after the supplied instant, or null if exhausted. */
    public function nextAfter(DateTimeInterface $at): ?DateTimeImmutable;
}
