<?php

namespace App\Modules\ExcelCentre\Http\Controllers;

use App\Modules\ExcelCentre\Application\ExcelTemplateRegistry;
use App\Modules\Foundation\Application\SessionService;
use App\Modules\MasterData\Application\PartyService;
use App\Modules\MasterData\Application\ProductMasterService;
use App\Modules\Procurement\Application\PurchaseRequisitionService;
use App\Modules\Procurement\Application\PurchaseOrderService;
use App\Modules\Procurement\Application\InboundProcurementService;
use App\Modules\Finance\Application\FinanceOperationsService;
use App\Modules\Finance\Application\AccountsPayableService;
use App\Modules\Finance\Application\FinanceSupplementService;
use App\Modules\Sales\Application\OrderToCashService;
use App\Modules\Inventory\Application\InventoryOperationService;
use App\Modules\Manufacturing\Application\ManufacturingPlanningService;
use App\Modules\Manufacturing\Application\ManufacturingExecutionService;
use App\Modules\Manufacturing\Application\ManufacturingQualityService;
use App\Modules\Manufacturing\Application\ManufacturingTraceCostService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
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
        private readonly PurchaseOrderService $purchaseOrderService,
        private readonly InboundProcurementService $inboundProcurementService,
        private readonly FinanceOperationsService $financeOperationsService,
        private readonly AccountsPayableService $accountsPayableService,
        private readonly FinanceSupplementService $financeSupplementService,
        private readonly OrderToCashService $orderToCashService,
        private readonly InventoryOperationService $inventoryOperationService,
        private readonly ManufacturingPlanningService $manufacturingPlanningService,
        private readonly ManufacturingExecutionService $manufacturingExecutionService,
        private readonly ManufacturingQualityService $manufacturingQualityService,
        private readonly ManufacturingTraceCostService $manufacturingTraceCostService,
        private readonly SessionService $sessions,
    ) {}

    private function enabled(): void
    {
        abort_unless((bool) config('excel_centre.enabled', false), SymfonyResponse::HTTP_NOT_FOUND);
    }

    public function templates(): array
    {
        $this->enabled();
        $permissions = $this->sessions->permissions(request()->user(), request());
        return ['data' => array_values(array_filter(ExcelTemplateRegistry::all(), fn (array $template): bool => $this->hasTemplatePermissions($template, $permissions, 'ACTION:EXCEL-CENTRE:DOWNLOAD-TEMPLATE') || $this->hasTemplatePermissions($template, $permissions, 'ACTION:EXCEL-CENTRE:EXPORT') || $this->hasTemplatePermissions($template, $permissions, 'ACTION:EXCEL-CENTRE:UPLOAD')))];
    }

    public function downloadTemplate(string $key): BinaryFileResponse
    {
        $this->enabled();
        $template = ExcelTemplateRegistry::find($key);
        abort_unless($template !== null, SymfonyResponse::HTTP_NOT_FOUND);
        $this->authorizeTemplate($template, 'ACTION:EXCEL-CENTRE:DOWNLOAD-TEMPLATE');

        $spreadsheet = new Spreadsheet();
        if ($template['key'] === 'all_erp_data_formats') {
            $permissions = $this->sessions->permissions(request()->user(), request());
            $spreadsheet->removeSheetByIndex(0);
            foreach (ExcelTemplateRegistry::all() as $candidate) {
                if ($candidate['key'] === 'all_erp_data_formats' || ! $this->hasTemplatePermissions($candidate, $permissions, 'ACTION:EXCEL-CENTRE:DOWNLOAD-TEMPLATE')) continue;
                $sheet = $spreadsheet->createSheet();
                $sheet->setTitle(substr(preg_replace('/[^A-Za-z0-9 &]/', '', $candidate['name']), 0, 31));
                foreach ($candidate['headers'] as $column => $header) {
                    $cell = $sheet->getCell(Coordinate::stringFromColumnIndex($column + 1).'1');
                    $cell->setValueExplicit($header, \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING);
                    $cell->getStyle()->getFont()->setBold(true);
                }
                $sheet->freezePane('A2');
                $sheet->getRowDimension(1)->setRowHeight(30);
                $sheet->getStyle('A1:'.$sheet->getHighestColumn().'1')->getAlignment()->setWrapText(true);
            }
            abort_if($spreadsheet->getSheetCount() === 0, SymfonyResponse::HTTP_FORBIDDEN, 'No permitted Excel formats are available for the consolidated workbook.');
        } else {
            $sheet = $spreadsheet->getActiveSheet();
            $sheet->setTitle(substr(preg_replace('/[^A-Za-z0-9 &]/', '', $template['name']), 0, 31));
            foreach ($template['headers'] as $column => $header) {
                $cell = $sheet->getCell(Coordinate::stringFromColumnIndex($column + 1).'1');
                $cell->setValueExplicit($header, \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING);
                $cell->getStyle()->getFont()->setBold(true);
            }
            $sheet->freezePane('A2');
            $sheet->getRowDimension(1)->setRowHeight(30);
            $sheet->getStyle('A1:'.$sheet->getHighestColumn().'1')->getAlignment()->setWrapText(true);
        }
        $path = tempnam(sys_get_temp_dir(), 'qt_excel_template_');
        (new Xlsx($spreadsheet))->save($path);
        $spreadsheet->disconnectWorksheets();

        return response()->download($path, $template['filename'], [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ])->deleteFileAfterSend(true);
    }

    private function hasTemplatePermissions(array $template, array $permissions, string $action): bool
    {
        return in_array('SCREEN:EXCEL-CENTRE:VIEW', $permissions, true)
            && in_array($action, $permissions, true)
            && ($template['screen'] === 'EXCEL-CENTRE' || in_array('SCREEN:'.$template['screen'].':VIEW', $permissions, true));
    }

    private function authorizeTemplate(array $template, string $action): void
    {
        $permissions = $this->sessions->permissions(request()->user(), request());
        abort_unless($this->hasTemplatePermissions($template, $permissions, $action), SymfonyResponse::HTTP_FORBIDDEN, 'You are not authorised for this Excel format in the active ERP context.');
    }

    public function preview(Request $request): array
    {
        $this->enabled();
        $request->validate([
            'template_key' => ['required','string'],
            'file' => ['required','file','mimes:xls,xlsx','max:'.config('excel_centre.max_upload_kilobytes', 10240)],
            'attachments' => ['nullable', 'array', 'max:100'],
            'attachments.*' => ['file', 'max:20480', 'mimes:pdf,png,jpg,jpeg,csv,txt'],
        ]);
        $template = ExcelTemplateRegistry::find((string) $request->string('template_key'));
        abort_unless($template !== null, SymfonyResponse::HTTP_UNPROCESSABLE_ENTITY, 'Unknown Excel format.');
        $this->authorizeTemplate($template, 'ACTION:EXCEL-CENTRE:UPLOAD');

        /** @var UploadedFile $file */
        $file = $request->file('file');
        abort_if(str_ends_with(strtolower($file->getClientOriginalName()), '.xlsm'), SymfonyResponse::HTTP_UNPROCESSABLE_ENTITY, 'Macro-enabled workbooks are not supported.');
        $extension = mb_strtolower($file->getClientOriginalExtension());
        $reader = IOFactory::createReader($extension === 'xls' ? 'Xls' : 'Xlsx');
        $reader->setReadDataOnly(true);
        $workbook = $reader->load($file->getRealPath());
        $context = $request->attributes->get('erp.context', []);
        $issues = [];
        $rows = [];
        $totalRows = 0;
        if ($template['key'] === 'all_erp_data_formats') {
            $permissions = $this->sessions->permissions(request()->user(), request());
            foreach ($workbook->getWorksheetIterator() as $worksheet) {
                $headers = array_map(static fn ($value): string => trim((string) $value), $worksheet->rangeToArray('A1:'.$worksheet->getHighestColumn().'1', null, true, false)[0] ?? []);
                $candidate = collect(ExcelTemplateRegistry::all())->first(static fn (array $item): bool => $item['key'] !== 'all_erp_data_formats' && array_map('trim', $item['headers']) === $headers);
                if (! $candidate) {
                    $issues[] = ['worksheet' => $worksheet->getTitle(), 'row' => 1, 'column' => null, 'existing_value' => implode(' | ', $headers), 'error' => 'Worksheet headers do not match a registered Excel Centre format.', 'suggestion' => 'Use a supplied worksheet template.'];
                    continue;
                }
                if (! $this->hasTemplatePermissions($candidate, $permissions, 'ACTION:EXCEL-CENTRE:UPLOAD')) {
                    $issues[] = ['worksheet' => $worksheet->getTitle(), 'row' => 1, 'column' => null, 'existing_value' => $candidate['filename'], 'error' => 'This worksheet is not authorised for the active user and context.', 'suggestion' => 'Remove the worksheet or request the underlying module permission.'];
                    continue;
                }
                if ($candidate['import_status'] !== 'AVAILABLE') {
                    $issues[] = ['worksheet' => $worksheet->getTitle(), 'row' => 1, 'column' => null, 'existing_value' => $candidate['import_status'], 'error' => 'This worksheet has no enabled import execution adapter.', 'suggestion' => 'Use an operational format or remove the worksheet.'];
                    continue;
                }
                $expected = array_map('trim', $candidate['headers']);
                foreach (array_slice($worksheet->toArray('', false, true, false), 1) as $offset => $values) {
                    if (collect($values)->every(fn (mixed $value): bool => trim((string) $value) === '')) continue;
                    $rowNumber = $offset + 2;
                    $row = array_combine($expected, array_map(static fn (mixed $value): string => trim((string) $value), array_slice(array_pad($values, count($expected), ''), 0, count($expected))));
                    $rows[] = ['template_key' => $candidate['key'], 'worksheet' => $worksheet->getTitle(), 'row_number' => $rowNumber, 'values' => $row];
                    $issues = array_merge($issues, $this->validateTemplateRow($candidate['key'], $row, $context, $worksheet->getTitle(), $rowNumber));
                }
            }
            $totalRows = count($rows);
            if ($totalRows > (int) config('excel_centre.max_rows', 10000)) $issues[] = ['worksheet' => null, 'row' => null, 'column' => null, 'existing_value' => $totalRows, 'error' => 'Workbook row limit exceeded.', 'suggestion' => 'Split the workbook into smaller imports.'];
            $id = (string) Str::uuid();
            $this->stageArchiveAttachments($request, $rows, $issues, $id);
            $workbook->disconnectWorksheets();
            DB::table('excel_centre_import_batches')->insert([
                'id' => $id, 'user_id' => (string) $request->user()->id, 'company_id' => (string) ($context['company_id'] ?? ''), 'plant_id' => $context['plant_id'] ?? null,
                'template_key' => $template['key'], 'file_name' => $file->getClientOriginalName(), 'status' => $issues === [] ? 'VALID' : 'INVALID',
                'row_count' => count($rows), 'error_count' => count($issues), 'rows_json' => json_encode($rows, JSON_THROW_ON_ERROR), 'errors_json' => json_encode($issues, JSON_THROW_ON_ERROR),
                'created_entities_json' => null, 'record_version' => 1, 'created_at' => now(), 'updated_at' => now(),
            ]);
            $invalidRows = $issues === [] ? 0 : count(array_unique(array_map(static fn (array $issue): string => (string) ($issue['worksheet'] ?? '').':'.(string) ($issue['row'] ?? ''), $issues)));
            return ['data' => ['id' => $id, 'template_key' => $template['key'], 'filename' => $file->getClientOriginalName(), 'total_rows' => count($rows), 'valid_rows' => $issues === [] ? count($rows) : 0, 'invalid_rows' => $invalidRows, 'blocking_errors' => count($issues), 'issues' => $issues, 'commit_allowed' => $issues === []]];
        }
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
            $issues = array_merge($issues, $this->validateTemplateRow($template['key'], $row, $context, $worksheet->getTitle(), $rowNumber));
            }
            $totalRows = count($rows);
            if ($totalRows > (int) config('excel_centre.max_rows', 10000)) {
                $issues[] = ['worksheet' => $worksheet->getTitle(), 'row' => null, 'column' => null, 'existing_value' => $totalRows, 'error' => 'Workbook row limit exceeded.', 'suggestion' => 'Split the workbook into smaller imports.'];
                break;
            }
        }
        $batchId = (string) Str::uuid();
        if ($template['key'] === '37_bill_archive') $this->stageArchiveAttachments($request, $rows, $issues, $batchId);
        $workbook->disconnectWorksheets();

        if (! in_array($template['import_status'], ['AVAILABLE'], true)) {
            $issues[] = ['worksheet' => null, 'row' => null, 'column' => null, 'existing_value' => $template['import_status'], 'error' => 'This format is registered but its domain adapter is not enabled yet; no records can be committed.', 'suggestion' => 'Use a format marked operational by the administrator.'];
        }
        $id = $batchId;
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
        $attachmentPaths = [];
        $archiveStoragePaths = [];
        try {
            $created = DB::transaction(function () use ($id, $context, &$attachmentPaths, &$archiveStoragePaths): array {
            $batch = DB::table('excel_centre_import_batches')->where('id', $id)->where('user_id', request()->user()->id)->lockForUpdate()->first();
            abort_unless($batch !== null, 404, 'Excel import batch not found.');
            abort_unless($batch->company_id === ($context['company_id'] ?? null) && $batch->plant_id === ($context['plant_id'] ?? null), 403);
            $batchTemplate = ExcelTemplateRegistry::find((string) $batch->template_key);
            abort_unless($batchTemplate !== null, 422, 'The import format is no longer registered.');
            $this->authorizeTemplate($batchTemplate, 'ACTION:EXCEL-CENTRE:COMMIT');
            if ($batch->status === 'COMMITTED') return json_decode((string) $batch->created_entities_json, true, 512, JSON_THROW_ON_ERROR);
            abort_if($batch->status !== 'VALID', 422, 'Only a validated import batch can be committed.');
            abort_unless($batch->template_key === 'all_erp_data_formats' || in_array($batch->template_key, ['01_customers_suppliers', '02_brands', '03_items_units', '04_products_skus', '05_recipes', '06_production_steps', '07_price_list', '08_sales_contracts', '09_customer_credit', '10_purchase_requisition', '11_purchase_orders', '12_gate_entry', '13_grn', '14_stock_count', '15_stock_issue_return', '16_stock_transfer', '17_expiry_disposal', '18_demand_plan', '19_production_orders', '20_packing', '21_production_cost', '22_sales_leads', '23_sales_orders', '23b_dispatch_delivery_pod', '24_returns_claims', '24b_customer_sales_invoices', '25_customer_payments', '26_supplier_invoices', '27_payment_proposals', '28_bank_accounts', '29_expenses', '30_journal_entries', '31_overhead_costs', '32_fixed_assets', '33_employees', '34_payroll', '35_opening_balances', '36_historical_import', '37_bill_archive'], true), 422, 'This Excel format has no verified execution adapter. No ERP record was created.');
            $rows = json_decode($batch->rows_json, true, 512, JSON_THROW_ON_ERROR);
            $attachmentPaths = array_values(array_filter(array_map(static fn (array $row): ?string => $row['attachment_path'] ?? null, $rows)));
            $batchTemplateKey = (string) $batch->template_key;
            if ($batchTemplateKey === 'all_erp_data_formats') {
                $rows = $this->groupConsolidatedRows($rows);
            } elseif ($batchTemplateKey === '10_purchase_requisition') $rows = $this->groupRows($rows, 'Requisition number *');
            if ($batch->template_key === '07_price_list') $rows = $this->groupRows($rows, 'List Number *');
            if ($batch->template_key === '08_sales_contracts') $rows = $this->groupRows($rows, 'Contract Number *');
            if ($batch->template_key === '30_journal_entries') $rows = $this->groupRows($rows, 'Journal Number *');
            if ($batch->template_key === '26_supplier_invoices') $rows = $this->groupRows($rows, 'AP number *');
            if ($batch->template_key === '27_payment_proposals') $rows = $this->groupRows($rows, 'Proposal number *');
            if ($batch->template_key === '35_opening_balances') $rows = $this->groupRows($rows, 'Batch Number *');
            if ($batch->template_key === '36_historical_import') $rows = $this->groupRows($rows, 'Batch Number *');
            if ($batch->template_key === '23_sales_orders') $rows = $this->groupRows($rows, 'Order Number *');
            if ($batch->template_key === '23b_dispatch_delivery_pod') $rows = $this->groupRows($rows, 'Shipment Number *');
            if ($batch->template_key === '24_returns_claims') $rows = $this->groupRows($rows, 'Claim Number *');
            if ($batch->template_key === '25_customer_payments') $rows = $this->groupRows($rows, 'Receipt Number *');
            if ($batch->template_key === '18_demand_plan') $rows = $this->groupRows($rows, 'Plan number *');
            if ($batch->template_key === '21_production_cost') $rows = $this->groupRows($rows, 'Cost number *');
            if ($batch->template_key === '11_purchase_orders') $rows = $this->groupRows($rows, 'Purchase-order number *');
            if ($batch->template_key === '13_grn') $rows = $this->groupRows($rows, 'GRN number *');
            if ($batch->template_key === '29_expenses') $rows = $this->groupRows($rows, 'Expense Number *');
            if (in_array($batch->template_key, ['14_stock_count', '15_stock_issue_return', '16_stock_transfer', '17_expiry_disposal'], true)) $rows = $this->groupRows($rows, 'Operation number *');
            $created = [];
            foreach ($rows as $index => $staged) {
                if ($batchTemplateKey === 'all_erp_data_formats') {
                    $batch->template_key = (string) ($staged['template_key'] ?? '');
                    $sheetTemplate = ExcelTemplateRegistry::find($batch->template_key);
                    abort_unless($sheetTemplate !== null && $sheetTemplate['import_status'] === 'AVAILABLE', 422, 'A consolidated worksheet has no verified execution adapter.');
                    $this->authorizeTemplate($sheetTemplate, 'ACTION:EXCEL-CENTRE:COMMIT');
                }
                if ($batch->template_key === '01_customers_suppliers') {
                    $data = $this->partyData($staged['values'], $context, $index, (string) request()->user()->id);
                    $result = $this->partyService->create($data);
                    $created[] = ['type' => 'party', 'id' => $result['id'] ?? $result['party_id'] ?? null, 'code' => $data['code']];
                } else {
                    if ($batch->template_key === '10_purchase_requisition') {
                        $data = $this->requisitionData($staged, $context, $index, (string) request()->user()->id, (string) $batch->id);
                        $result = $this->purchaseRequisitionService->create($data);
                        $created[] = ['type' => 'purchase_requisition', 'id' => $result['id'] ?? null, 'code' => $data['requisition_number']];
                    } elseif (in_array($batch->template_key, ['07_price_list', '08_sales_contracts', '09_customer_credit'], true)) {
                        $data = $this->commercialData($batch->template_key, $staged, $context, $index, (string) request()->user()->id, (string) $batch->id);
                        $result = match ($batch->template_key) {
                            '07_price_list' => $this->orderToCashService->createPriceList($data),
                            '08_sales_contracts' => $this->orderToCashService->createContract($data),
                            default => $this->orderToCashService->upsertCreditProfile($data),
                        };
                        $created[] = ['type' => $result['type'] ?? $batch->template_key, 'id' => $result['id'] ?? null, 'code' => $data['list_number'] ?? $data['contract_number'] ?? $data['customer_party_id']];
                    } elseif ($batch->template_key === '30_journal_entries') {
                        $data = $this->journalData($staged, $context, $index, (string) request()->user()->id, (string) $batch->id);
                        $result = $this->financeOperationsService->createJournal($data);
                        $created[] = ['type' => 'journal', 'id' => $result['id'] ?? null, 'code' => $data['journal_number']];
                    } elseif (in_array($batch->template_key, ['26_supplier_invoices', '27_payment_proposals'], true)) {
                        $data = $this->payablesData($batch->template_key, $staged, $context, $index, (string) request()->user()->id, (string) $batch->id);
                        $result = $batch->template_key === '26_supplier_invoices' ? $this->accountsPayableService->createInvoice($data) : $this->accountsPayableService->createProposal($data);
                        $created[] = ['type' => $batch->template_key === '26_supplier_invoices' ? 'payable_invoice' : 'payment_proposal', 'id' => $result['id'] ?? null, 'code' => $data['ap_number'] ?? $data['proposal_number']];
                    } elseif ($batch->template_key === '24b_customer_sales_invoices') {
                        $data = $this->customerInvoiceData($staged, $context, $index, (string) request()->user()->id, (string) $batch->id);
                        $result = $this->orderToCashService->importCustomerInvoice($data);
                        $created[] = ['type' => 'customer_invoice', 'id' => $result['id'] ?? null, 'code' => $data['invoice_number']];
                    } elseif (in_array($batch->template_key, ['23_sales_orders', '23b_dispatch_delivery_pod', '24_returns_claims', '25_customer_payments'], true)) {
                        $data = $this->salesTransactionData($batch->template_key, $staged, $context, $index, (string) request()->user()->id, (string) $batch->id);
                        $result = match ($batch->template_key) {
                            '23_sales_orders' => $this->orderToCashService->createOrder($data),
                            '23b_dispatch_delivery_pod' => $this->orderToCashService->createShipment($data),
                            '24_returns_claims' => $this->orderToCashService->createClaim($data),
                            default => $this->orderToCashService->collectReceivable($data),
                        };
                        $created[] = ['type' => $result['entity_type'] ?? $batch->template_key, 'id' => $result['id'] ?? null, 'code' => $data['order_number'] ?? $data['shipment_number'] ?? $data['claim_number'] ?? $data['receipt_number']];
                    } elseif (in_array($batch->template_key, ['18_demand_plan', '19_production_orders', '20_packing', '21_production_cost'], true)) {
                        $data = $this->manufacturingData($batch->template_key, $staged, $context, $index, (string) request()->user()->id, (string) $batch->id);
                        $result = match ($batch->template_key) {
                            '18_demand_plan' => $this->manufacturingPlanningService->createDemand($data),
                            '19_production_orders' => $this->manufacturingExecutionService->createOrder($data),
                            '20_packing' => $this->manufacturingQualityService->createPackingRun($data),
                            default => $this->manufacturingTraceCostService->calculateBatchCost($data),
                        };
                        $created[] = ['type' => $result['entity_type'] ?? $batch->template_key, 'id' => $result['id'] ?? null, 'code' => $data['plan_number'] ?? $data['order_number'] ?? $data['run_number'] ?? $data['cost_number']];
                    } elseif (in_array($batch->template_key, ['11_purchase_orders', '12_gate_entry', '13_grn'], true)) {
                        $data = $this->procurementData($batch->template_key, $staged, $context, $index, (string) request()->user()->id, (string) $batch->id);
                        $result = match ($batch->template_key) {
                            '11_purchase_orders' => $this->purchaseOrderService->create($data),
                            '12_gate_entry' => $this->inboundProcurementService->createGateEntry($data),
                            default => $this->inboundProcurementService->createReceipt($data),
                        };
                        $created[] = ['type' => $batch->template_key, 'id' => $result['id'] ?? null, 'code' => $data['po_number'] ?? $data['gate_entry_number'] ?? $data['receipt_number']];
                    } elseif (in_array($batch->template_key, ['35_opening_balances', '36_historical_import'], true)) {
                        $data = $this->migrationFinanceData($batch->template_key, $staged, $context, $index, (string) request()->user()->id, (string) $batch->id);
                        $result = $batch->template_key === '35_opening_balances' ? $this->financeSupplementService->createOpeningBalance($data) : $this->financeSupplementService->createLegacyImport($data);
                        $created[] = ['type' => $batch->template_key === '35_opening_balances' ? 'opening_balance_batch' : 'legacy_import_batch', 'id' => $result['id'] ?? null, 'code' => $data['batch_number']];
                    } elseif ($batch->template_key === '37_bill_archive') {
                        $path = (string) ($staged['attachment_path'] ?? '');
                        abort_unless($path !== '' && Storage::disk('local')->exists($path), 422, 'The staged archive attachment is no longer available. Re-upload the workbook and attachment.');
                        $absolutePath = Storage::disk('local')->path($path);
                        $attachment = new UploadedFile(
                            $absolutePath,
                            (string) ($staged['attachment_name'] ?? basename($absolutePath)),
                            mime_content_type($absolutePath) ?: null,
                            null,
                            true,
                        );
                        $values = $staged['values'];
                        $invoiceId = trim((string) ($values['Related invoice ID'] ?? '')) ?: null;
                        $data = [
                            'company_id' => $context['company_id'], 'plant_id' => $context['plant_id'], 'actor_id' => (string) request()->user()->id,
                            'permissions' => $context['permissions'] ?? [], 'idempotency_key' => 'excel-centre:'.$batch->id.':'.$index,
                            'correlation_id' => 'excel-centre:'.$batch->id, 'document_number' => trim((string) $values['Document number *']),
                            'invoice_id' => $invoiceId, 'document_type' => strtoupper(trim((string) $values['Document type *'])),
                            'document_date' => trim((string) $values['Document date *']), 'retain_until' => trim((string) $values['Retain until *']),
                            'notes' => trim((string) ($values['Notes'] ?? '')) ?: null,
                        ];
                        $result = $this->financeSupplementService->archive($attachment, $data);
                        if (! empty($result['id'])) $archiveStoragePaths[] = DB::table('bill_archive_documents')->where('id', $result['id'])->value('storage_path');
                        $created[] = ['type' => 'bill_archive_document', 'id' => $result['id'] ?? null, 'code' => $data['document_number']];
                    } elseif ($batch->template_key === '22_sales_leads') {
                        $data = $this->leadData($staged['values'], $context, $index, (string) request()->user()->id, (string) $batch->id);
                        $result = $this->orderToCashService->createLead($data);
                        $created[] = ['type' => 'sales_lead', 'id' => $result['id'] ?? null, 'code' => $data['lead_number']];
                    } elseif (in_array($batch->template_key, ['14_stock_count', '15_stock_issue_return', '16_stock_transfer', '17_expiry_disposal'], true)) {
                        $data = $this->inventoryData($batch->template_key, $staged, $context, $index, (string) request()->user()->id, (string) $batch->id);
                        $result = $this->inventoryOperationService->create($data);
                        $created[] = ['type' => 'inventory_operation', 'id' => $result['id'] ?? null, 'code' => $data['operation_number']];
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
        } catch (\Throwable $exception) {
            $disk = (string) config('qtfoods.private_document_disk', 'private');
            foreach (array_filter($archiveStoragePaths) as $archiveStoragePath) Storage::disk($disk)->delete($archiveStoragePath);
            throw $exception;
        }
        foreach ($attachmentPaths as $attachmentPath) Storage::disk('local')->delete($attachmentPath);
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
        $this->authorizeTemplate($template, 'ACTION:EXCEL-CENTRE:EXPORT');
        $spreadsheet = new Spreadsheet();
        $writeSheet = function ($sheet, array $definition, array $rows): void {
            $sheet->setTitle(substr(preg_replace('/[^A-Za-z0-9 &]/', '', $definition['name']), 0, 31));
            foreach ($definition['headers'] as $i => $header) $sheet->setCellValueExplicit(Coordinate::stringFromColumnIndex($i + 1).'1', $header, \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING);
            foreach ($rows as $rowIndex => $values) foreach ($values as $i => $value) $sheet->setCellValueExplicit(Coordinate::stringFromColumnIndex($i + 1).($rowIndex + 2), (string) $value, \PhpOffice\PhpSpreadsheet\Cell\DataType::TYPE_STRING);
            $sheet->freezePane('A2');
        };
        if ($key === 'all_erp_data_formats') {
            $permissions = $this->sessions->permissions(request()->user(), request());
            $spreadsheet->removeSheetByIndex(0);
            foreach (ExcelTemplateRegistry::all() as $candidate) {
                if ($candidate['key'] === 'all_erp_data_formats' || $candidate['export_status'] !== 'AVAILABLE' || ! $this->hasTemplatePermissions($candidate, $permissions, 'ACTION:EXCEL-CENTRE:EXPORT')) continue;
                $sheet = $spreadsheet->createSheet();
                $writeSheet($sheet, $candidate, $this->exportRows($candidate['key'], $context));
            }
            abort_if($spreadsheet->getSheetCount() === 0, SymfonyResponse::HTTP_FORBIDDEN, 'No permitted Excel exports are available for the consolidated workbook.');
        } else {
            $writeSheet($spreadsheet->getActiveSheet(), $template, $this->exportRows($key, $context));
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
        elseif (in_array($key, ['14_stock_count', '15_stock_issue_return', '16_stock_transfer', '17_expiry_disposal'], true)) {
            $positionLabel = static function (?string $id) use ($company, $plant): string {
                if (! $id) return '';
                $position = DB::table('stock_positions as position')->join('items as item', 'item.id', '=', 'position.item_id')->join('lots as lot', 'lot.id', '=', 'position.lot_id')->join('locations as location', 'location.id', '=', 'position.location_id')->where('position.id', $id)->where('position.company_id', $company)->where('position.plant_id', $plant)->select('item.code as item_code', 'lot.internal_lot_code as lot_code', 'location.code as location_code')->first();
                return $position ? implode(' · ', [$position->item_code, $position->lot_code, $position->location_code]) : '';
            };
            foreach (DB::table('inventory_operations as operation')->join('inventory_operation_lines as line', 'line.operation_id', '=', 'operation.id')->where('operation.company_id', $company)->where('operation.plant_id', $plant)->orderBy('operation.operation_number')->orderBy('line.sequence_no')->get(['operation.operation_number','operation.operation_type','operation.reason_code','operation.notes','line.source_position_id','line.target_position_id','line.quantity_base','line.counted_quantity_base','line.adjustment_direction','line.notes as line_notes']) as $r) {
                $source = $positionLabel($r->source_position_id); $target = $positionLabel($r->target_position_id);
                if ($key === '14_stock_count') $add([$r->operation_number, $r->operation_type, $r->reason_code, $r->notes ?? '', $source, $r->counted_quantity_base ?? '', $r->quantity_base ?? '', $r->adjustment_direction ?? '', $r->line_notes ?? '']);
                elseif ($key === '15_stock_issue_return') $add([$r->operation_number, $r->operation_type, $r->reason_code, $r->notes ?? '', $r->operation_type === 'ISSUE' ? $source : '', $r->operation_type === 'RETURN' ? $target : '', $r->quantity_base ?? '', $r->line_notes ?? '']);
                elseif ($key === '16_stock_transfer') $add([$r->operation_number, $r->operation_type, $r->reason_code, $r->notes ?? '', $source, $target, $r->quantity_base ?? '', $r->line_notes ?? '']);
                else $add([$r->operation_number, $r->operation_type, $r->reason_code, $r->notes ?? '', $source, $r->operation_type === 'EXPIRY' ? $target : '', $r->quantity_base ?? '', $r->line_notes ?? '']);
            }
        }
        elseif ($key === '22_sales_leads') foreach (DB::table('sales_leads')->where('company_id', $company)->when($plant, fn ($q) => $q->where('plant_id', $plant))->orderBy('lead_number')->get() as $r) { $customer = $r->customer_party_id ? DB::table('parties')->where('id', $r->customer_party_id)->value('code') : ''; $add([$r->lead_number, $customer, $r->company_name, $r->contact_name, $r->contact_email ?? '', $r->contact_phone ?? '', $r->source, $r->enquiry_date, $r->expected_close_date ?? '', $r->estimated_value, $r->notes ?? '']); }
        elseif ($key === '28_bank_accounts') foreach (DB::table('bank_accounts')->where('company_id', $company)->orderBy('account_code')->get() as $r) $add([$r->account_code, $r->bank_name, $r->account_name, $r->masked_account_number, $r->ifsc_code]);
        elseif ($key === '31_overhead_costs') foreach (DB::table('overhead_pools')->where('company_id', $company)->where('plant_id', $plant)->orderBy('pool_code')->get() as $r) { $account = DB::table('chart_accounts')->where('id', $r->expense_account_id)->value('account_code'); $add([$r->pool_code, $r->name, $account ?? '', $r->allocation_basis, $r->rate]); }
        elseif ($key === '32_fixed_assets') foreach (DB::table('assets')->where('company_id', $company)->where('plant_id', $plant)->orderBy('asset_number')->get() as $r) { $a = DB::table('chart_accounts')->where('id', $r->asset_account_id)->value('account_code'); $d = DB::table('chart_accounts')->where('id', $r->depreciation_account_id)->value('account_code'); $e = DB::table('chart_accounts')->where('id', $r->depreciation_expense_account_id)->value('account_code'); $add([$r->asset_number, $r->name, $r->category, $r->acquisition_date, $r->acquisition_cost, $r->residual_value, $r->useful_life_months, $a ?? '', $d ?? '', $e ?? '']); }
        elseif ($key === '33_employees') foreach (DB::table('employees')->where('company_id', $company)->where('plant_id', $plant)->orderBy('employee_number')->get() as $r) { $a = DB::table('chart_accounts')->where('id', $r->expense_account_id)->value('account_code'); $p = DB::table('chart_accounts')->where('id', $r->payable_account_id)->value('account_code'); $add([$r->employee_number, $r->name, $r->department, $r->monthly_gross, $r->monthly_deductions, $a ?? '', $p ?? '']); }
        elseif ($key === '34_payroll') foreach (DB::table('payroll_runs')->where('company_id', $company)->where('plant_id', $plant)->orderBy('run_number')->get() as $r) $add([$r->run_number, $r->period_start, $r->period_end, '']);
        elseif ($key === '07_price_list') foreach (DB::table('sales_price_lists as list')->join('sales_price_list_lines as line', 'line.sales_price_list_id', '=', 'list.id')->join('items as item', 'item.id', '=', 'line.item_id')->where('list.company_id', $company)->where('list.plant_id', $plant)->orderBy('list.list_number')->orderBy('line.line_number')->get(['list.list_number','list.name','list.effective_from','list.effective_to','list.notes','item.code as item_code','line.uom_code','line.minimum_quantity','line.unit_price','line.maximum_discount_percent','line.tax_rate']) as $r) $add([$r->list_number, $r->name, $r->effective_from, $r->effective_to ?? '', $r->notes ?? '', $r->item_code, $r->uom_code, $r->minimum_quantity, $r->unit_price, $r->maximum_discount_percent, $r->tax_rate]);
        elseif ($key === '08_sales_contracts') foreach (DB::table('sales_contracts as contract')->join('parties as customer', 'customer.id', '=', 'contract.customer_party_id')->leftJoin('sales_contract_lines as line', 'line.sales_contract_id', '=', 'contract.id')->leftJoin('items as item', 'item.id', '=', 'line.item_id')->where('contract.company_id', $company)->where('contract.plant_id', $plant)->orderBy('contract.contract_number')->orderBy('line.line_number')->get(['contract.contract_number','customer.code as customer_code','contract.sales_price_list_id','contract.effective_from','contract.effective_to','contract.committed_value','contract.notes','item.code as item_code','line.uom_code','line.committed_quantity','line.unit_price','line.tax_rate']) as $r) { $priceList = $r->sales_price_list_id ? DB::table('sales_price_lists')->where('id', $r->sales_price_list_id)->value('list_number') : ''; $add([$r->contract_number, $r->customer_code, $priceList ?? '', $r->effective_from, $r->effective_to, $r->committed_value, $r->notes ?? '', $r->item_code ?? '', $r->uom_code ?? '', $r->committed_quantity ?? '', $r->unit_price ?? '', $r->tax_rate ?? '']); }
        elseif ($key === '09_customer_credit') foreach (DB::table('customer_credit_profiles as credit')->join('parties as customer', 'customer.id', '=', 'credit.customer_party_id')->where('credit.company_id', $company)->orderBy('customer.code')->get(['customer.code as customer_code','credit.credit_limit','credit.payment_terms_days','credit.is_on_hold','credit.hold_reason','credit.record_version']) as $r) $add([$r->customer_code, $r->credit_limit, $r->payment_terms_days, $r->is_on_hold ? 'TRUE' : 'FALSE', $r->hold_reason ?? '', $r->record_version]);
        elseif ($key === '10_purchase_requisition') foreach (DB::table('requisitions as requisition')->join('requisition_lines as line', 'line.requisition_id', '=', 'requisition.id')->join('items as item', 'item.id', '=', 'line.item_id')->where('requisition.company_id', $company)->where('requisition.plant_id', $plant)->orderBy('requisition.requisition_number')->orderBy('line.line_number')->get(['requisition.requisition_number','requisition.department','requisition.purpose','requisition.requested_date','requisition.required_by_date','requisition.currency','item.code as item_code','line.uom_code','line.quantity','line.estimated_unit_cost','line.notes']) as $r) $add([$r->requisition_number, $r->department, $r->purpose, $r->requested_date, $r->required_by_date, $r->currency, $r->item_code, $r->uom_code, $r->quantity, $r->estimated_unit_cost, $r->notes ?? '']);
        elseif ($key === '11_purchase_orders') foreach (DB::table('purchase_orders as po')->join('purchase_order_lines as line', 'line.purchase_order_id', '=', 'po.id')->join('parties as supplier', 'supplier.id', '=', 'po.supplier_party_id')->join('items as item', 'item.id', '=', 'line.item_id')->where('po.company_id', $company)->where('po.plant_id', $plant)->orderBy('po.po_number')->orderBy('line.line_number')->get(['po.po_number','po.rfq_id','supplier.code as supplier_code','po.order_date','po.incoterm_code','po.delivery_terms','po.notes','item.code as item_code','line.ordered_quantity','line.uom_code','line.unit_price','po.freight_amount','po.discount_amount']) as $r) { $rfq = $r->rfq_id ? DB::table('requests_for_quotation')->where('id', $r->rfq_id)->value('rfq_number') : ''; $add([$r->po_number, $rfq ?? '', $r->supplier_code, $r->order_date, $r->incoterm_code ?? '', $r->delivery_terms ?? '', $r->notes ?? '', $r->item_code, $r->ordered_quantity, $r->uom_code, $r->unit_price, $r->freight_amount, $r->discount_amount]); }
        elseif ($key === '12_gate_entry') foreach (DB::table('gate_entries as gate')->join('purchase_orders as po', 'po.id', '=', 'gate.purchase_order_id')->where('gate.company_id', $company)->where('gate.plant_id', $plant)->orderBy('gate.gate_entry_number')->get(['gate.gate_entry_number','po.po_number','gate.vehicle_number','gate.arrived_at','gate.transporter_name','gate.supplier_document_number','gate.notes']) as $r) $add([$r->gate_entry_number, $r->po_number, $r->vehicle_number, $r->arrived_at, $r->transporter_name ?? '', $r->supplier_document_number ?? '', $r->notes ?? '']);
        elseif ($key === '13_grn') foreach (DB::table('receipts as receipt')->join('gate_entries as gate', 'gate.id', '=', 'receipt.gate_entry_id')->join('receipt_lines as line', 'line.receipt_id', '=', 'receipt.id')->join('items as item', 'item.id', '=', 'line.item_id')->leftJoin('locations as hold', 'hold.id', '=', 'line.quality_hold_location_id')->leftJoin('locations as released', 'released.id', '=', 'line.released_location_id')->where('receipt.company_id', $company)->where('receipt.plant_id', $plant)->orderBy('receipt.receipt_number')->orderBy('line.line_number')->get(['receipt.receipt_number','gate.gate_entry_number','receipt.receipt_date','receipt.supplier_document_number','receipt.notes','item.code as item_code','line.received_quantity','line.internal_lot_code','line.supplier_lot_code','line.manufacture_date','line.expiry_date','hold.code as hold_code','released.code as released_code']) as $r) $add([$r->receipt_number, $r->gate_entry_number, $r->receipt_date, $r->supplier_document_number, $r->notes ?? '', $r->item_code, $r->received_quantity, $r->internal_lot_code, $r->supplier_lot_code ?? '', $r->manufacture_date ?? '', $r->expiry_date ?? '', $r->hold_code ?? '', $r->released_code ?? '']);
        elseif ($key === '18_demand_plan') foreach (DB::table('demand_plans as plan')->join('demand_plan_lines as line', 'line.demand_plan_id', '=', 'plan.id')->join('items as item', 'item.id', '=', 'line.output_sku_id')->where('plan.company_id', $company)->where('plan.plant_id', $plant)->orderBy('plan.plan_number')->orderBy('line.line_number')->get(['plan.plan_number','plan.name','plan.horizon_start','plan.horizon_end','plan.notes','item.code as item_code','line.demand_date','line.demand_type','line.quantity','line.notes as line_notes']) as $r) $add([$r->plan_number, $r->name, $r->horizon_start, $r->horizon_end, $r->notes ?? '', $r->item_code, $r->demand_date, $r->demand_type, $r->quantity, $r->line_notes ?? '']);
        elseif ($key === '19_production_orders') foreach (DB::table('production_orders as order')->leftJoin('production_schedule_lines as schedule_line', 'schedule_line.id', '=', 'order.production_schedule_line_id')->where('order.company_id', $company)->where('order.plant_id', $plant)->orderBy('order.order_number')->get(['order.order_number','order.batch_number','order.production_schedule_line_id','order.planned_start_date','order.planned_end_date','order.shift_code','order.notes']) as $r) $add([$r->order_number, $r->batch_number, $r->production_schedule_line_id ?? '', $r->planned_start_date, $r->planned_end_date, $r->shift_code ?? '', $r->notes ?? '']);
        elseif ($key === '20_packing') foreach (DB::table('packing_runs as run')->join('production_orders as order', 'order.id', '=', 'run.production_order_id')->leftJoin('packaging_artworks as artwork', 'artwork.id', '=', 'run.packaging_artwork_id')->leftJoin('locations as location', 'location.id', '=', 'run.target_location_id')->where('run.company_id', $company)->where('run.plant_id', $plant)->orderBy('run.run_number')->get(['run.run_number','run.finished_lot_code','order.batch_number','artwork.artwork_code','run.packed_quantity','location.code as location_code','run.manufacture_date','run.expiry_date','run.coding_value','run.uom_code','run.notes']) as $r) $add([$r->run_number, $r->finished_lot_code, $r->batch_number, $r->artwork_code ?? '', $r->packed_quantity, $r->location_code, $r->manufacture_date, $r->expiry_date, '', $r->uom_code, '', $r->notes ?? '']);
        elseif ($key === '21_production_cost') foreach (DB::table('batch_costs as cost')->join('production_orders as order', 'order.id', '=', 'cost.production_order_id')->where('cost.company_id', $company)->where('cost.plant_id', $plant)->orderBy('cost.cost_number')->get(['cost.cost_number','order.batch_number','cost.labour_rate_per_minute','cost.overhead_rate_per_minute','cost.status','cost.actual_material_cost','cost.cost_per_good_unit']) as $r) $add([$r->cost_number, $r->batch_number, $r->labour_rate_per_minute, $r->overhead_rate_per_minute, 'TRUE', '', $r->cost_per_good_unit]);
        elseif ($key === '23_sales_orders') foreach (DB::table('sales_orders as order')->join('parties as customer', 'customer.id', '=', 'order.customer_party_id')->join('sales_order_lines as line', 'line.sales_order_id', '=', 'order.id')->join('items as item', 'item.id', '=', 'line.item_id')->leftJoin('sales_leads as lead', 'lead.id', '=', 'order.sales_lead_id')->leftJoin('sales_contracts as contract', 'contract.id', '=', 'order.sales_contract_id')->leftJoin('sales_price_lists as price', 'price.id', '=', 'order.sales_price_list_id')->where('order.company_id', $company)->where('order.plant_id', $plant)->where('order.order_type', 'SALES')->orderBy('order.order_number')->orderBy('line.line_number')->get(['order.order_number','customer.code as customer_code','lead.lead_number','contract.contract_number','price.list_number','order.order_date','order.requested_delivery_date','order.notes','item.code as item_code','line.uom_code','line.ordered_quantity','line.discount_percent']) as $r) $add([$r->order_number, $r->customer_code, $r->lead_number ?? '', $r->contract_number ?? '', $r->list_number ?? '', $r->order_date, $r->requested_delivery_date, $r->notes ?? '', $r->item_code, $r->uom_code, $r->ordered_quantity, $r->discount_percent]);
        elseif ($key === '23b_dispatch_delivery_pod') foreach (DB::table('shipments as shipment')->join('sales_orders as order', 'order.id', '=', 'shipment.sales_order_id')->join('parties as customer', 'customer.id', '=', 'shipment.party_id')->join('shipment_lines as line', 'line.shipment_id', '=', 'shipment.id')->join('items as item', 'item.id', '=', 'line.item_id')->leftJoin('lots as lot', 'lot.id', '=', 'line.fg_lot_id')->leftJoin('delivery_proofs as proof', 'proof.shipment_id', '=', 'shipment.id')->where('shipment.company_id', $company)->where('shipment.plant_id', $plant)->where('shipment.shipment_type', 'SALES')->orderBy('shipment.shipment_number')->get(['shipment.shipment_number','order.order_number','customer.code as customer_code','shipment.dispatched_at','shipment.vehicle_number','shipment.carrier_name','shipment.driver_name','item.code as item_code','lot.internal_lot_code','line.shipped_quantity','proof.event_at','line.shipped_quantity','shipment.notes']) as $r) $add([$r->shipment_number, $r->order_number, $r->customer_code, $r->dispatched_at, $r->vehicle_number ?? '', $r->carrier_name ?? '', $r->driver_name ?? '', $r->item_code, $r->internal_lot_code ?? '', $r->shipped_quantity, $r->event_at ?? '', $r->shipped_quantity, $r->notes ?? '']);
        elseif ($key === '24_returns_claims') foreach (DB::table('customer_claims as claim')->join('shipments as shipment', 'shipment.id', '=', 'claim.shipment_id')->join('customer_claim_lines as line', 'line.customer_claim_id', '=', 'claim.id')->where('claim.company_id', $company)->where('claim.plant_id', $plant)->orderBy('claim.claim_number')->get(['claim.claim_number','shipment.shipment_number','claim.claim_type','claim.requested_resolution','claim.reason','line.shipment_line_id','line.claimed_quantity']) as $r) $add([$r->claim_number, $r->shipment_number, $r->claim_type, $r->requested_resolution, $r->reason, $r->shipment_line_id, $r->claimed_quantity]);
        elseif ($key === '24b_customer_sales_invoices') foreach (DB::table('sales_invoice_financials as financial')->join('invoices as invoice', 'invoice.id', '=', 'financial.invoice_id')->join('parties as customer', 'customer.id', '=', 'financial.party_id')->leftJoin('shipments as shipment', 'shipment.id', '=', 'financial.shipment_id')->leftJoin('shipment_lines as line', 'line.shipment_id', '=', 'shipment.id')->leftJoin('items as item', 'item.id', '=', 'line.item_id')->leftJoin('sales_orders as order', 'order.id', '=', 'financial.sales_order_id')->where('financial.company_id', $company)->where('financial.plant_id', $plant)->orderBy('financial.invoice_number')->get(['financial.invoice_number','financial.issued_at','financial.due_date','customer.code as customer_code','order.order_number','shipment.shipment_number','item.code as item_code','line.uom_code','line.shipped_quantity','line.unit_price','line.tax_rate','financial.gross_amount','invoice.status','invoice.notes']) as $r) $add([$r->invoice_number, $r->issued_at, $r->due_date, $r->customer_code, $r->order_number ?? '', $r->shipment_number ?? '', $r->item_code ?? '', $r->uom_code ?? '', $r->shipped_quantity ?? '', $r->unit_price ?? '', '', $r->tax_rate ?? '', $r->gross_amount, $r->status, $r->notes ?? '']);
        elseif ($key === '25_customer_payments') foreach (DB::table('customer_receipts as receipt')->join('parties as customer', 'customer.id', '=', 'receipt.customer_party_id')->join('customer_receipt_allocations as allocation', 'allocation.customer_receipt_id', '=', 'receipt.id')->join('sales_invoice_financials as invoice', 'invoice.invoice_id', '=', 'allocation.invoice_id')->where('receipt.company_id', $company)->where('receipt.plant_id', $plant)->orderBy('receipt.receipt_number')->get(['receipt.receipt_number','customer.code as customer_code','receipt.receipt_date','receipt.payment_method','receipt.bank_reference','receipt.total_amount','invoice.invoice_number','allocation.allocated_amount']) as $r) $add([$r->receipt_number, $r->customer_code, $r->receipt_date, $r->payment_method, $r->bank_reference, $r->total_amount, $r->invoice_number, $r->allocated_amount]);
        elseif ($key === '26_supplier_invoices') foreach (DB::table('invoices as invoice')->join('parties as supplier', 'supplier.id', '=', 'invoice.supplier_party_id')->join('payable_invoice_lines as line', 'line.invoice_id', '=', 'invoice.id')->join('items as item', 'item.id', '=', 'line.item_id')->join('purchase_orders as po', 'po.id', '=', 'invoice.purchase_order_id')->where('invoice.company_id', $company)->where('invoice.plant_id', $plant)->where('invoice.invoice_type', 'PAYABLE')->orderBy('invoice.ap_number')->orderBy('line.line_number')->get(['invoice.ap_number','invoice.supplier_invoice_number','po.po_number','invoice.invoice_date','invoice.due_date','invoice.notes','item.code as item_code','line.invoice_quantity','line.invoice_unit_price','line.tax_rate']) as $r) $add([$r->ap_number, $r->supplier_invoice_number, $r->po_number, $r->invoice_date, $r->due_date, $r->notes ?? '', $r->item_code, $r->invoice_quantity, $r->invoice_unit_price, $r->tax_rate]);
        elseif ($key === '27_payment_proposals') foreach (DB::table('payment_proposals as proposal')->join('payment_proposal_lines as line', 'line.payment_proposal_id', '=', 'proposal.id')->join('invoices as invoice', 'invoice.id', '=', 'line.invoice_id')->where('proposal.company_id', $company)->where('proposal.plant_id', $plant)->orderBy('proposal.proposal_number')->orderBy('line.line_number')->get(['proposal.proposal_number','proposal.payment_date','invoice.ap_number','line.proposed_amount','proposal.notes']) as $r) $add([$r->proposal_number, $r->payment_date, $r->ap_number, $r->proposed_amount, $r->notes ?? '']);
        elseif ($key === '30_journal_entries') foreach (DB::table('journals as journal')->join('journal_lines as line', 'line.journal_id', '=', 'journal.id')->join('chart_accounts as account', 'account.id', '=', 'line.account_id')->leftJoin('parties as party', 'party.id', '=', 'line.party_id')->leftJoin('fiscal_periods as period', 'period.id', '=', 'journal.fiscal_period_id')->where('journal.company_id', $company)->where('journal.plant_id', $plant)->orderBy('journal.journal_number')->orderBy('line.line_number')->get(['journal.journal_number','period.period_code','journal.posting_date','journal.description','journal.source_reference','account.account_code','party.code as party_code','line.description as line_description','line.debit_amount','line.credit_amount']) as $r) $add([$r->journal_number, $r->period_code ?? '', $r->posting_date, $r->description, $r->source_reference ?? '', $r->account_code, $r->party_code ?? '', $r->line_description, $r->debit_amount, $r->credit_amount]);
        elseif ($key === '35_opening_balances') foreach (DB::table('opening_balance_batches as batch')->join('opening_balance_lines as line', 'line.opening_balance_batch_id', '=', 'batch.id')->join('chart_accounts as account', 'account.id', '=', 'line.account_id')->leftJoin('parties as party', 'party.id', '=', 'line.party_id')->where('batch.company_id', $company)->where('batch.plant_id', $plant)->orderBy('batch.batch_number')->orderBy('line.line_number')->get(['batch.batch_number','batch.opening_date','batch.notes','account.account_code','party.code as party_code','line.description','line.debit_amount','line.credit_amount']) as $r) $add([$r->batch_number, $r->opening_date, $r->notes ?? '', $r->account_code, $r->party_code ?? '', $r->description, $r->debit_amount, $r->credit_amount]);
        elseif ($key === '36_historical_import') foreach (DB::table('legacy_import_batches as batch')->join('legacy_import_rows as line', 'line.legacy_import_batch_id', '=', 'batch.id')->leftJoin('chart_accounts as account', 'account.id', '=', 'line.account_id')->where('batch.company_id', $company)->where('batch.plant_id', $plant)->orderBy('batch.batch_number')->orderBy('line.row_number')->get(['batch.batch_number','batch.source_system','batch.posting_date','line.legacy_account_code','account.account_code','line.description','line.debit_amount','line.credit_amount']) as $r) $add([$r->batch_number, $r->source_system, $r->posting_date, $r->legacy_account_code, $r->account_code ?? '', $r->description, $r->debit_amount, $r->credit_amount]);
        elseif ($key === '37_bill_archive') foreach (DB::table('bill_archive_documents')->where('company_id', $company)->where('plant_id', $plant)->orderBy('document_number')->get(['document_number','document_type','document_date','retain_until','invoice_id','notes','original_name']) as $r) $add([$r->document_number, $r->document_type, $r->document_date, $r->retain_until, $r->invoice_id ?? '', $r->notes ?? '', $r->original_name]);
        return $rows;
    }

    private function batch(string $id): object
    {
        $context = request()->attributes->get('erp.context', []);
        $batch = DB::table('excel_centre_import_batches')->where('id', $id)->where('user_id', request()->user()->id)->where('company_id', $context['company_id'] ?? '')->where('plant_id', $context['plant_id'] ?? null)->first();
        abort_unless($batch !== null, 404, 'Excel import batch not found.');
        $template = ExcelTemplateRegistry::find((string) $batch->template_key);
        abort_unless($template !== null, 422, 'The import format is no longer registered.');
        $this->authorizeTemplate($template, 'ACTION:EXCEL-CENTRE:VIEW-HISTORY');
        return $batch;
    }

    private function validateTemplateRow(string $key, array $row, array $context, string $worksheet, int $rowNumber): array
    {
        $issues = [];
        if ($key === '01_customers_suppliers') $issues = array_merge($issues, $this->validatePartyRow($row, $worksheet, $rowNumber));
        if (in_array($key, ['02_brands', '03_items_units', '04_products_skus', '05_recipes', '06_production_steps'], true)) $issues = array_merge($issues, $this->validateProductRow($key, $row, $worksheet, $rowNumber));
        if ($key === '10_purchase_requisition') $issues = array_merge($issues, $this->validateRequisitionRow($row, $worksheet, $rowNumber));
        if (in_array($key, ['28_bank_accounts', '29_expenses', '30_journal_entries', '31_overhead_costs', '32_fixed_assets', '33_employees', '34_payroll', '35_opening_balances', '36_historical_import'], true)) $issues = array_merge($issues, $this->validateFinanceRow($key, $row, $worksheet, $rowNumber));
        if ($key === '22_sales_leads') $issues = array_merge($issues, $this->validateLeadRow($row, $worksheet, $rowNumber));
        if (in_array($key, ['23_sales_orders', '23b_dispatch_delivery_pod', '24_returns_claims', '24b_customer_sales_invoices', '25_customer_payments'], true)) $issues = array_merge($issues, $this->validateSalesTransactionRow($key, $row, $worksheet, $rowNumber));
        if (in_array($key, ['18_demand_plan', '19_production_orders', '20_packing', '21_production_cost'], true)) $issues = array_merge($issues, $this->validateManufacturingRow($key, $row, $worksheet, $rowNumber));
        if (in_array($key, ['11_purchase_orders', '12_gate_entry', '13_grn'], true)) $issues = array_merge($issues, $this->validateProcurementRow($key, $row, $worksheet, $rowNumber));
        if (in_array($key, ['14_stock_count', '15_stock_issue_return', '16_stock_transfer', '17_expiry_disposal'], true)) $issues = array_merge($issues, $this->validateInventoryRow($key, $row, $context, $worksheet, $rowNumber));
        if ($key === '37_bill_archive') $issues = array_merge($issues, $this->validateArchiveRow($row, $context, $worksheet, $rowNumber));
        return $issues;
    }

    private function validateArchiveRow(array $row, array $context, string $worksheet, int $rowNumber): array
    {
        $issues = [];
        foreach (['Document number *', 'Document type *', 'Document date *', 'Retain until *', 'Local PDF/Scan File Path *'] as $column) {
            if (trim((string) ($row[$column] ?? '')) === '') $issues[] = ['worksheet' => $worksheet, 'row' => $rowNumber, 'column' => $column, 'existing_value' => $row[$column] ?? null, 'error' => 'Required value is missing.', 'suggestion' => null];
        }
        $type = strtoupper(trim((string) ($row['Document type *'] ?? '')));
        if ($type !== '' && ! in_array($type, FinanceSupplementService::DOCUMENT_TYPES, true)) $issues[] = ['worksheet' => $worksheet, 'row' => $rowNumber, 'column' => 'Document type *', 'existing_value' => $type, 'error' => 'Document type is not supported by the archive service.', 'suggestion' => implode(', ', FinanceSupplementService::DOCUMENT_TYPES)];
        $invoiceId = trim((string) ($row['Related invoice ID'] ?? ''));
        if ($invoiceId !== '' && (! Str::isUuid($invoiceId) || ! DB::table('invoices')->where('id', $invoiceId)->where('company_id', $context['company_id'] ?? '')->where('plant_id', $context['plant_id'] ?? null)->exists())) $issues[] = ['worksheet' => $worksheet, 'row' => $rowNumber, 'column' => 'Related invoice ID', 'existing_value' => $invoiceId, 'error' => 'Related invoice ID must reference an invoice in the active company and plant.', 'suggestion' => 'Use an existing invoice UUID or leave the field blank.'];
        return $issues;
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

    private function stageArchiveAttachments(Request $request, array &$rows, array &$issues, string $batchId): void
    {
        $attachments = $request->file('attachments', []);
        if ($attachments instanceof UploadedFile) $attachments = [$attachments];
        $attachments = is_array($attachments) ? array_values(array_filter($attachments)) : [];
        $byName = [];
        foreach ($attachments as $attachment) {
            $name = strtolower(basename(str_replace('\\', '/', $attachment->getClientOriginalName())));
            if (isset($byName[$name])) {
                $issues[] = ['worksheet' => null, 'row' => null, 'column' => 'attachments', 'existing_value' => $attachment->getClientOriginalName(), 'error' => 'Attachment filenames must be unique.', 'suggestion' => 'Rename duplicate attachments and upload again.'];
                continue;
            }
            $byName[$name] = $attachment;
        }
        $matched = [];
        foreach ($rows as $index => &$staged) {
            if (($staged['template_key'] ?? '37_bill_archive') !== '37_bill_archive') continue;
            $values = $staged['values'] ?? [];
            $reference = trim((string) ($values['Local PDF/Scan File Path *'] ?? ''));
            $name = strtolower(basename(str_replace('\\', '/', $reference)));
            if ($name === '' || ! isset($byName[$name])) {
                $issues[] = ['worksheet' => $staged['worksheet'] ?? null, 'row' => $staged['row_number'] ?? null, 'column' => 'Local PDF/Scan File Path *', 'existing_value' => $reference, 'error' => 'The workbook reference must match an uploaded PDF/scan attachment filename.', 'suggestion' => 'Upload the document with the same basename shown in the workbook.'];
                continue;
            }
            if (isset($matched[$name])) {
                $issues[] = ['worksheet' => $staged['worksheet'] ?? null, 'row' => $staged['row_number'] ?? null, 'column' => 'Local PDF/Scan File Path *', 'existing_value' => $reference, 'error' => 'One attachment cannot be used for multiple archive records.', 'suggestion' => 'Upload a separate document for each archive row.'];
                continue;
            }
            $matched[$name] = true;
            $staged['_archive_attachment'] = $byName[$name];
        }
        unset($staged);
        if ($issues !== []) {
            foreach ($rows as &$staged) unset($staged['_archive_attachment']);
            unset($staged);
            return;
        }
        foreach ($rows as &$staged) {
            if (($staged['template_key'] ?? '37_bill_archive') !== '37_bill_archive') continue;
            /** @var UploadedFile $attachment */
            $attachment = $staged['_archive_attachment'];
            $originalName = basename(str_replace('\\', '/', $attachment->getClientOriginalName()));
            $safeName = preg_replace('/[^A-Za-z0-9._-]/', '_', $originalName) ?: 'archive-document';
            $path = Storage::disk('local')->putFileAs('excel-centre/'.$batchId, $attachment, Str::uuid().'-'.$safeName);
            abort_unless($path !== false, 422, 'The archive attachment could not be staged securely.');
            $staged['attachment_path'] = $path;
            $staged['attachment_name'] = $originalName;
            unset($staged['_archive_attachment']);
        }
        unset($staged);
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
            '30_journal_entries' => ['Journal Number *', 'Accounting period *', 'Posting Date *', 'Description *', 'Ledger account *', 'Line Description *', 'Debit Amount *', 'Credit Amount *'],
            '26_supplier_invoices' => ['AP number *', 'Supplier invoice *', 'Issued purchase order *', 'Invoice date *', 'Due date *', 'SKU (from PO/QC accepted) *', 'Invoice quantity *', 'Invoice unit price *', 'Tax rate % *'],
            '27_payment_proposals' => ['Proposal number *', 'Payment date *', 'Approved invoice *', 'Proposed amount *'],
            '35_opening_balances' => ['Batch Number *', 'Opening Date *', 'Ledger account *', 'Description *', 'Debit Amount *', 'Credit Amount *'],
            '36_historical_import' => ['Batch Number *', 'Source System *', 'Posting Date *', 'Legacy Account Code *', 'Description *', 'Debit Amount *', 'Credit Amount *'],
            '31_overhead_costs' => ['Pool Code *', 'Name *', 'Expense account *', 'Allocation Basis *', 'Rate *'],
            '32_fixed_assets' => ['Asset Number *', 'Name *', 'Category *', 'Acquisition Date *', 'Acquisition Cost *', 'Residual Value *', 'Useful Life Months *', 'Asset account *', 'Accumulated depreciation account *', 'Depreciation expense account *'],
            '33_employees' => ['Employee number *', 'Name *', 'Department *', 'Monthly gross pay *', 'Monthly deductions *', 'Expense account *', 'Payroll payable account *'],
            default => ['Run Number *', 'Period Start *', 'Period End *', 'Employees included *'],
        };
        $issues = [];
        foreach ($required as $column) if (trim((string) ($row[$column] ?? '')) === '') $issues[] = ['worksheet' => $worksheet, 'row' => $rowNumber, 'column' => $column, 'existing_value' => $row[$column] ?? null, 'error' => 'Required value is missing.', 'suggestion' => null];
        $accountColumns = match ($key) {
            '30_journal_entries' => ['Ledger account *'],
            '35_opening_balances' => ['Ledger account *'],
            '36_historical_import' => ['Ledger account'],
            '29_expenses' => ['Line Expense account *'],
            '31_overhead_costs' => ['Expense account *'],
            '32_fixed_assets' => ['Asset account *', 'Accumulated depreciation account *', 'Depreciation expense account *'],
            '33_employees' => ['Expense account *', 'Payroll payable account *'],
            default => [],
        };
        $companyId = request()->attributes->get('erp.context')['company_id'] ?? '';
        foreach ($accountColumns as $column) {
            $code = strtoupper(trim((string) ($row[$column] ?? '')));
            if ($code !== '' && ! DB::table('chart_accounts')->where('company_id', $companyId)->where('account_code', $code)->where('status', 'ACTIVE')->exists()) $issues[] = ['worksheet' => $worksheet, 'row' => $rowNumber, 'column' => $column, 'existing_value' => $code, 'error' => 'No active chart account matches this code in the selected company.', 'suggestion' => 'Use an active account from Finance > Chart of Accounts.'];
        }
        if ($key === '30_journal_entries') {
            $period = trim((string) ($row['Accounting period *'] ?? ''));
            if ($period !== '' && ! DB::table('fiscal_periods')->where('company_id', $companyId)->where('period_code', $period)->where('status', 'OPEN')->exists()) $issues[] = ['worksheet' => $worksheet, 'row' => $rowNumber, 'column' => 'Accounting period *', 'existing_value' => $period, 'error' => 'No open accounting period matches this code.', 'suggestion' => 'Use an open fiscal period from Finance > Periods.'];
        }
        if (in_array($key, ['35_opening_balances', '36_historical_import'], true)) {
            $dateColumn = $key === '35_opening_balances' ? 'Opening Date *' : 'Posting Date *';
            $date = trim((string) ($row[$dateColumn] ?? ''));
            if ($date !== '' && ! DB::table('fiscal_periods')->where('company_id', $companyId)->where('starts_on', '<=', $date)->where('ends_on', '>=', $date)->where('status', 'OPEN')->exists()) $issues[] = ['worksheet' => $worksheet, 'row' => $rowNumber, 'column' => $dateColumn, 'existing_value' => $date, 'error' => 'No open accounting period contains this date.', 'suggestion' => 'Use a date inside an open fiscal period.'];
        }
        return $issues;
    }

    private function validateLeadRow(array $row, string $worksheet, int $rowNumber): array
    {
        $issues = [];
        foreach (['Lead Number *', 'Company Name *', 'Contact Name *', 'Source *', 'Enquiry Date *', 'Estimated Value *'] as $column) if (trim((string) ($row[$column] ?? '')) === '') $issues[] = ['worksheet' => $worksheet, 'row' => $rowNumber, 'column' => $column, 'existing_value' => $row[$column] ?? null, 'error' => 'Required value is missing.', 'suggestion' => null];
        if (trim((string) ($row['Contact Email *'] ?? '')) === '' && trim((string) ($row['Contact Phone *'] ?? '')) === '') $issues[] = ['worksheet' => $worksheet, 'row' => $rowNumber, 'column' => 'Contact Email *', 'existing_value' => null, 'error' => 'Contact email or phone is required.', 'suggestion' => null];
        return $issues;
    }

    private function validateSalesTransactionRow(string $key, array $row, string $worksheet, int $rowNumber): array
    {
        $required = match ($key) {
            '23_sales_orders' => ['Order Number *', 'Customer *', 'Order Date *', 'Requested Delivery Date *', 'Item *', 'Unit of measure *', 'Quantity *'],
            '23b_dispatch_delivery_pod' => ['Shipment Number *', 'Sales Order Number *', 'Dispatch Date *', 'Vehicle Number *', 'Item (SKU) *', 'Dispatched Quantity *'],
            '24_returns_claims' => ['Claim Number *', 'Shipment *', 'Claim Type *', 'Requested Resolution *', 'Reason *', 'Shipment line *', 'Quantity *'],
            '24b_customer_sales_invoices' => ['Invoice Number *', 'Invoice Date *', 'Due Date *', 'Customer *', 'Item (SKU) *', 'Unit of measure *', 'Quantity *', 'Unit Price *', 'Tax Rate % *', 'Invoice Total *'],
            default => ['Receipt Number *', 'Customer *', 'Receipt Date *', 'Payment Method *', 'Bank Reference *', 'Total Amount *', 'Allocation Invoice *', 'Allocation Amount *'],
        };
        return collect($required)->filter(fn (string $column): bool => trim((string) ($row[$column] ?? '')) === '')->map(fn (string $column): array => ['worksheet' => $worksheet, 'row' => $rowNumber, 'column' => $column, 'existing_value' => $row[$column] ?? null, 'error' => 'Required value is missing.', 'suggestion' => null])->values()->all();
    }

    private function validateManufacturingRow(string $key, array $row, string $worksheet, int $rowNumber): array
    {
        $required = match ($key) {
            '18_demand_plan' => ['Plan number *', 'Plan name *', 'Horizon start *', 'Horizon end *', 'Output SKU *', 'Demand date *', 'Demand type *', 'Quantity *'],
            '19_production_orders' => ['Order number *', 'Batch number *', 'Released schedule line *', 'Planned start *', 'Planned end *'],
            '20_packing' => ['Run number *', 'Finished lot code *', 'Quality-released batch *', 'Approved artwork *', 'Packed quantity *', 'Destination *', 'Manufacture date *', 'Expiry date *'],
            default => ['Cost number *', 'Completed production batch *', 'Labour rate / minute *', 'Overhead rate / minute *', 'All source costs included *', 'Consumed SKU (auto-populated)', 'Material Unit cost *'],
        };
        return collect($required)->filter(fn (string $column): bool => trim((string) ($row[$column] ?? '')) === '')->map(fn (string $column): array => ['worksheet' => $worksheet, 'row' => $rowNumber, 'column' => $column, 'existing_value' => $row[$column] ?? null, 'error' => 'Required value is missing.', 'suggestion' => null])->values()->all();
    }

    private function validateProcurementRow(string $key, array $row, string $worksheet, int $rowNumber): array
    {
        $required = match ($key) {
            '11_purchase_orders' => ['Purchase-order number *', 'Awarded RFQ *', 'Order date *', 'Item (RFQ Line) *', 'Quantity *', 'Unit Price *'],
            '12_gate_entry' => ['Gate-entry number *', 'Issued purchase order *', 'Vehicle number *', 'Arrival time *', 'Transporter *'],
            default => ['GRN number *', 'Arrived gate entry *', 'Receipt date *', 'Supplier document *', 'SKU (from PO line) *', 'Received quantity *', 'Internal lot *', 'Manufactured *', 'Expires *', 'Quality Hold location *', 'Released store location *'],
        };
        return collect($required)->filter(fn (string $column): bool => trim((string) ($row[$column] ?? '')) === '')->map(fn (string $column): array => ['worksheet' => $worksheet, 'row' => $rowNumber, 'column' => $column, 'existing_value' => $row[$column] ?? null, 'error' => 'Required value is missing.', 'suggestion' => null])->values()->all();
    }

    private function inventoryData(string $key, array $group, array $context, int $index, string $actorId, string $batchId): array
    {
        $rows = array_map(static fn (array $values): array => ['values' => $values], $group['line_values'] ?? [$group['values'] ?? []]);
        $first = $rows[0]['values'] ?? [];
        $type = trim((string) ($first['Operation type *'] ?? ''));
        $operationNumber = trim((string) ($first['Operation number *'] ?? ''));
        $lines = [];
        foreach ($rows as $lineIndex => $staged) {
            $row = $staged['values'] ?? [];
            $sourceLabel = trim((string) ($row['Source position (SKU · Lot · Location) *'] ?? $row['Source position *'] ?? $row['Source position (when Issue)'] ?? ''));
            $targetLabel = trim((string) ($row['Target position *'] ?? $row['Target position (Expiry only)'] ?? $row['Target position (when Return)'] ?? ''));
            $sourceId = $sourceLabel === '' ? null : $this->resolveInventoryPosition($sourceLabel, $context);
            $targetId = $targetLabel === '' ? null : $this->resolveInventoryPosition($targetLabel, $context);
            if (($sourceLabel !== '' && ! $sourceId) || ($targetLabel !== '' && ! $targetId)) abort(422, 'One or more inventory positions could not be resolved in the active company and plant.');
            $quantity = trim((string) ($row['Quantity *'] ?? $row['Adjustment Quantity (for Adjustment)'] ?? ''));
            $lines[] = [
                'source_position_id' => $sourceId,
                'target_position_id' => $targetId,
                'quantity_base' => $type === 'COUNT' ? null : $quantity,
                'counted_quantity_base' => $type === 'COUNT' ? trim((string) ($row['Counted quantity (for Count)'] ?? '')) : null,
                'adjustment_direction' => $type === 'ADJUSTMENT' ? trim((string) ($row['Direction (for Adjustment)'] ?? '')) : null,
                'notes' => trim((string) ($row['Line note'] ?? '')) ?: null,
            ];
        }
        return [
            'company_id' => $context['company_id'], 'plant_id' => $context['plant_id'], 'actor_id' => $actorId,
            'operation_number' => $operationNumber, 'operation_type' => $type,
            'reason_code' => trim((string) ($first['Reason code *'] ?? '')), 'notes' => trim((string) ($first['Notes'] ?? '')) ?: null,
            'lines' => $lines, 'idempotency_key' => 'excel-centre:'.$batchId, 'correlation_id' => 'excel-centre:'.$batchId,
            'permissions' => $context['permissions'] ?? [],
        ];
    }

    private function resolveInventoryPosition(string $label, array $context): ?string
    {
        if (($context['company_id'] ?? null) === null || ($context['plant_id'] ?? null) === null) return null;
        if (Str::isUuid($label)) return DB::table('stock_positions')->where('id', $label)->where('company_id', $context['company_id'])->where('plant_id', $context['plant_id'])->value('id');
        $parts = array_values(array_filter(array_map('trim', preg_split('/\s*[·|]\s*/u', $label) ?: []), static fn ($part) => $part !== ''));
        if (count($parts) !== 3) return null;
        return DB::table('stock_positions as position')
            ->join('items as item', 'item.id', '=', 'position.item_id')
            ->join('lots as lot', 'lot.id', '=', 'position.lot_id')
            ->join('locations as location', 'location.id', '=', 'position.location_id')
            ->where('position.company_id', $context['company_id'])->where('position.plant_id', $context['plant_id'])
            ->where('item.code', $parts[0])->where('lot.internal_lot_code', $parts[1])->where('location.code', $parts[2])
            ->orderBy('position.id')->limit(2)->pluck('position.id')->count() === 1
            ? (string) DB::table('stock_positions as position')->join('items as item', 'item.id', '=', 'position.item_id')->join('lots as lot', 'lot.id', '=', 'position.lot_id')->join('locations as location', 'location.id', '=', 'position.location_id')->where('position.company_id', $context['company_id'])->where('position.plant_id', $context['plant_id'])->where('item.code', $parts[0])->where('lot.internal_lot_code', $parts[1])->where('location.code', $parts[2])->value('position.id')
            : null;
    }

    private function validateInventoryRow(string $key, array $row, array $context, string $worksheet, int $rowNumber): array
    {
        $issues = [];
        $type = trim((string) ($row['Operation type *'] ?? ''));
        $allowed = match ($key) {
            '14_stock_count' => ['COUNT', 'ADJUSTMENT'],
            '15_stock_issue_return' => ['ISSUE', 'RETURN'],
            '16_stock_transfer' => ['TRANSFER'],
            '17_expiry_disposal' => ['EXPIRY', 'DISPOSAL'],
            default => [],
        };
        if ($type === '' || ! in_array($type, $allowed, true)) {
            $issues[] = $this->issue($worksheet, $rowNumber, 'Operation type *', $type, 'The operation type is not allowed for this workbook.', implode(', ', $allowed));
            return $issues;
        }
        if (trim((string) ($row['Operation number *'] ?? '')) === '') $issues[] = $this->issue($worksheet, $rowNumber, 'Operation number *', '', 'Operation number is required.', 'Use a unique number for the selected plant.');
        if (trim((string) ($row['Reason code *'] ?? '')) === '') $issues[] = $this->issue($worksheet, $rowNumber, 'Reason code *', '', 'Reason code is required.', 'Use the same reason code accepted by Inventory Operations.');
        $source = trim((string) ($row['Source position (SKU · Lot · Location) *'] ?? $row['Source position *'] ?? $row['Source position (when Issue)'] ?? ''));
        $target = trim((string) ($row['Target position *'] ?? $row['Target position (Expiry only)'] ?? $row['Target position (when Return)'] ?? ''));
        $sourceRequired = in_array($type, ['ISSUE', 'TRANSFER', 'COUNT', 'ADJUSTMENT', 'EXPIRY', 'DISPOSAL'], true);
        $targetRequired = in_array($type, ['RETURN', 'TRANSFER', 'EXPIRY'], true);
        if ($sourceRequired && $source === '') $issues[] = $this->issue($worksheet, $rowNumber, 'Source position', '', 'A source stock position is required for this operation type.', 'Use SKU · Lot · Location from the current plant.');
        if ($targetRequired && $target === '') $issues[] = $this->issue($worksheet, $rowNumber, 'Target position', '', 'A target stock position is required for this operation type.', 'Use SKU · Lot · Location from the current plant.');
        foreach ([['label' => 'Source position', 'value' => $source, 'required' => $sourceRequired], ['label' => 'Target position', 'value' => $target, 'required' => $targetRequired]] as $position) {
            if ($position['required'] && $position['value'] !== '' && ! $this->resolveInventoryPosition((string) $position['value'], $context)) $issues[] = $this->issue($worksheet, $rowNumber, $position['label'], $position['value'], 'Stock position was not found in the active company and plant.', 'Use an exact SKU · Lot · Location combination from Inventory.');
        }
        if ($type === 'COUNT' && trim((string) ($row['Counted quantity (for Count)'] ?? '')) === '') $issues[] = $this->issue($worksheet, $rowNumber, 'Counted quantity (for Count)', '', 'Counted quantity is required for COUNT.', 'Enter zero or a non-negative quantity.');
        if ($type !== 'COUNT' && trim((string) ($row['Quantity *'] ?? $row['Adjustment Quantity (for Adjustment)'] ?? '')) === '') $issues[] = $this->issue($worksheet, $rowNumber, 'Quantity *', '', 'Quantity is required for this operation type.', 'Enter a positive base quantity.');
        if ($type === 'ADJUSTMENT' && ! in_array(trim((string) ($row['Direction (for Adjustment)'] ?? '')), ['INCREASE', 'DECREASE'], true)) $issues[] = $this->issue($worksheet, $rowNumber, 'Direction (for Adjustment)', $row['Direction (for Adjustment)'] ?? '', 'Adjustment direction must be INCREASE or DECREASE.', 'Use INCREASE or DECREASE.');
        return $issues;
    }

    private function commercialData(string $key, array $group, array $context, int $index, string $actorId, string $batchId): array
    {
        $values = $group['values'] ?? [];
        $lineValues = $group['line_values'] ?? [$values];
        $base = ['company_id' => $context['company_id'], 'plant_id' => $context['plant_id'], 'actor_id' => $actorId, 'permissions' => $this->sessions->permissions(request()->user(), request()), 'idempotency_key' => 'excel-centre-'.$batchId.'-'.$index, 'correlation_id' => request()->header('X-Correlation-ID')];
        if ($key === '09_customer_credit') {
            return $base + ['customer_party_id' => $this->resolvePartyCode((string) $values['Customer *'], $context, true), 'credit_limit' => (string) $values['Credit Limit *'], 'payment_terms_days' => (int) $values['Payment Terms Days *'], 'is_on_hold' => filter_var($values['Is On Hold *'] ?? false, FILTER_VALIDATE_BOOLEAN), 'hold_reason' => trim((string) ($values['Hold Reason'] ?? '')), 'record_version' => trim((string) ($values['Record version'] ?? '')) !== '' ? (int) $values['Record version'] : null];
        }
        $lines = [];
        foreach ($lineValues as $line) {
            $item = $this->resolveItemCode((string) ($line['Item *'] ?? ''), $context);
            $uom = strtoupper(trim((string) ($line['Unit of measure *'] ?? '')));
            abort_unless($item && $uom !== '', 422, 'Each commercial line must reference an existing item and UOM.');
            $lines[] = $key === '07_price_list'
                ? ['item_id' => $item, 'uom_code' => $uom, 'minimum_quantity' => (string) $line['Minimum Quantity *'], 'unit_price' => (string) $line['Unit Price *'], 'maximum_discount_percent' => (string) ($line['Maximum Discount Percent *'] ?? 0), 'tax_rate' => (string) ($line['Tax Rate *'] ?? 0)]
                : ['item_id' => $item, 'uom_code' => $uom, 'committed_quantity' => (string) $line['Committed Quantity *'], 'unit_price' => (string) $line['Unit Price *'], 'tax_rate' => (string) ($line['Tax Rate *'] ?? 0)];
        }
        if ($key === '07_price_list') return $base + ['list_number' => trim((string) $values['List Number *']), 'name' => trim((string) $values['Name *']), 'effective_from' => trim((string) $values['Effective From *']), 'effective_to' => trim((string) ($values['Effective To'] ?? '')) ?: null, 'notes' => trim((string) ($values['Notes'] ?? '')) ?: null, 'lines' => $lines];
        $priceListNumber = trim((string) ($values['Sales price list'] ?? ''));
        $priceListId = $this->resolvePriceList($priceListNumber, $context);
        if ($priceListNumber !== '' && ! $priceListId) abort(422, 'Referenced sales price list was not found in the active company and plant.');
        return $base + ['contract_number' => trim((string) $values['Contract Number *']), 'customer_party_id' => $this->resolvePartyCode((string) $values['Customer *'], $context, true), 'sales_price_list_id' => $priceListId, 'effective_from' => trim((string) $values['Effective From *']), 'effective_to' => trim((string) $values['Effective To *'] ?? ''), 'committed_value' => (string) $values['Committed Value *'], 'notes' => trim((string) ($values['Notes'] ?? '')) ?: null, 'lines' => $lines];
    }

    private function journalData(array $group, array $context, int $index, string $actorId, string $batchId): array
    {
        $values = $group['values'] ?? [];
        $lines = collect($group['line_values'] ?? [$values])->map(function (array $line) use ($context): array {
            $account = DB::table('chart_accounts')->where('company_id', $context['company_id'])->where('account_code', strtoupper(trim((string) $line['Ledger account *'])))->where('status', 'ACTIVE')->value('id');
            abort_unless($account, 422, 'Every journal line must reference an active ledger account.');
            $partyCode = trim((string) ($line['Party'] ?? ''));
            $party = $partyCode === '' ? null : DB::table('parties')->where('company_id', $context['company_id'])->where('code', strtoupper($partyCode))->value('id');
            abort_if($partyCode !== '' && ! $party, 422, 'Journal party reference was not found in the selected company.');
            return ['account_id' => $account, 'party_id' => $party, 'description' => trim((string) $line['Line Description *']), 'debit_amount' => (string) $line['Debit Amount *'], 'credit_amount' => (string) $line['Credit Amount *']];
        })->all();
        $period = DB::table('fiscal_periods')->where('company_id', $context['company_id'])->where('period_code', trim((string) $values['Accounting period *']))->value('id');
        abort_unless($period, 422, 'Accounting period was not found in the selected company.');
        return ['company_id' => $context['company_id'], 'plant_id' => $context['plant_id'], 'actor_id' => $actorId, 'permissions' => $this->sessions->permissions(request()->user(), request()), 'idempotency_key' => 'excel-centre-'.$batchId.'-'.$index, 'correlation_id' => request()->header('X-Correlation-ID'), 'journal_number' => trim((string) $values['Journal Number *']), 'fiscal_period_id' => $period, 'posting_date' => trim((string) $values['Posting Date *']), 'description' => trim((string) $values['Description *']), 'source_reference' => trim((string) ($values['Source Reference'] ?? '')) ?: null, 'lines' => $lines];
    }

    private function payablesData(string $key, array $group, array $context, int $index, string $actorId, string $batchId): array
    {
        $values = $group['values'] ?? [];
        $base = ['company_id' => $context['company_id'], 'plant_id' => $context['plant_id'], 'actor_id' => $actorId, 'permissions' => $this->sessions->permissions(request()->user(), request()), 'idempotency_key' => 'excel-centre-'.$batchId.'-'.$index, 'correlation_id' => request()->header('X-Correlation-ID')];
        if ($key === '27_payment_proposals') {
            $lines = [];
            foreach ($group['line_values'] ?? [$values] as $line) {
                $identifier = trim((string) $line['Approved invoice *']);
                $invoice = DB::table('invoices')->where('company_id', $context['company_id'])->where('plant_id', $context['plant_id'])->where('invoice_type', 'PAYABLE')->where(function ($q) use ($identifier): void { $q->where('ap_number', $identifier)->orWhere('supplier_invoice_number', $identifier); })->value('id');
                abort_unless($invoice, 422, 'Approved payable invoice was not found in the active company and plant.');
                $lines[] = ['invoice_id' => $invoice, 'proposed_amount' => (string) $line['Proposed amount *']];
            }
            return $base + ['proposal_number' => trim((string) $values['Proposal number *']), 'payment_date' => trim((string) $values['Payment date *']), 'notes' => trim((string) ($values['Notes'] ?? '')) ?: null, 'lines' => $lines];
        }
        $poNumber = trim((string) $values['Issued purchase order *']);
        $po = DB::table('purchase_orders')->where('company_id', $context['company_id'])->where('plant_id', $context['plant_id'])->where('po_number', $poNumber)->value('id');
        abort_unless($po, 422, 'Issued purchase order was not found in the active plant.');
        $lines = [];
        foreach ($group['line_values'] ?? [$values] as $line) {
            $itemCode = trim((string) $line['SKU (from PO/QC accepted) *']);
            $query = DB::table('purchase_order_lines as line')->join('items as item', 'item.id', '=', 'line.item_id')->where('line.purchase_order_id', $po)->where('item.code', strtoupper($itemCode))->select('line.id');
            $lineId = $query->limit(2)->pluck('id');
            abort_unless($lineId->count() === 1, 422, 'Each supplier invoice SKU must resolve to exactly one purchase-order line.');
            $lines[] = ['purchase_order_line_id' => (string) $lineId->first(), 'invoice_quantity' => (string) $line['Invoice quantity *'], 'invoice_unit_price' => (string) $line['Invoice unit price *'], 'tax_rate' => (string) $line['Tax rate %']];
        }
        return $base + ['ap_number' => trim((string) $values['AP number *']), 'purchase_order_id' => $po, 'supplier_invoice_number' => trim((string) $values['Supplier invoice *']), 'invoice_date' => trim((string) $values['Invoice date *']), 'due_date' => trim((string) $values['Due date *']), 'notes' => trim((string) ($values['Notes'] ?? '')) ?: null, 'lines' => $lines];
    }

    private function migrationFinanceData(string $key, array $group, array $context, int $index, string $actorId, string $batchId): array
    {
        $values = $group['values'] ?? [];
        $base = ['company_id' => $context['company_id'], 'plant_id' => $context['plant_id'], 'actor_id' => $actorId, 'permissions' => $this->sessions->permissions(request()->user(), request()), 'idempotency_key' => 'excel-centre-'.$batchId.'-'.$index, 'correlation_id' => request()->header('X-Correlation-ID')];
        $lines = collect($group['line_values'] ?? [$values])->map(function (array $line) use ($context, $key): array {
            $code = strtoupper(trim((string) ($line['Ledger account *'] ?? $line['Ledger account'] ?? $line['Legacy Account Code *'] ?? '')));
            $account = DB::table('chart_accounts')->where('company_id', $context['company_id'])->where('account_code', $code)->where('status', 'ACTIVE')->value('id');
            return ['account_id' => $account, 'legacy_account_code' => $code, 'description' => trim((string) $line['Description *']), 'debit_amount' => (string) $line['Debit Amount *'], 'credit_amount' => (string) $line['Credit Amount *'], 'party_id' => $this->resolvePartyCode((string) ($line['Party'] ?? ''), $context), 'source' => $key === '36_historical_import' ? ['source_system' => $line['Source System *'] ?? null] : null];
        })->all();
        if ($key === '35_opening_balances') return $base + ['batch_number' => trim((string) $values['Batch Number *']), 'opening_date' => trim((string) $values['Opening Date *']), 'notes' => trim((string) ($values['Notes'] ?? '')) ?: null, 'lines' => $lines];
        return $base + ['batch_number' => trim((string) $values['Batch Number *']), 'source_system' => trim((string) $values['Source System *']), 'posting_date' => trim((string) $values['Posting Date *']), 'rows' => $lines];
    }

    private function customerInvoiceData(array $group, array $context, int $index, string $actorId, string $batchId): array
    {
        $values = $group['values'] ?? [];
        $shipmentNumber = trim((string) ($values['Shipment Number'] ?? ''));
        $customer = $this->resolvePartyCode((string) $values['Customer *'], $context, true);
        $itemId = $this->resolveItemCode((string) $values['Item (SKU) *'], $context);
        $uom = strtoupper(trim((string) $values['Unit of measure *']));
        $shipment = null;
        if ($shipmentNumber !== '') {
            $shipment = DB::table('shipments')->where('company_id', $context['company_id'])->where('plant_id', $context['plant_id'])->where('shipment_number', $shipmentNumber)->first();
            abort_unless($shipment, 422, 'Shipment was not found in the active plant.');
            abort_unless((string) $shipment->party_id === (string) $customer, 422, 'Customer does not match the dispatched shipment.');
            $line = DB::table('shipment_lines')->where('shipment_id', $shipment->id)->where('item_id', $itemId)->where('uom_code', $uom)->first();
            abort_unless($line, 422, 'Invoice item and unit do not match a dispatched shipment line.');
        }
        $paymentStatus = strtoupper(trim((string) ($values['Payment Status'] ?? 'UNPAID')));
        abort_unless($paymentStatus === 'UNPAID', 422, 'Import customer invoices as UNPAID; use Customer Payments for settlement.');
        return [
            'company_id' => $context['company_id'], 'plant_id' => $context['plant_id'], 'actor_id' => $actorId,
            'permissions' => $this->sessions->permissions(request()->user(), request()), 'shipment_id' => $shipment?->id, 'customer_party_id' => $customer, 'item_id' => $itemId,
            'uom_code' => $uom, 'invoice_number' => trim((string) $values['Invoice Number *']), 'invoice_date' => trim((string) $values['Invoice Date *']),
            'due_date' => trim((string) $values['Due Date *']), 'quantity' => (string) $values['Quantity *'], 'unit_price' => (string) $values['Unit Price *'],
            'tax_rate' => (string) $values['Tax Rate % *'], 'invoice_total' => (string) $values['Invoice Total *'],
            'notes' => trim((string) ($values['Notes'] ?? '')) ?: null, 'idempotency_key' => 'excel-centre-'.$batchId.'-'.$index,
            'correlation_id' => request()->header('X-Correlation-ID'),
        ];
    }

    private function salesTransactionData(string $key, array $group, array $context, int $index, string $actorId, string $batchId): array
    {
        $values = $group['values'] ?? [];
        $base = ['company_id' => $context['company_id'], 'plant_id' => $context['plant_id'], 'actor_id' => $actorId, 'permissions' => $this->sessions->permissions(request()->user(), request()), 'idempotency_key' => 'excel-centre-'.$batchId.'-'.$index, 'correlation_id' => request()->header('X-Correlation-ID')];
        if ($key === '23_sales_orders') {
            $customer = $this->resolvePartyCode((string) $values['Customer *'], $context, true);
            $priceList = $this->resolvePriceList((string) ($values['Sales price list'] ?? ''), $context);
            $contract = trim((string) ($values['Sales contract'] ?? '')) === '' ? null : DB::table('sales_contracts')->where('company_id', $context['company_id'])->where('plant_id', $context['plant_id'])->where('contract_number', trim((string) $values['Sales contract']))->value('id');
            $lead = trim((string) ($values['Sales lead'] ?? '')) === '' ? null : DB::table('sales_leads')->where('company_id', $context['company_id'])->where('plant_id', $context['plant_id'])->where('lead_number', trim((string) $values['Sales lead']))->value('id');
            abort_unless($priceList || $contract, 422, 'Sales order requires an existing sales price list or contract.');
            $lines = collect($group['line_values'] ?? [$values])->map(fn (array $line): array => ['item_id' => $this->resolveItemCode((string) $line['Item *'], $context), 'uom_code' => strtoupper(trim((string) $line['Unit of measure *'])), 'quantity' => (string) $line['Quantity *'], 'discount_percent' => (string) ($line['Discount Percent'] ?? 0)])->all();
            abort_unless(collect($lines)->every(fn (array $line): bool => (bool) $line['item_id']), 422, 'Every sales-order item must exist in the active company.');
            return $base + ['order_number' => trim((string) $values['Order Number *']), 'customer_party_id' => $customer, 'sales_lead_id' => $lead, 'sales_contract_id' => $contract, 'sales_price_list_id' => $priceList, 'order_date' => trim((string) $values['Order Date *']), 'requested_delivery_date' => trim((string) $values['Requested Delivery Date *']), 'notes' => trim((string) ($values['Notes'] ?? '')) ?: null, 'lines' => $lines];
        }
        if ($key === '23b_dispatch_delivery_pod') {
            $order = DB::table('sales_orders')->where('company_id', $context['company_id'])->where('plant_id', $context['plant_id'])->where('order_number', trim((string) $values['Sales Order Number *']))->first();
            abort_unless($order, 422, 'Sales order was not found in the active plant.');
            $allocations = DB::table('sales_allocations')->where('company_id', $context['company_id'])->where('plant_id', $context['plant_id'])->where('sales_order_id', $order->id)->where('status', 'PICKED')->limit(2)->pluck('id');
            abort_unless($allocations->count() === 1, 422, 'A single picked sales allocation is required before importing dispatch/POD data.');
            return $base + ['shipment_number' => trim((string) $values['Shipment Number *']), 'sales_allocation_id' => (string) $allocations->first(), 'vehicle_number' => trim((string) $values['Vehicle Number *']), 'carrier_name' => trim((string) ($values['Transporter'] ?? '')) ?: null, 'driver_name' => trim((string) ($values['Driver Name'] ?? '')) ?: null, 'notes' => trim((string) ($values['Notes'] ?? '')) ?: null];
        }
        if ($key === '24_returns_claims') {
            $shipment = DB::table('shipments')->where('company_id', $context['company_id'])->where('plant_id', $context['plant_id'])->where('shipment_number', trim((string) $values['Shipment *']))->first();
            abort_unless($shipment, 422, 'Shipment was not found in the active plant.');
            $lineIdentifier = trim((string) $values['Shipment line *']);
            $lineQuery = DB::table('shipment_lines as line')->join('items as item', 'item.id', '=', 'line.item_id')->where('line.shipment_id', $shipment->id)->select('line.id');
            if (Str::isUuid($lineIdentifier)) $lineQuery->where('line.id', $lineIdentifier); else $lineQuery->where('item.code', strtoupper($lineIdentifier));
            $lineIds = $lineQuery->limit(2)->pluck('id');
            abort_unless($lineIds->count() === 1, 422, 'Shipment line must resolve to exactly one line.');
            return $base + ['claim_number' => trim((string) $values['Claim Number *']), 'shipment_id' => $shipment->id, 'claim_type' => strtoupper(trim((string) $values['Claim Type *'])), 'requested_resolution' => strtoupper(trim((string) $values['Requested Resolution *'])), 'reason' => trim((string) $values['Reason *']), 'lines' => [['shipment_line_id' => (string) $lineIds->first(), 'quantity' => (string) $values['Quantity *']]]];
        }
        $customer = $this->resolvePartyCode((string) $values['Customer *'], $context, true);
        $invoiceIdentifier = trim((string) $values['Allocation Invoice *']);
        $invoice = DB::table('sales_invoice_financials')->where('company_id', $context['company_id'])->where('plant_id', $context['plant_id'])->where('invoice_number', $invoiceIdentifier)->value('invoice_id');
        abort_unless($invoice, 422, 'Customer invoice was not found in the active plant.');
        return $base + ['receipt_number' => trim((string) $values['Receipt Number *']), 'customer_party_id' => $customer, 'receipt_date' => trim((string) $values['Receipt Date *']), 'payment_method' => strtoupper(trim((string) $values['Payment Method *'])), 'bank_reference' => trim((string) $values['Bank Reference *']), 'total_amount' => (string) $values['Total Amount *'], 'allocations' => [['invoice_id' => $invoice, 'amount' => (string) $values['Allocation Amount *']]]];
    }

    private function manufacturingData(string $key, array $group, array $context, int $index, string $actorId, string $batchId): array
    {
        $values = $group['values'] ?? [];
        $base = ['company_id' => $context['company_id'], 'plant_id' => $context['plant_id'], 'actor_id' => $actorId, 'permissions' => $this->sessions->permissions(request()->user(), request()), 'idempotency_key' => 'excel-centre-'.$batchId.'-'.$index, 'correlation_id' => request()->header('X-Correlation-ID')];
        if ($key === '18_demand_plan') {
            $lines = collect($group['line_values'] ?? [$values])->map(fn (array $line): array => ['output_sku_id' => $this->resolveItemCode((string) $line['Output SKU *'], $context), 'demand_date' => trim((string) $line['Demand date *']), 'demand_type' => strtoupper(trim((string) $line['Demand type *'])), 'quantity' => (string) $line['Quantity *'], 'notes' => trim((string) ($line['Line note'] ?? '')) ?: null])->all();
            abort_unless(collect($lines)->every(fn (array $line): bool => (bool) $line['output_sku_id']), 422, 'Every demand-plan output SKU must exist in the active company.');
            return $base + ['plan_number' => trim((string) $values['Plan number *']), 'name' => trim((string) $values['Plan name *']), 'horizon_start' => trim((string) $values['Horizon start *']), 'horizon_end' => trim((string) $values['Horizon end *']), 'notes' => trim((string) ($values['Notes'] ?? '')) ?: null, 'lines' => $lines];
        }
        if ($key === '19_production_orders') {
            $identifier = trim((string) $values['Released schedule line *']);
            $query = DB::table('production_schedule_lines as line')->join('production_schedules as schedule', 'schedule.id', '=', 'line.production_schedule_id')->where('line.company_id', $context['company_id'])->where('line.plant_id', $context['plant_id'])->where('schedule.status', 'RELEASED')->select('line.id');
            if (Str::isUuid($identifier)) $query->where('line.id', $identifier); else $query->where('schedule.schedule_number', $identifier);
            $ids = $query->limit(2)->pluck('id');
            abort_unless($ids->count() === 1, 422, 'Released schedule line must resolve to exactly one active line.');
            return $base + ['order_number' => trim((string) $values['Order number *']), 'batch_number' => trim((string) $values['Batch number *']), 'production_schedule_line_id' => (string) $ids->first(), 'planned_start_date' => trim((string) $values['Planned start *']), 'planned_end_date' => trim((string) $values['Planned end *']), 'shift_code' => trim((string) ($values['Shift code'] ?? '')) ?: null, 'notes' => trim((string) ($values['Notes'] ?? '')) ?: null];
        }
        if ($key === '20_packing') {
            $order = DB::table('production_orders')->where('company_id', $context['company_id'])->where('plant_id', $context['plant_id'])->where('batch_number', trim((string) $values['Quality-released batch *']))->value('id');
            $artwork = DB::table('packaging_artworks')->where('company_id', $context['company_id'])->where('plant_id', $context['plant_id'])->where('artwork_code', trim((string) $values['Approved artwork *']))->orderByDesc('revision')->value('id');
            $location = DB::table('locations')->where('company_id', $context['company_id'])->where('plant_id', $context['plant_id'])->where('code', trim((string) $values['Destination *']))->value('id');
            abort_unless($order && $artwork && $location, 422, 'Packing requires an existing completed batch, approved artwork, and destination location.');
            return $base + ['run_number' => trim((string) $values['Run number *']), 'finished_lot_code' => trim((string) $values['Finished lot code *']), 'production_order_id' => $order, 'packaging_artwork_id' => $artwork, 'packed_quantity' => (string) $values['Packed quantity *'], 'target_location_id' => $location, 'manufacture_date' => trim((string) $values['Manufacture date *']), 'expiry_date' => trim((string) $values['Expiry date *']), 'actual_weight_samples' => trim((string) ($values['Actual weight samples'] ?? '')) ?: null, 'weight_uom_code' => trim((string) ($values['Weight UOM'] ?? '')) ?: null, 'packing_configuration' => trim((string) ($values['Packing configuration'] ?? '')) ?: null, 'notes' => trim((string) ($values['Notes'] ?? '')) ?: null];
        }
        $order = DB::table('production_orders')->where('company_id', $context['company_id'])->where('plant_id', $context['plant_id'])->where('batch_number', trim((string) $values['Completed production batch *']))->value('id');
        abort_unless($order, 422, 'Completed production batch was not found in the active plant.');
        $materialCosts = [];
        foreach ($group['line_values'] ?? [$values] as $line) {
            $material = DB::table('production_order_materials as material')->join('items as item', 'item.id', '=', 'material.component_sku_id')->where('material.production_order_id', $order)->where('item.code', strtoupper(trim((string) $line['Consumed SKU (auto-populated)'])))->select('material.id')->limit(2)->pluck('id');
            abort_unless($material->count() === 1, 422, 'Each production-cost SKU must resolve to exactly one material line.');
            $materialCosts[] = ['production_order_material_id' => (string) $material->first(), 'unit_cost' => (string) $line['Material Unit cost *']];
        }
        return $base + ['cost_number' => trim((string) $values['Cost number *']), 'production_order_id' => $order, 'labour_rate_per_minute' => (string) $values['Labour rate / minute *'], 'overhead_rate_per_minute' => (string) $values['Overhead rate / minute *'], 'material_costs' => $materialCosts];
    }

    private function procurementData(string $key, array $group, array $context, int $index, string $actorId, string $batchId): array
    {
        $values = $group['values'] ?? [];
        $base = ['company_id' => $context['company_id'], 'plant_id' => $context['plant_id'], 'actor_id' => $actorId, 'permissions' => $this->sessions->permissions(request()->user(), request()), 'idempotency_key' => 'excel-centre-'.$batchId.'-'.$index, 'correlation_id' => request()->header('X-Correlation-ID')];
        if ($key === '11_purchase_orders') {
            $identifier = trim((string) $values['Awarded RFQ *']);
            $query = DB::table('requests_for_quotation')->where('company_id', $context['company_id'])->where('plant_id', $context['plant_id']);
            if (Str::isUuid($identifier)) $query->where('id', $identifier); else $query->where('rfq_number', $identifier);
            $rfq = $query->value('id');
            abort_unless($rfq, 422, 'Awarded RFQ was not found in the active plant.');
            return $base + ['po_number' => trim((string) $values['Purchase-order number *']), 'rfq_id' => $rfq, 'order_date' => trim((string) $values['Order date *']), 'incoterm_code' => trim((string) ($values['Incoterm'] ?? '')) ?: null, 'delivery_terms' => trim((string) ($values['Delivery terms'] ?? '')) ?: null, 'notes' => trim((string) ($values['Order notes'] ?? '')) ?: null];
        }
        if ($key === '12_gate_entry') {
            $po = DB::table('purchase_orders')->where('company_id', $context['company_id'])->where('plant_id', $context['plant_id'])->where('po_number', trim((string) $values['Issued purchase order *']))->value('id');
            abort_unless($po, 422, 'Issued purchase order was not found in the active plant.');
            return $base + ['gate_entry_number' => trim((string) $values['Gate-entry number *']), 'purchase_order_id' => $po, 'vehicle_number' => trim((string) $values['Vehicle number *']), 'arrived_at' => trim((string) $values['Arrival time *']), 'transporter_name' => trim((string) $values['Transporter *']), 'supplier_document_number' => trim((string) ($values['Supplier document'] ?? '')) ?: null, 'notes' => trim((string) ($values['Notes'] ?? '')) ?: null];
        }
        $gate = DB::table('gate_entries')->where('company_id', $context['company_id'])->where('plant_id', $context['plant_id'])->where('gate_entry_number', trim((string) $values['Arrived gate entry *']))->first();
        abort_unless($gate, 422, 'Arrived gate entry was not found in the active plant.');
        $lines = [];
        foreach ($group['line_values'] ?? [$values] as $line) {
            $query = DB::table('purchase_order_lines as po_line')->join('items as item', 'item.id', '=', 'po_line.item_id')->where('po_line.purchase_order_id', $gate->purchase_order_id)->where('item.code', strtoupper(trim((string) $line['SKU (from PO line) *'])))->select('po_line.id')->limit(2)->pluck('id');
            abort_unless($query->count() === 1, 422, 'Each GRN SKU must resolve to exactly one purchase-order line.');
            $hold = DB::table('locations')->where('company_id', $context['company_id'])->where('plant_id', $context['plant_id'])->where('code', trim((string) $line['Quality Hold location *']))->value('id');
            $released = DB::table('locations')->where('company_id', $context['company_id'])->where('plant_id', $context['plant_id'])->where('code', trim((string) $line['Released store location *']))->value('id');
            abort_unless($hold && $released, 422, 'GRN locations must exist in the active plant.');
            $lines[] = ['purchase_order_line_id' => (string) $query->first(), 'received_quantity' => (string) $line['Received quantity *'], 'internal_lot_code' => trim((string) $line['Internal lot *']), 'supplier_lot_code' => trim((string) ($line['Supplier lot'] ?? '')) ?: null, 'manufacture_date' => trim((string) $line['Manufactured *']), 'expiry_date' => trim((string) $line['Expires *']), 'quality_hold_location_id' => $hold, 'released_location_id' => $released, 'notes' => trim((string) ($line['Notes'] ?? '')) ?: null];
        }
        return $base + ['receipt_number' => trim((string) $values['GRN number *']), 'gate_entry_id' => $gate->id, 'receipt_date' => trim((string) $values['Receipt date *']), 'supplier_document_number' => trim((string) $values['Supplier document *']), 'notes' => trim((string) ($values['Notes'] ?? '')) ?: null, 'lines' => $lines];
    }

    private function resolvePartyCode(string $code, array $context, bool $customer = false): ?string
    {
        $query = DB::table('parties')->where('company_id', $context['company_id'])->where('code', strtoupper(trim($code)));
        if ($customer) $query->whereExists(fn ($q) => $q->select(DB::raw(1))->from('party_roles')->whereColumn('party_roles.party_id', 'parties.id')->where('party_roles.role_code', 'CUSTOMER'));
        return $query->value('id');
    }

    private function resolveItemCode(string $code, array $context): ?string
    {
        return DB::table('items')->where('company_id', $context['company_id'])->where('code', strtoupper(trim($code)))->value('id');
    }

    private function resolvePriceList(string $number, array $context): ?string
    {
        if (trim($number) === '') return null;
        return DB::table('sales_price_lists')->where('company_id', $context['company_id'])->where('plant_id', $context['plant_id'])->where('list_number', trim($number))->value('id');
    }

    private function issue(string $worksheet, int $row, string $column, mixed $value, string $error, string $suggestion): array
    {
        return ['worksheet' => $worksheet, 'row' => $row, 'column' => $column, 'existing_value' => $value, 'error' => $error, 'suggestion' => $suggestion];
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

    private function groupConsolidatedRows(array $rows): array
    {
        $order = ['01_customers_suppliers', '02_brands', '03_items_units', '04_products_skus', '05_recipes', '06_production_steps', '07_price_list', '08_sales_contracts', '09_customer_credit', '10_purchase_requisition', '11_purchase_orders', '12_gate_entry', '13_grn', '14_stock_count', '15_stock_issue_return', '16_stock_transfer', '17_expiry_disposal', '18_demand_plan', '19_production_orders', '20_packing', '21_production_cost', '22_sales_leads', '23_sales_orders', '23b_dispatch_delivery_pod', '24_returns_claims', '24b_customer_sales_invoices', '25_customer_payments', '26_supplier_invoices', '27_payment_proposals', '28_bank_accounts', '29_expenses', '30_journal_entries', '31_overhead_costs', '32_fixed_assets', '33_employees', '34_payroll', '35_opening_balances', '36_historical_import', '37_bill_archive'];
        $groupKeys = ['07_price_list' => 'List Number *', '08_sales_contracts' => 'Contract Number *', '10_purchase_requisition' => 'Requisition number *', '11_purchase_orders' => 'Purchase-order number *', '13_grn' => 'GRN number *', '14_stock_count' => 'Operation number *', '15_stock_issue_return' => 'Operation number *', '16_stock_transfer' => 'Operation number *', '17_expiry_disposal' => 'Operation number *', '18_demand_plan' => 'Plan number *', '21_production_cost' => 'Cost number *', '23_sales_orders' => 'Order Number *', '23b_dispatch_delivery_pod' => 'Shipment Number *', '24_returns_claims' => 'Claim Number *', '24b_customer_sales_invoices' => 'Invoice Number *', '25_customer_payments' => 'Receipt Number *', '26_supplier_invoices' => 'AP number *', '27_payment_proposals' => 'Proposal number *', '29_expenses' => 'Expense Number *', '30_journal_entries' => 'Journal Number *', '35_opening_balances' => 'Batch Number *', '36_historical_import' => 'Batch Number *'];
        $byKey = [];
        foreach ($rows as $row) $byKey[(string) ($row['template_key'] ?? '')][] = $row;
        $result = [];
        foreach ($order as $key) {
            if (empty($byKey[$key])) continue;
            $sheetRows = $byKey[$key];
            $groups = isset($groupKeys[$key]) ? $this->groupRows($sheetRows, $groupKeys[$key]) : $sheetRows;
            foreach ($groups as $group) $result[] = $group + ['template_key' => $key];
        }
        return $result;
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
