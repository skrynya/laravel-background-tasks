<?php

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Bus;
use Skrynya\Laravel\BackgroundTasks\Data\TaskScope;
use Skrynya\Laravel\BackgroundTasks\Enums\ScheduleType;
use Skrynya\Laravel\BackgroundTasks\Exceptions\InvalidTaskDefinitionException;
use Skrynya\Laravel\BackgroundTasks\Exceptions\TaskConflictException;
use Skrynya\Laravel\BackgroundTasks\Jobs\RunBackgroundTask;
use Skrynya\Laravel\BackgroundTasks\Models\TaskRun;
use Skrynya\Laravel\BackgroundTasks\Schedules\RRuleSchedule;
use Skrynya\Laravel\BackgroundTasks\Services\TaskDispatcher;
use Skrynya\Laravel\BackgroundTasks\Services\TaskRegistry;
use Skrynya\Laravel\BackgroundTasks\Services\TaskScheduleRegistrar;
use Tests\Fixtures\ExampleScopes;
use Tests\Fixtures\RRuleTask;

const LAST_WEEKDAY = "DTSTART;TZID=Europe/Kyiv:20270129T090000\nRRULE:FREQ=MONTHLY;BYDAY=MO,TU,WE,TH,FR;BYSETPOS=-1";

it('resolves last weekdays and preserves local time after a DST change', function () {
    $schedule = new RRuleSchedule(LAST_WEEKDAY);
    expect($schedule->type())->toBe(ScheduleType::RRule)
        ->and($schedule->nextAfter(new DateTimeImmutable('2027-01-29T07:00:00Z'))?->format(DATE_ATOM))->toBe('2027-02-26T09:00:00+02:00')
        ->and($schedule->nextAfter(new DateTimeImmutable('2027-02-26T07:00:00Z'))?->format(DATE_ATOM))->toBe('2027-03-31T09:00:00+03:00')
        ->and($schedule->isDue(new DateTimeImmutable('2027-03-31T06:00:59Z')))->toBeTrue()
        ->and($schedule->isDue(new DateTimeImmutable('2027-03-30T06:00:00Z')))->toBeFalse()
        ->and($schedule->isDue(new DateTimeImmutable('2027-03-31T07:00:00Z')))->toBeFalse();
});

it('supports an anchored biweekly calendar with an inclusive UTC UNTIL', function () {
    $schedule = new RRuleSchedule("DTSTART:20270104T090000Z\nRRULE:FREQ=WEEKLY;INTERVAL=2;BYDAY=MO;UNTIL=20270118T090000Z");
    expect($schedule->nextAfter(new DateTimeImmutable('2027-01-01T00:00:00Z'))?->format(DATE_ATOM))->toBe('2027-01-04T09:00:00+00:00')
        ->and($schedule->isDue(new DateTimeImmutable('2027-01-11T09:00:00Z')))->toBeFalse()
        ->and($schedule->isDue(new DateTimeImmutable('2027-01-18T09:00:00Z')))->toBeTrue()
        ->and($schedule->nextAfter(new DateTimeImmutable('2027-01-18T09:00:00Z')))->toBeNull();
});

it('skips nonexistent DST minutes without consuming COUNT', function () {
    $schedule = new RRuleSchedule("DTSTART;TZID=Europe/Berlin:20270327T023000\nRRULE:FREQ=DAILY;COUNT=3");
    expect($schedule->nextAfter(new DateTimeImmutable('2027-03-27T01:30:00Z'))?->format(DATE_ATOM))->toBe('2027-03-29T02:30:00+02:00')
        ->and($schedule->isDue(new DateTimeImmutable('2027-03-28T01:30:00Z')))->toBeFalse()
        ->and($schedule->isDue(new DateTimeImmutable('2027-03-30T00:30:00Z')))->toBeTrue()
        ->and($schedule->nextAfter(new DateTimeImmutable('2027-03-30T00:30:00Z')))->toBeNull();
});

