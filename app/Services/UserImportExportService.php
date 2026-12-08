<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Maatwebsite\Excel\Facades\Excel;
use Maatwebsite\Excel\Concerns\FromCollection;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithMapping;
use Maatwebsite\Excel\Concerns\WithStyles;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

class UserImportExportService
{
    /**
     * Import users from Excel file
     */
    public function importUsers(UploadedFile $file, bool $updateExisting = false): array
    {
        try {
            // Validate file type
            $allowedMimeTypes = [
                'application/vnd.ms-excel',
                'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
                'text/csv'
            ];

            if (!in_array($file->getMimeType(), $allowedMimeTypes)) {
                throw new \Exception('File type not supported. Please use Excel (.xls, .xlsx) or CSV files.');
            }

            $reader = IOFactory::createReaderForFile($file->getRealPath());
            $reader->setReadDataOnly(true);
            $spreadsheet = $reader->load($file->getRealPath());
            $rows = $spreadsheet->getSheet(0)->toArray(null, false, false, false);
            $spreadsheet->disconnectWorksheets();

            $headers = array_map(fn ($v) => trim((string) $v), array_shift($rows) ?? []);
            if (!in_array('name', $headers) || !in_array('email', $headers)) {
                throw new \Exception('Missing required columns: name, email.');
            }

            $results = ['total' => 0, 'success' => 0, 'updated' => 0, 'failed' => 0, 'errors' => []];
            foreach ($rows as $i => $row) {
                $data = array_combine($headers, array_pad($row, count($headers), null));
                $data['name'] = trim((string) ($data['name'] ?? ''));
                $data['email'] = trim((string) ($data['email'] ?? ''));

                if ($data['name'] === '' || $data['email'] === '') {
                    continue;
                }
                $results['total']++;

                if (!filter_var($data['email'], FILTER_VALIDATE_EMAIL)) {
                    $results['failed']++;
                    $results['errors'][] = "Baris " . ($i + 2) . ": email tidak valid.";
                    continue;
                }

                $user = User::where('email', $data['email'])->first();
                if ($user && !$updateExisting) {
                    $results['failed']++;
                    $results['errors'][] = "Baris " . ($i + 2) . ": email sudah ada.";
                    continue;
                }

                $user ??= new User();
                $user->name = $data['name'];
                $user->email = $data['email'];
                if (!empty($data['password'])) {
                    $user->password = Hash::make((string) $data['password']);
                }
                $user->save();

                if ($user->wasRecentlyCreated) {
                    $results['success']++;
                } else {
                    $results['updated']++;
                }
            }

            return $results;

        } catch (\Exception $e) {
            return [
                'total' => 0,
                'success' => 0,
                'failed' => 0,
                'updated' => 0,
                'errors' => ['Error: ' . $e->getMessage()]
            ];
        }
    }

    /**
     * Export users to Excel
     */
    public function exportUsers(array $userIds = null): string
    {
        $export = new UserExport($userIds);
        $filename = 'users_export_' . date('Y-m-d_H-i-s') . '.xlsx';
        
        Excel::store($export, $filename, 'public');
        
        return Storage::disk('public')->path($filename);
    }

    /**
     * Generate Excel template for import
     */
    public function generateTemplate(): string
    {
        $template = new UserImportTemplate();
        $filename = 'user_import_template.xlsx';
        
        Excel::store($template, $filename, 'public');
        
        return Storage::disk('public')->path($filename);
    }

