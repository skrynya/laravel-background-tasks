# Laravel Background Tasks

[English](README.md) · [OpenAPI](openapi.json)

Універсальний пакет Laravel для фонових задач: ручний запуск і розклад, історія, прогрес, результати, повторний запуск та кооперативне скасування. Не залежить від Inertia, Vue або пакета організацій.

## Встановлення

PHP 8.3+ та Laravel 13. Використовує Laravel Queue, Scheduler, шифрування, Form Schema, JSON Extra та спільний контракт генератора ID. Налаштуйте драйвер черги й постійний воркер; синхронний драйвер виконує задачу в межах запиту.

```bash
composer require skrynya/laravel-background-tasks
php artisan vendor:publish --tag=background-tasks-config
php artisan vendor:publish --tag=background-tasks-lang
php artisan migrate
php artisan queue:work
```

Міграція завантажується автоматично. Назву таблиці та генератор ID задайте **до** її запуску. Переклади можна перевизначити в `lang/vendor/background-tasks/{locale}/messages.php`. Для розшифрування параметрів потрібен `APP_KEY` і, якщо ключ змінювався, попередні ключі Laravel.

Назва, іконка та публічне повідомлення прогресу/результату зберігаються в обов'язковому JSON-об'єкті `extra` за допомогою `skrynya/laravel-json-extra`. Доступ до них: `$run->name`, `$run->icon` і `$run->message`; формат API незмінний. Прогрес і завершення оновлюють лише JSON-шлях повідомлення в тому самому умовному SQL-запиті, що й стан виконання, не перезаписуючи інші метадані. Параметри залишаються окремо зашифрованими; результат, статус і ключі блокувань — окремими колонками. Початкова міграція описує нову схему; для баз, створених із попередніх неопублікованих версій, потрібна окрема міграція зі збереженням даних перед оновленням.

## Опис і реєстрація задачі

```php
use Skrynya\Laravel\BackgroundTasks\Attributes\BackgroundTask;
use Skrynya\Laravel\BackgroundTasks\Contracts\Task;
use Skrynya\Laravel\BackgroundTasks\Data\TaskResult;
use Skrynya\Laravel\BackgroundTasks\Data\TaskScope;
use Skrynya\Laravel\BackgroundTasks\Services\TaskContext;
use Skrynya\Laravel\FormSchema\Attributes\FormField;
use Skrynya\Laravel\FormSchema\Components\Number;

#[BackgroundTask(
    key: 'inventory.recount',
    name: 'tasks.recount.name',
    description: 'tasks.recount.description',
    icon: 'lucide:calculator',
    category: 'inventory',
    schedule: '0 2 * * *',
    permission: 'inventory.recount',
    timeout: 300,
)]
#[FormField('limit', new Number, labelKey: 'tasks.limit', required: true)]
final class RecountInventory implements Task
{
    public function rules(TaskScope $scope): array
    {
        return ['limit' => ['required', 'integer', 'min:1', 'max:1000']];
    }

    public function execute(TaskContext $context, array $parameters): TaskResult
    {
        $limit = (int) $parameters['limit'];

        for ($current = 0; $current < $limit; $current++) {
            $context->checkpoint();
            // Обробка одного обмеженого за обсягом елемента.
            $context->progress($current + 1, $limit);
        }

        return new TaskResult(['processed' => $limit], 'Recount complete.');
    }
}
```

У `config/background_tasks.php`:

```php
'tasks' => [App\Tasks\RecountInventory::class],
'schedule' => [
    'enabled' => true,
    'timezone' => 'Europe/Kyiv',
    'on_one_server' => false,
    'scopes' => null,
    'overrides' => [], // task key => cron, DTSTART + RRULE або null
    'parameters' => ['inventory.recount' => ['limit' => 100]],
    'retention_days' => 30,
    'prune_at' => '02:30',
],
```

Реєструються лише явно дозволені конкретні класи з атрибутом та контрактом `Task`. Дублікати ключів і неправильні вирази розкладу відхиляються. Назва й опис можуть бути ключами перекладу або текстом; іконка, категорія та необов’язковий HEX-колір повертаються через API. `FormField` описує інтерфейс, а не правила валідації. Невідомі параметри верхнього рівня відхиляються; вкладені поля потрібно обмежувати правилами Laravel (наприклад, `array:foo,bar`). Правила та сервіси задачі мають перевіряти приналежність пов’язаних сутностей до переданого scope. Провайдери опцій форми отримують авторизованого користувача та scope.

