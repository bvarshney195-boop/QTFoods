<?php

namespace App\Modules\ExcelCentre\Http\Controllers;

use App\Modules\ExcelCentre\Application\ExcelTemplateRegistry;
use App\Modules\Foundation\Application\SessionService;
use App\Modules\MasterData\Application\PartyService;
use App\Modules\MasterData\Application\ProductMasterService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;

final class ExcelCentreController
{
    public function __construct(
        private readonly PartyService $partyService,
        private readonly ProductMasterService $productMasterService,
        private readonly SessionService $sessions,
    ) {}

    private function enabled(): void
    {
        abort_unless((bool) config('excel_centre.enabled', false), SymfonyResponse::HTTP_NOT_FOUND);
    }

    public function templates(): array
    {
        $this->enabled();
        return ['data' => array_values(ExcelTemplateRegistry::all())];
    }

    public function downloadTemplate(string $key): BinaryFileResponse
    {
        $this->enabled();
        $template = ExcelTemplateRegistry::find($key);
        abort_unless($template !== null, SymfonyResponse::HTTP_NOT_FOUND);

        $spreadsheet = new Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle(substr(preg_replace('/[^A-Za-z0-9 ]/', '', $template['name']), 0, 31));
        foreach ($template['headers'] as $column => $header) {
            $cell = $sheet->getCellByColumnAndRow($column + 1, 1);
            $cell->setValueExplicit($header, \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING);
            $cell->getStyle()->getFont()->setBold(true);
        }
        $sheet->freezePane('A2');
        $sheet->getRowDimension(1)->setRowHeight(30);
        $sheet->getStyle('A1:'.$sheet->getHighestColumn().'1')->getAlignment()->setWrapText(true);
        $path = tempnam(sys_get_temp_dir(), 'qt_excel_template_');
        (new Xlsx($spreadsheet))->save($path);
        $spreadsheet->disconnectWorksheets();

        return response()->download($path, $template['filename'], [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ])->deleteFileAfterSend(true);
    }

