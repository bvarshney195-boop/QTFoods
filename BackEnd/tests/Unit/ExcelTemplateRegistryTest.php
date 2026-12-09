<?php

namespace Tests\Unit;

use App\Modules\ExcelCentre\Application\ExcelTemplateRegistry;
use PHPUnit\Framework\TestCase;

final class ExcelTemplateRegistryTest extends TestCase
{
    public function test_registry_contains_all_supplied_formats_with_headers(): void
    {
        $templates = ExcelTemplateRegistry::all();
        $this->assertCount(39, $templates);
        $this->assertArrayHasKey('01_customers_suppliers', $templates);
        $this->assertArrayHasKey('all_erp_data_formats', $templates);
        foreach ($templates as $template) {
            $this->assertNotEmpty($template['filename']);
            $this->assertNotEmpty($template['headers']);
            $this->assertSame(array_values($template['headers']), $template['headers']);
        }
    }
}
