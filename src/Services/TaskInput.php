<?php

namespace Skrynya\Laravel\BackgroundTasks\Services;

use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Skrynya\Laravel\BackgroundTasks\Contracts\Task;
use Skrynya\Laravel\BackgroundTasks\Data\TaskDefinition;
use Skrynya\Laravel\BackgroundTasks\Data\TaskScope;
use Skrynya\Laravel\FormSchema\Enums\FormMode;
use Skrynya\Laravel\FormSchema\FormSchemaBuilder;

final readonly class TaskInput
{
    public function __construct(private FormSchemaBuilder $forms) {}

    /** @param array<string, mixed> $input @return array<string, mixed> */
    public function validate(TaskDefinition $definition, TaskScope $scope, #[\SensitiveParameter] array $input): array
    {
        $rules = $this->task($definition)->rules($scope);
        $allowed = $this->allowedFields($rules);
        foreach (array_keys($input) as $key) {
            if (! is_string($key) || ! in_array($key, $allowed, true)) {
                throw ValidationException::withMessages(['parameters' => __('background-tasks::messages.invalid_input')]);
            }
        }

        return Validator::make($input, $rules)->validate();
    }

    public function form(TaskDefinition $definition, TaskScope $scope, ?object $actor = null): array
    {
        return $this->forms->build(
            $definition->class,
            FormMode::Create,
            $this->allowedFields($this->task($definition)->rules($scope)),
            ['scope' => $scope, 'actor' => $actor],
        )->toArray();
    }

    public function task(TaskDefinition $definition): Task
    {
        return app($definition->class);
    }

    /** @return list<string> */
    private function allowedFields(array $rules): array
    {
        return array_values(array_unique(array_map(
            static fn (string $key): string => explode('.', $key, 2)[0],
            array_keys($rules),
        )));
    }
}