Додаткові параметри атрибута: `scope` (global за замовчуванням), `manual`, `retryable`, `cancellable`, `allowOverlap` (false), `queue`, `timeout`, `color`. Розклад необов’язковий. Карта overrides у конфігурації дозволяє замінити cron на RRULE або навпаки, чи відключити розклад через null. Якщо визначення видалено з реєстру, історія залишається в БД, але не відображається в API до повторної реєстрації або очищення.

## Календарні розклади (RRULE)

Використовуйте той самий параметр атрибута `schedule` або перевизначення в конфігурації. Cron продовжує працювати без змін. Наприклад, о 09:00 за Києвом останнього буднього дня кожного місяця:

```php
#[BackgroundTask(
    key: 'monthly.report',
    name: 'Monthly report',
    schedule: "DTSTART;TZID=Europe/Kyiv:20270129T090000\nRRULE:FREQ=MONTHLY;BYDAY=MO,TU,WE,TH,FR;BYSETPOS=-1",
)]
```

Або кожного другого понеділка о 09:00 UTC, дванадцять календарних запусків:

```php
'overrides' => [
    'monthly.report' => "DTSTART:20270104T090000Z\nRRULE:FREQ=WEEKLY;INTERVAL=2;BYDAY=MO;COUNT=12",
],
```

