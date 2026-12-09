import { useEffect, useMemo, useState } from 'react';
import { isApiError } from '../api/client';
import { commitExcelImport, downloadExcelExport, downloadExcelTemplate, getExcelImportErrors, listExcelHistory, listExcelTemplates, previewExcelImport, type ExcelHistoryRow, type ExcelPreview, type ExcelTemplate } from '../api/excelCentre';
import { useErpSession } from '../app/ErpSessionContext';
import { PageHeader } from './PageHeader';

const tabs = ['Upload Excel', 'Download Templates', 'Export Data', 'Import History'] as const;

export function ExcelCentreWorkspace() {
  const session = useErpSession();
  const [tab, setTab] = useState<(typeof tabs)[number]>('Upload Excel');
  const [templates, setTemplates] = useState<ExcelTemplate[]>([]);
  const [selected, setSelected] = useState('');
  const [file, setFile] = useState<File | null>(null);
  const [attachments, setAttachments] = useState<File[]>([]);
  const [preview, setPreview] = useState<ExcelPreview | null>(null);
  const [message, setMessage] = useState('');
  const [history, setHistory] = useState<ExcelHistoryRow[]>([]);
  const [busy, setBusy] = useState(false);
  const allowed = useMemo(() => new Set(session.allowed_actions ?? []), [session.allowed_actions]);
  const canUpload = allowed.has('ACTION:EXCEL-CENTRE:UPLOAD');
  const canDownload = allowed.has('ACTION:EXCEL-CENTRE:DOWNLOAD-TEMPLATE');
  const canCommit = allowed.has('ACTION:EXCEL-CENTRE:COMMIT');
  const canExport = allowed.has('ACTION:EXCEL-CENTRE:EXPORT');

  useEffect(() => { void listExcelTemplates().then((items) => { setTemplates(items); setSelected(items[0]?.key ?? ''); }).catch((error) => setMessage(isApiError(error) ? error.message : 'Unable to load Excel formats.')); }, []);
  useEffect(() => { if (tab === 'Import History') void listExcelHistory().then(setHistory).catch((error) => setMessage(isApiError(error) ? error.message : 'Unable to load import history.')); }, [tab]);
  const visible = templates.filter((item) => item.screen === 'EXCEL-CENTRE' || session.allowed_screens.includes(item.screen));
  const current = visible.find((item) => item.key === selected) ?? visible[0];
  const saveBlob = async (load: () => Promise<Blob>, name: string) => { setBusy(true); try { const blob = await load(); const url = URL.createObjectURL(blob); const link = document.createElement('a'); link.href = url; link.download = name; link.click(); URL.revokeObjectURL(url); } catch (error) { setMessage(isApiError(error) ? error.message : 'Download failed.'); } finally { setBusy(false); } };
  const validate = async () => { if (!current || !file) return; setMessage(''); setBusy(true); try { setPreview(await previewExcelImport(current.key, file, current.key === '37_bill_archive' ? attachments : [])); } catch (error) { setMessage(isApiError(error) ? error.message : 'Validation failed.'); } finally { setBusy(false); } };
  const commit = async () => { if (!preview?.id || !preview.commit_allowed || !canCommit) return; setBusy(true); try { const result = await commitExcelImport(preview.id); setMessage(`Import committed: ${result.created_count} record(s).`); setPreview({ ...preview, commit_allowed: false }); } catch (error) { setMessage(isApiError(error) ? error.message : 'Commit failed.'); } finally { setBusy(false); } };
  const reset = () => { setFile(null); setAttachments([]); setPreview(null); setMessage(''); };
  const downloadErrors = async () => {
    if (!preview?.id) return;
    setBusy(true);
    try {
      const issues = await getExcelImportErrors(preview.id);
      const header = 'Worksheet,Excel row,Column,Existing value,Validation error,Suggested correction';
      const csv = [header, ...issues.map((issue) => [issue.worksheet ?? '', issue.row ?? '', issue.column ?? '', issue.existing_value ?? '', issue.error, issue.suggestion ?? ''].map((value) => `"${String(value).replaceAll('"', '""')}"`).join(','))].join('\n');
      const url = URL.createObjectURL(new Blob([csv], { type: 'text/csv;charset=utf-8' }));
      const link = document.createElement('a'); link.href = url; link.download = `${preview.filename.replace(/\.(xlsx|xls)$/i, '')}-errors.csv`; link.click(); URL.revokeObjectURL(url);
    } catch (error) { setMessage(isApiError(error) ? error.message : 'Error report download failed.'); } finally { setBusy(false); }
  };
  return <section className="workspace-page">
    <PageHeader code="EXCEL-CENTRE" batch="P0" title="Excel Centre" description="Controlled Excel templates, validation and import readiness for the active ERP context." />
    <div className="segmented-control" role="tablist">{tabs.map((item) => <button key={item} type="button" className={tab === item ? 'active' : ''} onClick={() => setTab(item)}>{item}</button>)}</div>
    {message && <div className="error-banner" role="alert">{message}</div>}
    <div className="card"><p><b>Company:</b> {session.selected_context?.company_id ?? 'Not selected'} &nbsp; <b>Plant:</b> {session.selected_context?.plant_id ?? 'Not selected'}</p>
      {tab === 'Upload Excel' && <>
        {!canUpload && <p>Upload permission has not been assigned to this account.</p>}
        {canUpload && <><label>Excel format<select aria-label="Excel format" value={current?.key ?? ''} onChange={(event) => { setSelected(event.target.value); setPreview(null); setAttachments([]); }}>{visible.map((item) => <option key={item.key} value={item.key}>{item.name} — import: {item.import_status}</option>)}</select></label><label className="card" htmlFor="excel-file" onDragOver={(event) => event.preventDefault()} onDrop={(event) => { event.preventDefault(); const dropped = event.dataTransfer.files[0]; if (dropped) { setFile(dropped); setPreview(null); } }}>Drop an .xls or .xlsx workbook here, or choose a file<input id="excel-file" aria-label="Excel file" type="file" accept=".xls,.xlsx" onChange={(event) => { setFile(event.target.files?.[0] ?? null); setPreview(null); }} /></label>{current?.key === '37_bill_archive' && <label className="card" htmlFor="excel-attachments">Archive attachments (match the filenames in “Local PDF/Scan File Path *”)<input id="excel-attachments" aria-label="Archive attachments" type="file" multiple accept=".pdf,.png,.jpg,.jpeg,.csv,.txt" onChange={(event) => { setAttachments(Array.from(event.target.files ?? [])); setPreview(null); }} />{attachments.length > 0 && <span>{attachments.length} attachment(s) selected</span>}</label>}<button className="primary" type="button" disabled={busy || !file || !current} onClick={() => void validate()}>Preview &amp; Validate</button><button className="secondary" type="button" disabled={busy || !preview?.commit_allowed || !canCommit} onClick={() => void commit()}>Commit Import</button><button className="secondary" type="button" disabled={busy || !preview?.id || preview.issues.length === 0} onClick={() => void downloadErrors()}>Download Error Report</button><button className="secondary" type="button" disabled={busy} onClick={reset}>Reset</button>{preview && <div className="validation-summary"><p>Batch {preview.id}: total rows {preview.total_rows}; valid {preview.valid_rows}; invalid {preview.invalid_rows}; blocking errors {preview.blocking_errors}</p>{preview.issues.map((issue, index) => <p key={index} className="error-text">{issue.worksheet ?? 'Workbook'} row {issue.row ?? '-'}{issue.column ? `, ${issue.column}` : ''}: {issue.error}{issue.suggestion ? ` Suggestion: ${issue.suggestion}` : ''}</p>)}</div>}</>}
      </>}
      {tab === 'Download Templates' && <>{canDownload ? <div className="table-wrap"><table><thead><tr><th>Template</th><th>Module</th><th>Version</th><th>Import</th><th>Export</th><th /></tr></thead><tbody>{visible.map((item) => <tr key={item.key}><td>{item.filename}</td><td>{item.module}</td><td>{item.version}</td><td>{item.import_status}</td><td>{item.export_status}</td><td><button className="secondary" type="button" disabled={busy} onClick={() => void saveBlob(() => downloadExcelTemplate(item.key), item.filename)}>Download</button></td></tr>)}</tbody></table></div> : <p>Template download permission has not been assigned to this account.</p>}</>}
      {tab === 'Export Data' && <>{canExport ? <div className="table-wrap"><table><thead><tr><th>Template</th><th>Module</th><th>Status</th><th /></tr></thead><tbody>{visible.filter((item) => item.export_status === 'AVAILABLE').map((item) => <tr key={item.key}><td>{item.filename}</td><td>{item.module}</td><td>{item.export_status}</td><td><button className="secondary" type="button" disabled={busy} onClick={() => void saveBlob(() => downloadExcelExport(item.key), item.filename)}>Export</button></td></tr>)}</tbody></table></div> : <p>Export permission has not been assigned to this account.</p>}</>}
      {tab === 'Import History' && <>{allowed.has('ACTION:EXCEL-CENTRE:VIEW-HISTORY') ? <div className="table-wrap"><table><thead><tr><th>Batch</th><th>File</th><th>Format</th><th>Status</th><th>Rows</th><th>Errors</th><th>Uploaded</th></tr></thead><tbody>{history.map((item) => <tr key={item.id}><td>{item.id}</td><td>{item.file_name}</td><td>{item.template_key}</td><td>{item.status}</td><td>{item.row_count}</td><td>{item.error_count}</td><td>{item.created_at}</td></tr>)}</tbody></table></div> : <p>Import history permission has not been assigned to this account.</p>}</>}
    </div>
  </section>;
}
