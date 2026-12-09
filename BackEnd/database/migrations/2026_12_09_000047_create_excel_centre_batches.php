<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('excel_centre_import_batches', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->uuid('user_id');
            $table->uuid('company_id');
            $table->uuid('plant_id')->nullable();
            $table->string('template_key', 100);
            $table->string('file_name', 255);
            $table->string('status', 32);
            $table->unsignedInteger('row_count')->default(0);
            $table->unsignedInteger('error_count')->default(0);
            $table->json('rows_json');
            $table->json('errors_json');
            $table->json('created_entities_json')->nullable();
            $table->timestampTz('committed_at')->nullable();
            $table->timestampTz('rolled_back_at')->nullable();
            $table->unsignedInteger('record_version')->default(1);
            $table->timestampsTz();
            $table->index(['user_id', 'company_id', 'plant_id']);
            $table->index(['template_key', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('excel_centre_import_batches');
    }
};