    public function preview(Request $request): array
    {
        $this->enabled();
        $request->validate(['template_key' => ['required','string'], 'file' => ['required','file','mimes:xls,xlsx','max:'.config('excel_centre.max_upload_kilobytes', 10240)]]);
        $template = ExcelTemplateRegistry::find((string) $request->string('template_key'));
        abort_unless($template !== null, SymfonyResponse::HTTP_UNPROCESSABLE_ENTITY, 'Unknown Excel format.');

        /** @var UploadedFile $file */
        $file = $request->file('file');
        abort_if(str_ends_with(strtolower($file->getClientOriginalName()), '.xlsm'), SymfonyResponse::HTTP_UNPROCESSABLE_ENTITY, 'Macro-enabled workbooks are not supported.');
        $extension = mb_strtolower($file->getClientOriginalExtension());
        $reader = IOFactory::createReader($extension === 'xls' ? 'Xls' : 'Xlsx');
        $reader->setReadDataOnly(true);
        $workbook = $reader->load($file->getRealPath());
        $issues = [];
        $rows = [];
        $totalRows = 0;
        foreach ($workbook->getWorksheetIterator() as $worksheet) {
            $headers = array_map(static fn ($value): string => trim((string) $value), $worksheet->rangeToArray('A1:'.$worksheet->getHighestColumn().'1', null, true, false)[0] ?? []);
            $expected = array_map('trim', $template['headers']);
            if ($headers !== $expected) {
                $issues[] = ['worksheet' => $worksheet->getTitle(), 'row' => 1, 'column' => null, 'existing_value' => implode(' | ', $headers), 'error' => 'Header row does not exactly match the selected supplied format.', 'suggestion' => implode(' | ', $expected)];
                continue;
            }
            $sheetRows = $worksheet->toArray('', false, true, false);
            foreach (array_slice($sheetRows, 1) as $offset => $values) {
                if (collect($values)->every(fn (mixed $value): bool => trim((string) $value) === '')) continue;
                $row = array_combine($expected, array_map(static fn (mixed $value): string => trim((string) $value), array_slice(array_pad($values, count($expected), ''), 0, count($expected))));
                $rowNumber = $offset + 2;
                $rows[] = ['worksheet' => $worksheet->getTitle(), 'row_number' => $rowNumber, 'values' => $row];
            if ($template['key'] === '01_customers_suppliers') $issues = array_merge($issues, $this->validatePartyRow($row, $worksheet->getTitle(), $rowNumber));
            if (in_array($template['key'], ['02_brands', '03_items_units'], true)) $issues = array_merge($issues, $this->validateProductRow($template['key'], $row, $worksheet->getTitle(), $rowNumber));
            }
            $totalRows += count($rows);
            if ($totalRows > (int) config('excel_centre.max_rows', 10000)) {
                $issues[] = ['worksheet' => $worksheet->getTitle(), 'row' => null, 'column' => null, 'existing_value' => $totalRows, 'error' => 'Workbook row limit exceeded.', 'suggestion' => 'Split the workbook into smaller imports.'];
                break;
            }
        }
        $workbook->disconnectWorksheets();

        if (! in_array($template['import_status'], ['AVAILABLE'], true)) {
            $issues[] = ['worksheet' => null, 'row' => null, 'column' => null, 'existing_value' => $template['import_status'], 'error' => 'This format is registered but its domain adapter is not enabled yet; no records can be committed.', 'suggestion' => 'Use a format marked operational by the administrator.'];
        }
        $id = (string) Str::uuid();
        $context = $request->attributes->get('erp.context', []);
        DB::table('excel_centre_import_batches')->insert([
            'id' => $id, 'user_id' => (string) $request->user()->id, 'company_id' => (string) ($context['company_id'] ?? ''), 'plant_id' => $context['plant_id'] ?? null,
            'template_key' => $template['key'], 'file_name' => $file->getClientOriginalName(), 'status' => $issues === [] ? 'VALID' : 'INVALID',
            'row_count' => count($rows), 'error_count' => count($issues), 'rows_json' => json_encode($rows, JSON_THROW_ON_ERROR), 'errors_json' => json_encode($issues, JSON_THROW_ON_ERROR),
            'created_entities_json' => null, 'record_version' => 1, 'created_at' => now(), 'updated_at' => now(),
        ]);
        return ['data' => ['id' => $id, 'template_key' => $template['key'], 'filename' => $file->getClientOriginalName(), 'total_rows' => count($rows), 'valid_rows' => $issues === [] ? count($rows) : 0, 'invalid_rows' => count($issues) > 0 ? count($rows) : 0, 'blocking_errors' => count($issues), 'issues' => $issues, 'commit_allowed' => $issues === [] && $template['import_status'] === 'AVAILABLE']];
    }

    public function history(): array
    {
        $this->enabled();
        $context = request()->attributes->get('erp.context', []);
        $rows = DB::table('excel_centre_import_batches')->where('user_id', request()->user()->id)->where('company_id', $context['company_id'] ?? '')->where('plant_id', $context['plant_id'] ?? null)->orderByDesc('created_at')->paginate(25, ['id','template_key','file_name','status','row_count','error_count','created_at','committed_at','rolled_back_at']);
        return ['data' => $rows->items(), 'meta' => ['current_page' => $rows->currentPage(), 'last_page' => $rows->lastPage(), 'total' => $rows->total()]];
    }

    public function show(string $id): array
    {
        $this->enabled();
        $batch = $this->batch($id);
        return ['data' => ['id' => $batch->id, 'template_key' => $batch->template_key, 'file_name' => $batch->file_name, 'status' => $batch->status, 'row_count' => $batch->row_count, 'error_count' => $batch->error_count, 'created_entities' => $batch->created_entities_json ? json_decode($batch->created_entities_json, true, 512, JSON_THROW_ON_ERROR) : [], 'created_at' => $batch->created_at, 'committed_at' => $batch->committed_at, 'rolled_back_at' => $batch->rolled_back_at]];
    }

