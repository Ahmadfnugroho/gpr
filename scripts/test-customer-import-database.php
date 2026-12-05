<?php

// Run: php scripts/test-customer-import-database.php. No application bootstrap or .env.
require dirname(__DIR__) . '/vendor/autoload.php';

use App\Filament\Imports\CustomerImporter;
use App\Models\Customer;
use App\Models\CustomerPhoneNumber;
use Filament\Actions\Imports\Exceptions\RowImportFailedException;
use Filament\Actions\Imports\Models\Import;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Facade;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;

$app = new Illuminate\Foundation\Application(dirname(__DIR__));
$app->instance('env', 'testing');
$app->instance('config', new Illuminate\Config\Repository([
    'database' => [
        'default' => 'sqlite',
        'connections' => ['sqlite' => [
            'driver' => 'sqlite', 'database' => ':memory:',
            'prefix' => '', 'foreign_key_constraints' => true,
        ]],
    ],
    'queue' => ['default' => 'sync', 'connections' => ['sync' => ['driver' => 'sync']]],
    'cache' => ['default' => 'array', 'stores' => ['array' => ['driver' => 'array']]],
    'auth' => ['defaults' => ['guard' => 'test'], 'guards' => ['test' => ['driver' => 'test']]],
    // ponytail: activity logging excluded; register its provider/schema for audit-log coverage.
    'activitylog' => ['enabled' => false],
]));
Facade::setFacadeApplication($app);
foreach ([
    Illuminate\Filesystem\FilesystemServiceProvider::class,
    Illuminate\Translation\TranslationServiceProvider::class,
    Illuminate\Validation\ValidationServiceProvider::class,
    Illuminate\Database\DatabaseServiceProvider::class,
    Illuminate\Auth\AuthServiceProvider::class,
    Illuminate\Cache\CacheServiceProvider::class,
    Illuminate\Bus\BusServiceProvider::class,
    Illuminate\Queue\QueueServiceProvider::class,
] as $provider) {
    $app->register($provider);
}
Http::preventStrayRequests();
Http::fake(function () {
    throw new RuntimeException('HTTP is forbidden in this regression');
});
Mail::swap(new Illuminate\Support\Testing\Fakes\MailFake(new Illuminate\Mail\MailManager($app)));
Notification::swap(new Illuminate\Support\Testing\Fakes\NotificationFake());
$app->boot();

function checkDatabaseImport($condition, $message) {
    if (! $condition) throw new RuntimeException($message);
}

checkDatabaseImport(DB::connection()->getDatabaseName() === ':memory:', 'Only in-memory SQLite allowed');
(require dirname(__DIR__) . '/database/migrations/2024_12_23_093300_create_customer_tables.php')->up();

function importSnapshot() {
    return [
        DB::table('customers')->orderBy('id')->get()->toJson(),
        DB::table('customer_phone_numbers')->orderBy('id')->get()->toJson(),
    ];
}

