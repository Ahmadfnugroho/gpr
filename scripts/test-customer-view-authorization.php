<?php

// Run: php scripts/test-customer-view-authorization.php. No bootstrap, .env, database or notifications.
require dirname(__DIR__) . '/vendor/autoload.php';

use App\Models\Customer;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

$app = new Illuminate\Foundation\Application(dirname(__DIR__));
$app->instance('env', 'testing');
$app->instance('config', new Illuminate\Config\Repository([
    'auth' => ['defaults' => ['guard' => 'web']],
    'view' => ['paths' => []],
    'logging' => ['default' => 'null', 'channels' => ['null' => ['driver' => 'monolog', 'handler' => Monolog\Handler\NullHandler::class]]],
]));
Illuminate\Support\Facades\Facade::setFacadeApplication($app);
$app->register(Illuminate\Auth\AuthServiceProvider::class);
$app->register(Illuminate\Log\LogServiceProvider::class);
$app->register(Illuminate\Filesystem\FilesystemServiceProvider::class);
$app->register(Illuminate\View\ViewServiceProvider::class);
$guard = Mockery::mock(Illuminate\Contracts\Auth\Guard::class);
$user = null;
$guard->shouldReceive('user')->andReturnUsing(function () use (&$user) { return $user; });
$guard->shouldReceive('check')->andReturnUsing(function () use (&$user) { return $user !== null; });
$app['auth']->extend('fixture', fn () => $guard);
$app['config']->set('auth.guards.web', ['driver' => 'fixture']);
$app->boot();
require dirname(__DIR__) . '/routes/web.php';
$app['router']->aliasMiddleware('auth', Illuminate\Auth\Middleware\Authenticate::class);
$app['router']->aliasMiddleware('can', Illuminate\Auth\Middleware\Authorize::class);

function checkCustomerAccess($condition, $message): void
{
    if (!$condition) throw new RuntimeException($message);
}

$staff = new class extends User {
    public array $permissionsForTest = [];
    public function can($abilities, $arguments = []) { return in_array($abilities, $this->permissionsForTest, true); }
};
$staff->id = 7;
$passed = 0;
foreach ([['/customers', 'view_any_customer', 'view_customer'], ['/customers/7', 'view_customer', 'view_any_customer']] as [$path, $permission, $wrongPermission]) {
    foreach (['guest', 'denied', 'wrong-permission', 'allowed'] as $case) {
        $user = $case === 'guest' ? null : $staff;
        $staff->permissionsForTest = match ($case) {
            'allowed' => [$permission],
            'wrong-permission' => [$wrongPermission],
            default => [],
        };
        $request = Request::create($path, 'GET', [], [], [], ['HTTP_ACCEPT' => 'application/json']);
        $app->instance('request', $request);
        $route = Route::getRoutes()->match($request);
        $request->setRouteResolver(fn () => $route);
        if ($route->hasParameter('customer')) {
            $customer = new Customer();
            $customer->id = 7;
            $route->setParameter('customer', $customer);
        }
        $reached = false;
        try {
            $response = (new Illuminate\Pipeline\Pipeline($app))->send($request)
                ->through($app['router']->gatherRouteMiddleware($route))
                ->then(function () use (&$reached) {
                    $reached = true;
                    return new Symfony\Component\HttpFoundation\Response('authorized');
                });
        } catch (Illuminate\Auth\AuthenticationException | Illuminate\Auth\Access\AuthorizationException $e) {
            $response = (new Illuminate\Foundation\Exceptions\Handler($app))->render($request, $e);
        }
        $expected = match ($case) { 'guest' => 401, 'allowed' => 200, default => 403 };
        checkCustomerAccess($response->getStatusCode() === $expected, "$path $case expected $expected, got " . $response->getStatusCode());
        checkCustomerAccess($reached === ($case === 'allowed'), "$path $case middleware bypass");
        ++$passed;
    }
}
Mockery::close();
echo "PASS: $passed customer list/detail middleware cases; real routes/policy, guest 401, missing/wrong permission 403, allowed 200. No DB/network/notifications.\n";
