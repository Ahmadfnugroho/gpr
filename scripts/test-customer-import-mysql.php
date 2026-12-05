<?php

// Run only inside the isolated verification container; password arrives on stdin.
$loader = require dirname(__DIR__) . '/vendor/autoload.php';
$loader->setClassMapAuthoritative(false);
$loader->addPsr4('App\\', dirname(__DIR__) . '/app', true);
foreach ($loader->getClassMap() as $class => $path) {
    if (str_starts_with($class, 'App\\')) {
        $loader->addClassMap([$class => dirname(__DIR__) . '/app/' . str_replace('\\', '/', substr($class, 4)) . '.php']);
    }
}

use App\Filament\Imports\CustomerImporter;
use App\Models\Customer;
use App\Models\CustomerPhoneNumber;
use Filament\Actions\Imports\Exceptions\RowImportFailedException;
use Filament\Actions\Imports\Models\Import;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;

function mysqlCheck($condition, $message) {
    if (! $condition) throw new RuntimeException($message);
}

mysqlCheck(getenv('GPR_MYSQL_SANDBOX') === 'trae-mysql8-b6c8d9241654/sandbox_probe', 'Explicit sandbox acknowledgement required');
$password = trim(stream_get_contents(STDIN));
mysqlCheck((bool) preg_match('/^[a-f0-9]{64}$/D', $password), 'Synthetic stdin credential required');
$app = new Illuminate\Foundation\Application(dirname(__DIR__));
$app->instance('env', 'testing');
$app->instance('config', new Illuminate\Config\Repository([
    'app' => ['key' => 'base64:' . base64_encode(str_repeat('s', 32)), 'cipher' => 'AES-256-CBC', 'locale' => 'en', 'fallback_locale' => 'en'],
    'database' => ['default' => 'mysql', 'connections' => ['mysql' => [
        'driver' => 'mysql', 'host' => 'trae-mysql8-b6c8d9241654', 'port' => 3306,
        'database' => 'sandbox_probe', 'username' => 'sandbox_probe', 'password' => $password,
        'charset' => 'utf8mb4', 'collation' => 'utf8mb4_unicode_ci', 'prefix' => '', 'strict' => true,
    ]]],
    'queue' => ['default' => 'database', 'connections' => ['database' => [
        'driver' => 'database', 'connection' => 'mysql', 'table' => 'jobs',
        'queue' => 'sandbox-customer-import', 'retry_after' => 90, 'after_commit' => false,
    ]]],
    'cache' => ['default' => 'array', 'stores' => ['array' => ['driver' => 'array']]],
    'auth' => ['defaults' => ['guard' => 'test'], 'guards' => ['test' => ['driver' => 'test']]],
    // ponytail: policy decisions and activity logging excluded; use full bootstrap for their UAT.
    'activitylog' => ['enabled' => false],
]));
unset($password);
Illuminate\Support\Facades\Facade::setFacadeApplication($app);
foreach ([
    Illuminate\Filesystem\FilesystemServiceProvider::class,
    Illuminate\Translation\TranslationServiceProvider::class,
    Illuminate\Validation\ValidationServiceProvider::class,
    Illuminate\Database\DatabaseServiceProvider::class,
    Illuminate\Auth\AuthServiceProvider::class,
    Illuminate\Cache\CacheServiceProvider::class,
    Illuminate\Bus\BusServiceProvider::class,
    Illuminate\Queue\QueueServiceProvider::class,
] as $provider) $app->register($provider);
Http::preventStrayRequests();
Http::fake(function () { throw new RuntimeException('HTTP forbidden'); });
Mail::swap(new Illuminate\Support\Testing\Fakes\MailFake(new Illuminate\Mail\MailManager($app)));
Notification::swap(new Illuminate\Support\Testing\Fakes\NotificationFake());
$app->boot();
$app->bind(Illuminate\Contracts\Auth\Authenticatable::class, App\Models\User::class);
$app['auth']->extend('test', fn () => new Illuminate\Auth\RequestGuard(fn () => null, Illuminate\Http\Request::create('/')));
$gate = new Illuminate\Auth\Access\Gate($app, fn () => new App\Models\User());
$gate->before(fn () => true);
$app->instance(Illuminate\Contracts\Auth\Access\Gate::class, $gate);

