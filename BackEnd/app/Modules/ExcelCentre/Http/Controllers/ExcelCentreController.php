<?php

namespace App\Modules\ExcelCentre\Http\Controllers;

use App\Modules\ExcelCentre\Application\ExcelTemplateRegistry;
use App\Modules\Foundation\Application\SessionService;
use App\Modules\MasterData\Application\PartyService;
use App\Modules\MasterData\Application\ProductMasterService;
use App\Modules\Procurement\Application\PurchaseRequisitionService;
use App\Modules\Finance\Application\FinanceOperationsService;
use App\Modules\Sales\Application\OrderToCashService;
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
        private readonly PurchaseRequisitionService $purchaseRequisitionService,
        private readonly FinanceOperationsService $financeOperationsService,
        private readonly OrderToCashService $orderToCashService,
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
            if (in_array($template['key'], ['02_brands', '03_items_units', '04_products_skus', '05_recipes', '06_production_steps'], true)) $issues = array_merge($issues, $this->validateProductRow($template['key'], $row, $worksheet->getTitle(), $rowNumber));
            if ($template['key'] === '10_purchase_requisition') $issues = array_merge($issues, $this->validateRequisitionRow($row, $worksheet->getTitle(), $rowNumber));
            if (in_array($template['key'], ['28_bank_accounts', '29_expenses', '31_overhead_costs', '32_fixed_assets', '33_employees', '34_payroll'], true)) $issues = array_merge($issues, $this->validateFinanceRow($template['key'], $row, $worksheet->getTitle(), $rowNumber));
            if ($template['key'] === '22_sales_leads') $issues = array_merge($issues, $this->validateLeadRow($row, $worksheet->getTitle(), $rowNumber));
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
            abort_unless(in_array($batch->template_key, ['01_customers_suppliers', '02_brands', '03_items_units', '04_products_skus', '05_recipes', '06_production_steps', '10_purchase_requisition', '22_sales_leads', '28_bank_accounts', '29_expenses', '31_overhead_costs', '32_fixed_assets', '33_employees', '34_payroll'], true), 422, 'This Excel format has no verified execution adapter. No ERP record was created.');
            $rows = json_decode($batch->rows_json, true, 512, JSON_THROW_ON_ERROR);
            if ($batch->template_key === '10_purchase_requisition') $rows = $this->groupRows($rows, 'Requisition number *');
            if ($batch->template_key === '29_expenses') $rows = $this->groupRows($rows, 'Expense Number *');
            $created = [];
            foreach ($rows as $index => $staged) {
                if ($batch->template_key === '01_customers_suppliers') {
                    $data = $this->partyData($staged['values'], $context, $index, (string) request()->user()->id);
                    $result = $this->partyService->create($data);
                    $created[] = ['type' => 'party', 'id' => $result['id'] ?? $result['party_id'] ?? null, 'code' => $data['code']];
                } else {
                    if ($batch->template_key === '10_purchase_requisition') {
                        $data = $this->requisitionData($staged, $context, $index, (string) request()->user()->id, (string) $batch->id);
                        $result = $this->purchaseRequisitionService->create($data);
                        $created[] = ['type' => 'purchase_requisition', 'id' => $result['id'] ?? null, 'code' => $data['requisition_number']];
                    } elseif ($batch->template_key === '22_sales_leads') {
                        $data = $this->leadData($staged['values'], $context, $index, (string) request()->user()->id, (string) $batch->id);
                        $result = $this->orderToCashService->createLead($data);
                        $created[] = ['type' => 'sales_lead', 'id' => $result['id'] ?? null, 'code' => $data['lead_number']];
                    } elseif (in_array($batch->template_key, ['28_bank_accounts', '29_expenses', '31_overhead_costs', '32_fixed_assets', '33_employees', '34_payroll'], true)) {
                        [$method, $data, $type, $code] = $this->financeData($batch->template_key, $batch->template_key === '29_expenses' ? $staged : $staged['values'], $context, $index, (string) request()->user()->id, (string) $batch->id);
                        $result = $method === 'upsertBankAccount' ? $this->financeOperationsService->{$method}(null, $data) : $this->financeOperationsService->{$method}($data);
                        $created[] = ['type' => $type, 'id' => $result['id'] ?? null, 'code' => $code];
                    } else {
                        [$resource, $data] = $this->productData($batch->template_key, $staged['values'], $context, $index, (string) request()->user()->id, (string) $batch->id);
                        $result = $this->productMasterService->create($resource, $data);
                        $created[] = ['type' => $resource, 'id' => $result['id'] ?? null, 'code' => $data['code']];
                    }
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
        $context = request()->attributes->get('erp.context', []);
        $template = ExcelTemplateRegistry::find($key);
        abort_unless($template !== null && $template['export_status'] === 'AVAILABLE', 422, 'This Excel format has no verified export adapter.');
        $rows = $this->exportRows($key, $context);
        $spreadsheet = new Spreadsheet(); $sheet = $spreadsheet->getActiveSheet(); $sheet->setTitle(substr(preg_replace('/[^A-Za-z0-9 ]/', '', $template['name']), 0, 31));
        foreach ($template['headers'] as $i => $header) $sheet->setCellValueExplicit(Coordinate::stringFromColumnIndex($i + 1).'1', $header, \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING);
        foreach ($rows as $rowIndex => $values) {
            foreach ($values as $i => $value) $sheet->setCellValueExplicit(Coordinate::stringFromColumnIndex($i + 1).($rowIndex + 2), (string) $value, \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING);
        }
        $path = tempnam(sys_get_temp_dir(), 'qt_excel_export_'); (new Xlsx($spreadsheet))->save($path); $spreadsheet->disconnectWorksheets();
        return response()->download($path, $template['filename'], ['Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'])->deleteFileAfterSend(true);
    }

    private function exportRows(string $key, array $context): array
    {
        $company = $context['company_id'] ?? '';
        $plant = $context['plant_id'] ?? null;
        $rows = [];
        $add = function (array $values) use (&$rows): void { $rows[] = $values; };
        if ($key === '01_customers_suppliers') foreach (DB::table('parties')->where('company_id', $company)->orderBy('code')->get() as $r) $add([$r->code, $r->party_kind, $r->status, $r->display_name, $r->legal_name, '', '', '', '', $r->notes ?? '']);
        elseif ($key === '02_brands') foreach (DB::table('brands')->where('company_id', $company)->orderBy('code')->get() as $r) $add([$r->code, $r->status, $r->name, $r->description ?? '']);
        elseif ($key === '03_items_units') foreach (DB::table('catalog_items')->where('company_id', $company)->orderBy('code')->get() as $r) $add([$r->code, $r->status, $r->name, '', $r->item_type, $r->base_uom, $r->shelf_life_days ?? '', '', $r->description ?? '']);
        elseif ($key === '04_products_skus') foreach (DB::table('items')->where('company_id', $company)->orderBy('code')->get() as $r) { $catalog = DB::table('catalog_items')->where('id', $r->catalog_item_id)->value('code'); $add([$r->code, $r->status, $r->name, $catalog ?? '', $r->barcode ?? '', $r->pack_quantity, $r->pack_uom_code, $r->description ?? '']); }
        elseif ($key === '05_recipes') foreach (DB::table('recipes')->where('company_id', $company)->orderBy('code')->get() as $r) { $sku = DB::table('items')->where('id', $r->output_sku_id)->value('code'); $add([$r->code, $r->status, $r->name, $sku ?? '', $r->revision, $r->calculation_model, $r->basis_quantity, $r->basis_uom_code, $r->output_quantity, $r->output_uom_code, $r->yield_percent, '', '', '', '', '', '', '', '', $r->effective_from, $r->effective_to ?? '', $r->notes ?? '']); }
        elseif ($key === '06_production_steps') foreach (DB::table('production_routes')->where('company_id', $company)->orderBy('code')->get() as $r) { $item = DB::table('catalog_items')->where('id', $r->catalog_item_id)->value('code'); $add([$r->code, $r->status, $r->name, $item ?? '', $r->description ?? '']); }
        elseif ($key === '22_sales_leads') foreach (DB::table('sales_leads')->where('company_id', $company)->when($plant, fn ($q) => $q->where('plant_id', $plant))->orderBy('lead_number')->get() as $r) { $customer = $r->customer_party_id ? DB::table('parties')->where('id', $r->customer_party_id)->value('code') : ''; $add([$r->lead_number, $customer, $r->company_name, $r->contact_name, $r->contact_email ?? '', $r->contact_phone ?? '', $r->source, $r->enquiry_date, $r->expected_close_date ?? '', $r->estimated_value, $r->notes ?? '']); }
        elseif ($key === '28_bank_accounts') foreach (DB::table('bank_accounts')->where('company_id', $company)->orderBy('account_code')->get() as $r) $add([$r->account_code, $r->bank_name, $r->account_name, $r->masked_account_number, $r->ifsc_code]);
        elseif ($key === '31_overhead_costs') foreach (DB::table('overhead_pools')->where('company_id', $company)->where('plant_id', $plant)->orderBy('pool_code')->get() as $r) { $account = DB::table('chart_accounts')->where('id', $r->expense_account_id)->value('account_code'); $add([$r->pool_code, $r->name, $account ?? '', $r->allocation_basis, $r->rate]); }
        elseif ($key === '32_fixed_assets') foreach (DB::table('assets')->where('company_id', $company)->where('plant_id', $plant)->orderBy('asset_number')->get() as $r) { $a = DB::table('chart_accounts')->where('id', $r->asset_account_id)->value('account_code'); $d = DB::table('chart_accounts')->where('id', $r->depreciation_account_id)->value('account_code'); $e = DB::table('chart_accounts')->where('id', $r->depreciation_expense_account_id)->value('account_code'); $add([$r->asset_number, $r->name, $r->category, $r->acquisition_date, $r->acquisition_cost, $r->residual_value, $r->useful_life_months, $a ?? '', $d ?? '', $e ?? '']); }
        elseif ($key === '33_employees') foreach (DB::table('employees')->where('company_id', $company)->where('plant_id', $plant)->orderBy('employee_number')->get() as $r) { $a = DB::table('chart_accounts')->where('id', $r->expense_account_id)->value('account_code'); $p = DB::table('chart_accounts')->where('id', $r->payable_account_id)->value('account_code'); $add([$r->employee_number, $r->name, $r->department, $r->monthly_gross, $r->monthly_deductions, $a ?? '', $p ?? '']); }
        elseif ($key === '34_payroll') foreach (DB::table('payroll_runs')->where('company_id', $company)->where('plant_id', $plant)->orderBy('run_number')->get() as $r) $add([$r->run_number, $r->period_start, $r->period_end, '']);
        return $rows;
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
        $required = match ($key) {
            '02_brands' => ['Code *', 'Name *'],
            '03_items_units' => ['Code *', 'Name *', 'Item type *', 'Base UOM *'],
            '04_products_skus' => ['Code *', 'Name *', 'Catalog item *', 'Pack quantity *', 'Pack UOM *', 'Pack Code *', 'Pack Name *', 'Pack Line UOM *', 'Pack Line Quantity *'],
            '05_recipes' => ['Code *', 'Name *', 'Output SKU *', 'Revision *', 'Recipe basis quantity *', 'Recipe basis UOM *', 'Output quantity *', 'Output UOM *', 'Effective from *', 'Component SKU *', 'Sequence *', 'Component Quantity *', 'Component UOM *'],
            default => ['Code *', 'Name *', 'Catalog item *', 'Op Sequence *', 'Op Name *', 'Work centre *'],
        };
        $issues = [];
        foreach ($required as $column) {
            if (trim((string) ($row[$column] ?? '')) === '') $issues[] = ['worksheet' => $worksheet, 'row' => $rowNumber, 'column' => $column, 'existing_value' => $row[$column] ?? null, 'error' => 'Required value is missing.', 'suggestion' => null];
        }
        $code = strtoupper(trim((string) ($row['Code *'] ?? '')));
        if ($code !== '') {
            $table = $key === '02_brands' ? 'brands' : ($key === '03_items_units' ? 'catalog_items' : ($key === '04_products_skus' ? 'items' : ($key === '05_recipes' ? 'recipes' : 'production_routes')));
            if (DB::table($table)->where('company_id', request()->attributes->get('erp.context')['company_id'] ?? '')->whereRaw('LOWER(code) = ?', [strtolower($code)])->exists()) $issues[] = ['worksheet' => $worksheet, 'row' => $rowNumber, 'column' => 'Code *', 'existing_value' => $code, 'error' => 'Code already exists in the selected company.', 'suggestion' => null];
        }
        if ($key === '03_items_units') {
            $type = strtoupper(trim((string) ($row['Item type *'] ?? '')));
            if ($type !== '' && ! in_array($type, ProductMasterService::ITEM_TYPES, true)) $issues[] = ['worksheet' => $worksheet, 'row' => $rowNumber, 'column' => 'Item type *', 'existing_value' => $type, 'error' => 'Item type is not supported.', 'suggestion' => implode(', ', ProductMasterService::ITEM_TYPES)];
            $uom = strtoupper(trim((string) ($row['Base UOM *'] ?? '')));
            if ($uom !== '' && ! DB::table('uoms')->where('code', $uom)->exists()) $issues[] = ['worksheet' => $worksheet, 'row' => $rowNumber, 'column' => 'Base UOM *', 'existing_value' => $uom, 'error' => 'Unit of measure does not exist.', 'suggestion' => 'Use an existing UOM code.'];
        }
        if ($key === '04_products_skus' && ! DB::table('catalog_items')->where('company_id', request()->attributes->get('erp.context')['company_id'] ?? '')->where('code', strtoupper(trim((string) ($row['Catalog item *'] ?? ''))))->exists()) $issues[] = ['worksheet' => $worksheet, 'row' => $rowNumber, 'column' => 'Catalog item *', 'existing_value' => $row['Catalog item *'] ?? null, 'error' => 'Catalog item code does not exist.', 'suggestion' => 'Import the item first.'];
        if ($key === '05_recipes' && ! DB::table('items')->where('company_id', request()->attributes->get('erp.context')['company_id'] ?? '')->where('code', strtoupper(trim((string) ($row['Output SKU *'] ?? ''))))->exists()) $issues[] = ['worksheet' => $worksheet, 'row' => $rowNumber, 'column' => 'Output SKU *', 'existing_value' => $row['Output SKU *'] ?? null, 'error' => 'Output SKU code does not exist.', 'suggestion' => 'Import the SKU first.'];
        if ($key === '06_production_steps' && ! DB::table('catalog_items')->where('company_id', request()->attributes->get('erp.context')['company_id'] ?? '')->where('code', strtoupper(trim((string) ($row['Catalog item *'] ?? ''))))->exists()) $issues[] = ['worksheet' => $worksheet, 'row' => $rowNumber, 'column' => 'Catalog item *', 'existing_value' => $row['Catalog item *'] ?? null, 'error' => 'Catalog item code does not exist.', 'suggestion' => 'Import the item first.'];
        return $issues;
    }

    private function validateRequisitionRow(array $row, string $worksheet, int $rowNumber): array
    {
        $issues = [];
        foreach (['Requisition number *', 'Department *', 'Purpose *', 'Requested date *', 'Required by date *', 'Item *', 'Quantity *', 'Estimated unit cost *'] as $column) if (trim((string) ($row[$column] ?? '')) === '') $issues[] = ['worksheet' => $worksheet, 'row' => $rowNumber, 'column' => $column, 'existing_value' => $row[$column] ?? null, 'error' => 'Required value is missing.', 'suggestion' => null];
        $item = strtoupper(trim((string) ($row['Item *'] ?? '')));
        if ($item !== '' && ! DB::table('items')->where('company_id', request()->attributes->get('erp.context')['company_id'] ?? '')->where('code', $item)->where('status', 'ACTIVE')->exists()) $issues[] = ['worksheet' => $worksheet, 'row' => $rowNumber, 'column' => 'Item *', 'existing_value' => $item, 'error' => 'Item code must reference an active item in the selected company.', 'suggestion' => 'Import or activate the item first.'];
        return $issues;
    }

    private function validateBankRow(array $row, string $worksheet, int $rowNumber): array
    {
        $issues = [];
        foreach (['Account Code *', 'Bank Name *', 'Account Name *', 'Masked Account Number *', 'IFSC code *'] as $column) if (trim((string) ($row[$column] ?? '')) === '') $issues[] = ['worksheet' => $worksheet, 'row' => $rowNumber, 'column' => $column, 'existing_value' => $row[$column] ?? null, 'error' => 'Required value is missing.', 'suggestion' => null];
        $code = strtoupper(trim((string) ($row['Account Code *'] ?? '')));
        if ($code !== '' && DB::table('bank_accounts')->where('company_id', request()->attributes->get('erp.context')['company_id'] ?? '')->where('account_code', $code)->exists()) $issues[] = ['worksheet' => $worksheet, 'row' => $rowNumber, 'column' => 'Account Code *', 'existing_value' => $code, 'error' => 'Bank account code already exists in the selected company.', 'suggestion' => null];
        return $issues;
    }

    private function validateFinanceRow(string $key, array $row, string $worksheet, int $rowNumber): array
    {
        $required = match ($key) {
            '28_bank_accounts' => ['Account Code *', 'Bank Name *', 'Account Name *', 'Masked Account Number *', 'IFSC code *'],
            '29_expenses' => ['Expense Number *', 'Employee or claimant *', 'Expense Date *', 'Category *', 'Description *', 'Line Expense account *', 'Line Description *', 'Net Amount *', 'Tax Rate *'],
            '31_overhead_costs' => ['Pool Code *', 'Name *', 'Expense account *', 'Allocation Basis *', 'Rate *'],
            '32_fixed_assets' => ['Asset Number *', 'Name *', 'Category *', 'Acquisition Date *', 'Acquisition Cost *', 'Residual Value *', 'Useful Life Months *', 'Asset account *', 'Accumulated depreciation account *', 'Depreciation expense account *'],
            '33_employees' => ['Employee number *', 'Name *', 'Department *', 'Monthly gross pay *', 'Monthly deductions *', 'Expense account *', 'Payroll payable account *'],
            default => ['Run Number *', 'Period Start *', 'Period End *', 'Employees included *'],
        };
        $issues = [];
        foreach ($required as $column) if (trim((string) ($row[$column] ?? '')) === '') $issues[] = ['worksheet' => $worksheet, 'row' => $rowNumber, 'column' => $column, 'existing_value' => $row[$column] ?? null, 'error' => 'Required value is missing.', 'suggestion' => null];
        return $issues;
    }

    private function validateLeadRow(array $row, string $worksheet, int $rowNumber): array
    {
        $issues = [];
        foreach (['Lead Number *', 'Company Name *', 'Contact Name *', 'Source *', 'Enquiry Date *', 'Estimated Value *'] as $column) if (trim((string) ($row[$column] ?? '')) === '') $issues[] = ['worksheet' => $worksheet, 'row' => $rowNumber, 'column' => $column, 'existing_value' => $row[$column] ?? null, 'error' => 'Required value is missing.', 'suggestion' => null];
        if (trim((string) ($row['Contact Email *'] ?? '')) === '' && trim((string) ($row['Contact Phone *'] ?? '')) === '') $issues[] = ['worksheet' => $worksheet, 'row' => $rowNumber, 'column' => 'Contact Email *', 'existing_value' => null, 'error' => 'Contact email or phone is required.', 'suggestion' => null];
        return $issues;
    }

    private function leadData(array $row, array $context, int $index, string $actorId, string $batchId): array
    {
        $customerCode = strtoupper(trim((string) ($row['Customer'] ?? '')));
        $customerId = $customerCode === '' ? null : DB::table('parties')->where('company_id', $context['company_id'])->where('code', $customerCode)->where('status', 'ACTIVE')->value('id');
        abort_if($customerCode !== '' && ! $customerId, 422, 'Customer must reference an active party code.');
        return ['company_id' => $context['company_id'], 'plant_id' => $context['plant_id'], 'actor_id' => $actorId, 'permissions' => $this->sessions->permissions(request()->user(), request()), 'idempotency_key' => 'excel-centre-'.$batchId.'-'.$index, 'correlation_id' => request()->header('X-Correlation-ID'), 'lead_number' => strtoupper(trim((string) $row['Lead Number *'])), 'customer_party_id' => $customerId, 'company_name' => trim((string) $row['Company Name *']), 'contact_name' => trim((string) $row['Contact Name *']), 'contact_email' => trim((string) ($row['Contact Email *'] ?? '')) ?: null, 'contact_phone' => trim((string) ($row['Contact Phone *'] ?? '')) ?: null, 'source' => strtoupper(trim((string) $row['Source *'])), 'enquiry_date' => trim((string) $row['Enquiry Date *']), 'expected_close_date' => trim((string) ($row['Expected Close Date'] ?? '')) ?: null, 'estimated_value' => (string) $row['Estimated Value *'], 'notes' => trim((string) ($row['Notes'] ?? '')) ?: null];
    }

    private function bankData(array $row, array $context, int $index, string $actorId, string $batchId): array
    {
        return ['company_id' => $context['company_id'], 'plant_id' => $context['plant_id'], 'actor_id' => $actorId, 'permissions' => $this->sessions->permissions(request()->user(), request()), 'idempotency_key' => 'excel-centre-'.$batchId.'-'.$index, 'correlation_id' => request()->header('X-Correlation-ID'), 'account_code' => strtoupper(trim((string) $row['Account Code *'])), 'bank_name' => trim((string) $row['Bank Name *']), 'account_name' => trim((string) $row['Account Name *']), 'masked_account_number' => trim((string) $row['Masked Account Number *']), 'ifsc_code' => strtoupper(trim((string) $row['IFSC code *']))];
    }

    private function financeData(string $key, array $row, array $context, int $index, string $actorId, string $batchId): array
    {
        $base = ['company_id' => $context['company_id'], 'plant_id' => $context['plant_id'], 'actor_id' => $actorId, 'permissions' => $this->sessions->permissions(request()->user(), request()), 'idempotency_key' => 'excel-centre-'.$batchId.'-'.$index, 'correlation_id' => request()->header('X-Correlation-ID')];
        $values = $key === '29_expenses' ? $row['values'] : $row;
        $account = fn (string $code): string => (string) (DB::table('chart_accounts')->where('company_id', $context['company_id'])->where('account_code', strtoupper(trim($code)))->where('status', 'ACTIVE')->value('id') ?: abort(422, 'Referenced chart account is not active in the selected company.'));
        return match ($key) {
            '28_bank_accounts' => ['upsertBankAccount', $this->bankData($row, $context, $index, $actorId, $batchId), 'bank_account', strtoupper(trim((string) $row['Account Code *']))],
            '29_expenses' => ['createExpense', $base + ['expense_number' => strtoupper(trim((string) $values['Expense Number *'])), 'claimant_user_id' => $this->resolveUser((string) $values['Employee or claimant *'], $context), 'expense_date' => trim((string) $values['Expense Date *']), 'category' => strtoupper(trim((string) $values['Category *'])), 'description' => trim((string) $values['Description *']), 'lines' => collect($row['line_values'] ?? [$values])->map(fn (array $line) => ['expense_account_id' => $account((string) $line['Line Expense account *']), 'description' => trim((string) $line['Line Description *']), 'net_amount' => (string) $line['Net Amount *'], 'tax_rate' => (string) $line['Tax Rate *']])->all()], 'expense_claim', strtoupper(trim((string) $values['Expense Number *']))],
            '31_overhead_costs' => ['createOverheadPool', $base + ['pool_code' => strtoupper(trim((string) $row['Pool Code *'])), 'name' => trim((string) $row['Name *']), 'expense_account_id' => $account((string) $row['Expense account *']), 'allocation_basis' => strtoupper(trim((string) $row['Allocation Basis *'])), 'rate' => (string) $row['Rate *']], 'overhead_pool', strtoupper(trim((string) $row['Pool Code *']))],
            '32_fixed_assets' => ['createAsset', $base + ['asset_number' => strtoupper(trim((string) $row['Asset Number *'])), 'name' => trim((string) $row['Name *']), 'category' => trim((string) $row['Category *']), 'acquisition_date' => trim((string) $row['Acquisition Date *']), 'acquisition_cost' => (string) $row['Acquisition Cost *'], 'residual_value' => (string) $row['Residual Value *'], 'useful_life_months' => (int) $row['Useful Life Months *'], 'asset_account_id' => $account((string) $row['Asset account *']), 'depreciation_account_id' => $account((string) $row['Accumulated depreciation account *']), 'depreciation_expense_account_id' => $account((string) $row['Depreciation expense account *'])], 'asset', strtoupper(trim((string) $row['Asset Number *']))],
            '33_employees' => ['createEmployee', $base + ['employee_number' => strtoupper(trim((string) $row['Employee number *'])), 'name' => trim((string) $row['Name *']), 'department' => trim((string) $row['Department *']), 'monthly_gross' => (string) $row['Monthly gross pay *'], 'monthly_deductions' => (string) $row['Monthly deductions *'], 'expense_account_id' => $account((string) $row['Expense account *']), 'payable_account_id' => $account((string) $row['Payroll payable account *'])], 'employee', strtoupper(trim((string) $row['Employee number *']))],
            default => ['createPayroll', $base + ['run_number' => strtoupper(trim((string) $row['Run Number *'])), 'period_start' => trim((string) $row['Period Start *']), 'period_end' => trim((string) $row['Period End *']), 'employee_ids' => collect(preg_split('/[|,;]+/', (string) ($row['Employees included *'] ?? '')) ?: [])->map(fn ($code) => DB::table('employees')->where('company_id', $context['company_id'])->where('employee_number', strtoupper(trim((string) $code)))->value('id'))->filter()->values()->all()], 'payroll_run', strtoupper(trim((string) $row['Run Number *']))],
        };
    }

    private function resolveUser(string $identifier, array $context): string
    {
        $value = trim($identifier);
        $id = DB::table('users')->where('company_id', $context['company_id'])->where(function ($query) use ($value): void {
            $query->where('id', $value)->orWhere('email', $value);
        })->where('status', 'ACTIVE')->value('id');
        abort_unless($id, 422, 'Employee or claimant must reference an active user ID or email.');
        return (string) $id;
    }

    private function groupRows(array $rows, string $key): array
    {
        $groups = [];
        foreach ($rows as $staged) {
            $value = trim((string) ($staged['values'][$key] ?? ''));
            if (! isset($groups[$value])) $groups[$value] = ['worksheet' => $staged['worksheet'], 'row_number' => $staged['row_number'], 'values' => $staged['values'], 'line_values' => []];
            $groups[$value]['line_values'][] = $staged['values'];
        }
        return array_values($groups);
    }

    private function requisitionData(array $staged, array $context, int $index, string $actorId, string $batchId): array
    {
        $lines = [];
        foreach ($staged['line_values'] as $row) {
            $itemCode = strtoupper(trim((string) ($row['Item *'] ?? '')));
            $itemId = DB::table('items')->where('company_id', $context['company_id'])->where('code', $itemCode)->where('status', 'ACTIVE')->value('id');
            abort_unless($itemId, 422, 'Requisition line item must reference an active item.');
            $lines[] = ['item_id' => $itemId, 'quantity' => (string) $row['Quantity *'], 'estimated_unit_cost' => (string) $row['Estimated unit cost *'], 'notes' => trim((string) ($row['Line notes'] ?? '')) ?: null];
        }
        $row = $staged['values'];
        return ['company_id' => $context['company_id'], 'plant_id' => $context['plant_id'], 'actor_id' => $actorId, 'permissions' => $this->sessions->permissions(request()->user(), request()), 'idempotency_key' => 'excel-centre-'.$batchId.'-'.$index, 'correlation_id' => request()->header('X-Correlation-ID'), 'requisition_number' => strtoupper(trim((string) $row['Requisition number *'])), 'department' => trim((string) $row['Department *']), 'purpose' => trim((string) $row['Purpose *']), 'requested_date' => trim((string) $row['Requested date *']), 'required_by_date' => trim((string) $row['Required by date *']), 'currency' => strtoupper(trim((string) ($row['Currency'] ?? 'INR'))), 'lines' => $lines];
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
        if ($key === '04_products_skus') {
            $catalogId = DB::table('catalog_items')->where('company_id', $context['company_id'])->where('code', strtoupper(trim((string) $row['Catalog item *'])))->value('id');
            return ['skus', $common + ['name' => trim((string) $row['Name *']), 'catalog_item_id' => $catalogId, 'barcode' => trim((string) ($row['Barcode'] ?? '')) ?: null, 'description' => trim((string) ($row['Description'] ?? '')) ?: null, 'pack_quantity' => (string) $row['Pack quantity *'], 'pack_uom_code' => strtoupper(trim((string) $row['Pack UOM *'])), 'packs' => [['code' => strtoupper(trim((string) $row['Pack Code *'])), 'name' => trim((string) $row['Pack Name *']), 'uom_code' => strtoupper(trim((string) $row['Pack Line UOM *'])), 'quantity' => (string) $row['Pack Line Quantity *'], 'barcode' => trim((string) ($row['Pack Barcode'] ?? '')) ?: null, 'is_default' => $this->truthy($row['Default pack *'] ?? true)]]]];
        }
        if ($key === '05_recipes') {
            $outputId = DB::table('items')->where('company_id', $context['company_id'])->where('code', strtoupper(trim((string) $row['Output SKU *'])))->value('id');
            $componentId = DB::table('items')->where('company_id', $context['company_id'])->where('code', strtoupper(trim((string) $row['Component SKU *'])))->value('id');
            if (! $outputId || ! $componentId) abort(422, 'Recipe SKU references must point to existing SKU codes.');
            $component = ['component_sku_id' => $componentId, 'sequence_no' => (int) $row['Sequence *'], 'quantity' => (string) $row['Component Quantity *'], 'uom_code' => strtoupper(trim((string) $row['Component UOM *'])), 'waste_percent' => (string) ($row['Waste %'] ?? 0), 'scaling_method' => strtoupper(trim((string) ($row['Scaling method *'] ?? 'SCALABLE'))), 'bakers_percentage' => ($row["Baker's %"] ?? '') === '' ? null : (string) $row["Baker's %"], 'is_basis_component' => $this->truthy($row["Baker's-percentage basis ingredient"] ?? false), 'loss_included_in_standard' => $this->truthy($row['Loss already included'] ?? false), 'is_packaging' => $this->truthy($row['Packaging material'] ?? false)];
            return ['recipes', $common + ['name' => trim((string) $row['Name *']), 'revision' => (int) $row['Revision *'], 'output_sku_id' => $outputId, 'output_quantity' => (string) $row['Output quantity *'], 'output_uom_code' => strtoupper(trim((string) $row['Output UOM *'])), 'yield_percent' => (string) ($row['Yield %'] ?? 100), 'basis_quantity' => (string) $row['Recipe basis quantity *'], 'basis_uom_code' => strtoupper(trim((string) $row['Recipe basis UOM *'])), 'calculation_model' => strtoupper(trim((string) ($row['Calculation model *'] ?? 'LEGACY_YIELD'))), 'effective_from' => trim((string) $row['Effective from *']), 'effective_to' => trim((string) ($row['Effective to'] ?? '')) ?: null, 'notes' => trim((string) ($row['Notes'] ?? '')) ?: null, 'components' => [$component]]];
        }
        if ($key === '06_production_steps') {
            $catalogId = DB::table('catalog_items')->where('company_id', $context['company_id'])->where('code', strtoupper(trim((string) $row['Catalog item *'])))->value('id');
            return ['routes', $common + ['name' => trim((string) $row['Name *']), 'catalog_item_id' => $catalogId, 'description' => trim((string) ($row['Description'] ?? '')) ?: null, 'operations' => [['sequence_no' => (int) $row['Op Sequence *'], 'name' => trim((string) $row['Op Name *']), 'work_center_code' => strtoupper(trim((string) $row['Work centre *'])), 'setup_minutes' => (string) ($row['Setup minutes'] ?? 0), 'run_minutes_per_unit' => (string) ($row['Run minutes / unit'] ?? 0), 'instructions' => trim((string) ($row['Instructions'] ?? '')) ?: null]]]];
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
