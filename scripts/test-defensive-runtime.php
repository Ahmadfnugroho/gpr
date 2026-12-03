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
    'session' => ['driver' => 'array'],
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
require $root . '/routes/web.php';
$routes = Route::getRoutes();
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
