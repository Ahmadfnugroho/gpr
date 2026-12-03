<?php

require __DIR__ . '/../vendor/autoload.php';

use App\Services\CustomerImportExportService;
use Illuminate\Container\Container;
use Illuminate\Support\Facades\Facade;
use Illuminate\Translation\ArrayLoader;
use Illuminate\Translation\Translator;
use Illuminate\Validation\Factory;
use Illuminate\Validation\ValidationException;

$container = new Container();
Container::setInstance($container);
Facade::setFacadeApplication($container);
$container->instance('validator', new Factory(new Translator(new ArrayLoader(), 'en'), $container));
$service = new CustomerImportExportService();
$check = function (bool $condition, string $message): void {
    if (!$condition) {
        throw new RuntimeException($message);
    }
};

$row = ['name' => 'Fixture', 'phone_number_1' => '081234567890', 'gender' => 'p', 'status' => 'active'];
$data = $service->validateRow($row + ['password' => 'ignored', 'email_verified_at' => 'ignored', 'id' => 42]);
$check($data === $row, 'Only declared profile columns may survive validation.');
$check($data['phone_number_1'] === '081234567890', 'Leading phone zero must survive.');
$check(count($service->headers()) === 13, 'Template must match existing importer columns.');
foreach ([['name' => ''], ['phone_number_1' => ''], ['email' => 'invalid'], ['status' => 'unknown'], ['gender' => 'unknown'], ['phone_number_1' => 812345], ['name' => str_repeat('x', 256)]] as $invalid) {
    try {
        $service->validateRow(array_replace($row, $invalid));
        throw new RuntimeException('Invalid row accepted: ' . implode(',', array_keys($invalid)));
    } catch (ValidationException $e) {
        $check($e->validator->fails(), 'Validation failure expected.');
    }
}

$path = null;
try {
    $method = new ReflectionMethod($service, 'writeWorkbook');
    $values = array_fill(0, count($service->headers()), '');
    $values[0] = '=not_a_formula';
    $values[2] = '081234567890';
    $path = $method->invoke($service, [$values]);
    $spreadsheet = \PhpOffice\PhpSpreadsheet\IOFactory::load($path);
    $sheet = $spreadsheet->getActiveSheet();
    $check($sheet->getCell('A2')->getDataType() === 's', 'Export must store text, not formulas.');
    $check($sheet->getCell('C2')->getValue() === '081234567890', 'Workbook must preserve phone text.');
    $check($sheet->rangeToArray('A1:M1')[0] === $service->headers(), 'Workbook headings must match mapping.');
    $spreadsheet->disconnectWorksheets();
} finally {
    if ($path !== null) {
        unlink($path);
    }
}

$user = new \App\Models\User();
$user->id = 7;
$auth = new class($user) {
    public function __construct(public $user) {}
    public function id() { return $this->user?->id; }
};
$container->instance(\Illuminate\Contracts\Auth\Factory::class, $auth);
$cache = new \Illuminate\Cache\Repository(new \Illuminate\Cache\ArrayStore());
$container->instance('cache', $cache);
$gate = new \Illuminate\Auth\Access\Gate($container, fn () => $auth->user);
$container->instance(\Illuminate\Contracts\Auth\Access\Gate::class, $gate);
$allowed = true;
$gate->before(function () use (&$allowed) { return $allowed; });
$results = ['total' => 1, 'success' => 1, 'updated' => 0, 'failed' => 0, 'errors' => []];
$cache->put('customer_import_results_fixture', ['user_id' => 7, 'results' => $results]);
$check($service->getImportResults('fixture') === $results, 'Owner must receive import results.');
$check($service->getImportStatus('fixture') === ['status' => 'completed'], 'Completed status contract changed.');
$user->id = 8;
$check($service->getImportResults('fixture') === null, 'Other user must not receive results.');
$check($service->getImportStatus('fixture') === ['status' => 'not_found'], 'Other user must not receive status.');
$allowed = false;
foreach (['getImportResults', 'getImportStatus', 'generateTemplate'] as $method) {
    try {
        $service->$method('fixture');
        throw new RuntimeException('Denied operation accepted: ' . $method);
    } catch (\Illuminate\Auth\Access\AuthorizationException $e) {
    }
}
echo "PASS: customer mapping, validation, workbook text safety, authorization, per-user results; no DB/network.\n";