it('chooses only the first of two ambiguous local DST minutes', function () {
    $schedule = new RRuleSchedule("DTSTART;TZID=Europe/Berlin:20271030T023000\nRRULE:FREQ=DAILY;COUNT=3");
    expect($schedule->isDue(new DateTimeImmutable('2027-10-31T00:30:00Z')))->toBeTrue()
        ->and($schedule->isDue(new DateTimeImmutable('2027-10-31T01:30:00Z')))->toBeFalse()
        ->and($schedule->nextAfter(new DateTimeImmutable('2027-10-31T00:30:00Z'))?->format(DATE_ATOM))->toBe('2027-11-01T02:30:00+01:00');
});

it('handles a finite rule with several times per day', function () {
    $schedule = new RRuleSchedule("DTSTART:20270101T090000Z\nRRULE:FREQ=DAILY;BYHOUR=9,17;COUNT=3");
    expect($schedule->nextAfter(new DateTimeImmutable('2027-01-01T09:00:00Z'))?->format(DATE_ATOM))->toBe('2027-01-01T17:00:00+00:00')
        ->and($schedule->isDue(new DateTimeImmutable('2027-01-02T09:00:00Z')))->toBeTrue()
        ->and($schedule->isDue(new DateTimeImmutable('2027-01-02T17:00:00Z')))->toBeFalse();
});

it('rejects ambiguous, unsupported and malformed RRULE definitions', function (string $invalid) {
    config(['background_tasks.schedule.overrides' => ['example.run' => $invalid]]);
    expect(fn () => (new TaskRegistry)->all())->toThrow(InvalidTaskDefinitionException::class);
})->with([
    'missing start' => 'RRULE:FREQ=DAILY',
    'floating start' => "DTSTART:20270101T090000\nRRULE:FREQ=DAILY",
    'seconds' => "DTSTART:20270101T090001Z\nRRULE:FREQ=DAILY",
    'impossible date' => "DTSTART:20270230T090000Z\nRRULE:FREQ=DAILY",
    'unknown timezone' => "DTSTART;TZID=Europe/NotAZone:20270101T090000\nRRULE:FREQ=DAILY",
    'nonexistent start' => "DTSTART;TZID=Europe/Berlin:20270328T023000\nRRULE:FREQ=DAILY",
    'secondly' => "DTSTART:20270101T090000Z\nRRULE:FREQ=SECONDLY",
    'bysecond' => "DTSTART:20270101T090000Z\nRRULE:FREQ=DAILY;BYSECOND=0,30",
    'duplicate' => "DTSTART:20270101T090000Z\nRRULE:FREQ=DAILY;FREQ=WEEKLY",
    'count and until' => "DTSTART:20270101T090000Z\nRRULE:FREQ=DAILY;COUNT=1;UNTIL=20270102T090000Z",
    'local until' => "DTSTART:20270101T090000Z\nRRULE:FREQ=DAILY;UNTIL=20270102T090000",
    'bad count' => "DTSTART:20270101T090000Z\nRRULE:FREQ=DAILY;COUNT=0",
    'unmatched start' => "DTSTART:20270101T090000Z\nRRULE:FREQ=WEEKLY;BYDAY=MO",
    'unsupported rule' => "DTSTART:20270101T090000Z\nRRULE:FREQ=DAILY;BYFOO=1",
    'extra rule' => "DTSTART:20270101T090000Z\nRRULE:FREQ=DAILY\nRRULE:FREQ=WEEKLY",
    'too many hours' => "DTSTART:20270101T090000Z\nRRULE:FREQ=DAILY;BYHOUR=9,10,11,12,13",
]);

