import { apiDownload, apiMutation, apiRequest } from './client';

export type ExcelTemplate = { key: string; filename: string; module: string; name: string; screen: string; headers: string[]; version: string; description: string; import_status: string; export_status: string; required_permissions: string[] };
export type ExcelPreview = { id: string; template_key: string; filename: string; total_rows: number; valid_rows: number; invalid_rows: number; blocking_errors: number; commit_allowed: boolean; issues: Array<{ worksheet: string | null; row: number | null; column: string | null; existing_value: unknown; error: string; suggestion: string }> };

export const listExcelTemplates = async () => (await apiRequest<{ data: ExcelTemplate[] }>('/api/v1/excel-centre/templates')).data;
export const downloadExcelTemplate = (key: string) => apiDownload(`/api/v1/excel-centre/templates/${encodeURIComponent(key)}/download`);
export const previewExcelImport = async (templateKey: string, file: File, attachments: File[] = []) => { const body = new FormData(); body.append('template_key', templateKey); body.append('file', file); attachments.forEach((attachment) => body.append('attachments[]', attachment)); return (await apiMutation<{ data: ExcelPreview }>('/api/v1/excel-centre/imports/preview', body)).data; };
export const commitExcelImport = async (id: string) => (await apiMutation<{ data: { id: string; status: string; created_count: number } }>(`/api/v1/excel-centre/imports/${encodeURIComponent(id)}/commit`, {})).data;
export type ExcelHistoryRow = { id: string; template_key: string; file_name: string; status: string; row_count: number; error_count: number; created_at: string; committed_at: string | null; rolled_back_at: string | null };
export const listExcelHistory = async () => (await apiRequest<{ data: ExcelHistoryRow[] }>('/api/v1/excel-centre/imports')).data;
export const getExcelImportErrors = async (id: string) => (await apiRequest<{ data: ExcelPreview['issues'] }>(`/api/v1/excel-centre/imports/${encodeURIComponent(id)}/errors`)).data;
export const downloadExcelExport = (key: string) => apiDownload(`/api/v1/excel-centre/exports/${encodeURIComponent(key)}`);
