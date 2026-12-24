<?php

namespace Skrynya\Laravel\BackgroundTasks\Enums;

enum TaskAction: string
{
    case View = 'view';
    case Run = 'run';
    case Retry = 'retry';
    case Cancel = 'cancel';
}
