import { useEffect, useMemo, useState } from 'react';
import { isApiError } from '../api/client';
import { downloadExcelTemplate, listExcelTemplates, previewExcelImport, type ExcelPreview, type ExcelTemplate } from '../api/excelCentre';
import { useErpSession } from '../app/ErpSessionContext';
import { PageHeader } from './PageHeader';

const tabs = ['Upload Excel', 'Download Templates', 'Export Data', 'Import History'] as const;

export function ExcelCentreWorkspace() {
  const session = useErpSession();
  const [tab, setTab] = useState<(typeof tabs)[number]>('Upload Excel');
  const [templates, setTemplates] = useState<ExcelTemplate[]>([]);
  const [selected, setSelected] = useState('');
  const [file, setFile] = useState<File | null>(null);
  const [preview, setPreview] = useState<ExcelPreview | null>(null);
  const [message, setMessage] = useState('');
  const allowed = useMemo(() => new Set(session.allowed_actions ?? []), [session.allowed_actions]);
  const canUpload = allowed.has('ACTION:EXCEL-CENTRE:UPLOAD');
  const canDownload = allowed.has('ACTION:EXCEL-CENTRE:DOWNLOAD-TEMPLATE');

  useEffect(() => { void listExcelTemplates().then((items) => { setTemplates(items); setSelected(items[0]?.key ?? ''); }).catch((error) => setMessage(isApiError(error) ? error.message : 'Unable to load Excel formats.')); }, []);
  const visible = templates.filter((item) => item.required_permissions.every((permission) => permission.startsWith('SCREEN:') ? session.allowed_screens.includes(permission.split(':')[1]) : allowed.has(permission)));
  const current = visible.find((item) => item.key === selected) ?? visible[0];
  const validate = async () => { if (!current || !file) return; setMessage(''); try { setPreview(await previewExcelImport(current.key, file)); } catch (error) { setMessage(isApiError(error) ? error.message : 'Validation failed.'); } };
  return <section className="workspace-page">
    <PageHeader code="EXCEL-CENTRE" batch="P0" title="Excel Centre" description="Controlled Excel templates, validation and import readiness for the active ERP context." />
    <div className="segmented-control" role="tablist">{tabs.map((item) => <button key={item} type="button" className={tab === item ? 'active' : ''} onClick={() => setTab(item)}>{item}</button>)}</div>
    {message && <div className="error-banner" role="alert">{message}</div>}
    <div className="card"><p><b>Company:</b> {session.selected_context?.company_id ?? 'Not selected'} &nbsp; <b>Plant:</b> {session.selected_context?.plant_id ?? 'Not selected'}</p>
      {tab === 'Upload Excel' && <>
        {!canUpload && <p>Upload permission has not been assigned to this account.</p>}
        {canUpload && <><label>Excel format<select aria-label="Excel format" value={current?.key ?? ''} onChange={(event) => { setSelected(event.target.value); setPreview(null); }}>{visible.map((item) => <option key={item.key} value={item.key}>{item.name} — {item.import_status}</option>)}</select></label><input aria-label="Excel file" type="file" accept=".xls,.xlsx" onChange={(event) => { setFile(event.target.files?.[0] ?? null); setPreview(null); }} /><button className="primary" type="button" disabled={!file || !current} onClick={() => void validate()}>Preview &amp; Validate</button>{preview && <div className="validation-summary"><p>Total rows: {preview.total_rows}; valid: {preview.valid_rows}; invalid: {preview.invalid_rows}; blocking errors: {preview.blocking_errors}</p>{preview.issues.map((issue, index) => <p key={index} className="error-text">{issue.worksheet ?? 'Workbook'} row {issue.row ?? '-'}: {issue.error}{issue.suggestion ? ` Suggestion: ${issue.suggestion}` : ''}</p>)}</div>}</>}
      </>}
      {tab === 'Download Templates' && <>{canDownload ? <div className="table-wrap"><table><thead><tr><th>Template</th><th>Module</th><th>Version</th><th>Status</th><th /></tr></thead><tbody>{visible.map((item) => <tr key={item.key}><td>{item.filename}</td><td>{item.module}</td><td>{item.version}</td><td>{item.import_status}</td><td><button className="secondary" type="button" onClick={() => void downloadExcelTemplate(item.key)}>Download</button></td></tr>)}</tbody></table></div> : <p>Template download permission has not been assigned to this account.</p>}</>}
      {tab === 'Export Data' && <p>Exports are permission-controlled and will appear here as domain adapters are enabled. No read-only reporting export is exposed by this screen until its underlying entity permission is present.</p>}
      {tab === 'Import History' && <p>Import history is unavailable until the history permission and batch persistence adapter are enabled.</p>}
    </div>
  </section>;
}
