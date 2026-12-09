<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('sales_invoice_financials', function (Blueprint $table): void {
            $table->uuid('shipment_id')->nullable()->change();
        });
    }

    public function down(): void
    {
        // Existing standalone records must be resolved before reverting this migration.
        if (Schema::hasTable('sales_invoice_financials')) {
            Schema::table('sales_invoice_financials', function (Blueprint $table): void {
                $table->uuid('shipment_id')->nullable(false)->change();
            });
        }
    }
};