    public function commit(string $id): array
    {
        $this->enabled();
        $context = request()->attributes->get('erp.context', []);
        $created = DB::transaction(function () use ($id, $context): array {
            $batch = DB::table('excel_centre_import_batches')->where('id', $id)->where('user_id', request()->user()->id)->lockForUpdate()->first();
            abort_unless($batch !== null, 404, 'Excel import batch not found.');
            abort_unless($batch->company_id === ($context['company_id'] ?? null) && $batch->plant_id === ($context['plant_id'] ?? null), 403);
            if ($batch->status === 'COMMITTED') return json_decode((string) $batch->created_entities_json, true, 512, JSON_THROW_ON_ERROR);
            abort_if($batch->status !== 'VALID', 422, 'Only a validated import batch can be committed.');
            abort_unless(in_array($batch->template_key, ['01_customers_suppliers', '02_brands', '03_items_units'], true), 422, 'This Excel format has no verified execution adapter. No ERP record was created.');
            $rows = json_decode($batch->rows_json, true, 512, JSON_THROW_ON_ERROR);
            $created = [];
            foreach ($rows as $index => $staged) {
                if ($batch->template_key === '01_customers_suppliers') {
                    $data = $this->partyData($staged['values'], $context, $index, (string) request()->user()->id);
                    $result = $this->partyService->create($data);
                    $created[] = ['type' => 'party', 'id' => $result['id'] ?? $result['party_id'] ?? null, 'code' => $data['code']];
                } else {
                    [$resource, $data] = $this->productData($batch->template_key, $staged['values'], $context, $index, (string) request()->user()->id, (string) $batch->id);
                    $result = $this->productMasterService->create($resource, $data);
                    $created[] = ['type' => $resource, 'id' => $result['id'] ?? null, 'code' => $data['code']];
                }
            }
            DB::table('excel_centre_import_batches')->where('id', $batch->id)->update(['status' => 'COMMITTED', 'created_entities_json' => json_encode($created, JSON_THROW_ON_ERROR), 'committed_at' => now(), 'record_version' => ((int) $batch->record_version) + 1, 'updated_at' => now()]);
            return $created;
        });
        return ['data' => ['id' => $id, 'status' => 'COMMITTED', 'created_count' => count($created), 'created_entities' => $created]];
    }

    public function errors(string $id): array
    {
        $this->enabled();
        return ['data' => json_decode((string) $this->batch($id)->errors_json, true, 512, JSON_THROW_ON_ERROR)];
    }

    public function rollback(string $id): array
    {
        $this->enabled();
        abort(422, 'Rollback is unavailable until the import execution and reversal adapter is enabled.');
    }

    public function export(string $key)
    {
        $this->enabled();
        abort_unless($key === '01_customers_suppliers', 422, 'This Excel format has no verified export adapter.');
        $context = request()->attributes->get('erp.context', []);
        $parties = DB::table('parties')->where('company_id', $context['company_id'] ?? '')->orderBy('code')->get(['code','party_kind','status','display_name','legal_name','notes']);
        $template = ExcelTemplateRegistry::find($key);
        $spreadsheet = new Spreadsheet(); $sheet = $spreadsheet->getActiveSheet(); $sheet->setTitle('Customers & Suppliers');
        foreach ($template['headers'] as $i => $header) $sheet->setCellValueExplicit(Coordinate::stringFromColumnIndex($i + 1).'1', $header, \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING);
        foreach ($parties as $rowIndex => $party) {
            $values = array_fill(0, count($template['headers']), '');
            $values[0] = $party->code; $values[1] = $party->party_kind; $values[2] = $party->status; $values[3] = $party->display_name; $values[4] = $party->legal_name; $values[9] = $party->notes ?? '';
            foreach ($values as $i => $value) $sheet->setCellValueExplicit(Coordinate::stringFromColumnIndex($i + 1).($rowIndex + 2), (string) $value, \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING);
        }
        $path = tempnam(sys_get_temp_dir(), 'qt_excel_export_'); (new Xlsx($spreadsheet))->save($path); $spreadsheet->disconnectWorksheets();
        return response()->download($path, $template['filename'], ['Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'])->deleteFileAfterSend(true);
    }

