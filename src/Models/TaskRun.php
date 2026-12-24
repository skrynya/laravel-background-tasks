<?php

namespace Skrynya\Laravel\BackgroundTasks\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Skrynya\Laravel\BackgroundTasks\Data\TaskScope;
use Skrynya\Laravel\BackgroundTasks\Enums\TaskScopeType;
use Skrynya\Laravel\BackgroundTasks\Enums\TaskStatus;
use Skrynya\Laravel\BackgroundTasks\Enums\TaskTrigger;
use Skrynya\Laravel\IdGenerator\Contracts\IdGenerator;
use Skrynya\Laravel\JsonExtra\Attributes\ExtraField;
use Skrynya\Laravel\JsonExtra\Concerns\HasExtraData;

/**
 * @property int $id
 * @property string $task_key
 * @property string $name
 * @property string $icon
 * @property string|null $message
 * @property array<string, mixed> $extra
 * @property TaskStatus $status
 * @property TaskTrigger $trigger
 * @property TaskScopeType $scope_type
 * @property string $scope_id
 * @property array<string, mixed> $parameters
 * @property array<string, mixed>|null $result
 */
#[Fillable([
    'task_key', 'name', 'icon', 'scope_type', 'scope_id', 'actor_id',
    'trigger', 'status', 'active_key', 'schedule_key', 'retry_of_id',
    'parameters', 'result', 'message', 'error_code', 'progress_current',
    'progress_total', 'heartbeat_at', 'started_at', 'cancel_requested_at',
    'finished_at', 'duration_ms', 'created_at', 'updated_at',
])]
#[ExtraField('name', cast: 'string')]
#[ExtraField('icon', cast: 'string')]
#[ExtraField('message', cast: 'string')]
final class TaskRun extends Model
{
    use HasExtraData;

    public const string DATABASE_DATE_FORMAT = 'Y-m-d H:i:s.u';

    protected $dateFormat = self::DATABASE_DATE_FORMAT;

    protected $hidden = ['parameters', 'active_key', 'schedule_key'];

    public function getTable(): string
    {
        return (string) config('background_tasks.table');
    }

    public function getIncrementing(): bool
    {
        return config('background_tasks.id_generator') === null;
    }

    protected static function booted(): void
    {
        self::creating(function (self $run): void {
            $generator = config('background_tasks.id_generator');
            if ($generator !== null && $run->getKey() === null) {
                $instance = app($generator);
                if (! $instance instanceof IdGenerator) {
                    throw new \LogicException('Invalid background task ID generator.');
                }
                $run->setAttribute($run->getKeyName(), $instance->next());
            }
        });
    }

    protected function casts(): array
    {
        return [
            'id' => 'integer',
            'retry_of_id' => 'integer',
            'status' => TaskStatus::class,
            'scope_type' => TaskScopeType::class,
            'trigger' => TaskTrigger::class,
            'parameters' => 'encrypted:array',
            'result' => 'array',
            'progress_current' => 'integer',
            'progress_total' => 'integer',
            'duration_ms' => 'integer',
            'heartbeat_at' => 'datetime',
            'started_at' => 'datetime',
            'cancel_requested_at' => 'datetime',
            'finished_at' => 'datetime',
        ];
    }

    public function scopeForScope(Builder $query, TaskScope $scope): Builder
    {
        return $query->where('scope_type', $scope->type->value)->where('scope_id', $scope->databaseId());
    }

    public function taskScope(): TaskScope
    {
        return new TaskScope($this->scope_type, $this->scope_id === '' ? null : $this->scope_id);
    }
}
