<?php

namespace Skrynya\Laravel\BackgroundTasks\Data;

use InvalidArgumentException;
use Skrynya\Laravel\BackgroundTasks\Enums\TaskScopeType;

final readonly class TaskScope
{
    public function __construct(public TaskScopeType $type, public ?string $id = null)
    {
        if ($type === TaskScopeType::Global && $id !== null) {
            throw new InvalidArgumentException('Global scope cannot have an identifier.');
        }
        if ($type === TaskScopeType::Organization && ($id === null || preg_match('/^[A-Za-z0-9][A-Za-z0-9_-]{0,99}$/D', $id) !== 1)) {
            throw new InvalidArgumentException('Organization scope requires a valid identifier.');
        }
    }

    public static function global(): self
    {
        return new self(TaskScopeType::Global);
    }

    public static function organization(int|string $id): self
    {
        return new self(TaskScopeType::Organization, (string) $id);
    }

    public function databaseId(): string
    {
        return $this->id ?? '';
    }

    public function toArray(): array
    {
        return ['type' => $this->type->value, 'id' => $this->id];
    }
}
