<?php

namespace App\Modules\ExcelCentre\Http\Controllers;

use App\Modules\ExcelCentre\Application\ExcelTemplateRegistry;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Response;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Response as SymfonyResponse;

final class ExcelCentreController
{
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
        $reader = IOFactory::createReaderForFile($file->getRealPath());
        $reader->setReadDataOnly(true);
        $workbook = $reader->load($file->getRealPath());
        $issues = [];
        $totalRows = 0;
        foreach ($workbook->getWorksheetIterator() as $worksheet) {
            $headers = array_map(static fn ($value): string => trim((string) $value), $worksheet->rangeToArray('A1:'.$worksheet->getHighestColumn().'1', null, true, false)[0] ?? []);
            $expected = array_map('trim', $template['headers']);
            if ($headers !== $expected) {
                $issues[] = ['worksheet' => $worksheet->getTitle(), 'row' => 1, 'column' => null, 'existing_value' => implode(' | ', $headers), 'error' => 'Header row does not exactly match the selected supplied format.', 'suggestion' => implode(' | ', $expected)];
                continue;
            }
            $totalRows += max(0, $worksheet->getHighestRow() - 1);
            if ($totalRows > (int) config('excel_centre.max_rows', 10000)) {
                $issues[] = ['worksheet' => $worksheet->getTitle(), 'row' => null, 'column' => null, 'existing_value' => $totalRows, 'error' => 'Workbook row limit exceeded.', 'suggestion' => 'Split the workbook into smaller imports.'];
                break;
            }
        }
        $workbook->disconnectWorksheets();

        if ($template['import_status'] !== 'FULL') {
            $issues[] = ['worksheet' => null, 'row' => null, 'column' => null, 'existing_value' => $template['import_status'], 'error' => 'This format is registered but its domain adapter is not enabled yet; no records can be committed.', 'suggestion' => 'Use a format marked operational by the administrator.'];
        }
        return ['data' => ['template_key' => $template['key'], 'filename' => $file->getClientOriginalName(), 'total_rows' => $totalRows, 'valid_rows' => $issues === [] ? $totalRows : 0, 'invalid_rows' => count($issues) > 0 ? $totalRows : 0, 'blocking_errors' => count($issues), 'issues' => $issues, 'commit_allowed' => $issues === [] && $template['import_status'] === 'FULL']];
    }

    public function history(): array
    {
        $this->enabled();
        return ['data' => [], 'meta' => ['total' => 0, 'message' => 'Import history persistence is enabled with the verified execution adapter.']];
    }

    public function show(string $id): array
    {
        $this->enabled();
        abort(404, 'Excel import batch not found.');
    }

    public function commit(string $id): array
    {
        $this->enabled();
        abort(422, 'This Excel format has no verified execution adapter. No ERP record was created.');
    }

    public function errors(string $id): array
    {
        $this->enabled();
        abort(404, 'Excel import batch not found.');
    }

    public function rollback(string $id): array
    {
        $this->enabled();
        abort(422, 'Rollback is unavailable until the import execution and reversal adapter is enabled.');
    }

    public function export(string $key): array
    {
        $this->enabled();
        abort(422, 'This Excel format has no verified export adapter.');
    }
}
