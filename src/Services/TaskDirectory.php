<?php

namespace Skrynya\Laravel\BackgroundTasks\Services;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Builder;
use Skrynya\Laravel\BackgroundTasks\Data\TaskDefinition;
use Skrynya\Laravel\BackgroundTasks\Data\TaskRunView;
use Skrynya\Laravel\BackgroundTasks\Data\TaskScope;
use Skrynya\Laravel\BackgroundTasks\Enums\TaskAction;
use Skrynya\Laravel\BackgroundTasks\Enums\TaskScopeType;
use Skrynya\Laravel\BackgroundTasks\Enums\TaskStatus;
use Skrynya\Laravel\BackgroundTasks\Exceptions\TaskNotFoundException;
use Skrynya\Laravel\BackgroundTasks\Models\TaskRun;

final readonly class TaskDirectory
{
    public function __construct(private TaskRegistry $registry, private TaskAccess $access, private TaskInput $input) {}

    public function catalog(Authenticatable $user, TaskScope $scope): array
    {
        $result = [];
        foreach ($this->visibleDefinitions($user, $scope) as $key => $definition) {
            $metadata = $definition->metadata;
            $latest = TaskRun::query()->forScope($scope)->where('task_key', $key)->orderByDesc('created_at')->orderByDesc('id')->first();
            $canRun = $metadata->manual && $this->access->allows($user, TaskAction::Run, $scope, $definition);
            $nextRun = null;
            if ($definition->schedule !== null && config('background_tasks.schedule.enabled')
                && ($scope->type === TaskScopeType::Global || config('background_tasks.schedule.scopes') !== null)) {
                $nextRun = $definition->scheduleExpression?->nextAfter(now())?->format(DATE_ATOM);
            }

            $result[] = [
                ...$definition->description(),
                'next_run_at' => $nextRun,
                'can_run' => $canRun,
                'form' => $canRun ? $this->input->form($definition, $scope, $user) : null,
                'latest_run' => $latest === null ? null : $this->runView($user, $scope, $definition, $latest),
            ];
        }

        return $result;
    }

    public function history(Authenticatable $user, TaskScope $scope, ?string $key, ?TaskStatus $status, int $perPage): array
    {
        $definitions = $this->visibleDefinitions($user, $scope);
        if ($key !== null && ! isset($definitions[$key])) {
            throw new TaskNotFoundException('Task not found.');
        }

        $query = $this->query($scope, $definitions);
        if ($key !== null) {
            $query->where('task_key', $key);
        }
        if ($status !== null) {
            $query->where('status', $status->value);
        }
        $page = $query->orderByDesc('created_at')->orderByDesc('id')->paginate($perPage);

        return [
            'data' => $page->getCollection()->map(fn (TaskRun $run) => $this->runView($user, $scope, $definitions[$run->task_key], $run))->values()->all(),
            'current_page' => $page->currentPage(),
            'last_page' => $page->lastPage(),
            'per_page' => $page->perPage(),
            'total' => $page->total(),
        ];
    }

    public function find(Authenticatable $user, TaskScope $scope, int $id): TaskRun
    {
        $run = $this->query($scope, $this->visibleDefinitions($user, $scope))->find($id);
        if ($run === null) {
            throw new TaskNotFoundException('Run not found.');
        }

        return $run;
    }

    public function detail(Authenticatable $user, TaskScope $scope, TaskRun $run): array
    {
        if ($run->taskScope() != $scope) {
            throw new TaskNotFoundException('Run not found.');
        }
        $definition = $this->registry->get($run->task_key, $scope);
        $this->access->require($user, TaskAction::View, $scope, $definition);

        return $this->runView($user, $scope, $definition, $run);
    }

    public function stats(Authenticatable $user, TaskScope $scope): array
    {
        $definitions = $this->visibleDefinitions($user, $scope);
        $query = $this->query($scope, $definitions);
        $result = ['tasks' => count($definitions)];
        foreach (TaskStatus::cases() as $status) {
            $result[$status->value] = (clone $query)->where('status', $status->value)->count();
        }

        return $result;
    }

    private function runView(Authenticatable $user, TaskScope $scope, TaskDefinition $definition, TaskRun $run): array
    {
        return [
            ...TaskRunView::make($run),
            'can_retry' => $definition->metadata->retryable && in_array($run->status, [TaskStatus::Failed, TaskStatus::Cancelled], true)
                && $this->access->allows($user, TaskAction::Run, $scope, $definition)
                && $this->access->allows($user, TaskAction::Retry, $scope, $definition),
            'can_cancel' => $definition->metadata->cancellable && ! $run->status->terminal() && $run->cancel_requested_at === null
                && $this->access->allows($user, TaskAction::Cancel, $scope, $definition),
        ];
    }

    /** @return array<string, TaskDefinition> */
    private function visibleDefinitions(Authenticatable $user, TaskScope $scope): array
    {
        return array_filter($this->registry->all(), fn (TaskDefinition $definition) => $this->access->allows($user, TaskAction::View, $scope, $definition));
    }

    private function query(TaskScope $scope, array $definitions): Builder
    {
        return TaskRun::query()->forScope($scope)->whereIn('task_key', array_keys($definitions));
    }
}