it('integrates RRULE overrides with scheduler filters, API preview and UTC minute deduplication', function () {
    Bus::fake();
    config([
        'background_tasks.schedule.enabled' => true,
        'background_tasks.schedule.timezone' => 'America/New_York', // RRULE has its own timezone.
        'background_tasks.schedule.overrides' => ['example.run' => LAST_WEEKDAY, 'org.run' => null],
        'background_tasks.schedule.parameters' => ['example.run' => ['count' => 1]],
    ]);
    $this->travelTo(Carbon::parse('2027-01-29T06:59:59Z'));

    $this->actingAs(actor(1))->getJson('/api/background-tasks/tasks')
        ->assertOk()->assertJsonPath('data.0.schedule', LAST_WEEKDAY)
        ->assertJsonPath('data.0.schedule_type', 'rrule')
        ->assertJsonPath('data.0.next_run_at', '2027-01-29T09:00:00+02:00');
    $schedule = new Schedule;
    app(TaskScheduleRegistrar::class)->register($schedule);
    $event = $schedule->events()[0];
    expect($event->expression)->toBe('* * * * *')
        ->and($event->filtersPass(app()))->toBeFalse();
    $definition = app(TaskRegistry::class)->get('example.run', TaskScope::global());
    app(TaskScheduleRegistrar::class)->dispatch($definition);
    expect(TaskRun::count())->toBe(0);
    expect(fn () => app(TaskDispatcher::class)->scheduled('example.run', TaskScope::global(), ['count' => 1]))->toThrow(TaskConflictException::class);

    $this->travelTo(Carbon::parse('2027-01-29T07:00:15Z'));
    expect($event->filtersPass(app()))->toBeTrue();
    $event->run(app());
    $event->run(app());
    expect(TaskRun::count())->toBe(1);
    Bus::assertDispatchedTimes(RunBackgroundTask::class, 1);
    $this->actingAs(actor(1))->getJson('/api/background-tasks/tasks')
        ->assertOk()->assertJsonPath('data.0.next_run_at', '2027-02-26T09:00:00+02:00');

    $this->travelTo(Carbon::parse('2027-01-29T07:01:00Z'));
    expect($event->filtersPass(app()))->toBeFalse();
    $event->run(app()); // callback itself refuses to dispatch outside its due minute.
    expect(TaskRun::count())->toBe(1);
    $this->travelBack();
});

it('keeps cron previews unchanged and supports clearing an RRULE override', function () {
    config(['background_tasks.schedule.enabled' => true, 'background_tasks.schedule.timezone' => 'UTC']);
    $this->travelTo(Carbon::parse('2027-01-01T01:00:00Z'));
    $this->actingAs(actor(1))->getJson('/api/background-tasks/tasks')->assertOk()
        ->assertJsonPath('data.0.schedule_type', 'cron')
        ->assertJsonPath('data.0.next_run_at', '2027-01-01T02:00:00+00:00');
    config(['background_tasks.schedule.overrides' => ['example.run' => null]]);
    $definition = (new TaskRegistry)->get('example.run', TaskScope::global());
    expect($definition->description()['schedule_type'])->toBeNull();
    $this->travelBack();
});

it('supports the RRULE attribute directly, exhausted API previews and overriding with cron', function () {
    config(['background_tasks.tasks' => [RRuleTask::class], 'background_tasks.schedule.enabled' => true]);
    $this->travelTo(Carbon::parse('2027-01-02T09:00:00Z'));
    $this->actingAs(actor(1))->getJson('/api/background-tasks/tasks')->assertOk()
        ->assertJsonPath('data.0.schedule_type', 'rrule')->assertJsonPath('data.0.next_run_at', null);
    config(['background_tasks.schedule.overrides' => ['calendar.run' => '0 9 * * *']]);
    $definition = (new TaskRegistry)->get('calendar.run', TaskScope::global());
    expect($definition->description()['schedule_type'])->toBe('cron')
        ->and($definition->schedule)->toBe('0 9 * * *');
    $this->travelBack();
});

it('deduplicates an RRULE occurrence independently for organization scopes', function () {
    Bus::fake();
    config([
        'background_tasks.schedule.enabled' => true,
        'background_tasks.schedule.scopes' => ExampleScopes::class,
        'background_tasks.schedule.overrides' => ['example.run' => null, 'org.run' => LAST_WEEKDAY],
    ]);
    $this->travelTo(Carbon::parse('2027-01-29T07:00:45Z'));
    $schedule = new Schedule;
    app(TaskScheduleRegistrar::class)->register($schedule);
    expect($schedule->events())->toHaveCount(1);
    $event = $schedule->events()[0];
    expect($event->filtersPass(app()))->toBeTrue();
    $event->run(app());
    $event->run(app());
    expect(TaskRun::query()->pluck('scope_id')->sort()->values()->all())->toBe(['101', '102'])
        ->and(TaskRun::query()->pluck('schedule_key')->unique()->count())->toBe(2);
    Bus::assertDispatchedTimes(RunBackgroundTask::class, 2);
    $this->travelBack();
});
