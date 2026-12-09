<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

return new class extends Migration {
    public function up(): void
    {
        $now = now();
        $codes = [
            'SCREEN:EXCEL-CENTRE:VIEW',
            'ACTION:EXCEL-CENTRE:DOWNLOAD-TEMPLATE',
            'ACTION:EXCEL-CENTRE:UPLOAD',
            'ACTION:EXCEL-CENTRE:VALIDATE',
            'ACTION:EXCEL-CENTRE:COMMIT',
            'ACTION:EXCEL-CENTRE:EXPORT',
            'ACTION:EXCEL-CENTRE:VIEW-HISTORY',
            'ACTION:EXCEL-CENTRE:ROLLBACK',
        ];
        foreach ($codes as $code) {
            DB::table('permissions')->updateOrInsert(['code' => $code], [
                'id' => DB::table('permissions')->where('code', $code)->value('id') ?: (string) Str::uuid(),
                'name' => str_starts_with($code, 'SCREEN:') ? 'View Excel Centre' : 'Excel Centre '.str_replace(['ACTION:EXCEL-CENTRE:', '-'], ['', ' '], $code),
                'company_id' => null, 'description' => 'Explicitly assignable Excel Centre permission; does not replace underlying module permissions.',
                'status' => 'ACTIVE', 'is_system' => true, 'record_version' => 1, 'created_at' => $now, 'updated_at' => $now,
            ]);
        }
    }

    public function down(): void
    {
        DB::table('permissions')->whereIn('code', [
            'SCREEN:EXCEL-CENTRE:VIEW', 'ACTION:EXCEL-CENTRE:DOWNLOAD-TEMPLATE', 'ACTION:EXCEL-CENTRE:UPLOAD',
            'ACTION:EXCEL-CENTRE:VALIDATE', 'ACTION:EXCEL-CENTRE:COMMIT', 'ACTION:EXCEL-CENTRE:EXPORT',
            'ACTION:EXCEL-CENTRE:VIEW-HISTORY', 'ACTION:EXCEL-CENTRE:ROLLBACK',
        ])->delete();
    }
};
