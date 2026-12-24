<?php

namespace Skrynya\Laravel\BackgroundTasks\Http;

use Closure;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Skrynya\Laravel\BackgroundTasks\Data\TaskScope;
use Skrynya\Laravel\BackgroundTasks\Enums\TaskAction;
use Skrynya\Laravel\BackgroundTasks\Enums\TaskScopeType;
use Skrynya\Laravel\BackgroundTasks\Enums\TaskStatus;
use Skrynya\Laravel\BackgroundTasks\Exceptions\TaskConflictException;
use Skrynya\Laravel\BackgroundTasks\Exceptions\TaskNotFoundException;
use Skrynya\Laravel\BackgroundTasks\Services\TaskAccess;
use Skrynya\Laravel\BackgroundTasks\Services\TaskDirectory;
use Skrynya\Laravel\BackgroundTasks\Services\TaskDispatcher;
use Skrynya\Laravel\BackgroundTasks\Services\TaskRegistry;
use Skrynya\Laravel\BackgroundTasks\Services\TaskRunStore;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

final readonly class TaskController
{
    public function __construct(
        private TaskDirectory $directory,
        private TaskRegistry $registry,
        private TaskAccess $access,
        private TaskDispatcher $dispatcher,
        private TaskRunStore $store,
    ) {}

    public function index(Request $request): JsonResponse
    {
        return $this->respond($request, fn ($user, $scope) => [
            'data' => $this->directory->catalog($user, $scope),
            'stats' => $this->directory->stats($user, $scope),
        ]);
    }

    public function runs(Request $request): JsonResponse
    {
        return $this->respond($request, function ($user, $scope) use ($request): array {
            $data = $request->validate([
                'key' => ['nullable', 'string', 'max:120'],
                'status' => ['nullable', Rule::enum(TaskStatus::class)],
                'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
                'page' => ['nullable', 'integer', 'min:1', 'max:1000000'],
            ]);

            return $this->directory->history($user, $scope, $data['key'] ?? null, isset($data['status']) ? TaskStatus::from($data['status']) : null, (int) ($data['per_page'] ?? 25));
        });
    }

    public function show(Request $request, string $run): JsonResponse
    {
        return $this->respond($request, fn ($user, $scope) => $this->directory->detail($user, $scope, $this->directory->find($user, $scope, $this->runId($run))));
    }

    public function run(Request $request, string $key): JsonResponse
    {
        return $this->respond($request, function ($user, $scope) use ($request, $key): array {
            $definition = $this->registry->get($key, $scope);
            $this->access->require($user, TaskAction::View, $scope, $definition);
            $this->access->require($user, TaskAction::Run, $scope, $definition);
            $data = $request->validate(['parameters' => ['nullable', 'array']]);
            $run = $this->dispatcher->dispatch($key, $scope, $data['parameters'] ?? [], (string) $user->getAuthIdentifier());

            return $this->directory->detail($user, $scope, $run->refresh());
        }, Response::HTTP_ACCEPTED);
    }

    public function retry(Request $request, string $run): JsonResponse
    {
        return $this->respond($request, function ($user, $scope) use ($run): array {
            $record = $this->directory->find($user, $scope, $this->runId($run));
            $definition = $this->registry->get($record->task_key, $scope);
            $this->access->require($user, TaskAction::Run, $scope, $definition);
            $this->access->require($user, TaskAction::Retry, $scope, $definition);
            $retry = $this->dispatcher->retry($record, (string) $user->getAuthIdentifier());

            return $this->directory->detail($user, $scope, $retry->refresh());
        }, Response::HTTP_ACCEPTED);
    }

    public function cancel(Request $request, string $run): JsonResponse
    {
        return $this->respond($request, function ($user, $scope) use ($run): array {
            $record = $this->directory->find($user, $scope, $this->runId($run));
            $definition = $this->registry->get($record->task_key, $scope);
            $this->access->require($user, TaskAction::Cancel, $scope, $definition);
            if (! $definition->metadata->cancellable) {
                throw new TaskConflictException('Task does not support cancellation.');
            }

            return $this->directory->detail($user, $scope, $this->store->requestCancellation($record));
        });
    }

    private function runId(string $value): int
    {
        $id = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($id === false) {
            throw new TaskNotFoundException('Run not found.');
        }

        return $id;
    }

    private function respond(Request $request, Closure $operation, int $status = Response::HTTP_OK): JsonResponse
    {
        $user = $request->user();
        if (! $user instanceof Authenticatable) {
            return $this->error('unauthenticated', Response::HTTP_UNAUTHORIZED);
        }

        try {
            $data = $request->validate([
                'scope' => ['nullable', Rule::enum(TaskScopeType::class)],
                'scope_id' => ['nullable', 'string', 'max:100'],
            ]);
            try {
                $scope = new TaskScope(TaskScopeType::from($data['scope'] ?? 'global'), $data['scope_id'] ?? null);
            } catch (InvalidArgumentException) {
                throw ValidationException::withMessages(['scope' => __('background-tasks::messages.invalid_input')]);
            }

            return response()->json($operation($user, $scope), $status)->header('Cache-Control', 'no-store');
        } catch (ValidationException $exception) {
            return response()->json([
                'code' => 'validation_failed',
                'message' => __('background-tasks::messages.invalid_input'),
                'errors' => array_fill_keys(array_keys($exception->errors()), [__('background-tasks::messages.invalid_input')]),
            ], Response::HTTP_UNPROCESSABLE_ENTITY)->header('Cache-Control', 'no-store');
        } catch (TaskNotFoundException) {
            return $this->error('not_found', Response::HTTP_NOT_FOUND);
        } catch (TaskConflictException) {
            return $this->error('conflict', Response::HTTP_CONFLICT);
        } catch (Throwable $exception) {
            Log::warning('Background tasks API failed.', ['exception_type' => $exception::class]);

            return $this->error('unavailable', Response::HTTP_SERVICE_UNAVAILABLE);
        }
    }

    private function error(string $code, int $status): JsonResponse
    {
        return response()->json(['code' => $code, 'message' => __('background-tasks::messages.'.$code)], $status)->header('Cache-Control', 'no-store');
    }
}