mysqlCheck(DB::connection()->getConfig('host') === 'trae-mysql8-b6c8d9241654' && DB::connection()->getDatabaseName() === 'sandbox_probe', 'Sandbox target mismatch');
mysqlCheck(DB::selectOne('SELECT DATABASE() AS db, CURRENT_USER() AS account')->db === 'sandbox_probe', 'Connected schema mismatch');
mysqlCheck(str_starts_with(DB::selectOne('SELECT CURRENT_USER() AS account')->account, 'sandbox_probe@'), 'Sandbox account required');
$migrations = array_map(fn ($path) => basename($path, '.php'), glob(dirname(__DIR__) . '/database/migrations/*.php'));
$applied = DB::table('migrations')->pluck('migration')->all();
mysqlCheck(array_diff($migrations, $applied) === [], 'Pending migrations');
$tables = ['customers', 'customer_phone_numbers', 'users', 'imports', 'failed_import_rows', 'jobs', 'failed_jobs'];
foreach ($tables as $table) mysqlCheck(DB::table($table)->count() === 0, "Nonempty fixture table: {$table}");
echo 'PASS: MySQL ' . DB::selectOne('SELECT VERSION() AS version')->version . ', ' . count($applied) . " migrations, zero pending; fixture tables empty\n";

function mysqlSnapshot() {
    return [DB::table('customers')->orderBy('id')->get()->toJson(), DB::table('customer_phone_numbers')->orderBy('id')->get()->toJson()];
}
function mysqlNoEgress() {
    mysqlCheck(Http::recorded()->count() === 0, 'HTTP recorded');
    mysqlCheck(Mail::sent(Illuminate\Contracts\Mail\Mailable::class)->count() === 0, 'Mail sent');
    mysqlCheck(Mail::queued(Illuminate\Contracts\Mail\Mailable::class)->count() === 0, 'Mail queued');
    mysqlCheck(count(Notification::sentNotifications()) === 0, 'Notification sent');
}

