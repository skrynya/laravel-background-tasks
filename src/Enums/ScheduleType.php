<?php

namespace Skrynya\Laravel\BackgroundTasks\Enums;

enum ScheduleType: string
{
    case Cron = 'cron';
    case RRule = 'rrule';
}
