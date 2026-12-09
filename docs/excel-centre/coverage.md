# Excel format coverage

The authoritative filename/header registry is `BackEnd/app/Modules/ExcelCentre/Application/ExcelTemplateRegistry.php`.

| Format group | Files | Registry | Preview | Commit/export adapter |
|---|---:|---|---|---|
| Master Data and Commercial | 9 | Complete | Exact header validation | Pending domain adapter verification |
| Procurement | 4 | Complete | Exact header validation | Pending domain adapter verification |
| Inventory | 4 | Complete | Exact header validation | Pending domain adapter verification |
| Manufacturing | 4 | Complete | Exact header validation | Pending domain adapter verification |
| Sales and CRM | 6 | Complete | Exact header validation | Pending domain adapter verification |
| Finance and Accounts | 7 | Complete | Exact header validation | Pending domain adapter verification |
| HR and Payroll | 2 | Complete | Exact header validation | Pending domain adapter verification |
| Migration and Archive | 3 | Complete | Exact header validation | Pending domain adapter verification |
| Consolidated workbook | 1 | Complete | Catalogue validation | Pending dependency-aware adapter |

Total discovered: 40 workbook files (39 individual formats plus one consolidated catalogue workbook).

No format is presented as fully operational until its adapter calls the corresponding existing service, preserves workflow state, is idempotent, and has a passing feature test.
