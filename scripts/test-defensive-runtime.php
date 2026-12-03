<?php

// Run: php scripts/test-defensive-runtime.php. No application bootstrap or .env is loaded.
$root = dirname(__DIR__);
if (!is_file($root . '/vendor/autoload.php')) {
    fwrite(STDERR, "BLOCKED: vendor/autoload.php unavailable; wait for Composer.\n");
    exit(2);
}
require $root . '/vendor/autoload.php';

use App\Http\Controllers\Api\TransactionController;
use App\Http\Requests\TransactionRequest;
use App\Models\Customer;
use App\Models\Transaction;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;

function check($condition, $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$app = new Illuminate\Foundation\Application($root);
$app->instance('env', 'testing');
$app->instance('config', new Illuminate\Config\Repository([
    'app' => ['key' => 'base64:' . base64_encode(str_repeat('x', 32)), 'cipher' => 'AES-256-CBC', 'url' => 'http://localhost', 'debug' => false],
    'database' => ['default' => 'sqlite', 'connections' => ['sqlite' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => true]]],
    'cache' => ['default' => 'array', 'stores' => ['array' => ['driver' => 'array', 'serialize' => false]]],
    'session' => ['driver' => 'array', 'path' => '/', 'domain' => null, 'secure' => false],
    'view' => ['paths' => []],
    'auth' => ['defaults' => ['guard' => 'web'], 'guards' => ['web' => ['driver' => 'session', 'provider' => 'users'], 'sanctum' => ['driver' => 'session', 'provider' => 'users']], 'providers' => ['users' => ['driver' => 'eloquent', 'model' => App\Models\User::class]]],
    'logging' => ['default' => 'null', 'channels' => ['null' => ['driver' => 'monolog', 'handler' => Monolog\Handler\NullHandler::class]]],
    'activitylog' => ['enabled' => false],
]));
Illuminate\Support\Facades\Facade::setFacadeApplication($app);
foreach ([Illuminate\Events\EventServiceProvider::class, Illuminate\Log\LogServiceProvider::class, Illuminate\Database\DatabaseServiceProvider::class, Illuminate\Cache\CacheServiceProvider::class, Illuminate\Translation\TranslationServiceProvider::class, Illuminate\Validation\ValidationServiceProvider::class, Illuminate\Session\SessionServiceProvider::class, Illuminate\Auth\AuthServiceProvider::class, Illuminate\Notifications\NotificationServiceProvider::class] as $provider) {
    $app->register($provider);
}
$app->bind(Illuminate\Contracts\Routing\ResponseFactory::class, fn () => new Illuminate\Routing\ResponseFactory($app->make('view'), $app->make('redirect')));
$app->register(Illuminate\Filesystem\FilesystemServiceProvider::class);
$app->register(Illuminate\Cookie\CookieServiceProvider::class);
$app->register(Illuminate\Hashing\HashServiceProvider::class);
$app->register(Illuminate\View\ViewServiceProvider::class);
$app->instance('request', Request::create('/'));
Request::macro('validate', function (array $rules) { return app('validator')->make($this->all(), $rules)->validate(); });
Notification::fake();
Illuminate\Support\Facades\Http::preventStrayRequests();
$app->boot();

$passed = 0;
$failed = 0;
$test = function ($name, $run) use (&$passed, &$failed) {
    try {
        $run();
        ++$passed;
        echo "PASS: $name\n";
    } catch (Throwable $e) {
        ++$failed;
        echo "FAIL: $name: " . get_class($e) . ': ' . $e->getMessage() . "\n";
    }
};