    private function batch(string $id): object
    {
        $context = request()->attributes->get('erp.context', []);
        $batch = DB::table('excel_centre_import_batches')->where('id', $id)->where('user_id', request()->user()->id)->where('company_id', $context['company_id'] ?? '')->where('plant_id', $context['plant_id'] ?? null)->first();
        abort_unless($batch !== null, 404, 'Excel import batch not found.');
        return $batch;
    }

    private function validatePartyRow(array $row, string $worksheet, int $rowNumber): array
    {
        $data = $this->partyData($row, request()->attributes->get('erp.context', []), 0, (string) request()->user()->id, false);
        $validator = Validator::make($data, ['code' => ['required','string','max:64','regex:/^[A-Z0-9][A-Z0-9_-]*$/'], 'display_name' => ['required','string'], 'legal_name' => ['required','string'], 'party_kind' => ['required','in:ORGANISATION,INDIVIDUAL'], 'roles' => ['required','array','min:1'], 'addresses.0.line_1' => ['required'], 'addresses.0.city' => ['required'], 'addresses.0.region' => ['required'], 'addresses.0.postal_code' => ['required'], 'contacts.0.name' => ['required']]);
        if (! $validator->fails()) {
            if (DB::table('parties')->where('company_id', request()->attributes->get('erp.context')['company_id'] ?? '')->where('code', $data['code'])->exists()) $validator->errors()->add('code', 'That party code already exists in the selected company.');
        }
        return collect($validator->errors()->toArray())->flatMap(fn ($messages, $field) => array_map(fn ($message) => ['worksheet' => $worksheet, 'row' => $rowNumber, 'column' => $field, 'existing_value' => $row[$field] ?? null, 'error' => $message, 'suggestion' => null], $messages))->values()->all();
    }

    private function validateProductRow(string $key, array $row, string $worksheet, int $rowNumber): array
    {
        $required = $key === '02_brands' ? ['Code *', 'Name *'] : ['Code *', 'Name *', 'Item type *', 'Base UOM *'];
        $issues = [];
        foreach ($required as $column) {
            if (trim((string) ($row[$column] ?? '')) === '') $issues[] = ['worksheet' => $worksheet, 'row' => $rowNumber, 'column' => $column, 'existing_value' => $row[$column] ?? null, 'error' => 'Required value is missing.', 'suggestion' => null];
        }
        $code = strtoupper(trim((string) ($row['Code *'] ?? '')));
        if ($code !== '') {
            $table = $key === '02_brands' ? 'brands' : 'catalog_items';
            if (DB::table($table)->where('company_id', request()->attributes->get('erp.context')['company_id'] ?? '')->whereRaw('LOWER(code) = ?', [strtolower($code)])->exists()) $issues[] = ['worksheet' => $worksheet, 'row' => $rowNumber, 'column' => 'Code *', 'existing_value' => $code, 'error' => 'Code already exists in the selected company.', 'suggestion' => null];
        }
        if ($key === '03_items_units') {
            $type = strtoupper(trim((string) ($row['Item type *'] ?? '')));
            if ($type !== '' && ! in_array($type, ProductMasterService::ITEM_TYPES, true)) $issues[] = ['worksheet' => $worksheet, 'row' => $rowNumber, 'column' => 'Item type *', 'existing_value' => $type, 'error' => 'Item type is not supported.', 'suggestion' => implode(', ', ProductMasterService::ITEM_TYPES)];
            $uom = strtoupper(trim((string) ($row['Base UOM *'] ?? '')));
            if ($uom !== '' && ! DB::table('uoms')->where('code', $uom)->exists()) $issues[] = ['worksheet' => $worksheet, 'row' => $rowNumber, 'column' => 'Base UOM *', 'existing_value' => $uom, 'error' => 'Unit of measure does not exist.', 'suggestion' => 'Use an existing UOM code.'];
        }
        return $issues;
    }

