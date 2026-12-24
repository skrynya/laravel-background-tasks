<?php

namespace Tests\Fixtures;

use Skrynya\Laravel\BackgroundTasks\Attributes\BackgroundTask;
use Skrynya\Laravel\BackgroundTasks\Contracts\Task;
use Skrynya\Laravel\BackgroundTasks\Data\TaskResult;
use Skrynya\Laravel\BackgroundTasks\Data\TaskScope;
use Skrynya\Laravel\BackgroundTasks\Services\TaskContext;
use Skrynya\Laravel\FormSchema\Attributes\FormField;
use Skrynya\Laravel\FormSchema\Components\Number;
use Skrynya\Laravel\FormSchema\Components\Password;

#[BackgroundTask('example.run', 'Example task', description: 'Example task description', icon: 'database', category: 'maintenance', schedule: '0 2 * * *', permission: 'tasks.example')]
#[FormField('count', new Number, required: true)]
#[FormField('secret', new Password)]
final class ExampleTask implements Task
{
    public function rules(TaskScope $scope): array
    {
        return ['count' => ['required', 'integer', 'min:1', 'max:10'], 'secret' => ['nullable', 'string'], 'fail' => ['sometimes', 'boolean']];
    }

    public function execute(TaskContext $context, array $parameters): TaskResult
    {
        $context->progress(0, $parameters['count'], 'Starting');
        if ($parameters['fail'] ?? false) {
            throw new \RuntimeException('private exception '.$parameters['secret']);
        }
        $context->progress($parameters['count'], $parameters['count']);

        return new TaskResult(['processed' => $parameters['count']], 'Done');
    }
}