$passed = 0;
foreach (['missing' => [], 'off' => ['updateExisting' => false], 'on' => ['updateExisting' => true]] as $label => $options) {
    foreach (['new', 'email', 'phone', 'invalid', 'invalid_existing'] as $match) {
        CustomerPhoneNumber::query()->delete();
        Customer::query()->delete();
        $existing = Customer::create(['name' => 'Original', 'email' => 'original@example.test']);
        $existing->customerPhoneNumbers()->createMany([
            ['phone_number' => '628000000001'], ['phone_number' => '628000000002'],
        ]);
        $before = importSnapshot();
        $original = $existing->fresh()->getAttributes();
        $originalPhones = $existing->customerPhoneNumbers()->orderBy('id')->get()->toJson();
        $data = [
            'name' => 'Imported',
            'email' => in_array($match, ['email', 'invalid_existing'], true) ? 'original@example.test' : 'new@example.test',
            'phone_number_1' => $match === 'phone' ? '628000000001' : '628000000003',
            'phone_number_2' => '628000000004',
            'gender' => 'p',
        ];
        $invalid = in_array($match, ['invalid', 'invalid_existing'], true);
        if ($invalid) $data['name'] = '';
        $blocked = in_array($match, ['email', 'phone', 'invalid_existing'], true) && ! ($options['updateExisting'] ?? false);
        $importer = new CustomerImporter(new Import(), array_combine(array_keys($data), array_keys($data)), $options);
        DB::connection()->enableQueryLog();
        DB::connection()->flushQueryLog();
        try {
            $importer($data);
            checkDatabaseImport(! $blocked && ! $invalid, 'Expected row rejection');
        } catch (RowImportFailedException $e) {
            checkDatabaseImport($blocked, 'Unexpected duplicate rejection');
        } catch (ValidationException $e) {
            checkDatabaseImport($invalid && ! $blocked, 'Unexpected validation failure');
            checkDatabaseImport(isset($e->errors()['name']), 'Expected name validation failure');
        }
        $queries = DB::connection()->getQueryLog();
        DB::connection()->disableQueryLog();
        if ($blocked || $invalid) {
            checkDatabaseImport(importSnapshot() === $before, 'Rejected row changed persisted data');
            foreach ($queries as $query) {
                checkDatabaseImport(! preg_match('/^\s*(insert|update|delete|replace)\b/i', $query['query']), 'Rejected row issued a write');
            }
        } else {
            $record = Customer::findOrFail($importer->getRecord()->getKey());
            checkDatabaseImport($record->name === 'Imported' && $record->gender === 'female' && $record->status === 'active', 'Persisted hooks/fields incorrect');
            checkDatabaseImport($record->email === $data['email'], 'Email not persisted');
            checkDatabaseImport(($record->getKey() === $existing->getKey()) === ($match !== 'new'), 'Wrong customer persisted');
            checkDatabaseImport(Customer::count() === ($match === 'new' ? 2 : 1), 'Unexpected customer count');
            $phones = $record->customerPhoneNumbers()->orderBy('id')->get();
            checkDatabaseImport($phones->pluck('phone_number')->all() === [$data['phone_number_1'], $data['phone_number_2']], 'Phone replacement not persisted');
            checkDatabaseImport($phones->every(fn ($phone) => $phone instanceof CustomerPhoneNumber && $phone->customer_id === $record->getKey()), 'Incorrect phone model/foreign key');
            checkDatabaseImport(CustomerPhoneNumber::count() === ($match === 'new' ? 4 : 2), 'Unexpected phone count');
            if ($match === 'new') {
                checkDatabaseImport($existing->fresh()->getAttributes() === $original, 'Create changed existing customer');
                checkDatabaseImport($existing->customerPhoneNumbers()->orderBy('id')->get()->toJson() === $originalPhones, 'Create changed existing phones');
            }
        }
        echo "PASS: {$label}/{$match}\n";
        ++$passed;
    }
}
$gate = new Illuminate\Auth\Access\Gate($app, fn () => new App\Models\User());
$app->instance(Illuminate\Contracts\Auth\Access\Gate::class, $gate);
// ponytail: policy decisions excluded; this gate covers service persistence and workbook contracts.
$gate->before(fn () => true);
$service = new App\Services\CustomerImportExportService();
$paths = [];
try {
    CustomerPhoneNumber::query()->delete();
    Customer::query()->delete();
    $fixture = [
        'name' => 'Roundtrip fixture', 'email' => 'roundtrip@example.test',
        'gender' => 'female', 'status' => 'active', 'address' => 'Fixture address',
        'job' => 'Tester', 'office_address' => 'Fixture office', 'instagram_username' => 'fixture',
        'emergency_contact_name' => 'Fixture contact', 'emergency_contact_number' => '080000000003',
        'source_info' => 'Regression',
    ];
    $customer = Customer::create($fixture);
    $phones = ['080000000001', '080000000002'];
    $customer->customerPhoneNumbers()->createMany(array_map(fn ($phone) => ['phone_number' => $phone], $phones));
    $other = Customer::create(['name' => 'Unselected', 'email' => 'other@example.test']);
    $other->customerPhoneNumbers()->create(['phone_number' => '080000000004']);
    foreach (['selected' => [$customer->id], 'all' => null, 'empty' => []] as $label => $ids) {
        $paths[$label] = $service->exportCustomers($ids);
        $book = PhpOffice\PhpSpreadsheet\IOFactory::load($paths[$label]);
        try {
            $sheet = $book->getActiveSheet();
            $rows = $sheet->toArray(null, false, false, false);
            checkDatabaseImport(array_shift($rows) === $service->headers(), 'Workbook headers mismatch');
            checkDatabaseImport(count($rows) === ['selected' => 1, 'all' => 2, 'empty' => 0][$label], 'Export selection mismatch');
            if ($label === 'selected') {
                checkDatabaseImport($rows[0][0] === $fixture['name'], 'Wrong selected customer');
                checkDatabaseImport($sheet->getCell('C2')->getDataType() === 's' && $rows[0][2] === $phones[0] && $rows[0][3] === $phones[1], 'Leading-zero workbook phones lost');
            }
        } finally {
            $book->disconnectWorksheets();
        }
        echo "PASS: service export/{$label}\n";
    }
    CustomerPhoneNumber::query()->delete();
    Customer::query()->delete();
    $upload = new Illuminate\Http\UploadedFile($paths['selected'], 'customers.xlsx', null, null, true);
    checkDatabaseImport($service->validateFileStructure($upload)['total_rows'] === 1, 'Actual workbook unreadable');
    $expected = ['total' => 1, 'success' => 1, 'updated' => 0, 'failed' => 0, 'errors' => []];
    checkDatabaseImport($service->importCustomers($upload) === $expected, 'Service workbook create failed');
    $imported = Customer::sole();
    checkDatabaseImport($imported->only(array_keys($fixture)) === $fixture, 'Roundtrip profile mismatch');
    checkDatabaseImport($imported->customerPhoneNumbers->pluck('phone_number')->all() === $phones, 'Roundtrip DB phones mismatch');
    checkDatabaseImport(CustomerPhoneNumber::count() === 2, 'Roundtrip phone count mismatch');
    echo "PASS: service XLSX/SQLite roundtrip, profile and leading-zero phones\n";
    foreach (['email', 'phone'] as $match) {
        $imported->update(['name' => 'Changed', 'email' => $match === 'email' ? $fixture['email'] : 'changed@example.test']);
        $before = importSnapshot();
        $result = $service->importCustomers($upload, false);
        checkDatabaseImport($result['total'] === 1 && $result['failed'] === 1 && $result['success'] === 0 && $result['updated'] === 0 && count($result['errors']) === 1, 'Duplicate off result mismatch');
        checkDatabaseImport(importSnapshot() === $before, 'Duplicate off changed database');
        echo "PASS: service duplicate/{$match}/off unchanged\n";
        $result = $service->importCustomers($upload, true);
        checkDatabaseImport($result === array_replace($expected, ['success' => 0, 'updated' => 1]), 'Duplicate on result mismatch: ' . json_encode($result));
        checkDatabaseImport(Customer::count() === 1 && Customer::sole()->id === $imported->id, 'Update created another customer');
        checkDatabaseImport($imported->fresh()->only(array_keys($fixture)) === $fixture, 'Update profile mismatch');
        checkDatabaseImport(CustomerPhoneNumber::count() === 2 && $imported->customerPhoneNumbers()->orderBy('id')->pluck('phone_number')->all() === $phones, 'Update phone replacement mismatch');
        echo "PASS: service duplicate/{$match}/on persisted\n";
    }
} finally {
    foreach ($paths as $path) {
        if (is_file($path)) unlink($path);
        checkDatabaseImport(!file_exists($path), 'Temporary workbook not removed');
    }
}
echo "PASS: temporary workbooks removed\n";
// ponytail: execute real queued chunks; the Livewire batch completion callback remains a UI integration boundary.
Illuminate\Support\Facades\Schema::create('users', function (Illuminate\Database\Schema\Blueprint $table) {
    $table->id();
    $table->string('name');
    $table->string('email');
    $table->timestamps();
});
foreach (['create_imports_table', 'create_failed_import_rows_table'] as $migration) {
    (require dirname(__DIR__) . '/vendor/filament/actions/database/migrations/' . $migration . '.php')->up();
}
$app->bind(Illuminate\Contracts\Auth\Authenticatable::class, App\Models\User::class);
$app['auth']->extend('test', fn () => new Illuminate\Auth\RequestGuard(fn () => null, Illuminate\Http\Request::create('/')));
$user = App\Models\User::create(['name' => 'Queue fixture', 'email' => 'queue@example.test']);
$events = [];
$app['events']->listen(Filament\Actions\Imports\Events\ImportChunkProcessed::class, function ($event) use (&$events) {
    $events[] = $event;
});
$csv = tmpfile();
checkDatabaseImport($csv !== false, 'Cannot create temporary CSV');
$csvPath = stream_get_meta_data($csv)['uri'];
try {
    $headers = ['Name', 'Email', 'Phone', 'Gender'];
    fputcsv($csv, $headers, ',', '"', '');
    foreach ([
        ['Email updated', 'original@example.test', '080000000010', 'p'],
        ['Phone updated', 'phone-new@example.test', '080000000002', 'l'],
        ['New queued', 'new-queue@example.test', '080000000003', 'p'],
        ['', 'invalid@example.test', '080000000004', 'p'],
    ] as $row) fputcsv($csv, $row, ',', '"', '');
    fflush($csv);
    $reader = League\Csv\Reader::createFromPath($csvPath);
    $reader->setHeaderOffset(0);
    $rows = iterator_to_array((new League\Csv\Statement())->process($reader)->getRecords());
    $columnMap = array_combine(['name', 'email', 'phone_number_1', 'gender'], $headers);
    foreach ([false, true] as $updateExisting) {
        CustomerPhoneNumber::query()->delete();
        Customer::query()->delete();
        $existing = Customer::create(['name' => 'Original', 'email' => 'original@example.test']);
        $existing->customerPhoneNumbers()->create(['phone_number' => '080000000001']);
        $phoneMatch = Customer::create(['name' => 'Phone original', 'email' => 'phone@example.test']);
        $phoneMatch->customerPhoneNumbers()->create(['phone_number' => '080000000002']);
        $before = [$existing->fresh()->getAttributes(), $phoneMatch->fresh()->getAttributes()];
        $beforePhones = CustomerPhoneNumber::orderBy('id')->get()->toJson();
        $import = Import::create([
            'user_id' => $user->id, 'file_name' => 'synthetic.csv', 'file_path' => $csvPath,
            'importer' => CustomerImporter::class, 'total_rows' => count($rows),
        ]);
        // Match CanImportRecords: submitted checkbox overrides the action's default false.
        $options = array_merge(['updateExisting' => false], ['updateExisting' => $updateExisting]);
        foreach (array_chunk($rows, 2) as $chunk) {
            (new Filament\Actions\Imports\Jobs\ImportCsv(
                $import, base64_encode(serialize($chunk)), $columnMap, $options,
            ))->handle();
        }
        $import->refresh();
        $success = $updateExisting ? 3 : 1;
        checkDatabaseImport($import->processed_rows === 4 && $import->successful_rows === $success, 'Queued processed/success counts incorrect');
        checkDatabaseImport($import->getFailedRowsCount() === 4 - $success && $import->failedRows()->count() === 4 - $success, 'Queued failure counts incorrect');
        checkDatabaseImport($import->completed_at === null, 'Chunk job unexpectedly marked batch complete');
        foreach ($import->failedRows as $failed) {
            checkDatabaseImport(filled($failed->validation_error) && isset($failed->data['Email']), 'Failed row details missing');
        }
        checkDatabaseImport(Customer::count() === 3 && CustomerPhoneNumber::count() === 3, 'Queued persistence counts incorrect');
        checkDatabaseImport(! Customer::where('email', 'invalid@example.test')->exists(), 'Invalid queued row persisted');
        $created = Customer::where('email', 'new-queue@example.test')->sole();
        checkDatabaseImport($created->name === 'New queued' && $created->gender === 'female' && $created->status === 'active', 'Queued new customer incorrect');
        checkDatabaseImport($created->customerPhoneNumbers()->sole()->phone_number === '080000000003', 'Queued leading-zero phone lost');
        if ($updateExisting) {
            checkDatabaseImport($existing->fresh()->name === 'Email updated' && $existing->customerPhoneNumbers()->sole()->phone_number === '080000000010', 'Queued email update failed');
            checkDatabaseImport($phoneMatch->fresh()->name === 'Phone updated' && $phoneMatch->fresh()->email === 'phone-new@example.test' && $phoneMatch->customerPhoneNumbers()->sole()->phone_number === '080000000002', 'Queued phone update failed');
        } else {
            checkDatabaseImport([$existing->fresh()->getAttributes(), $phoneMatch->fresh()->getAttributes()] === $before, 'Queued off mutated existing customers');
            checkDatabaseImport(CustomerPhoneNumber::whereIn('customer_id', [$existing->id, $phoneMatch->id])->orderBy('id')->get()->toJson() === $beforePhones, 'Queued off mutated phones');
        }
        $chunkEvents = array_splice($events, 0);
        checkDatabaseImport(count($chunkEvents) === 2, 'Queued chunk events missing');
        foreach ($chunkEvents as $event) {
            checkDatabaseImport($event->getOptions() === $options && $event->getExceptions() === [] && $event->getProcessedRows() === 2, 'Queued options/exception mismatch');
        }
        checkDatabaseImport(auth()->id() === $user->id, 'Queued user not restored');
        echo 'PASS: actual sync ImportCsv/' . ($updateExisting ? 'on' : 'off') . "/2 chunks, 4 processed, {$success} successful, " . (4 - $success) . " failed; SQLite persistence and failed rows\n";
    }
} finally {
    unset($reader);
    fclose($csv);
}
checkDatabaseImport(! file_exists($csvPath), 'Temporary CSV not removed');
echo "PASS: temporary CSV removed\n";
checkDatabaseImport(Http::recorded()->isEmpty(), 'HTTP requests were recorded');
checkDatabaseImport(Mail::sent(Illuminate\Contracts\Mail\Mailable::class)->isEmpty(), 'Mail was sent');
checkDatabaseImport(Mail::queued(Illuminate\Contracts\Mail\Mailable::class)->isEmpty(), 'Mail was queued');
checkDatabaseImport(Notification::sentNotifications() === [], 'Notifications were sent');
echo "PASS: {$passed} database importer cases; actual Customer/CustomerPhoneNumber, migration schema, SQLite :memory:.\n";
echo "PASS: no HTTP, mail or notifications; no .env/application bootstrap. Actual ImportCsv::handle() covered synchronously; queue worker, middleware, retries, activity logging, UI batch completion and MySQL excluded.\n";