    private function partyData(array $row, array $context, int $index, string $actorId, bool $withCommand = true): array
    {
        $roles = []; foreach (['CUSTOMER' => 'Role: Customer', 'SUPPLIER' => 'Role: Supplier', 'CARRIER' => 'Role: Carrier', 'SERVICE_PROVIDER' => 'Role: Service provider'] as $role => $column) if ($this->truthy($row[$column] ?? false)) $roles[] = $role;
        $data = ['code' => strtoupper(trim((string) ($row['Party code *'] ?? '')),), 'display_name' => trim((string) ($row['Display name *'] ?? '')), 'legal_name' => trim((string) ($row['Legal name *'] ?? '')), 'party_kind' => strtoupper(trim((string) ($row['Kind *'] ?? ''))), 'status' => strtoupper(trim((string) ($row['Initial status *'] ?? 'DRAFT'))), 'notes' => trim((string) ($row['Internal notes'] ?? '')) ?: null, 'roles' => $roles ?: ['CUSTOMER'], 'addresses' => [['label' => trim((string) ($row['Address Label'] ?? 'Primary')) ?: 'Primary', 'address_type' => strtoupper(trim((string) ($row['Address Type'] ?? 'REGISTERED'))) ?: 'REGISTERED', 'line_1' => trim((string) ($row['Address line 1 *'] ?? '')), 'line_2' => trim((string) ($row['Address line 2'] ?? '')) ?: null, 'city' => trim((string) ($row['City *'] ?? '')), 'district' => trim((string) ($row['District'] ?? '')) ?: null, 'region' => trim((string) ($row['Region / state *'] ?? '')), 'postal_code' => trim((string) ($row['Postal code'] ?? '')), 'country_code' => strtoupper(trim((string) ($row['Country code'] ?? 'IN'))) ?: 'IN', 'is_primary' => true]], 'contacts' => [['name' => trim((string) ($row['Contact Name *'] ?? '')), 'job_title' => trim((string) ($row['Contact Job title'] ?? '')) ?: null, 'department' => trim((string) ($row['Contact Department'] ?? '')) ?: null, 'email' => trim((string) ($row['Contact Email'] ?? '')) ?: null, 'phone' => trim((string) ($row['Contact Phone'] ?? '')) ?: null, 'mobile' => trim((string) ($row['Contact Mobile'] ?? '')) ?: null, 'is_primary' => true]], 'tax_registrations' => [], 'commercial_terms' => ['currency_code' => strtoupper(trim((string) ($row['Currency'] ?? 'INR'))) ?: 'INR', 'payment_terms_days' => (int) ($row['Payment days'] ?? 0), 'credit_limit' => (string) ($row['Credit limit'] ?? 0), 'credit_hold' => $this->truthy($row['Credit hold'] ?? false), 'incoterm_code' => strtoupper(trim((string) ($row['Incoterm'] ?? ''))) ?: null, 'delivery_terms' => trim((string) ($row['Delivery terms'] ?? '')) ?: null]];
        if (trim((string) ($row['Tax Registration number'] ?? '')) !== '') $data['tax_registrations'][] = ['registration_type' => strtoupper(trim((string) ($row['Tax Type'] ?? 'GSTIN'))), 'registration_number' => strtoupper(trim((string) $row['Tax Registration number'])), 'country_code' => strtoupper(trim((string) ($row['Tax Country code'] ?? 'IN'))), 'is_primary' => true, 'valid_from' => trim((string) ($row['Tax Valid from'] ?? '')) ?: null, 'valid_to' => trim((string) ($row['Tax Valid to'] ?? '')) ?: null];
        return $withCommand ? $data + ['company_id' => $context['company_id'], 'plant_id' => $context['plant_id'] ?? null, 'actor_id' => $actorId, 'permissions' => $this->sessions->permissions(request()->user(), request()), 'idempotency_key' => 'excel-centre-'.$index.'-'.request()->route('id'), 'correlation_id' => request()->header('X-Correlation-ID')] : $data;
    }

