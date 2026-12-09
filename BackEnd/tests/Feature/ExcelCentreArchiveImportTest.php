<?php

namespace Tests\Feature;

use App\Modules\Foundation\Domain\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Tests\TestCase;

final class ExcelCentreArchiveImportTest extends TestCase
{
    use RefreshDatabase;

    private const COMPANY = '00000000-0000-4000-8000-000000000001';
    private const PLANT = '00000000-0000-4000-8000-000000000101';
    private const ADMIN = '00000000-0000-4000-8000-000000000204';

    protected function setUp(): void
    {
        parent::setUp();
        config()->set('excel_centre.enabled', true);
        Storage::fake('private');
        $this->seed();
        $this->actingAs(User::query()->findOrFail(self::ADMIN))->withSession([
            'erp.company_id' => self::COMPANY,
            'erp.plant_id' => self::PLANT,
        ]);
    }

    public function test_bill_archive_workbook_matches_uploaded_attachment_and_commits_through_archive_service(): void
    {
        $workbook = $this->workbook('bill-archive.xlsx', [
            ['Document number *', 'Document type *', 'Document date *', 'Retain until *', 'Related invoice ID', 'Notes', 'Local PDF/Scan File Path *'],
            ['ARCH-EXCEL-001', 'SUPPLIER_INVOICE', '2026-12-01', '2031-12-01', '', 'Excel archive test', 'invoice.pdf'],
        ]);
        $attachment = UploadedFile::fake()->createWithContent('invoice.pdf', "%PDF-1.4\nExcel archive test\n%%EOF");

        $preview = $this->withHeader('Accept', 'application/json')->post('/api/v1/excel-centre/imports/preview', [
            'template_key' => '37_bill_archive', 'file' => $workbook, 'attachments' => [$attachment],
        ])->assertOk()->assertJsonPath('data.commit_allowed', true)->assertJsonPath('data.blocking_errors', 0);
        $batchId = (string) $preview->json('data.id');

        $this->postJson('/api/v1/excel-centre/imports/'.$batchId.'/commit')->assertOk()
            ->assertJsonPath('data.status', 'COMMITTED')->assertJsonPath('data.created_count', 1);

        $archive = DB::table('bill_archive_documents')->where('document_number', 'ARCH-EXCEL-001')->first();
        self::assertNotNull($archive);
        self::assertSame('invoice.pdf', $archive->original_name);
        self::assertSame('SUPPLIER_INVOICE', $archive->document_type);
        self::assertTrue(Storage::disk('private')->exists($archive->storage_path));
    }

    public function test_customer_invoice_workbook_is_fail_closed_without_creating_a_financial_record(): void
    {
        $workbook = $this->workbook('customer-invoices.xlsx', [
            ['Invoice Number *', 'Invoice Date *', 'Due Date *', 'Customer *', 'Sales Order Number', 'Shipment Number', 'Item (SKU) *', 'Unit of measure *', 'Quantity *', 'Unit Price *', 'Discount Percent', 'Tax Rate % *', 'Invoice Total *', 'Payment Status', 'Notes'],
            ['INV-EXCEL-BLOCKED', '2026-12-01', '2027-01-01', 'CUSTOMER-001', '', 'SHIP-001', 'SKU-001', 'EA', '1', '100', '0', '18', '118', 'UNPAID', 'Must follow dispatch workflow'],
        ]);

        $preview = $this->withHeader('Accept', 'application/json')->post('/api/v1/excel-centre/imports/preview', [
            'template_key' => '24b_customer_sales_invoices', 'file' => $workbook,
        ])->assertOk()->assertJsonPath('data.commit_allowed', false);

        self::assertStringContainsString('domain adapter is not enabled', strtolower((string) $preview->json('data.issues.0.error')));
        self::assertSame(0, DB::table('sales_invoice_financials')->where('company_id', self::COMPANY)->where('invoice_number', 'INV-EXCEL-BLOCKED')->count());
        self::assertSame(0, DB::table('receivable_transactions')->where('company_id', self::COMPANY)->where('reference_number', 'INV-EXCEL-BLOCKED')->count());
    }

    private function workbook(string $name, array $rows): UploadedFile
    {
        $spreadsheet = new Spreadsheet();
        $spreadsheet->getActiveSheet()->fromArray($rows);
        ob_start();
        (new Xlsx($spreadsheet))->save('php://output');
        $content = (string) ob_get_clean();
        $spreadsheet->disconnectWorksheets();

        return UploadedFile::fake()->createWithContent($name, $content);
    }
}
