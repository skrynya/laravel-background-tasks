<?php

namespace Skrynya\Laravel\BackgroundTasks\Enums;

enum TaskTrigger: string
{
    case Manual = 'manual';
    case Scheduled = 'scheduled';
    case Retry = 'retry';
}