    /**
     * Validate Excel file structure
     */
    public function validateFileStructure(UploadedFile $file): array
    {
        try {
            $reader = IOFactory::createReaderForFile($file->getRealPath());
            $reader->setReadDataOnly(true);
            $spreadsheet = $reader->load($file->getRealPath());
            $rows = $spreadsheet->getSheet(0)->toArray(null, false, false, false);
            $spreadsheet->disconnectWorksheets();

            $headers = array_map(fn ($v) => trim((string) $v), array_shift($rows) ?? []);

            if (empty($headers)) {
                return [
                    'valid' => false,
                    'errors' => ['File is empty or corrupted']
                ];
            }

            $expectedHeaders = ['name', 'email', 'password']; // Define expected headers
            $missingHeaders = array_diff($expectedHeaders, $headers);

            if (!empty($missingHeaders)) {
                return [
                    'valid' => false,
                    'errors' => [
                        'Missing required columns: ' . implode(', ', $missingHeaders),
                        'Expected columns: ' . implode(', ', $expectedHeaders)
                    ]
                ];
            }

            return [
                'valid' => true,
                'total_rows' => count($rows),
                'headers' => $headers
            ];

        } catch (\Exception $e) {
            return [
                'valid' => false,
                'errors' => ['File validation error: ' . $e->getMessage()]
            ];
        }
    }
}

/**
 * User Export Class
 */
class UserExport implements FromCollection, WithHeadings, WithMapping, WithStyles
{
    protected $userIds;

    public function __construct(array $userIds = null)
    {
        $this->userIds = $userIds;
    }

    public function collection()
    {
        $query = User::query();
        
        if ($this->userIds) {
            $query->whereIn('id', $this->userIds);
        }
        
        return $query->get();
    }

    public function headings(): array
    {
        return [
            'ID',
            'Nama',
            'Email',
            'Email Verified At',
            'Roles',
            'Tanggal Dibuat',
            'Terakhir Update'
        ];
    }

    public function map($user): array
    {
        return [
            $user->id,
            $user->name,
            $user->email,
            $user->email_verified_at?->format('Y-m-d H:i:s'),
            $user->roles->pluck('name')->implode(', '),
            $user->created_at?->format('Y-m-d H:i:s'),
            $user->updated_at?->format('Y-m-d H:i:s')
        ];
    }

    public function styles(Worksheet $sheet)
    {
        return [
            // Style the first row as bold text
            1 => ['font' => ['bold' => true]],
            
            // Set auto width for all columns
            'A:G' => ['alignment' => ['wrapText' => true]]
        ];
    }
}

/**
 * User Import Template Class
 */
class UserImportTemplate implements FromCollection, WithHeadings, WithStyles
{
    public function collection()
    {
        // Return empty collection with sample data
        return collect([
            [
                'John Admin',
                'admin@example.com',
                'password123',
                'admin',
            ]
        ]);
    }

    public function headings(): array
    {
        return ['name', 'email']; // Define expected headers
    }

    public function styles(Worksheet $sheet)
    {
        // Set header row style
        $sheet->getStyle('A1:D1')->applyFromArray([
            'font' => [
                'bold' => true,
                'color' => ['rgb' => 'FFFFFF']
            ],
            'fill' => [
                'fillType' => 'solid',
                'startColor' => ['rgb' => '4CAF50']
            ]
        ]);
     
        // Set sample data row style
        $sheet->getStyle('A2:D2')->applyFromArray([
            'fill' => [
                'fillType' => 'solid',
                'startColor' => ['rgb' => 'E8F5E8']
            ]
        ]);
     
        // Auto-size columns
        foreach (range('A', 'D') as $column) {
            $sheet->getColumnDimension($column)->setAutoSize(true);
        }
     
        // Add data validation for roles column (D)
        $validation = $sheet->getCell('D2')->getDataValidation();
        $validation->setType(\PhpOffice\PhpSpreadsheet\Cell\DataValidation::TYPE_LIST);
        $validation->setErrorStyle(\PhpOffice\PhpSpreadsheet\Cell\DataValidation::STYLE_INFORMATION);
        $validation->setAllowBlank(false);
        $validation->setShowInputMessage(true);
        $validation->setShowErrorMessage(true);
        $validation->setShowDropDown(true);
        $validation->setErrorTitle('Input error');
        $validation->setError('Value is not in list.');
        $validation->setPromptTitle('Pick from list');
        $validation->setPrompt('Please pick a value from the drop-down list.');
        $validation->setFormula1('"super_admin,admin,staff,panel_user"');
     
        return [];
    }
}