Route::prefix('api')->group($root . '/routes/api.php');
$apiRoutes = Route::getRoutes()->getRoutes();
require $root . '/routes/web.php';
$routes = Route::getRoutes();
$test('public routes require throttling, not browser credentials', function () use ($routes, $apiRoutes) {
    foreach ($apiRoutes as $route) {
        if (!str_starts_with($route->uri(), 'api/')) {
            continue;
        }
        $middleware = $route->gatherMiddleware();
        check(!in_array('api_key', $middleware, true), 'Browser key still required: ' . $route->uri());
        if (in_array('auth:sanctum', $middleware, true) || str_starts_with($route->uri(), 'api/regions/')) {
            continue;
        }
        check(count(array_filter($middleware, fn ($m) => str_starts_with($m, 'throttle:'))) > 0, 'Public route missing throttle: ' . $route->uri());
    }
    foreach ([['GET', '/api/transactions'], ['POST', '/api/transaction']] as [$method, $path]) {
        $middleware = $routes->match(Request::create($path, $method))->gatherMiddleware();
        check(in_array('throttle:60,1', $middleware, true), 'Guest endpoint throttle changed');
        check(!count(array_filter($middleware, fn ($m) => str_starts_with($m, 'auth'))), 'Guest endpoint requires authentication');
    }
});
$test('customer export route precedes wildcard and controller resolves through container', function () use ($routes, $app) {
    $export = $routes->match(Request::create('/customers/export', 'GET'));
    check($export->getName() === 'customers.export', 'Customer export route shadowed by wildcard');
    check($export->getControllerClass() === App\Http\Controllers\CustomerController::class, 'Wrong customer export controller');
    check($app->make(App\Http\Controllers\CustomerController::class) instanceof App\Http\Controllers\CustomerController, 'CustomerController is not container-resolvable');
    $stub = new class(new App\Services\CustomerImportExportService()) extends App\Http\Controllers\CustomerController {
        public bool $called = false;
        public function bulkAction(Request $request) { $this->called = true; return response()->json(['success' => true, 'count' => 1]); }
    };
    $app->instance(App\Http\Controllers\CustomerController::class, $stub);
    try {
        $controller = new App\Http\Controllers\BulkActionProgressController();
        $response = (new ReflectionMethod($controller, 'processImmediately'))->invoke($controller, new Request(['action' => 'activate', 'customer_ids' => [1]]), 'fixture');
        check($stub->called && $response->getData(true)['success'], 'Immediate processing bypassed container');
    } finally {
        $app->forgetInstance(App\Http\Controllers\CustomerController::class);
    }
});
$test('bulk progress is isolated by owner including legacy entries', function () {
    $user = new App\Models\User();
    $user->id = 7;
    auth()->setUser($user);
    try {
        $job = new App\Jobs\BulkCustomerUpdateJob([1], 'activate', 'owner-fixture', 7);
        (new ReflectionMethod($job, 'updateProgress'))->invoke($job, 1, 1, 'Completed');
        $controller = new App\Http\Controllers\BulkActionProgressController();
        $request = new Request(['job_id' => 'owner-fixture']);
        check($controller->getProgress($request)->getStatusCode() === 200, 'Owner cannot read progress');
        $user->id = 8;
        check($controller->getProgress($request)->getStatusCode() === 404, 'Other user can read progress');
        Illuminate\Support\Facades\Cache::put('bulk_job_progress_owner-fixture', ['status' => 'completed']);
        check($controller->getProgress($request)->getStatusCode() === 404, 'Unowned legacy progress exposed');
    } finally {
        auth()->forgetUser();
        Illuminate\Support\Facades\Cache::forget('bulk_job_progress_owner-fixture');
    }
});
$test('removed routes do not match', function () use ($routes) {
    foreach ([['POST', '/api/server/stop'], ['POST', '/api/sessions/test/restart'], ['POST', '/api/sessions/test/logout'], ['POST', '/api/sessions/test/start'], ['POST', '/api/sendText'], ['POST', '/api/categories'], ['POST', '/api/brands'], ['POST', '/api/products'], ['POST', '/api/sub-categories'], ['POST', '/api/check-transaction'], ['GET', '/api/google-sheet-export'], ['GET', '/auth/google/callback'], ['GET', '/sync']] as [$method, $path]) {
        try {
            $routes->match(Request::create($path, $method));
            throw new RuntimeException("Unexpected route: $method $path");
        } catch (Symfony\Component\HttpKernel\Exception\NotFoundHttpException | Symfony\Component\HttpKernel\Exception\MethodNotAllowedHttpException $e) {
        }
    }
});
$test('protected routes reject guests using real authentication middleware', function () use ($routes, $app) {
    foreach ([['POST', '/api/bundlings'], ['PUT', '/api/bundlings/1'], ['DELETE', '/api/bundlings/1'], ['POST', '/api/google-sheet-sync'], ['GET', '/api/transactions-check'], ['GET', '/api/cluster/status'], ['GET', '/api/import/status/test'], ['GET', '/api/import/results/test'], ['GET', '/api/import/queue-status'], ['GET', '/pdf/1'], ['POST', '/sync']] as [$method, $path]) {
        $request = Request::create($path, $method, [], [], [], ['HTTP_ACCEPT' => 'application/json']);
        $middleware = $routes->match($request)->gatherMiddleware();
        $auth = array_values(array_filter($middleware, fn ($m) => $m === 'auth' || str_starts_with($m, 'auth:')));
        check(count($auth) === 1, "Missing authentication: $path");
        try {
            (new Illuminate\Auth\Middleware\Authenticate($app['auth']))->handle($request, fn () => throw new RuntimeException('Guest reached controller'), str_contains($auth[0], ':') ? explode(':', $auth[0], 2)[1] : null);
            throw new RuntimeException("Guest accepted: $path");
        } catch (Illuminate\Auth\AuthenticationException $e) {
        }
        if ($path !== '/api/cluster/status') {
            $abilities = array_filter($middleware, fn ($m) => str_starts_with($m, 'can:'));
            check(count($abilities) > 0, "Missing permission: $path");
            foreach ($abilities as $ability) {
                try {
                    (new Illuminate\Auth\Middleware\Authorize($app->make(Illuminate\Contracts\Auth\Access\Gate::class)))->handle($request, fn () => throw new RuntimeException('Unauthorized controller reached'), substr($ability, 4));
                    throw new RuntimeException("Permission accepted: $path");
                } catch (Illuminate\Auth\Access\AuthorizationException $e) {
                }
            }
        }
    }
});