- Правило містить два рядки: фіксований `DTSTART`, що відповідає першому повторенню, з явним IANA `TZID` або UTC `Z`, і один `RRULE`. RRULE використовує власний часовий пояс; глобальний пояс розкладу застосовується до cron.
- Частоти: `DAILY`, `WEEKLY`, `MONTHLY`, `YEARLY`; календарні параметри `BYDAY`, `BYMONTHDAY`, `BYMONTH`, `BYSETPOS`, `INTERVAL` та опційно `COUNT` **або** включний UTC `UNTIL`. Для щогодинних/щохвилинних задач використовуйте cron. Секунди — лише нуль, не більше чотирьох комбінацій годин і хвилин на день, інтервал до 100, старт від 1970 року, ліміт count/розгортання — 100 000 повторень. Це обмежена підмножина RFC 5545 для планування задач, не повний iCalendar (без RDATE/EXDATE, локального часу без поясу та подій на весь день).
- Календарні повторення обчислює [php-rrule](https://github.com/rlanvin/php-rrule). Неіснуюча локальна хвилина після вибору повторення пропускається і не враховується в COUNT; якщо локальна хвилина повторюється при переході часу, використовується перша.
- Laravel перевіряє RRULE кожну хвилину з тими самими блокуваннями, скоупами організацій і дедуплікацією в БД за хвилиною UTC. Пропущені через простої повторення автоматично не надолужуються; COUNT рахує календарні повторення, а не успішні виконання.
- API повертає початковий `schedule`, `schedule_type` (`cron`, `rrule` або null) і `next_run_at` (ISO 8601 або null, якщо розклад вимкнений чи вичерпаний). `ScheduleParser::parse($expression)` надає таку ж перевірку й обчислення через контракт `ScheduleExpression`. Розклад задається довіреною конфігурацією застосунку; ці API-роути не редагують розклад.

## Запуск і моніторинг

З довіреного серверного коду:

```php
use Skrynya\Laravel\BackgroundTasks\Data\TaskScope;
use Skrynya\Laravel\BackgroundTasks\Services\TaskDispatcher;

$run = app(TaskDispatcher::class)->dispatch(
    'inventory.recount',
    TaskScope::global(),
    ['limit' => 50],
    actorId: (string) auth()->id(),
);
```

Кожен запуск створює запис історії. У чергу передаються лише ID виконання і таймаут, валідовані параметри шифруються в БД. Постановка в чергу відбувається після коміту транзакції. Воркер атомарно захоплює запис; повторна доставка не запускає його вдруге. За замовчуванням одночасний запуск тієї самої задачі в одному scope блокується унікальним ключем. Розклад дедуплікується за задачею, scope та хвилиною в UTC.

Статуси: `queued`, `running`, `completed`, `failed`, `cancelled`. Для довгої роботи використовуйте обмежені за обсягом одиниці обробки, `checkpoint()` перед незворотними діями, `progress(current, total, message)` або `heartbeat()` між ними. Якщо загальна кількість невідома, передайте `null`. Повідомлення та результат — **публічні підсумки**: не записуйте туди паролі, приватні дані або сирі винятки. Параметри й технічні повідомлення винятків не потрапляють у відповіді API. Після завершення надсилається подія `TaskFinished(runId, status)` для інтеграції сповіщень.

Автоматичного повторного запуску після помилки немає. Ручний повтор створює новий пов’язаний запис і повторно валідує параметри. Таймаут воркера та retry-after/visibility timeout черги налаштовуються так, щоб не відбулася повторна доставка, поки попередній воркер працює. Робіть дії ідемпотентними, де це можливо: гарантувати одноразовість зовнішніх side effects неможливо.

Очікувану задачу можна скасувати атомарно; активна продовжує працювати зі встановленим прапорцем скасування, поки її код не дійде до checkpoint. Якщо робота завершилась раніше, результатом залишається завершення. Вже виконані дії не відкочуються.

Застарілий heartbeat є лише індикатором, а не доказом зупинки воркера. Помилка черги до захоплення запису звільняє очікувану задачу; активний запис не звільняється через неперевірену помилку воркера. Лише після незалежної перевірки, що старий воркер зупинений, довірений серверний код може викликати `TaskRunStore::confirmAbandoned($runId)`; HTTP-методу для цього немає. Автоматичного розблокування та очищення Laravel failed_jobs немає. Очищення історії опційне й видаляє лише старі завершені записи. Використовуйте `schedule:run` через cron або `schedule:work`, не дублюйте задачі в інших розкладах. `on_one_server` вимагає спільного кешу з атомарними блокуваннями.

## Організації та Shortflake

Для задач організації використовуйте `scope: TaskScopeType::Organization` та `TaskScope::organization($id)`. Пакет не залежить від конкретних моделей організацій, таблиць membership чи системи дозволів. Для планового запуску таких задач налаштуйте реалізацію `ScheduledScopes::forTask()`, яка повертає дозволені застосунком scope; без неї автоматичний запуск в організаціях вимкнено. Scope входить до запитів історії, пошуку та ключа блокування.

Для JavaScript-safe Shortflake встановіть генератор і налаштуйте до міграції:

```php
'id_generator' => \Skrynya\Laravel\Shortflake\Identifiers\ShortflakeIdGenerator::class,
```

Використовується спільний контракт `Skrynya\Laravel\IdGenerator\Contracts\IdGenerator`. Якщо `null`, БД використовує звичайний auto-increment bigint. Після міграції змінюйте цей параметр або назву таблиці лише з окремою міграцією застосунку.

## API та авторизація

API **вимкнено за замовчуванням**. Без реалізації `Contracts\TaskAuthorizer` доступ заборонено. Застосунок має перевіряти membership у відповідному scope та дозвіл кожної операції `TaskAction` (View, Run, Retry, Cancel). Визначення задачі надає ключ конкретної операції через `$task->permissionFor($action)`; попередній опційний спільний ключ доступний через `$task->metadata->permission`. Усі операції вимагають View; повтор також Run і Retry. Недоступна задача/запис повертає 404.

```php
'api' => [
    'enabled' => true,
    'prefix' => 'api/background-tasks',
    'domain' => env('API_DOMAIN'),
    'middleware' => ['api', 'auth:sanctum', 'throttle:60,1'],
    'authorizer' => App\Authorization\BackgroundTaskAuthorizer::class,
],
```

Використовуйте guard вашого застосунку; Sanctum наведено як приклад. Для cookie/session застосовуйте відповідні web і CSRF middleware. Domain задається як hostname. API має бути приватним і доступним через HTTPS.

Приклад методу авторизатора:

```php
public function allows(
    \Illuminate\Contracts\Auth\Authenticatable $user,
    \Skrynya\Laravel\BackgroundTasks\Enums\TaskAction $action,
    \Skrynya\Laravel\BackgroundTasks\Data\TaskScope $scope,
    \Skrynya\Laravel\BackgroundTasks\Data\TaskDefinition $task,
): bool {
    // Перевіряйте і membership, і конкретний дозвіл.
    return Gate::forUser($user)->allows(
        'background-tasks.authorize-scope',
        [$scope, $task->permissionFor($action), $action],
    );
}
```

Реалізуйте цей Gate ability у застосунку: він перевіряє membership і переданий дозвіл саме в цьому scope; відсутній ability означає відмову. Для задач організацій недостатньо перевірити глобальний дозвіл. Не довіряйте переданому клієнтом ID організації.

### Опційна інтеграція Laravel Permissions

Встановіть версію [Laravel Permissions](https://packagist.org/packages/skrynya/laravel-permissions) із контрактом `PermissionSource` (2026.12.2 або новішу):

```bash
composer require skrynya/laravel-permissions:^2026.12.2
```

Увімкніть discovery у `config/background_tasks.php`:

```php
'permissions' => [
    'enabled' => true,
    'guard' => 'web',
],
```

Для задачі без явно заданого ключа використовується `background-tasks.{task-key}.{action}` (view, run, retry, cancel). Наявний `permission: 'inventory.recount'` залишається спільним ключем усіх операцій. Окремі операції можна перевизначити:

```php
#[BackgroundTask(
    key: 'inventory.recount',
    name: 'Recount inventory',
    scope: TaskScopeType::Organization,
    permissions: [
        'view' => 'inventory.recount.view',
        'run' => 'inventory.recount.run',
        'retry' => 'inventory.recount.retry',
        'cancel' => 'inventory.recount.cancel',
    ],
)]
```

Пакет автоматично реєструє `BackgroundTaskPermissionSource`, якщо Laravel Permissions підтримує цей контракт. Збираються лише дозволені класами задачі та підтримувані дії, спільний ключ дедуплікується. Для повторного запуску потрібен дозвіл run навіть коли ручні старти вимкнені. Глобальні й організаційні визначення потрапляють у відповідні налаштовані каталоги зі вказаним guard. Їх синхронізує наявна `SyncPermissionsJob` (включно з онбордингом і періодичним розкладом); нові scheduler чи міграція не потрібні. Перед синхронізацією налаштуйте сховища прав. Якщо потрібний контракт відсутній, увімкнення інтеграції зупинить реєстрацію пакета з явною помилкою.

Інтеграція **лише реєструє визначення прав**. Вона не призначає дозволи користувачам, не змінює ролі й не авторизує запити. `TaskAuthorizer` все одно перевіряє membership та право, повернене `permissionFor()`, через систему дозволів застосунку; запис у каталозі сам по собі не дає доступу.

| Метод | Шлях відносно prefix | Призначення |
| --- | --- | --- |
| GET | /tasks | Каталог, останній запуск, дозволені схеми форм і статистика |
| GET | /runs | Історія з пагінацією та фільтрами key, status, page, per_page |
| GET | /runs/{run} | Публічні деталі, прогрес і доступні дії |
| POST | /tasks/{key}/runs | Валідація та постановка в чергу, HTTP 202 |
| POST | /runs/{run}/retry | Окремий повторний запуск, HTTP 202 |
| POST | /runs/{run}/cancel | Скасування очікуваного або запит кооперативного скасування |

У GET задавайте `scope=organization&scope_id=101`; у POST передавайте `{"scope":"organization","scope_id":"101"}` в JSON разом з параметрами для запуску. Глобальний scope за замовчуванням. Ідентифікатор організації — рядок. Фронтенд може показувати іконки та форми з API й опитувати історію, поки задача активна. HTTP 202 означає прийняття запиту, не завершення задачі. Довільні класи/команди та сирі винятки не приймаються і не повертаються. Документація — `openapi.json`.

## Розробка

```bash
composer install
composer test
composer format
```

Pest використовує SQLite в пам’яті. Для PostgreSQL задайте `BACKGROUND_TASKS_TEST_PG_URL` із виділеною базою `background_tasks_test`; тести працюють в ізольованій схемі. CI перевіряє підтримувані комбінації PHP/Laravel і PostgreSQL. Встановлення пакета не змінює записи інших застосунків; міграцію запускає застосунок.
