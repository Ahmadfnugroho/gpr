<?php

// Run: php scripts/test-customer-import.php. Actual importer; in-memory model double, no app bootstrap or .env.
namespace App\Models {
    require dirname(__DIR__) . '/vendor/autoload.php';

    class Customer extends \Illuminate\Database\Eloquent\Model
    {
        public const STATUS_ACTIVE = 'active';
        protected $guarded = [];
        public static array $rows = [];
        public static int $writes = 0;
        public array $phones = [];

        public static function where($field, $value)
        {
            return new class($field, $value) {
                public function __construct(private $field, private $value) {}
                public function first() {
                    foreach (Customer::$rows as $row) {
                        if ($row->{$this->field} === $this->value) return $row;
                    }
                    return null;
                }
            };
        }

        public static function whereHas($relation, $callback)
        {
            if ($relation !== 'customerPhoneNumbers') throw new \RuntimeException('Unexpected relation');
            $query = new class {
                public $phone;
                public function where($field, $value) {
                    if ($field !== 'phone_number') throw new \RuntimeException('Unexpected phone field');
                    $this->phone = $value;
                }
                public function first() {
                    foreach (Customer::$rows as $row) {
                        if (in_array($this->phone, $row->phones, true)) return $row;
                    }
                    return null;
                }
            };
            $callback($query);
            return $query;
        }

        public function save(array $options = [])
        {
            ++self::$writes;
            $this->wasRecentlyCreated = !$this->exists;
            if (!$this->exists) self::$rows[] = $this;
            $this->exists = true;
            return true;
        }

        public function customerPhoneNumbers()
        {
            return new class($this) {
                public function __construct(private Customer $customer) {}
                public function delete() { ++Customer::$writes; $this->customer->phones = []; }
                public function create($data) { ++Customer::$writes; $this->customer->phones[] = $data['phone_number']; }
            };
        }
    }
}

namespace {
    use App\Filament\Imports\CustomerImporter;
    use App\Models\Customer;
    use Filament\Actions\Imports\Exceptions\RowImportFailedException;
    use Filament\Actions\Imports\Models\Import;

    $app = new Illuminate\Foundation\Application(dirname(__DIR__));
    $app->instance('env', 'testing');
    $app->instance('config', new Illuminate\Config\Repository());
    Illuminate\Support\Facades\Facade::setFacadeApplication($app);
    foreach ([Illuminate\Filesystem\FilesystemServiceProvider::class, Illuminate\Translation\TranslationServiceProvider::class, Illuminate\Validation\ValidationServiceProvider::class] as $provider) {
        $app->register($provider);
    }
    Illuminate\Support\Facades\Http::preventStrayRequests();
    $app->boot();

    function checkImport($condition, $message) {
        if (!$condition) throw new RuntimeException($message);
    }

    $checkbox = CustomerImporter::getOptionsFormComponents()[0];
    checkImport($checkbox->getName() === 'updateExisting' && $checkbox->getDefaultState() === false, 'Checkbox contract');
    $passed = 0;
    foreach ([[], ['updateExisting' => false], ['updateExisting' => true]] as $options) {
        foreach (['email', 'phone', 'new', 'invalid'] as $match) {
            $existing = new Customer(['name' => 'Original', 'email' => 'original@example.test']);
            $existing->exists = true;
            $existing->phones = ['628123456789', '628987654321'];
            Customer::$rows = [$existing];
            Customer::$writes = 0;
            $before = $existing->getAttributes();
            $phones = $existing->phones;
            $data = ['name' => 'Imported', 'email' => $match === 'email' ? 'original@example.test' : 'new@example.test',
                'phone_number_1' => $match === 'phone' ? $phones[0] : '628111111111', 'phone_number_2' => '628222222222', 'gender' => 'p'];
            if ($match === 'invalid') $data['name'] = '';
            $importer = new CustomerImporter(new Import(), array_combine(array_keys($data), array_keys($data)), $options);
            $blocked = in_array($match, ['email', 'phone'], true) && !($options['updateExisting'] ?? false);
            try {
                $importer($data);
                checkImport(!$blocked && $match !== 'invalid', 'Expected row rejection');
                $record = $importer->getRecord();
                checkImport($record->name === 'Imported' && $record->gender === 'female', 'Actual fill/beforeSave hooks');
                checkImport($record->phones === [$data['phone_number_1'], $data['phone_number_2']], 'Actual afterSave phone replacement');
                checkImport(count(Customer::$rows) === ($match === 'new' ? 2 : 1), 'Unexpected record count');
                checkImport(($record === $existing) === ($match !== 'new'), 'Wrong record updated');
            } catch (RowImportFailedException $e) {
                checkImport($blocked, 'Unexpected duplicate rejection');
            } catch (Illuminate\Validation\ValidationException $e) {
                checkImport($match === 'invalid', 'Unexpected validation failure');
            }
            if ($blocked || $match === 'invalid' || $match === 'new') {
                checkImport($existing->getAttributes() === $before && $existing->phones === $phones, 'Existing customer changed');
            }
            if ($blocked || $match === 'invalid') checkImport(Customer::$writes === 0, 'Rejected row wrote data');
            ++$passed;
        }
    }
    echo "PASS: {$passed} actual importer cases (missing/off/on; email/phone/new/invalid), checkbox default. No DB/network/notifications.\n";
}