$paths = [];
$customerIds = [];
$importIds = [];
$jobIds = [];
$user = null;
try {
    foreach (['importer', 'service'] as $entry) {
        foreach (['email', 'phone'] as $match) {
            $email = "{$entry}-{$match}@fixture.invalid";
            $phone = '08000000000' . count($customerIds);
            $data = ['name' => 'Synthetic imported', 'email' => $email, 'phone_number_1' => $phone, 'phone_number_2' => $phone . '2', 'gender' => 'p'];
            $map = array_combine(array_keys($data), array_keys($data));
            $service = new App\Services\CustomerImportExportService();
            $book = new PhpOffice\PhpSpreadsheet\Spreadsheet();
            $path = tempnam(sys_get_temp_dir(), 'mysql_import_');
            mysqlCheck($path !== false, 'Cannot create workbook');
            $paths[] = $path;
            try {
                foreach ([array_keys($data), array_values($data)] as $row => $values) {
                    foreach ($values as $column => $value) $book->getActiveSheet()->setCellValueExplicit([$column + 1, $row + 1], $value, PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING);
                }
                (new PhpOffice\PhpSpreadsheet\Writer\Xlsx($book))->save($path);
            } finally { $book->disconnectWorksheets(); }
            $upload = new Illuminate\Http\UploadedFile($path, 'synthetic.xlsx', null, null, true);
            $execute = function ($update) use ($entry, $data, $map, $service, $upload) {
                if ($entry === 'service') return $service->importCustomers($upload, $update);
                (new CustomerImporter(new Import(), $map, ['updateExisting' => $update]))($data);
                return null;
            };
            $result = $execute(false);
            if ($entry === 'service') mysqlCheck($result === ['total' => 1, 'success' => 1, 'updated' => 0, 'failed' => 0, 'errors' => []], 'Service create failed');
            $customer = Customer::where('email', $email)->sole();
            $customerIds[] = $customer->id;
            mysqlCheck($customer->name === $data['name'] && $customer->gender === 'female' && $customer->status === 'active', 'Create fields mismatch');
            $customer->update(['name' => 'Synthetic original', 'email' => $match === 'phone' ? "old-{$email}" : $email]);
            $before = mysqlSnapshot();
            try {
                $result = $execute(false);
                mysqlCheck($entry === 'service' && $result['failed'] === 1 && $result['success'] === 0 && $result['updated'] === 0 && count($result['errors']) === 1, 'Duplicate should fail');
            } catch (RowImportFailedException $e) { mysqlCheck($entry === 'importer', 'Unexpected service exception'); }
            mysqlCheck(mysqlSnapshot() === $before, 'Update off changed persisted data');
            echo "PASS: {$entry}/{$match}/off unchanged\n";
            $result = $execute(true);
            if ($entry === 'service') mysqlCheck($result === ['total' => 1, 'success' => 0, 'updated' => 1, 'failed' => 0, 'errors' => []], 'Service update failed');
            mysqlCheck(Customer::where('email', $email)->sole()->id === $customer->id && $customer->fresh()->name === $data['name'], 'Wrong update target');
            mysqlCheck($customer->customerPhoneNumbers()->orderBy('id')->pluck('phone_number')->all() === [$phone, $phone . '2'], 'Phone replacement/leading zeros mismatch');
            mysqlCheck(Customer::count() === count($customerIds), 'Unexpected customer count');
            echo "PASS: {$entry}/{$match}/on persisted, same ID, phones replaced\n";
        }
    }

    $user = App\Models\User::create(['name' => 'Synthetic worker', 'email' => 'worker@fixture.invalid']);
    $processed = 0;
    $app['events']->listen(Illuminate\Queue\Events\JobProcessed::class, function ($event) use (&$processed) {
        mysqlCheck($event->connectionName === 'database' && $event->job instanceof Illuminate\Queue\Jobs\DatabaseJob, 'Not a database worker job');
        ++$processed;
    });
    $app['events']->listen(Filament\Actions\Imports\Events\ImportChunkProcessed::class, function ($event) {
        mysqlCheck($event->getExceptions() === [], 'Unexpected importer exception');
    });
    $handler = new class($app) extends Illuminate\Foundation\Exceptions\Handler {
        public function report(Throwable $e) { throw new RuntimeException('Worker failure: ' . $e::class, 0, $e); }
    };
    $worker = new Illuminate\Queue\Worker($app['queue'], $app['events'], $handler, fn () => false);
    foreach ([false, true] as $update) {
        $customer = Customer::findOrFail($customerIds[0]);
        $customer->update(['name' => 'Synthetic before worker']);
        $before = mysqlSnapshot();
        $row = ['name' => 'Synthetic worker updated', 'email' => $customer->email, 'phone_number_1' => '080000000099'];
        $import = Import::create(['user_id' => $user->id, 'file_name' => 'synthetic.csv', 'file_path' => '/tmp/synthetic.csv', 'importer' => CustomerImporter::class, 'total_rows' => 2]);
        $importIds[] = $import->id;
        $job = new Filament\Actions\Imports\Jobs\ImportCsv($import, base64_encode(serialize([$row, array_replace($row, ['name' => '', 'email' => 'invalid@fixture.invalid'])])), array_combine(array_keys($row), array_keys($row)), ['updateExisting' => $update]);
        $jobIds[] = $app['queue']->connection('database')->push($job);
        mysqlCheck(DB::table('jobs')->count() === 1, 'Job was not persisted');
        $worker->runNextJob('database', 'sandbox-customer-import', new Illuminate\Queue\WorkerOptions(sleep: 0, maxTries: 1));
        mysqlCheck(DB::table('jobs')->count() === 0, 'Worker did not acknowledge job');
        $import->refresh();
        mysqlCheck($import->processed_rows === 2 && $import->successful_rows === (int) $update && $import->failedRows()->count() === 2 - (int) $update, 'Worker counters/failed rows mismatch');
        foreach ($import->failedRows as $failed) mysqlCheck(filled($failed->validation_error), 'Failed row explanation missing');
        if ($update) {
            mysqlCheck($customer->fresh()->name === $row['name'] && $customer->customerPhoneNumbers()->sole()->phone_number === $row['phone_number_1'], 'Worker update not persisted');
        } else mysqlCheck(mysqlSnapshot() === $before, 'Worker off changed data');
        mysqlCheck(auth()->id() === $user->id, 'Worker user not restored');
        echo 'PASS: database Worker::runNextJob/' . ($update ? 'on' : 'off') . ', serialized ImportCsv, 2 processed, ' . (int) $update . ' successful, ' . (2 - (int) $update) . " failed\n";
    }
    mysqlCheck($processed === 2, 'Missing database JobProcessed events');
    mysqlNoEgress();
    echo "PASS: HTTP=0 mail_sent=0 mail_queued=0 notifications=0\n";
} finally {
    DB::table('jobs')->whereIn('id', $jobIds)->delete();
    DB::table('failed_import_rows')->whereIn('import_id', $importIds)->delete();
    DB::table('imports')->whereIn('id', $importIds)->delete();
    // Include a partially created synthetic customer if its import failed before ID capture.
    $syntheticIds = Customer::where('email', 'like', '%@fixture.invalid')->pluck('id');
    DB::table('customer_phone_numbers')->whereIn('customer_id', $syntheticIds)->delete();
    DB::table('customers')->whereIn('id', $syntheticIds)->delete();
    if ($user) DB::table('users')->where('id', $user->id)->delete();
    foreach ($paths as $path) {
        if (is_file($path)) unlink($path);
        mysqlCheck(! file_exists($path), 'Workbook cleanup failed');
    }
    foreach ($tables as $table) mysqlCheck(DB::table($table)->count() === 0, "Fixture cleanup failed: {$table}");
    mysqlNoEgress();
    echo "PASS: finally cleanup, seven fixture tables empty, workbooks removed\n";
}
