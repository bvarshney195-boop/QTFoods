<?php

namespace App\Modules\Experience\Http\Controllers;

use App\Modules\Foundation\Application\SessionService;
use App\Modules\Foundation\Domain\User;
use App\Modules\MasterData\Application\PartyService;
use App\Shared\Visibility\OperationalVisibilityScope;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use PhpOffice\PhpSpreadsheet\Writer\Xls;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class ExperienceController
{
    public function __construct(
        private readonly SessionService $sessions,
        private readonly OperationalVisibilityScope $visibility,
    ) {}

    public function search(Request $request): JsonResponse
    {
        $query = trim((string) $request->validate(['q' => ['required', 'string', 'min:2', 'max:100']])['q']);
        [$user, $context] = $this->actor($request);
        $like = '%'.str_replace(['%', '_'], ['\\%', '\\_'], mb_strtolower($query)).'%';
        $results = [];

        if ($this->sessions->canViewScreen($user, $request, 'MD-PARTY')) {
            $rows = DB::table('parties as p')
                ->where('p.company_id', $context['company_id'])
                ->where(fn (Builder $q) => $q->whereRaw('LOWER(p.display_name) LIKE ?', [$like])->orWhereRaw('LOWER(p.code) LIKE ?', [$like])->orWhereRaw('LOWER(COALESCE(p.legal_name, ?)) LIKE ?', ['', $like]))
                ->select(['p.id', 'p.code', 'p.display_name', 'p.status', 'p.party_kind'])->limit(8)->get();
            foreach ($rows as $row) $results[] = $this->result('PARTY', $row->id, $row->display_name, $row->code, $row->party_kind, $row->status, 'MD-PARTY');
        }

        if ($this->sessions->canViewScreen($user, $request, 'MD-SKU')) {
            $rows = DB::table('items')->where('company_id', $context['company_id'])
                ->where(fn (Builder $q) => $q->whereRaw('LOWER(name) LIKE ?', [$like])->orWhereRaw('LOWER(code) LIKE ?', [$like]))
                ->select(['id', 'code', 'name', 'item_type', 'status'])->limit(8)->get();
            foreach ($rows as $row) $results[] = $this->result('SKU', $row->id, $row->name, $row->code, $row->item_type, $row->status, 'MD-SKU');
        }

        $this->searchTransactions($results, $user, $request, $context, $like);

        return response()->json(['data' => array_slice($results, 0, 30), 'meta' => ['query' => $query, 'count' => min(count($results), 30)]]);
    }

    public function workspace(Request $request): JsonResponse
    {
        [$user, $context] = $this->actor($request);
        $settings = DB::table('user_workspace_settings')->where($this->scope($user, $context))->get()->mapWithKeys(fn ($row) => [$row->setting_key => json_decode($row->setting_value, true)])->all();
        $views = DB::table('user_saved_views')->where($this->scope($user, $context))->orderBy('name')->get()->map(fn ($row) => [
            'id' => (string) $row->id, 'screen_code' => $row->screen_code, 'name' => $row->name, 'filters' => json_decode($row->filters_json, true),
        ])->values()->all();
        return response()->json(['settings' => $settings, 'saved_views' => $views]);
    }

    public function saveSetting(Request $request): JsonResponse
    {
        $data = $request->validate(['key' => ['required', 'string', 'max:80'], 'value' => ['present']]);
        [$user, $context] = $this->actor($request); $scope = $this->scope($user, $context);
        $existing = DB::table('user_workspace_settings')->where($scope)->where('setting_key', $data['key'])->first();
        $values = ['setting_value' => json_encode($data['value'], JSON_THROW_ON_ERROR), 'updated_at' => now()];
        if ($existing) DB::table('user_workspace_settings')->where('id', $existing->id)->update($values + ['record_version' => ((int) $existing->record_version) + 1]);
        else DB::table('user_workspace_settings')->insert($scope + $values + ['id' => (string) Str::uuid(), 'setting_key' => $data['key'], 'record_version' => 1, 'created_at' => now()]);
        return response()->json(['data' => ['key' => $data['key'], 'value' => $data['value']]]);
    }

    public function createView(Request $request): JsonResponse
    {
        $data = $request->validate(['screen_code' => ['required', 'string', 'max:32'], 'name' => ['required', 'string', 'max:80'], 'filters' => ['required', 'array']]);
        [$user, $context] = $this->actor($request); $id = (string) Str::uuid();
        DB::table('user_saved_views')->updateOrInsert($this->scope($user, $context) + ['screen_code' => $data['screen_code'], 'name' => $data['name']], ['id' => $id, 'filters_json' => json_encode($data['filters'], JSON_THROW_ON_ERROR), 'created_at' => now(), 'updated_at' => now()]);
        $row = DB::table('user_saved_views')->where($this->scope($user, $context))->where('screen_code', $data['screen_code'])->where('name', $data['name'])->first();
        return response()->json(['data' => ['id' => $row->id, 'screen_code' => $row->screen_code, 'name' => $row->name, 'filters' => json_decode($row->filters_json, true)]], 201);
    }

    public function deleteView(string $viewId, Request $request): JsonResponse
    {
        [$user, $context] = $this->actor($request);
        DB::table('user_saved_views')->where($this->scope($user, $context))->where('id', $viewId)->delete();
        return response()->json(['data' => ['deleted' => true]]);
    }

    public function notifications(Request $request): JsonResponse
    {
        [$user, $context] = $this->actor($request); $preferences = $this->notificationPreferences($user, $context);
        if (! $preferences['urgent'] && ! $preferences['high'] && ! $preferences['overdue']) return response()->json(['data' => [], 'summary' => ['unread' => 0, 'total' => 0], 'preferences' => $preferences]);
        $permissions = $this->sessions->permissions($user, $request);
        $query = DB::table('work_items as w')->leftJoin('user_notification_states as ns', fn ($join) => $join->on('ns.work_item_id', '=', 'w.id')->where('ns.user_id', '=', $user->id))
            ->leftJoin('users as assignee', 'assignee.id', '=', 'w.assigned_user_id')->where('w.company_id', $context['company_id'])
            ->when($context['plant_id'], fn (Builder $q) => $q->where(fn (Builder $p) => $p->whereNull('w.plant_id')->orWhere('w.plant_id', $context['plant_id'])))
            ->where(fn (Builder $q) => $q->whereNull('w.required_permission')->orWhereIn('w.required_permission', $permissions))
            ->whereNull('ns.dismissed_at')->whereIn('w.status', $preferences['include_completed'] ? ['OPEN', 'COMPLETED'] : ['OPEN'])
            ->where(function (Builder $q) use ($preferences): void {
                if ($preferences['urgent']) $q->orWhere('w.priority', 'URGENT');
                if ($preferences['high']) $q->orWhere('w.priority', 'HIGH');
                if ($preferences['overdue']) $q->orWhere('w.due_at', '<', now());
            })
            ->select(['w.*', 'assignee.name as assignee_name', 'ns.read_at']);
        $this->visibility->applyWorkItemTargets($query, 'w.target_screen_code', 'w.target_record_id', $permissions);
        $query = $query->orderByRaw('CASE WHEN ns.read_at IS NULL THEN 0 ELSE 1 END')->orderBy('w.due_at')->limit(50)->get();
        $data = $query->map(fn ($row) => ['id' => (string) $row->id, 'title' => $row->title, 'description' => $row->description, 'priority' => $row->priority, 'status' => $row->status, 'is_overdue' => $row->due_at !== null && CarbonImmutable::parse($row->due_at)->isPast() && $row->status === 'OPEN', 'read_at' => $row->read_at, 'assignee_name' => $row->assignee_name, 'target' => $row->target_screen_code ? ['screen_code' => $row->target_screen_code, 'href' => $row->target_screen_code.($row->target_record_id ? '?id='.$row->target_record_id : '')] : null, 'created_at' => $row->created_at])->all();
        return response()->json(['data' => $data, 'summary' => ['unread' => collect($data)->whereNull('read_at')->count(), 'total' => count($data)], 'preferences' => $preferences]);
    }

    public function readNotification(string $workItemId, Request $request): JsonResponse
    {
        return $this->notificationState($workItemId, $request, false);
    }

    public function dismissNotification(string $workItemId, Request $request): JsonResponse
    {
        return $this->notificationState($workItemId, $request, true);
    }

    public function saveNotificationPreferences(Request $request): JsonResponse
    {
        $value = $request->validate(['urgent' => ['required', 'boolean'], 'high' => ['required', 'boolean'], 'overdue' => ['required', 'boolean'], 'include_completed' => ['required', 'boolean']]);
        $request->merge(['key' => 'notification_preferences', 'value' => $value]);
        return $this->saveSetting($request);
    }

    public function analytics(Request $request): JsonResponse
    {
        $data = $request->validate(['period' => ['sometimes', Rule::in(['7d', '30d', '90d', '365d'])]]); [$user, $context] = $this->actor($request);
        $days = (int) rtrim($data['period'] ?? '30d', 'd'); $end = CarbonImmutable::now(); $start = $end->subDays($days); $priorStart = $start->subDays($days);
        $permissions = $this->sessions->permissions($user, $request);
        $sales = fn (CarbonImmutable $from, CarbonImmutable $to): string => $this->salesMetric($context, $permissions, $from, $to, true);
        $orders = fn (CarbonImmutable $from, CarbonImmutable $to): int => (int) $this->salesMetric($context, $permissions, $from, $to, false);
        $currentSales = $sales($start, $end); $priorSales = $sales($priorStart, $start); $currentOrders = $orders($start, $end); $priorOrders = $orders($priorStart, $start);
        $targets = DB::table('analytics_targets')->where($this->scope($user, $context))->pluck('target_value', 'metric_code')->map(fn ($v) => (float) $v)->all();
        return response()->json(['period' => $data['period'] ?? '30d', 'range' => ['from' => $start->toDateString(), 'to' => $end->toDateString()], 'metrics' => [
            ['code' => 'SALES_VALUE', 'label' => 'Sales value', 'current' => $currentSales, 'previous' => $priorSales, 'change_percent' => $this->change((float) $currentSales, (float) $priorSales), 'target' => $targets['SALES_VALUE'] ?? null, 'format' => 'currency'],
            ['code' => 'SALES_ORDERS', 'label' => 'Sales orders', 'current' => $currentOrders, 'previous' => $priorOrders, 'change_percent' => $this->change($currentOrders, $priorOrders), 'target' => $targets['SALES_ORDERS'] ?? null, 'format' => 'number'],
        ], 'operational_view' => $this->visibility->viewDescriptor($permissions)]);
    }

    public function saveTarget(Request $request): JsonResponse
    {
        $data = $request->validate(['metric_code' => ['required', Rule::in(['SALES_VALUE', 'SALES_ORDERS'])], 'target_value' => ['required', 'numeric', 'min:0']]); [$user, $context] = $this->actor($request);
        DB::table('analytics_targets')->updateOrInsert($this->scope($user, $context) + ['metric_code' => $data['metric_code']], ['id' => (string) Str::uuid(), 'target_value' => $data['target_value'], 'created_at' => now(), 'updated_at' => now()]);
        return response()->json(['data' => $data]);
    }

    public function previewImport(Request $request): JsonResponse
    {
        $data = $request->validate([
            'entity_type' => ['required', Rule::in(['PARTIES', 'ITEMS'])],
            'file' => ['required', 'file', 'mimes:csv,txt,xls,xlsx', 'max:10240'],
        ]);
        [$user, $context] = $this->actor($request);
        $this->authoriseImport($user, $request, $data['entity_type'], false);
        [$rows, $lineNumbers] = $this->readImportRows($data['file']);
        $errors = [];
        $seenCodes = [];
        foreach ($rows as $index => $row) {
            $rowErrors = $this->validateImportRow($data['entity_type'], $row, $context);
            $code = mb_strtoupper(trim((string) ($row['code'] ?? '')));
            if ($code !== '' && isset($seenCodes[$code])) {
                $rowErrors[] = ['code', 'Code is duplicated within this import file.'];
            }
            if ($code !== '') $seenCodes[$code] = true;
            foreach ($rowErrors as $error) {
                $errors[] = [
                    'row' => $lineNumbers[$index],
                    'field' => $error[0],
                    'message' => $error[1],
                    'value' => $row[$error[0]] ?? null,
                ];
            }
        }

        $id = (string) Str::uuid();
        DB::table('bulk_import_batches')->insert($this->scope($user, $context) + [
            'id' => $id,
            'entity_type' => $data['entity_type'],
            'file_name' => $data['file']->getClientOriginalName(),
            'status' => count($errors) ? 'INVALID' : 'VALID',
            'row_count' => count($rows),
            'error_count' => count($errors),
            'rows_json' => json_encode($rows, JSON_THROW_ON_ERROR),
            'errors_json' => json_encode($errors, JSON_THROW_ON_ERROR),
            'created_entities_json' => null,
            'record_version' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return response()->json(['data' => [
            'id' => $id,
            'status' => count($errors) ? 'INVALID' : 'VALID',
            'row_count' => count($rows),
            'error_count' => count($errors),
            'preview' => array_slice($rows, 0, 20),
            'errors' => array_slice($errors, 0, 100),
        ]], 201);
    }

    public function commitImport(string $batchId, Request $request): JsonResponse
    {
        [$user, $context] = $this->actor($request); $batch = $this->batch($batchId, $user, $context);
        $this->authoriseImport($user, $request, $batch->entity_type, true);
        if ($batch->status !== 'VALID') throw ValidationException::withMessages(['batch' => ['Only a validated import batch can be committed.']]);
        $rows = json_decode($batch->rows_json, true); $created = [];
        DB::transaction(function () use ($batch, $rows, $user, $context, &$created): void {
            foreach ($rows as $row) {
                $id = (string) Str::uuid();
                $now = now();
                if ($batch->entity_type === 'PARTIES') {
                    $displayName = trim((string) $row['display_name']);
                    DB::table('parties')->insert([
                        'id' => $id,
                        'company_id' => $context['company_id'],
                        'code' => mb_strtoupper(trim((string) $row['code'])),
                        'display_name' => $displayName,
                        'legal_name' => trim((string) ($row['legal_name'] ?? '')) ?: $displayName,
                        'party_kind' => mb_strtoupper(trim((string) ($row['party_kind'] ?? ''))) ?: 'ORGANISATION',
                        'notes' => $this->nullable($row['notes'] ?? null),
                        'status' => 'DRAFT',
                        'record_version' => 1,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ]);
                    foreach ($this->partyRoles($row) as $roleCode) {
                        DB::table('party_roles')->insert([
                            'id' => (string) Str::uuid(),
                            'company_id' => $context['company_id'],
                            'party_id' => $id,
                            'role_code' => $roleCode,
                            'created_at' => $now,
                            'updated_at' => $now,
                        ]);
                    }
                    $contactName = trim((string) ($row['contact_name'] ?? ''));
                    $contactEmail = $this->nullable($row['contact_email'] ?? $row['email'] ?? null);
                    $contactPhone = $this->nullable($row['contact_phone'] ?? $row['phone'] ?? null);
                    $contactMobile = $this->nullable($row['contact_mobile'] ?? $row['mobile'] ?? null);
                    if ($contactName !== '' || $contactEmail !== null || $contactPhone !== null || $contactMobile !== null) {
                        DB::table('party_contacts')->insert([
                            'id' => (string) Str::uuid(),
                            'company_id' => $context['company_id'],
                            'party_id' => $id,
                            'name' => $contactName,
                            'job_title' => $this->nullable($row['contact_job_title'] ?? null),
                            'department' => $this->nullable($row['contact_department'] ?? null),
                            'email' => $contactEmail,
                            'phone' => $contactPhone,
                            'mobile' => $contactMobile,
                            'is_primary' => true,
                            'created_at' => $now,
                            'updated_at' => $now,
                        ]);
                    }
                    $this->insertPartyChildren($id, $context['company_id'], $row, $now);
                    $table = 'parties';
                } else {
                    DB::table('items')->insert([
                        'id' => $id,
                        'company_id' => $context['company_id'],
                        'code' => mb_strtoupper(trim((string) $row['code'])),
                        'name' => trim((string) $row['name']),
                        'item_type' => mb_strtoupper(trim((string) $row['item_type'])),
                        'base_uom' => mb_strtoupper(trim((string) $row['base_uom'])),
                        'status' => 'DRAFT',
                        'record_version' => 1,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ]);
                    $table = 'items';
                }
                $created[] = ['table' => $table, 'id' => $id];
            }
            DB::table('bulk_import_batches')->where('id', $batch->id)->update(['status' => 'COMMITTED', 'created_entities_json' => json_encode($created, JSON_THROW_ON_ERROR), 'committed_at' => now(), 'record_version' => ((int) $batch->record_version) + 1, 'updated_at' => now()]);
        });
        return response()->json(['data' => ['id' => $batchId, 'status' => 'COMMITTED', 'created_count' => count($created)]]);
    }

    public function rollbackImport(string $batchId, Request $request): JsonResponse
    {
        [$user, $context] = $this->actor($request); $batch = $this->batch($batchId, $user, $context);
        $this->authoriseImport($user, $request, $batch->entity_type, true);
        if ($batch->status !== 'COMMITTED') throw ValidationException::withMessages(['batch' => ['Only a committed import batch can be rolled back.']]);
        $created = json_decode($batch->created_entities_json ?: '[]', true);
        DB::transaction(function () use ($created, $batch): void { foreach (array_reverse($created) as $entity) DB::table($entity['table'])->where('id', $entity['id'])->delete(); DB::table('bulk_import_batches')->where('id', $batch->id)->update(['status' => 'ROLLED_BACK', 'rolled_back_at' => now(), 'record_version' => ((int) $batch->record_version) + 1, 'updated_at' => now()]); });
        return response()->json(['data' => ['id' => $batchId, 'status' => 'ROLLED_BACK', 'deleted_count' => count($created)]]);
    }

    public function importErrors(string $batchId, Request $request): StreamedResponse
    {
        [$user, $context] = $this->actor($request); $batch = $this->batch($batchId, $user, $context); $errors = json_decode($batch->errors_json, true);
        return response()->streamDownload(function () use ($errors): void { $out = fopen('php://output', 'wb'); fputcsv($out, ['row', 'field', 'message', 'value']); foreach ($errors as $error) fputcsv($out, [$error['row'], $error['field'], $error['message'], $error['value']]); fclose($out); }, 'import-errors-'.$batchId.'.csv', ['Content-Type' => 'text/csv']);
    }

    public function exportParties(Request $request): StreamedResponse
    {
        $data = $request->validate([
            'role_code' => ['sometimes', 'string', Rule::in(PartyService::ROLE_CODES)],
            'format' => ['sometimes', 'string', Rule::in(['xls', 'xlsx'])],
        ]);
        [$user, $context] = $this->actor($request);
        abort_unless($this->sessions->canViewScreen($user, $request, 'MD-PARTY'), 403);

        $query = DB::table('parties')->where('company_id', $context['company_id']);
        if (isset($data['role_code'])) {
            $query->whereExists(fn (Builder $role) => $role->selectRaw('1')->from('party_roles')
                ->whereColumn('party_roles.party_id', 'parties.id')->where('party_roles.role_code', $data['role_code']));
        }
        $parties = $query->orderBy('code')->get([
            'id', 'code', 'display_name', 'legal_name', 'party_kind', 'notes',
        ]);
        $partyIds = $parties->pluck('id')->all();
        $roles = $partyIds === [] ? collect() : DB::table('party_roles')
            ->where('company_id', $context['company_id'])->whereIn('party_id', $partyIds)
            ->orderBy('role_code')->get(['party_id', 'role_code'])->groupBy('party_id');
        $contacts = $partyIds === [] ? collect() : DB::table('party_contacts')
            ->where('company_id', $context['company_id'])->whereIn('party_id', $partyIds)
            ->orderByDesc('is_primary')->orderBy('name')->get(['party_id', 'name', 'job_title', 'department', 'email', 'phone', 'mobile', 'is_primary'])->groupBy('party_id');
        $addresses = $partyIds === [] ? collect() : DB::table('party_addresses')
            ->where('company_id', $context['company_id'])->whereIn('party_id', $partyIds)
            ->orderByDesc('is_primary')->orderBy('address_type')->get()->groupBy('party_id');
        $tax = $partyIds === [] ? collect() : DB::table('party_tax_registrations')
            ->where('company_id', $context['company_id'])->whereIn('party_id', $partyIds)
            ->orderByDesc('is_primary')->orderBy('registration_type')->get()->groupBy('party_id');
        $terms = $partyIds === [] ? collect() : DB::table('party_commercial_terms')
            ->where('company_id', $context['company_id'])->whereIn('party_id', $partyIds)->get()->keyBy('party_id');

        $spreadsheet = new Spreadsheet();
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle('CRM Parties');
        $headings = ['Party code *', 'Kind *', 'Initial status *', 'Display name *', 'Legal name *', 'Role: Customer', 'Role: Supplier', 'Role: Carrier', 'Role: Service provider', 'Internal notes', 'Address Label', 'Address Type', 'Address Primary for type', 'Address line 1 *', 'Address line 2', 'City *', 'District', 'Region / state *', 'Postal code', 'Country code', 'Contact Name *', 'Contact Job title', 'Contact Department', 'Contact Email', 'Contact Phone', 'Contact Mobile', 'Primary contact', 'Tax Type', 'Tax Registration number', 'Tax Country code', 'Tax Valid from', 'Tax Valid to', 'Tax Primary for type', 'Currency', 'Payment days', 'Credit limit', 'Incoterm', 'Credit hold', 'Delivery terms'];
        $this->writeSpreadsheetRow($sheet, 1, $headings);
        foreach ($parties as $index => $party) {
            $contact = $contacts->get($party->id)?->first();
            $address = $addresses->get($party->id)?->first();
            $registration = $tax->get($party->id)?->first();
            $commercial = $terms->get($party->id);
            $partyRoles = $roles->get($party->id)?->pluck('role_code')->all() ?? [];
            $this->writeSpreadsheetRow($sheet, $index + 2, [
                $party->code,
                $party->party_kind,
                'DRAFT',
                $party->display_name,
                $party->legal_name,
                in_array('CUSTOMER', $partyRoles, true) ? 'TRUE' : 'FALSE',
                in_array('SUPPLIER', $partyRoles, true) ? 'TRUE' : 'FALSE',
                in_array('CARRIER', $partyRoles, true) ? 'TRUE' : 'FALSE',
                in_array('SERVICE_PROVIDER', $partyRoles, true) ? 'TRUE' : 'FALSE',
                $party->notes ?? '',
                $address?->label ?? '', $address?->address_type ?? '', $address?->is_primary ? 'TRUE' : 'FALSE',
                $address?->line_1 ?? '', $address?->line_2 ?? '', $address?->city ?? '', $address?->district ?? '', $address?->region ?? '', $address?->postal_code ?? '', $address?->country_code ?? '',
                $contact?->name ?? '',
                $contact?->job_title ?? '', $contact?->department ?? '',
                $contact?->email ?? '',
                $contact?->phone ?? '',
                $contact?->mobile ?? '', $contact?->is_primary ? 'TRUE' : 'FALSE',
                $registration?->registration_type ?? '', $registration?->registration_number ?? '', $registration?->country_code ?? '', $registration?->valid_from ?? '', $registration?->valid_to ?? '', $registration?->is_primary ? 'TRUE' : 'FALSE',
                $commercial?->currency_code ?? 'INR', $commercial?->payment_terms_days ?? 0, $commercial?->credit_limit ?? 0, $commercial?->incoterm_code ?? '', $commercial?->credit_hold ? 'TRUE' : 'FALSE', $commercial?->delivery_terms ?? '',
            ]);
        }
        $sheet->getStyle('A1:AM1')->getFont()->setBold(true);
        $sheet->freezePane('A2');
        $sheet->setAutoFilter('A1:AM'.max(1, $parties->count() + 1));
        foreach (range('A', 'Z') as $column) $sheet->getColumnDimension($column)->setAutoSize(true);
        foreach (['AA', 'AB', 'AC', 'AD', 'AE', 'AF', 'AG', 'AH', 'AI', 'AJ', 'AK', 'AL', 'AM'] as $column) $sheet->getColumnDimension($column)->setAutoSize(true);
        $format = $data['format'] ?? 'xlsx';
        $writer = $format === 'xls' ? new Xls($spreadsheet) : new Xlsx($spreadsheet);
        $contentType = $format === 'xls' ? 'application/vnd.ms-excel' : 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet';
        $fileName = 'qtfoods-crm-parties-'.now()->format('Ymd').'.'.$format;

        return response()->streamDownload(function () use ($writer, $spreadsheet): void {
            $writer->save('php://output');
            $spreadsheet->disconnectWorksheets();
        }, $fileName, [
            'Content-Type' => $contentType,
            'Cache-Control' => 'no-store, private',
        ]);
    }

    private function readImportRows(UploadedFile $file): array
    {
        $extension = mb_strtolower($file->getClientOriginalExtension());
        if (in_array($extension, ['csv', 'txt'], true)) {
            $handle = fopen($file->getRealPath(), 'rb');
            if ($handle === false) {
                throw ValidationException::withMessages(['file' => ['The import file could not be read.']]);
            }
            try {
                $matrix = [];
                while (($values = fgetcsv($handle, null, ',', '"', '')) !== false) $matrix[] = $values;
            } finally {
                fclose($handle);
            }
        } else {
            try {
                $reader = IOFactory::createReader($extension === 'xls' ? 'Xls' : 'Xlsx');
                $reader->setReadDataOnly(true);
                $spreadsheet = $reader->load($file->getRealPath());
                $matrix = $spreadsheet->getActiveSheet()->toArray('', false, true, false);
                $spreadsheet->disconnectWorksheets();
            } catch (\Throwable) {
                throw ValidationException::withMessages([
                    'file' => ['The Excel workbook could not be read. Upload a valid .xls or .xlsx file.'],
                ]);
            }
        }

        if ($matrix === []) {
            throw ValidationException::withMessages(['file' => ['The import file is empty.']]);
        }
        $headingValues = array_shift($matrix);
        $headers = array_map(fn (mixed $value): string => $this->normaliseImportHeader((string) $value), $headingValues);
        if ($headers === [] || in_array('', $headers, true)) {
            throw ValidationException::withMessages(['file' => ['Every import column must have a heading.']]);
        }
        if (count($headers) !== count(array_unique($headers))) {
            throw ValidationException::withMessages(['file' => ['Import column headings must be unique.']]);
        }

        $rows = [];
        $lineNumbers = [];
        foreach ($matrix as $offset => $values) {
            $values = array_slice(array_pad($values, count($headers), ''), 0, count($headers));
            if (collect($values)->every(fn (mixed $value): bool => trim((string) $value) === '')) continue;
            if (count($rows) >= 5000) break;
            $rows[] = array_combine($headers, array_map(fn (mixed $value): string => trim((string) $value), $values));
            $lineNumbers[] = $offset + 2;
        }
        if ($rows === []) {
            throw ValidationException::withMessages(['file' => ['The import file contains no data rows.']]);
        }

        return [$rows, $lineNumbers];
    }

    private function partyRoles(array $row): array
    {
        $value = trim((string) ($row['role_codes'] ?? $row['roles'] ?? $row['role_code'] ?? ''));
        $roleColumns = ['CUSTOMER' => 'role_customer', 'SUPPLIER' => 'role_supplier', 'CARRIER' => 'role_carrier', 'SERVICE_PROVIDER' => 'role_service_provider'];
        $hasRoleColumns = array_intersect(array_values($roleColumns), array_keys($row)) !== [];
        if ($value === '' && $hasRoleColumns) {
            return array_keys(array_filter($roleColumns, fn (string $column): bool => $this->truthy($row[$column] ?? false)));
        }
        if ($value === '') return ['CUSTOMER'];
        $aliases = ['CLIENT' => 'CUSTOMER', 'BUYER' => 'CUSTOMER', 'SELLER' => 'SUPPLIER', 'VENDOR' => 'SUPPLIER'];
        $roles = array_map(function (string $role) use ($aliases): string {
            $role = mb_strtoupper(trim($role));
            return $aliases[$role] ?? $role;
        }, preg_split('/[|,;]+/', $value) ?: []);

        return array_values(array_unique(array_filter($roles)));
    }

    private function normaliseImportHeader(string $value): string
    {
        $value = mb_strtolower(trim(ltrim($value, "\xEF\xBB\xBF")));
        $value = trim((string) preg_replace('/[^a-z0-9]+/', '_', $value), '_');
        return [
            'party_code' => 'code', 'kind' => 'party_kind', 'initial_status' => 'initial_status',
            'role_customer' => 'role_customer', 'role_supplier' => 'role_supplier', 'role_carrier' => 'role_carrier', 'role_service_provider' => 'role_service_provider',
            'internal_notes' => 'notes', 'address_primary_for_type' => 'address_primary', 'address_line_1' => 'address_line_1', 'address_line_2' => 'address_line_2',
            'region_state' => 'region', 'contact_name' => 'contact_name', 'contact_job_title' => 'contact_job_title', 'contact_department' => 'contact_department',
            'contact_email' => 'contact_email', 'contact_phone' => 'contact_phone', 'contact_mobile' => 'contact_mobile', 'primary_contact' => 'contact_primary',
            'tax_type' => 'tax_type', 'tax_registration_number' => 'tax_number', 'tax_country_code' => 'tax_country_code', 'tax_valid_from' => 'tax_valid_from', 'tax_valid_to' => 'tax_valid_to', 'tax_primary_for_type' => 'tax_primary',
            'payment_days' => 'payment_terms_days', 'credit_limit' => 'credit_limit', 'credit_hold' => 'credit_hold', 'delivery_terms' => 'delivery_terms',
        ][$value] ?? $value;
    }

    private function insertPartyChildren(string $partyId, string $companyId, array $row, Carbon $now): void
    {
        $addressLine = $this->nullable($row['address_line_1'] ?? null);
        if ($addressLine !== null) {
            DB::table('party_addresses')->insert([
                'id' => (string) Str::uuid(), 'company_id' => $companyId, 'party_id' => $partyId,
                'label' => $this->nullable($row['address_label'] ?? null) ?? 'Primary',
                'address_type' => mb_strtoupper($this->nullable($row['address_type'] ?? null) ?? 'REGISTERED'),
                'line_1' => $addressLine, 'line_2' => $this->nullable($row['address_line_2'] ?? null),
                'city' => trim((string) ($row['city'] ?? '')), 'district' => $this->nullable($row['district'] ?? null),
                'region' => trim((string) ($row['region'] ?? '')), 'postal_code' => trim((string) ($row['postal_code'] ?? '')),
                'country_code' => mb_strtoupper(trim((string) ($row['country_code'] ?? 'IN'))), 'is_primary' => $this->truthy($row['address_primary'] ?? true),
                'created_at' => $now, 'updated_at' => $now,
            ]);
        }
        $taxNumber = $this->nullable($row['tax_number'] ?? null);
        if ($taxNumber !== null) {
            DB::table('party_tax_registrations')->insert([
                'id' => (string) Str::uuid(), 'company_id' => $companyId, 'party_id' => $partyId,
                'registration_type' => mb_strtoupper($this->nullable($row['tax_type'] ?? null) ?? 'GSTIN'),
                'registration_number' => mb_strtoupper($taxNumber), 'country_code' => mb_strtoupper(trim((string) ($row['tax_country_code'] ?? 'IN'))),
                'is_primary' => $this->truthy($row['tax_primary'] ?? true), 'valid_from' => $this->excelDate($row['tax_valid_from'] ?? null), 'valid_to' => $this->excelDate($row['tax_valid_to'] ?? null),
                'created_at' => $now, 'updated_at' => $now,
            ]);
        }
        DB::table('party_commercial_terms')->insert([
            'id' => (string) Str::uuid(), 'company_id' => $companyId, 'party_id' => $partyId,
            'currency_code' => mb_strtoupper($this->nullable($row['currency'] ?? null) ?? 'INR'), 'payment_terms_days' => (int) ($row['payment_terms_days'] ?? 0),
            'credit_limit' => $this->nullable($row['credit_limit'] ?? null) ?? '0', 'credit_hold' => $this->truthy($row['credit_hold'] ?? false),
            'incoterm_code' => $this->nullable($row['incoterm'] ?? null), 'delivery_terms' => $this->nullable($row['delivery_terms'] ?? null),
            'created_at' => $now, 'updated_at' => $now,
        ]);
    }

    private function truthy(mixed $value): bool
    {
        return in_array(mb_strtoupper(trim((string) $value)), ['1', 'TRUE', 'YES', 'Y'], true);
    }

    private function excelDate(mixed $value): ?string
    {
        $value = trim((string) ($value ?? ''));
        if ($value === '') return null;
        foreach (['Y-m-d', 'd-m-Y', 'd/m/Y', 'm/d/Y'] as $format) {
            try {
                $date = CarbonImmutable::createFromFormat($format, $value);
                if ($date !== false && $date->format($format) === $value) return $date->toDateString();
            } catch (\Throwable) {
                continue;
            }
        }
        return $value;
    }

    private function writeSpreadsheetRow(Worksheet $sheet, int $row, array $values): void
    {
        foreach (array_values($values) as $index => $value) {
            $coordinate = Coordinate::stringFromColumnIndex($index + 1).$row;
            $sheet->setCellValueExplicit($coordinate, (string) $value, DataType::TYPE_STRING);
        }
    }

    private function searchTransactions(array &$results, User $user, Request $request, array $context, string $like): void
    {
        $specs = [
            ['CRM-ORDER', 'sales_orders', 'SALES_ORDER', 'order_number', 'Sales order', 'status'], ['PUR-PO', 'purchase_orders', 'PURCHASE_ORDER', 'po_number', 'Purchase order', 'status'], ['PRO-ORDER', 'production_orders', 'PRODUCTION_BATCH', 'order_number', 'Production order / batch', 'status'], ['FIN-AR', 'receivable_transactions', 'INVOICE', 'reference_number', 'Invoice / receivable', 'transaction_type'],
        ];
        foreach ($specs as [$screen, $table, $type, $number, $subtitle, $status]) {
            if (! $this->sessions->canViewScreen($user, $request, $screen) || ! Schema::hasColumn($table, $number)) continue;
            $rowsQuery = DB::table("{$table} as searched_transaction")->where('searched_transaction.company_id', $context['company_id'])
                ->when($context['plant_id'] && Schema::hasColumn($table, 'plant_id'), fn (Builder $q) => $q->where('searched_transaction.plant_id', $context['plant_id']))
                ->whereRaw('LOWER(COALESCE(searched_transaction.'.$number.', ?)) LIKE ?', ['', $like])
                ->select(['searched_transaction.id', "searched_transaction.{$number}", "searched_transaction.{$status}"]);
            if (in_array($type, ['SALES_ORDER', 'PURCHASE_ORDER'], true)) {
                $this->visibility->apply($rowsQuery, $type, 'searched_transaction.id', $this->sessions->permissions($user, $request), null, 'search_visibility', false);
            } elseif ($type === 'INVOICE') {
                $rowsQuery
                    ->join('sales_invoice_financials as searched_invoice', 'searched_invoice.invoice_id', '=', 'searched_transaction.invoice_id')
                    ->join('shipments as searched_shipment', 'searched_shipment.id', '=', 'searched_invoice.shipment_id')
                    ->leftJoin('sales_orders as searched_order', 'searched_order.id', '=', 'searched_invoice.sales_order_id');
                $permissions = $this->sessions->permissions($user, $request);
                $this->visibility->apply($rowsQuery, 'SHIPMENT', 'searched_shipment.id', $permissions, null, 'search_invoice_shipment_visibility', false);
                $this->visibility->apply($rowsQuery, 'SALES_ORDER', 'searched_order.id', $permissions, null, 'search_invoice_order_visibility', false);
            }
            $rows = $rowsQuery->limit(6)->get();
            foreach ($rows as $row) $results[] = $this->result($type, $row->id, $row->{$number} ?: $subtitle, $row->{$number} ?: '', $subtitle, $row->{$status}, $screen);
        }
        if ($this->sessions->canViewScreen($user, $request, 'PRO-ORDER')) {
            $rows = DB::table('production_orders')->where('company_id', $context['company_id'])->when($context['plant_id'], fn (Builder $q) => $q->where('plant_id', $context['plant_id']))->whereRaw('LOWER(COALESCE(batch_number, ?)) LIKE ?', ['', $like])->select(['id', 'batch_number', 'status'])->limit(6)->get();
            foreach ($rows as $row) $results[] = $this->result('BATCH', $row->id, $row->batch_number, $row->batch_number, 'Production batch', $row->status, 'PRO-ORDER');
        }
    }

    private function salesMetric(array $context, array $permissions, CarbonImmutable $from, CarbonImmutable $to, bool $sum): string|int
    {
        $query = DB::table('sales_orders as metric_order')->where('metric_order.company_id', $context['company_id'])
            ->when($context['plant_id'], fn (Builder $q) => $q->where('metric_order.plant_id', $context['plant_id']))
            ->where('metric_order.order_type', 'SALES')
            ->whereBetween('metric_order.order_date', [$from->toDateString(), $to->toDateString()]);
        $this->visibility->apply($query, 'SALES_ORDER', 'metric_order.id', $permissions, null, 'metric_visibility', false);

        return $sum ? bcadd((string) $query->sum('metric_order.total_amount'), '0', 6) : $query->count();
    }

    private function result(string $type, mixed $id, mixed $title, mixed $code, mixed $subtitle, mixed $status, string $screen): array { return ['type' => $type, 'id' => (string) $id, 'title' => (string) $title, 'code' => (string) $code, 'subtitle' => (string) $subtitle, 'status' => (string) $status, 'screen_code' => $screen, 'href' => $screen.'?id='.$id]; }
    private function actor(Request $request): array { /** @var User $user */ $user = $request->user(); $context = $request->attributes->get('erp.context'); if (! is_array($context)) throw ValidationException::withMessages(['context' => ['An active company context is required.']]); return [$user, ['company_id' => $context['company_id'], 'plant_id' => $context['plant_id']]]; }
    private function scope(User $user, array $context): array { return ['user_id' => (string) $user->id, 'company_id' => $context['company_id'], 'plant_id' => $context['plant_id']]; }
    private function notificationPreferences(User $user, array $context): array { $row = DB::table('user_workspace_settings')->where($this->scope($user, $context))->where('setting_key', 'notification_preferences')->first(); return array_merge(['urgent' => true, 'high' => true, 'overdue' => true, 'include_completed' => true], $row ? json_decode($row->setting_value, true) : []); }
    private function notificationState(string $id, Request $request, bool $dismiss): JsonResponse { [$user, $context] = $this->actor($request); abort_unless(DB::table('work_items')->where('id', $id)->where('company_id', $context['company_id'])->exists(), 404); DB::table('user_notification_states')->updateOrInsert(['user_id' => $user->id, 'work_item_id' => $id], ['id' => (string) Str::uuid(), 'read_at' => now(), 'dismissed_at' => $dismiss ? now() : null, 'created_at' => now(), 'updated_at' => now()]); return response()->json(['data' => ['id' => $id, 'read' => true, 'dismissed' => $dismiss]]); }
    private function change(float|int $current, float|int $previous): ?float { return $previous == 0 ? ($current == 0 ? 0.0 : null) : round((($current - $previous) / abs($previous)) * 100, 1); }
    private function validateImportRow(string $type, array $row, array $context): array
    {
        $errors = [];
        foreach ($type === 'PARTIES' ? ['code', 'display_name'] : ['code', 'name', 'item_type', 'base_uom'] as $field) {
            if (trim((string) ($row[$field] ?? '')) === '') $errors[] = [$field, 'Required value is missing.'];
        }
        $table = $type === 'PARTIES' ? 'parties' : 'items';
        $code = trim((string) ($row['code'] ?? ''));
        if ($code !== '' && DB::table($table)->where('company_id', $context['company_id'])
            ->whereRaw('LOWER(code) = ?', [mb_strtolower($code)])->exists()) {
            $errors[] = ['code', 'Code already exists in this company.'];
        }
        if ($type === 'PARTIES') {
            $kind = mb_strtoupper(trim((string) ($row['party_kind'] ?? '')));
            if ($kind !== '' && ! in_array($kind, PartyService::PARTY_KINDS, true)) {
                $errors[] = ['party_kind', 'Party kind must be ORGANISATION or INDIVIDUAL.'];
            }
            $invalidRoles = array_values(array_diff($this->partyRoles($row), PartyService::ROLE_CODES));
            if ($invalidRoles !== []) {
                $errors[] = ['role_codes', 'Unknown role code(s): '.implode(', ', $invalidRoles).'.'];
            }
            if ($this->partyRoles($row) === []) {
                $errors[] = ['role_codes', 'At least one CRM role must be selected.'];
            }
            $contactName = trim((string) ($row['contact_name'] ?? ''));
            $contactEmail = trim((string) ($row['contact_email'] ?? $row['email'] ?? ''));
            $contactPhone = trim((string) ($row['contact_phone'] ?? $row['phone'] ?? ''));
            $contactMobile = trim((string) ($row['contact_mobile'] ?? $row['mobile'] ?? ''));
            if (($contactEmail !== '' || $contactPhone !== '' || $contactMobile !== '') && $contactName === '') {
                $errors[] = ['contact_name', 'Contact name is required when contact email or phone is supplied.'];
            }
            if ($contactName !== '' && $contactEmail === '' && $contactPhone === '' && $contactMobile === '') {
                $errors[] = ['contact_email', 'A contact requires an email, phone, or mobile channel.'];
            }
            if ($contactEmail !== '' && filter_var($contactEmail, FILTER_VALIDATE_EMAIL) === false) {
                $errors[] = ['contact_email', 'Contact email must be a valid email address.'];
            }
            if ($this->nullable($row['address_line_1'] ?? null) !== null) {
                foreach (['city', 'region', 'postal_code', 'country_code'] as $field) {
                    if ($this->nullable($row[$field] ?? null) === null) $errors[] = [$field, 'This field is required when an address is supplied.'];
                }
                if (strlen(trim((string) ($row['country_code'] ?? ''))) !== 2) $errors[] = ['country_code', 'Country code must be a 2-letter ISO code.'];
            }
            $taxNumber = $this->nullable($row['tax_number'] ?? null);
            if ($taxNumber !== null) {
                if (! in_array(mb_strtoupper(trim((string) ($row['tax_type'] ?? 'GSTIN'))), ['GSTIN', 'PAN', 'VAT', 'TIN', 'OTHER'], true)) $errors[] = ['tax_type', 'Tax type is invalid.'];
                if (strlen(trim((string) ($row['tax_country_code'] ?? 'IN'))) !== 2) $errors[] = ['tax_country_code', 'Tax country code must be a 2-letter ISO code.'];
                if ($this->excelDate($row['tax_valid_from'] ?? null) === null && $this->nullable($row['tax_valid_from'] ?? null) !== null) $errors[] = ['tax_valid_from', 'Tax valid-from date is invalid.'];
                if ($this->excelDate($row['tax_valid_to'] ?? null) === null && $this->nullable($row['tax_valid_to'] ?? null) !== null) $errors[] = ['tax_valid_to', 'Tax valid-to date is invalid.'];
            }
            $currency = trim((string) ($row['currency'] ?? 'INR'));
            if (strlen($currency) !== 3) $errors[] = ['currency', 'Currency must be a 3-letter code.'];
            if (is_numeric($row['payment_terms_days'] ?? 0) === false || (int) ($row['payment_terms_days'] ?? 0) < 0 || (int) ($row['payment_terms_days'] ?? 0) > 3650) $errors[] = ['payment_terms_days', 'Payment days must be between 0 and 3650.'];
            if (($row['credit_limit'] ?? '') !== '' && (! is_numeric($row['credit_limit']) || (float) $row['credit_limit'] < 0)) $errors[] = ['credit_limit', 'Credit limit must be a non-negative number.'];
        }
        if ($type === 'ITEMS' && ($row['base_uom'] ?? '') !== ''
            && ! DB::table('uoms')->where('code', mb_strtoupper(trim((string) $row['base_uom'])))->exists()) {
            $errors[] = ['base_uom', 'Unit of measure does not exist.'];
        }

        return $errors;
    }
    private function nullable(mixed $value): ?string { $value = trim((string) ($value ?? '')); return $value === '' ? null : $value; }
    private function batch(string $id, User $user, array $context): object { $row = DB::table('bulk_import_batches')->where($this->scope($user, $context))->where('id', $id)->first(); abort_unless($row, 404); return $row; }
    private function authoriseImport(User $user, Request $request, string $type, bool $write): void { $screen = $type === 'PARTIES' ? 'MD-PARTY' : 'MD-ITEM'; $allowed = $write ? $this->sessions->can($user, $request, 'ACTION:'.$screen.':CREATE') : $this->sessions->canViewScreen($user, $request, $screen); abort_unless($allowed, 403); }
}
