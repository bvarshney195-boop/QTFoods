# Excel Centre

The Excel Centre is feature-flagged and disabled by default. Enable it only after UAT with:

```env
EXCEL_CENTRE_ENABLED=true
```

The server still requires the user to have `SCREEN:EXCEL-CENTRE:VIEW`, the relevant Excel Centre action permission, and the underlying ERP screen permission. The migration adds permissions but does not attach them to existing production roles.

The registry contains the 38 supplied individual workbooks and `All_ERP_Data_Formats.xlsx`. Headers are exact, including the supplied `*` markers. Downloads are generated as blank `.xlsx` workbooks with the supplied header row; no sample data is copied into production templates.

## Current safe status

All 39 definitions are available to the registry and template catalogue. Upload preview performs exact worksheet/header matching, macro rejection, row limits and explicit adapter-state reporting. Formats marked `ADAPTER_PENDING` or `VALIDATE_ONLY` cannot be committed. This is intentional: no import is allowed to bypass an existing domain service or workflow.

The existing `BulkImportCentre` and `/api/v1/experience/*` contracts are unchanged.

## Administrator rollout

1. Run migrations.
2. Assign `SCREEN:EXCEL-CENTRE:VIEW` and the required Excel Centre action permissions through Roles & Permissions.
3. Assign the underlying module screen and create permission for each approved format.
4. Set `EXCEL_CENTRE_ENABLED=true` in the deployment environment.
5. Execute the UAT checklist in `docs/uat/` before enabling for business users.
