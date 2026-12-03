<?php

namespace App\Http\Controllers {
    class Controller {}
}

namespace Illuminate\Support {
    class Collection implements \JsonSerializable
    {
        public function __construct(private array $items) {}
        public function map(callable $callback): self { return new self(array_map($callback, $this->items)); }
        public function count(): int { return count($this->items); }
        public function toArray(): array { return $this->items; }
        public function jsonSerialize(): array { return $this->items; }
    }
}

namespace {
    function check(bool $condition, string $message): void
    {
        if (!$condition) {
            throw new \RuntimeException($message);
        }
    }

    $root = dirname(__DIR__);
    require $root . '/app/Http/Controllers/Api/TransactionController.php';
    require $root . '/app/Services/AvailabilityService.php';

    $details = new \Illuminate\Support\Collection([(object) [
        'id' => 2, 'product_id' => 3, 'bundling_id' => null, 'quantity' => 1,
    ]]);
    $transactions = new \Illuminate\Support\Collection([(object) [
        'id' => 1, 'booking_transaction_id' => 'PRIVATE',
        'start_date' => '2030-01-01', 'end_date' => '2030-01-03',
        'booking_status' => 'booking', 'detailTransactions' => $details,
        'customer' => (object) ['name' => 'PRIVATE', 'email' => 'PRIVATE'],
    ]]);
    $controller = new \App\Http\Controllers\Api\TransactionController();
    $projection = new \ReflectionMethod($controller, 'transformTransactions');
    $actual = $projection->invoke($controller, $transactions)->toArray()[0];
    check(array_keys($actual) === ['id', 'start_date', 'end_date', 'booking_status', 'details'], 'Calendar allowlist changed');
    check($actual['details']->toArray()[0] === ['id' => 2, 'product_id' => 3, 'bundling_id' => null, 'quantity' => 1], 'Calendar quantities changed');
    check(!str_contains(json_encode($actual), 'PRIVATE'), 'Calendar exposes PII');

    $service = new \ReflectionClass(\App\Services\AvailabilityService::class);
    $conflicts = $service->getMethod('formatConflictingTransactions')->invoke($service->newInstanceWithoutConstructor(), $transactions);
    check(!str_contains(json_encode($conflicts), 'PRIVATE'), 'Availability exposes PII');

    $webRoutes = file_get_contents($root . '/routes/web.php');
    check(str_contains($webRoutes, "Route::get('pdf/{order}', PdfController::class)->middleware(['auth', 'can:view_transaction'])->name('pdf');"), 'Invoice must require staff authentication and permission');

    $routes = file_get_contents($root . '/routes/api.php');
    foreach (['WhatsAppController', "'/check-transaction'", "'/google-sheet-export'", 'apiResource'] as $removed) {
        check(!str_contains($routes, $removed), 'Dead/public alias restored: ' . $removed);
    }
    check(str_contains($routes, "['auth:sanctum', 'throttle:30,1']"), 'Missing authenticated API boundary');
    foreach (['can:create_bundling::availability', 'can:update_bundling::availability', 'can:delete_bundling::availability', 'can:create_customer', 'can:update_customer', 'can:view_any_transaction'] as $permission) {
        check(str_contains($routes, $permission), 'Missing permission: ' . $permission);
    }
    $store = file_get_contents($root . '/app/Http/Controllers/Api/TransactionController.php');
    check(strpos($store, 'DB::transaction(') < strpos($store, 'Customer::firstOrCreate('), 'Customer must be created inside transaction');
    check(strpos($store, '$product->price <= 0') < strpos($store, 'Customer::firstOrCreate('), 'Reject invalid server price before customer write');
    $model = file_get_contents($root . '/app/Models/Transaction.php');
    check(substr_count($model, '->afterCommit(') === 2, 'Notifications must wait for commit');
    check(str_contains($model, '$transaction = clone $transaction;'), 'Updated notification must preserve event-time original status');
    $allocation = file_get_contents($root . '/app/Models/DetailTransaction.php');
    check(substr_count($allocation, '->lockForUpdate()') >= 2, 'Both allocation paths must lock inventory');
    foreach (['CreateTransaction', 'EditTransaction'] as $page) {
        $source = file_get_contents($root . '/app/Filament/Resources/TransactionResource/Pages/' . $page . '.php');
        check(str_contains($source, 'protected ?bool $hasDatabaseTransactions = true;'), $page . ' must commit relationships before notifying');
    }
    echo "PASS: isolated projection checks and source contract guards; no Laravel bootstrap, DB, network or env.\n";
}
