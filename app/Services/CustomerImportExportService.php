<?php

namespace App\Services;

use App\Filament\Imports\CustomerImporter;
use App\Models\Customer;
use Filament\Actions\Imports\Models\Import;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

class CustomerImportExportService
{
    public function headers(): array
    {
        return array_map(fn ($column) => $column->getName(), CustomerImporter::getColumns());
    }

    public function validateRow(array $row): array
    {
        $rules = [];
        foreach (CustomerImporter::getColumns() as $column) {
            $rules[$column->getName()] = $column->getDataValidationRules();
        }

        return Validator::make(array_intersect_key($row, $rules), $rules)->validate();
    }

    private function readRows(UploadedFile $file): array
    {
        Validator::make(['file' => $file], ['file' => 'required|file|mimes:xlsx,xls,csv|max:15360'])->validate();
        $reader = IOFactory::createReaderForFile($file->getRealPath());
        $reader->setReadDataOnly(true);
        $spreadsheet = $reader->load($file->getRealPath());
        try {
            // Never evaluate formulas supplied by an upload.
            $rows = $spreadsheet->getSheet(0)->toArray(null, false, false, false);
            $headers = array_map(fn ($value) => trim((string) $value), array_shift($rows) ?? []);
            if (count($headers) !== count(array_unique($headers)) || array_diff(['name', 'phone_number_1'], $headers)) {
                throw ValidationException::withMessages(['file' => 'Kolom name dan phone_number_1 wajib tersedia; nama kolom harus unik.']);
            }
            $mapped = [];
            foreach ($rows as $index => $row) {
                if (count(array_filter($row, fn ($value) => $value !== null && $value !== '')) === 0) {
                    continue;
                }
                $mapped[$index + 2] = array_combine($headers, $row);
            }
            if (!$mapped) {
                throw ValidationException::withMessages(['file' => 'File tidak berisi data pelanggan.']);
            }
            return $mapped;
        } finally {
            $spreadsheet->disconnectWorksheets();
        }
    }

    public function validateFileStructure(UploadedFile $file): array
    {
        Gate::authorize('create', Customer::class);
        try {
            $rows = $this->readRows($file);
            return ['valid' => true, 'total_rows' => count($rows), 'headers' => array_keys(reset($rows))];
        } catch (ValidationException $e) {
            return ['valid' => false, 'errors' => $e->validator->errors()->all()];
        }
    }

    public function importCustomers(UploadedFile $file, bool $updateExisting = false): array
    {
        Gate::authorize('create', Customer::class);
        $rows = $this->readRows($file);
        $results = ['total' => count($rows), 'success' => 0, 'updated' => 0, 'failed' => 0, 'errors' => []];
        $headers = $this->headers();
        foreach ($rows as $number => $row) {
            try {
                $data = $this->validateRow($row);
                $importer = new SynchronousCustomerImporter(new Import(), array_combine($headers, $headers), ['update_existing' => $updateExisting]);
                DB::transaction(fn () => $importer($data));
                $results[$importer->updated ? 'updated' : 'success']++;
            } catch (ValidationException $e) {
                $results['failed']++;
                $results['errors'][] = "Baris {$number}: " . implode(' ', $e->validator->errors()->all());
            } catch (\Illuminate\Auth\Access\AuthorizationException $e) {
                throw $e;
            } catch (\Exception $e) {
                $results['failed']++;
                $results['errors'][] = "Baris {$number}: gagal menyimpan pelanggan.";
            }
        }
        return $results;
    }

    public function exportCustomers(?array $customerIds = null): string
    {
        Gate::authorize('viewAny', Customer::class);
        if ($customerIds !== null) {
            Validator::make(['ids' => $customerIds], ['ids' => 'array', 'ids.*' => 'required|integer|min:1'])->validate();
        }
        $query = Customer::with('customerPhoneNumbers');
        if ($customerIds !== null) {
            $query->whereIn('id', $customerIds);
        }
        $rows = [];
        foreach ($query->get() as $customer) {
            Gate::authorize('view', $customer);
            $row = [];
            foreach ($this->headers() as $header) {
                $row[] = match ($header) {
                    'phone_number_1' => $customer->customerPhoneNumbers->get(0)?->phone_number,
                    'phone_number_2' => $customer->customerPhoneNumbers->get(1)?->phone_number,
                    default => $customer->getAttribute($header),
                };
            }
            $rows[] = $row;
        }
        return $this->writeWorkbook($rows);
    }

    public function generateTemplate(): string
    {
        Gate::authorize('create', Customer::class);
        return $this->writeWorkbook([]);
    }

    private function writeWorkbook(array $rows): string
    {
        $spreadsheet = new Spreadsheet();
        $path = tempnam(sys_get_temp_dir(), 'customer_');
        if ($path === false) {
            throw new \RuntimeException('Tidak dapat membuat file sementara.');
        }
        if (!rename($path, $path . '.xlsx')) {
            unlink($path);
            throw new \RuntimeException('Tidak dapat menyiapkan file Excel.');
        }
        $path .= '.xlsx';
        try {
            foreach ([$this->headers(), ...$rows] as $index => $row) {
                foreach ($row as $column => $value) {
                    $spreadsheet->getActiveSheet()->setCellValueExplicit([$column + 1, $index + 1], (string) $value, DataType::TYPE_STRING);
                }
            }
            (new Xlsx($spreadsheet))->save($path);
            return $path;
        } catch (\Throwable $e) {
            unlink($path);
            throw $e;
        } finally {
            $spreadsheet->disconnectWorksheets();
        }
    }

    public function getImportResults(string $importId): ?array
    {
        Gate::authorize('create', Customer::class);
        $entry = Cache::get("customer_import_results_{$importId}");
        if (!$entry || !auth()->id() || (string) ($entry['user_id'] ?? '') !== (string) auth()->id()) {
            return null;
        }
        return $entry['results'];
    }

    public function getImportStatus(string $importId): array
    {
        $results = $this->getImportResults($importId);
        // ponytail: the existing job stores only final results, not running progress.
        return ['status' => $results === null ? 'not_found' : 'completed'];
    }
}

class SynchronousCustomerImporter extends CustomerImporter
{
    public bool $updated = false;

    public function resolveRecord(): ?Customer
    {
        $record = parent::resolveRecord();
        if ($record->exists) {
            if (!$this->options['update_existing']) {
                throw ValidationException::withMessages(['customer' => 'Pelanggan sudah ada; pembaruan tidak diaktifkan.']);
            }
            Gate::authorize('update', $record);
            $this->updated = true;
        }
        return $record;
    }
}