$test('cluster rejects authenticated non-admin before server access', function () {
    $request = Request::create('/api/cluster/status');
    $request->setUserResolver(fn () => new class {
        public function hasRole($role) { return false; }
    });
    $service = (new ReflectionClass(App\Services\KubernetesService::class))->newInstanceWithoutConstructor();
    try {
        (new App\Http\Controllers\Api\ClusterStatusController())($request, $service);
        throw new RuntimeException('Non-admin reached cluster service');
    } catch (Symfony\Component\HttpKernel\Exception\HttpException $e) {
        check($e->getStatusCode() === 403, 'Expected forbidden');
    }
});

if (!extension_loaded('pdo_sqlite')) {
    echo "BLOCKED: pdo_sqlite missing; database tests not executed\n";
    exit(2);
}
Schema::create('products', function (Blueprint $t) { $t->id(); $t->integer('price')->nullable(); });
Schema::create('customers', function (Blueprint $t) { $t->id(); $t->string('name'); $t->string('email'); $t->timestamps(); });
Schema::create('transactions', function (Blueprint $t) {
    $t->id(); $t->unsignedBigInteger('customer_id')->nullable(); $t->unsignedBigInteger('user_id')->nullable();
    $t->string('booking_transaction_id')->nullable(); $t->string('booking_status'); $t->dateTime('start_date'); $t->dateTime('end_date')->nullable();
    $t->integer('duration')->nullable(); $t->text('note')->nullable(); $t->integer('grand_total')->nullable(); $t->timestamps();
});
Schema::create('detail_transactions', function (Blueprint $t) { $t->id(); $t->unsignedBigInteger('transaction_id'); $t->unsignedBigInteger('product_id')->nullable(); $t->unsignedBigInteger('bundling_id')->nullable(); $t->integer('quantity'); });
$test('bulk policies reject both entry points before writes or dispatch', function () use ($app) {
    $app->register(Illuminate\Bus\BusServiceProvider::class);
    class_alias(Illuminate\Support\Facades\Log::class, 'Log');
    Illuminate\Support\Facades\Bus::fake();
    Illuminate\Support\Facades\Gate::policy(Customer::class, App\Policies\CustomerPolicy::class);
    $user = new class extends App\Models\User {
        public array $permissionsForTest = [];
        public function can($abilities, $arguments = []) { return in_array($abilities, $this->permissionsForTest, true); }
    };
    $user->id = 7;
    auth()->setUser($user);
    DB::table('customers')->insert(['id' => 777, 'name' => 'Bulk fixture', 'email' => 'bulk@example.invalid']);
    $direct = $app->make(App\Http\Controllers\CustomerController::class);
    $progress = new App\Http\Controllers\BulkActionProgressController();
    try {
        foreach (['delete', 'activate', 'deactivate', 'blacklist'] as $action) {
            foreach ([1, 101] as $size) {
                foreach ([[$direct, 'bulkAction'], [$progress, 'startBulkAction']] as $call) {
                    $request = new Request(['action' => $action, 'customer_ids' => array_fill(0, $size, 777)]);
                    $request->headers->set('Accept', 'application/json');
                    try {
                        $call($request);
                        throw new RuntimeException('Denied bulk operation accepted');
                    } catch (Illuminate\Auth\Access\AuthorizationException $e) {
                        $handler = new Illuminate\Foundation\Exceptions\Handler($app);
                        check($handler->render($request, $e)->getStatusCode() === 403, 'Authorization must render 403');
                    }
                }
            }
        }
        check(DB::table('customers')->where('id', 777)->exists(), 'Denied delete changed data');
        check(count(Illuminate\Support\Facades\Bus::dispatched(App\Jobs\BulkCustomerUpdateJob::class)) === 0, 'Denied job dispatched');
        $user->permissionsForTest = ['update_customer'];
        $request = new Request(['action' => 'activate', 'customer_ids' => array_fill(0, 101, 777)]);
        check($progress->startBulkAction($request)->getData(true)['use_polling'], 'Authorized background action failed');
        check(count(Illuminate\Support\Facades\Bus::dispatched(App\Jobs\BulkCustomerUpdateJob::class)) === 1, 'Authorized job not dispatched');
        $response = $progress->startBulkAction(new Request(['action' => 'activate', 'customer_ids' => [777]]));
        check($response->getStatusCode() === 500 && !$response->getData(true)['success'], 'SQL failure reported success');
        check(DB::transactionLevel() === 0, 'Failure left transaction open');
        Schema::table('customers', function (Blueprint $t) { $t->string('status')->nullable(); });
        foreach (['activate' => Customer::STATUS_ACTIVE, 'deactivate' => Customer::STATUS_INACTIVE, 'blacklist' => Customer::STATUS_BLACKLIST] as $action => $status) {
            $response = $progress->startBulkAction(new Request(['action' => $action, 'customer_ids' => [777, 777]]));
            check($response->getData(true)['success'] && $response->getData(true)['count'] === 1, 'Actual affected count lost');
            check(DB::table('customers')->where('id', 777)->value('status') === $status, 'Status mutation failed');
        }
        $user->permissionsForTest = ['delete_any_customer'];
        foreach (['customer_phone_numbers', 'customer_photos'] as $table) {
            Schema::create($table, function (Blueprint $t) { $t->unsignedBigInteger('customer_id'); });
            DB::table($table)->insert(['customer_id' => 777]);
        }
        $response = $progress->startBulkAction(new Request(['action' => 'delete', 'customer_ids' => [777]]));
        check($response->getData(true)['success'] && !DB::table('customers')->where('id', 777)->exists(), 'Authorized bulk delete failed');
        foreach (['customer_phone_numbers', 'customer_photos'] as $table) {
            check(DB::table($table)->count() === 0, 'Related rows not deleted');
        }
    } finally {
        DB::table('customers')->where('id', 777)->delete();
        auth()->forgetUser();
    }
});
$test('immediate bulk preserves validation failures and authorization exceptions', function () use ($app) {
    $stub = new class(new App\Services\CustomerImportExportService()) extends App\Http\Controllers\CustomerController {
        public bool $deny = false;
        public function bulkAction(Request $request) {
            check($request->expectsJson(), 'Immediate caller must request JSON');
            if ($this->deny) { throw new Illuminate\Auth\Access\AuthorizationException(); }
            return response()->json(['success' => false, 'errors' => ['customer_ids' => ['invalid']]], 422);
        }
    };
    $app->instance(App\Http\Controllers\CustomerController::class, $stub);
    $controller = new App\Http\Controllers\BulkActionProgressController();
    $method = new ReflectionMethod($controller, 'processImmediately');
    $request = new Request(['action' => 'activate', 'customer_ids' => [1]]);
    try {
        $response = $method->invoke($controller, $request, 'fixture');
        check($response->getStatusCode() === 422 && !$response->getData(true)['success'], 'Validation failure reported success');
        $stub->deny = true;
        try {
            $method->invoke($controller, $request, 'fixture');
            throw new RuntimeException('Authorization exception swallowed');
        } catch (Illuminate\Auth\Access\AuthorizationException $e) {
        }
    } finally {
        $app->forgetInstance(App\Http\Controllers\CustomerController::class);
    }
});
DB::table('products')->insert(['id' => 1, 'price' => 100]);
DB::table('transactions')->insert(['id' => 1, 'customer_id' => 99, 'user_id' => 88, 'booking_transaction_id' => 'PRIVATE-REFERENCE', 'booking_status' => 'booking', 'start_date' => now()->addDay(), 'end_date' => now()->addDays(2), 'note' => 'private@example.invalid']);
DB::table('detail_transactions')->insert(['transaction_id' => 1, 'product_id' => 1, 'quantity' => 1]);
$controller = new TransactionController();
$test('public transaction response uses allowlisted fields, including cached response', function () use ($controller, $app) {
    for ($i = 0; $i < 2; ++$i) {
        $request = Request::create('/api/transactions');
        $app->instance('request', $request);
        $response = $controller->index($request);
        check($response->getStatusCode() === 200, $response->getContent());
        $data = $response->getData(true)['data'];
        check(count($data) === 1, 'Fixture not returned');
        check(array_keys($data[0]) === ['id', 'start_date', 'end_date', 'booking_status', 'details'], 'Unexpected public fields');
        check(array_keys($data[0]['details'][0]) === ['id', 'product_id', 'bundling_id', 'quantity'], 'Unexpected detail fields');
        check(!str_contains($response->getContent(), 'PRIVATE-REFERENCE') && !str_contains($response->getContent(), 'private@example.invalid'), 'Private fixture leaked');
    }
});
DB::table('detail_transactions')->delete();
DB::table('transactions')->delete();

