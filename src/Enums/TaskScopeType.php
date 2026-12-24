<?php

namespace Skrynya\Laravel\BackgroundTasks\Enums;

enum TaskScopeType: string
{
    case Global = 'global';
    case Organization = 'organization';
}
