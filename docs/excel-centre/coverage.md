# Excel format coverage

The authoritative filename/header registry is `BackEnd/app/Modules/ExcelCentre/Application/ExcelTemplateRegistry.php`.

| Format group | Files | Registry | Preview | Commit/export adapter |
|---|---:|---|---|---|
| Master Data and Commercial | 9 | Complete | Exact headers + service adapters | Import/export available |
| Procurement | 4 | Complete | Exact headers + service adapters | Import/export available |
| Inventory | 4 | Complete | Exact headers + service adapters | Import/export available |
| Manufacturing | 4 | Complete | Exact headers + service adapters | Import/export available |
| Sales and CRM | 6 | Complete | Exact headers + service adapters | 5 import/export available; customer invoice export-only |
| Finance and Accounts | 7 | Complete | Exact headers + service adapters | Import/export available |
| HR and Payroll | 2 | Complete | Exact headers + service adapters | Import/export available |
| Migration and Archive | 3 | Complete | Exact headers + service adapters | Opening/historical/bill-archive import/export; archive attachments are filename-matched and service-backed |
| Consolidated workbook | 1 | Complete | Permission-filtered multi-sheet validation | Dependency-ordered import and populated export |

Total discovered: 40 workbook files (39 individual formats plus one consolidated catalogue workbook).

The registry currently reports 39 individual formats as import-enabled, all 39 individual formats as export-enabled, and one individual format as export-only. Bill archive imports require separately uploaded attachments whose basenames match the workbook path column; customer sales invoice import remains blocked because the ERP creates receivable invoices through dispatch. The consolidated workbook is import-enabled/export-enabled with permission-filtered multi-sheet execution. No format is enabled merely because its headers validate.
