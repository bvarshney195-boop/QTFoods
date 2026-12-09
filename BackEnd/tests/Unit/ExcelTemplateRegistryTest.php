<?php

namespace Tests\Unit;

use App\Modules\ExcelCentre\Application\ExcelTemplateRegistry;
use PHPUnit\Framework\TestCase;

final class ExcelTemplateRegistryTest extends TestCase
{
    public function test_registry_contains_all_supplied_formats_with_headers(): void
    {
        $templates = ExcelTemplateRegistry::all();
        // The supplied directory contains 39 individual workbooks plus the consolidated workbook.
        $this->assertCount(40, $templates);
        $this->assertArrayHasKey('01_customers_suppliers', $templates);
        $this->assertArrayHasKey('all_erp_data_formats', $templates);
        foreach ($templates as $template) {
            $this->assertNotEmpty($template['filename']);
            $this->assertNotEmpty($template['headers']);
            $this->assertSame(array_values($template['headers']), $template['headers']);
        }
        $this->assertSame(39, count(array_filter($templates, static fn (array $template): bool => $template['import_status'] === 'AVAILABLE')));
        $this->assertSame(1, count(array_filter($templates, static fn (array $template): bool => $template['import_status'] === 'ADAPTER_PENDING')));
        $this->assertSame(0, count(array_filter($templates, static fn (array $template): bool => $template['import_status'] === 'VALIDATE_ONLY')));
        $this->assertSame(40, count(array_filter($templates, static fn (array $template): bool => $template['export_status'] === 'AVAILABLE')));
    }
}
