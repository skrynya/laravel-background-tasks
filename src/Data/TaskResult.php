<?php

namespace Skrynya\Laravel\BackgroundTasks\Data;

final readonly class TaskResult
{
    /** @param array<string, mixed> $data Explicitly public result; never include credentials or private inputs. */
    public function __construct(public array $data = [], public ?string $message = null) {}
}