    private function productData(string $key, array $row, array $context, int $index, string $actorId, string $batchId): array
    {
        $status = strtoupper(trim((string) ($row['Initial status *'] ?? 'DRAFT')));
        $common = ['code' => strtoupper(trim((string) ($row['Code *'] ?? ''))), 'status' => in_array($status, ['DRAFT', 'ACTIVE'], true) ? $status : 'DRAFT', 'company_id' => $context['company_id'], 'actor_id' => $actorId, 'permissions' => $this->sessions->permissions(request()->user(), request()), 'idempotency_key' => 'excel-centre-'.$batchId.'-'.$index, 'correlation_id' => request()->header('X-Correlation-ID')];
        if ($key === '02_brands') {
            $partyCode = strtoupper(trim((string) ($row['Agreement Party'] ?? '')));
            $partyId = $partyCode === '' ? null : DB::table('parties')->where('company_id', $context['company_id'])->where('code', $partyCode)->value('id');
            if ($partyCode !== '' && ! $partyId) abort(422, 'Agreement Party must reference an existing party code.');
            $agreements = $partyId ? [[
                'party_id' => $partyId, 'agreement_number' => strtoupper(trim((string) ($row['Agreement Number'] ?? ''))), 'agreement_type' => strtoupper(trim((string) ($row['Agreement Type'] ?? 'SUPPLY'))), 'effective_from' => trim((string) ($row['Agreement Effective from'] ?? now()->toDateString())), 'effective_to' => trim((string) ($row['Agreement Effective to'] ?? '')) ?: null, 'currency_code' => strtoupper(trim((string) ($row['Agreement Currency'] ?? 'INR'))), 'minimum_commitment' => (string) ($row['Minimum commitment'] ?? 0), 'status' => strtoupper(trim((string) ($row['Agreement Status'] ?? 'DRAFT'))), 'notes' => trim((string) ($row['Agreement Notes'] ?? '')) ?: null,
            ]] : [];
            return ['brands', $common + ['name' => trim((string) ($row['Name *'] ?? '')), 'description' => trim((string) ($row['Description'] ?? '')) ?: null, 'agreements' => $agreements]];
        }
        $brandCode = strtoupper(trim((string) ($row['Brand'] ?? '')));
        $brandId = $brandCode === '' ? null : DB::table('brands')->where('company_id', $context['company_id'])->where('code', $brandCode)->value('id');
        if ($brandCode !== '' && ! $brandId) abort(422, 'Brand must reference an existing brand code.');
        $conversions = [];
        if (trim((string) ($row['Conv: From UOM'] ?? '')) !== '' || trim((string) ($row['Conv: To UOM'] ?? '')) !== '') $conversions[] = ['from_uom_code' => strtoupper(trim((string) $row['Conv: From UOM'])), 'to_uom_code' => strtoupper(trim((string) $row['Conv: To UOM'])), 'multiplier' => (string) ($row['Conv: Multiplier'] ?? 1), 'rounding_mode' => strtoupper(trim((string) ($row['Conv: Rounding'] ?? 'NONE')))];
        return ['items', $common + ['name' => trim((string) ($row['Name *'] ?? '')), 'brand_id' => $brandId, 'item_type' => strtoupper(trim((string) ($row['Item type *'] ?? ''))), 'base_uom' => strtoupper(trim((string) ($row['Base UOM *'] ?? ''))), 'description' => trim((string) ($row['Description'] ?? '')) ?: null, 'shelf_life_days' => ($row['Shelf life days'] ?? '') === '' ? null : (int) $row['Shelf life days'], 'lot_controlled' => $this->truthy($row['Lot controlled *'] ?? false), 'conversions' => $conversions]];
    }

    private function truthy(mixed $value): bool { return in_array(strtoupper(trim((string) $value)), ['1','TRUE','YES','Y'], true); }
}