function bookingRequest(): TransactionRequest
{
    $request = new TransactionRequest();
    $request->setValidator(app('validator')->make(['name' => 'Test Customer', 'email' => 'test@example.invalid', 'phone' => '000000000', 'start_date' => now()->addDay()->format('Y-m-d'), 'duration' => 1, 'quantity' => 1, 'product_id' => 1], $request->rules()));
    return $request;
}

$test('zero, negative and missing prices rejected before writes', function () use ($controller) {
    foreach ([0, -100, null] as $price) {
        DB::table('products')->where('id', 1)->update(['price' => $price]);
        try {
            $controller->store(bookingRequest());
            throw new RuntimeException('Invalid price accepted');
        } catch (Illuminate\Validation\ValidationException $e) {
            check(isset($e->errors()['product_id']), 'Wrong validation failure');
        }
        check(DB::table('customers')->count() === 0 && DB::table('transactions')->count() === 0, 'Invalid price persisted data');
        check(DB::transactionLevel() === 0, 'Transaction left open');
    }
});
$test('failure after transaction insert rolls back customer and transaction, no notification', function () use ($controller) {
    DB::table('products')->where('id', 1)->update(['price' => 100]);
    // Disable only audit logging; retain transaction lifecycle and afterCommit callbacks.
    app()->instance(Spatie\Activitylog\ActivityLogStatus::class, new Spatie\Activitylog\ActivityLogStatus(app('config')));
    Transaction::created(function () { throw new RuntimeException('isolated injected failure after insert'); });
    try {
        $controller->store(bookingRequest());
        throw new RuntimeException('Expected injected failure');
    } catch (RuntimeException $e) {
        check($e->getMessage() === 'isolated injected failure after insert', $e->getMessage());
    }
    check(DB::table('customers')->count() === 0, 'Customer survived rollback');
    check(DB::table('transactions')->count() === 0, 'Transaction survived rollback');
    check(DB::transactionLevel() === 0, 'Transaction left open');
    Notification::assertNothingSent();
});
echo "$passed passed; $failed failed\n";
exit($failed ? 1 : 0);
