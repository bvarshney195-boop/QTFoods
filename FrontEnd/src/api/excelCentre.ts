import { apiDownload, apiMutation, apiRequest } from './client';

export type ExcelTemplate = { key: string; filename: string; module: string; name: string; screen: string; headers: string[]; version: string; description: string; import_status: string; export_status: string; required_permissions: string[] };
export type ExcelPreview = { template_key: string; filename: string; total_rows: number; valid_rows: number; invalid_rows: number; blocking_errors: number; commit_allowed: boolean; issues: Array<{ worksheet: string | null; row: number | null; column: string | null; existing_value: unknown; error: string; suggestion: string }> };

export const listExcelTemplates = async () => (await apiRequest<{ data: ExcelTemplate[] }>('/api/v1/excel-centre/templates')).data;
export const downloadExcelTemplate = (key: string) => apiDownload(`/api/v1/excel-centre/templates/${encodeURIComponent(key)}/download`);
export const previewExcelImport = async (templateKey: string, file: File) => { const body = new FormData(); body.append('template_key', templateKey); body.append('file', file); return (await apiMutation<{ data: ExcelPreview }>('/api/v1/excel-centre/imports/preview', body)).data; };
