# Excel Centre

The Excel Centre is feature-flagged and disabled by default. Enable it only after UAT with:

```env
EXCEL_CENTRE_ENABLED=true
```

The server still requires the user to have `SCREEN:EXCEL-CENTRE:VIEW`, the relevant Excel Centre action permission, and the underlying ERP screen permission. The migration adds permissions but does not attach them to existing production roles.

The supplied directory contains 39 individual workbooks and `All_ERP_Data_Formats.xlsx` (40 workbook files total). The registry contains every supplied filename. Headers are exact, including the supplied `*` markers. Downloads are generated as blank `.xlsx` workbooks with the supplied header row; no sample data is copied into production templates.

## Current safe status

All 40 discovered workbook definitions are available to the registry and template catalogue. The 37 operational individual formats support import execution through existing domain services; all 39 individual formats have governed export adapters. `All_ERP_Data_Formats.xlsx` supports permission-filtered multi-sheet preview, dependency-ordered commit, and populated permission-filtered export. `24B_Customer_Sales_Invoices.xlsx` remains export-only because the current ERP creates receivable invoices as part of dispatch, and `37_Bill_Archive.xlsx` remains export-only because its supplied local-file-path field cannot safely upload the document itself. Formats marked `ADAPTER_PENDING` or `VALIDATE_ONLY` cannot be committed. This is intentional: no import is allowed to bypass an existing domain service or workflow.

The existing `BulkImportCentre` and `/api/v1/experience/*` contracts are unchanged.

## Administrator rollout

1. Run migrations.
2. Assign `SCREEN:EXCEL-CENTRE:VIEW` and the required Excel Centre action permissions through Roles & Permissions.
3. Assign the underlying module screen and create permission for each approved format.
4. Set `EXCEL_CENTRE_ENABLED=true` in the deployment environment.
5. Execute the UAT checklist in `docs/uat/` before enabling for business users.
