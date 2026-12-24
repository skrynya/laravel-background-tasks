<?php

namespace Skrynya\Laravel\BackgroundTasks\Services;

use Illuminate\Support\Facades\Log;
use Skrynya\Laravel\BackgroundTasks\Exceptions\TaskCancelledException;
use Throwable;

final readonly class TaskRunner
{
    public function __construct(private TaskRegistry $registry, private TaskInput $input, private TaskRunStore $store) {}

    public function run(int $id): void
    {
        $run = $this->store->claim($id);
        if ($run === null) {
            return;
        }

        try {
            $definition = $this->registry->get($run->task_key, $run->taskScope());
            $parameters = $this->input->validate($definition, $run->taskScope(), $run->parameters);
            $context = new TaskContext($id, $run->taskScope());
            $context->checkpoint();
            $result = $this->input->task($definition)->execute($context, $parameters);
            $this->store->complete($id, $result);
        } catch (TaskCancelledException) {
            $this->store->cancelled($id);
        } catch (Throwable $exception) {
            $this->store->fail($id);
            Log::warning('Background task failed.', ['run_id' => $id, 'exception_type' => $exception::class]);
            // The run is authoritative. Intentionally no automatic retry or raw exception serialization.
        }
    }
}
