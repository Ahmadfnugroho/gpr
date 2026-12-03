<?php

// Run: php scripts/test-invoice-links.php. No .env, database, or network.
require dirname(__DIR__) . '/vendor/autoload.php';

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\URL;
use Illuminate\Routing\Middleware\ValidateSignature;
use Illuminate\Routing\Exceptions\InvalidSignatureException;

function checkInvoice($condition, $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$app = new Illuminate\Foundation\Application(dirname(__DIR__));
$app->instance('env', 'testing');
$app->instance('config', new Illuminate\Config\Repository([
    'app' => ['key' => str_repeat('test-only-', 4), 'url' => 'https://example.invalid'],
]));
$app->instance('request', Request::create('https://example.invalid'));
Illuminate\Support\Facades\Facade::setFacadeApplication($app);
(new Illuminate\Foundation\Providers\FoundationServiceProvider($app))->registerRequestSignatureValidation();
$app->boot();
require dirname(__DIR__) . '/routes/web.php';
$routes = Route::getRoutes();
$routes->refreshNameLookups();
Illuminate\Support\Carbon::setTestNow('2026-12-03 12:00:00');

$customer = $routes->match(Request::create('https://example.invalid/customer-invoices/41'));
checkInvoice($customer->getName() === 'customer.invoice', 'Wrong customer route');
checkInvoice(in_array('signed', $customer->gatherMiddleware(), true), 'Missing signed middleware');
checkInvoice($customer->getControllerClass() === App\Http\Controllers\PdfController::class, 'Wrong controller');
$admin = $routes->match(Request::create('https://example.invalid/pdf/41'));
checkInvoice($admin->getName() === 'pdf', 'Admin route shadowed');
checkInvoice(in_array('auth', $admin->gatherMiddleware(), true) && in_array('can:view_transaction', $admin->gatherMiddleware(), true), 'Admin protection changed');

$url = URL::temporarySignedRoute('customer.invoice', now()->addDays(7), ['order' => 41]);
parse_str(parse_url($url, PHP_URL_QUERY), $query);
checkInvoice((int) $query['expires'] === now()->addDays(7)->timestamp, 'Wrong expiry');
$middleware = new ValidateSignature();
checkInvoice($middleware->handle(Request::create($url), fn () => true) === true, 'Valid signature denied');
checkInvoice($routes->match(Request::create($url))->parameter('order') === '41', 'Wrong transaction binding');
foreach ([
    'https://example.invalid/customer-invoices/41',
    str_replace('/41?', '/42?', $url),
    str_replace('expires=' . $query['expires'], 'expires=' . ($query['expires'] + 86400), $url),
    preg_replace('/&signature=[^&]+/', '', $url),
    $url . '&extra=1',
    URL::temporarySignedRoute('customer.invoice', now()->subSecond(), ['order' => 41]),
] as $invalid) {
    try {
        $middleware->handle(Request::create($invalid), fn () => throw new RuntimeException('Invalid link reached controller'));
        throw new RuntimeException('Invalid link accepted');
    } catch (InvalidSignatureException $e) {
        checkInvoice($e->getStatusCode() === 403, 'Wrong rejection status');
    }
}
Illuminate\Support\Carbon::setTestNow(now()->addDays(7)->addSecond());
try {
    $middleware->handle(Request::create($url), fn () => throw new RuntimeException('Expired link reached controller'));
    throw new RuntimeException('Expired link accepted');
} catch (InvalidSignatureException $e) {
    checkInvoice($e->getStatusCode() === 403, 'Wrong expired status');
}
Illuminate\Support\Carbon::setTestNow();
echo "PASS: route separation, admin guards, valid ID, unsigned denial, ID/expiry tampering, expiration (no DB/network).\n";
