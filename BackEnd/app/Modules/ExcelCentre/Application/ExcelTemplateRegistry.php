<?php

namespace App\Modules\ExcelCentre\Application;

final class ExcelTemplateRegistry
{
    /** @return array<string, array<string, mixed>> */
    public static function all(): array
    {
        static $templates;
        if ($templates !== null) return $templates;

        $raw = [
            ['01_Customers_Suppliers.xlsx','Master Data and Commercial','Customers & Suppliers','MD-PARTY',['Party code *','Kind *','Initial status *','Display name *','Legal name *','Role: Customer','Role: Supplier','Role: Carrier','Role: Service provider','Internal notes','Address Label','Address Type','Address Primary for type','Address line 1 *','Address line 2','City *','District','Region / state *','Postal code','Country code','Contact Name *','Contact Job title','Contact Department','Contact Email','Contact Phone','Contact Mobile','Primary contact','Tax Type','Tax Registration number','Tax Country code','Tax Valid from','Tax Valid to','Tax Primary for type','Currency','Payment days','Credit limit','Incoterm','Credit hold','Delivery terms']],
            ['02_Brands.xlsx','Master Data and Commercial','Brands','MD-BRAND',['Code *','Initial status *','Name *','Description','Agreement Number','Agreement Party','Agreement Type','Agreement Effective from','Agreement Effective to','Agreement Status','Agreement Currency','Minimum commitment','Agreement Notes']],
            ['03_Items_Units.xlsx','Master Data and Commercial','Items & Units','MD-ITEM',['Code *','Initial status *','Name *','Brand','Item type *','Base UOM *','Shelf life days','Lot controlled *','Description','Conv: From UOM','Conv: To UOM','Conv: Multiplier','Conv: Rounding']],
            ['04_Products_SKUs.xlsx','Master Data and Commercial','Products & Packs','MD-SKU',['Code *','Initial status *','Name *','Catalog item *','Barcode','Pack quantity *','Pack UOM *','Description','Pack Code *','Pack Name *','Pack Line UOM *','Pack Line Quantity *','Pack Barcode','Default pack *']],
            ['05_Recipes.xlsx','Master Data and Commercial','Recipes','MD-REC',['Code *','Initial status *','Name *','Output SKU *','Revision *','Calculation model *','Recipe basis quantity *','Recipe basis UOM *','Output quantity *','Output UOM *','Yield %','Finished target weight','Target-weight UOM','Pieces per pack','Handling loss %','Handling loss already in standard','Transformation / moisture loss %','Transformation loss already in standard','Rejection allowance %','Output rounding','Effective from *','Effective to','Notes','Component SKU *','Sequence *','Component Quantity *','Component UOM *','Waste %','Scaling method *',"Baker's %","Baker's-percentage basis ingredient",'Loss already included','Packaging material']],
            ['06_Production_Steps.xlsx','Master Data and Commercial','Production Steps','MD-ROUTE',['Code *','Initial status *','Name *','Catalog item *','Description','Op Sequence *','Op Name *','Work centre *','Setup minutes','Run minutes / unit','Instructions']],
            ['07_Price_List.xlsx','Master Data and Commercial','Price List','CRM-PRICE',['List Number *','Name *','Effective From *','Effective To','Notes','Item *','Unit of measure *','Minimum Quantity *','Unit Price *','Maximum Discount Percent *','Tax Rate *']],
            ['08_Sales_Contracts.xlsx','Master Data and Commercial','Sales Contracts','CON-WORK',['Contract Number *','Customer *','Sales price list','Effective From *','Effective To *','Committed Value *','Notes','Item *','Unit of measure *','Committed Quantity *','Unit Price *','Tax Rate *']],
            ['09_Customer_Credit.xlsx','Master Data and Commercial','Customer Credit','CRM-PRICE',['Customer *','Credit Limit *','Payment Terms Days *','Is On Hold *','Hold Reason','Record version']],
            ['10_Purchase_Requisition.xlsx','Procurement','Purchase Requisition','PUR-REQ',['Requisition number *','Department *','Purpose *','Requested date *','Required by date *','Currency','Item *','UOM (auto)','Quantity *','Estimated unit cost *','Line notes']],
            ['11_Purchase_Orders.xlsx','Procurement','Purchase Orders','PUR-PO',['Purchase-order number *','Awarded RFQ *','Supplier (from RFQ)','Order date *','Incoterm','Delivery terms','Order notes','Item (RFQ Line) *','Quantity *','UOM','Unit Price *','Freight + Other','Discount']],
            ['12_Gate_Entry.xlsx','Procurement','Gate Entry','INB-GATE',['Gate-entry number *','Issued purchase order *','Vehicle number *','Arrival time *','Transporter *','Supplier document','Notes']],
            ['13_GRN.xlsx','Procurement','GRN','INB-GRN',['GRN number *','Arrived gate entry *','Receipt date *','Supplier document *','Notes','SKU (from PO line) *','Received quantity *','Internal lot *','Supplier lot','Manufactured *','Expires *','Quality Hold location *','Released store location *']],
            ['14_Stock_Count.xlsx','Inventory','Stock Count','INV-COUNT',['Operation number *','Operation type *','Reason code *','Notes','Source position (SKU · Lot · Location) *','Counted quantity (for Count)','Adjustment Quantity (for Adjustment)','Direction (for Adjustment)','Line note']],
            ['15_Stock_Issue_Return.xlsx','Inventory','Stock Issue Return','INV-ISS',['Operation number *','Operation type *','Reason code *','Notes','Source position (when Issue)','Target position (when Return)','Quantity *','Line note']],
            ['16_Stock_Transfer.xlsx','Inventory','Stock Transfer','INV-TRF',['Operation number *','Operation type *','Reason code *','Notes','Source position *','Target position *','Quantity *','Line note']],
            ['17_Expiry_Disposal.xlsx','Inventory','Expiry Disposal','INV-EXP',['Operation number *','Operation type *','Reason code *','Notes','Source position *','Target position (Expiry only)','Quantity *','Line note']],
            ['18_Demand_Plan.xlsx','Manufacturing','Demand Plan','PLAN-DEM',['Plan number *','Plan name *','Horizon start *','Horizon end *','Notes','Output SKU *','Demand date *','Demand type *','Quantity *','Line note']],
            ['19_Production_Orders.xlsx','Manufacturing','Production Orders','PRO-ORDER',['Order number *','Batch number *','Released schedule line *','Planned start *','Planned end *','Shift code','Notes']],
            ['20_Packing.xlsx','Manufacturing','Packing','PACK-RUN',['Run number *','Finished lot code *','Quality-released batch *','Approved artwork *','Packed quantity *','Destination *','Manufacture date *','Expiry date *','Actual weight samples','Weight UOM','Packing configuration','Notes']],
            ['21_Production_Cost.xlsx','Manufacturing','Production Cost','COST-BATCH',['Cost number *','Completed production batch *','Labour rate / minute *','Overhead rate / minute *','All source costs included *','Consumed SKU (auto-populated)','Material Unit cost *']],
            ['22_Sales_Leads.xlsx','Sales and CRM','Sales Leads','CRM-LEAD',['Lead Number *','Customer','Company Name *','Contact Name *','Contact Email *','Contact Phone *','Source *','Enquiry Date *','Expected Close Date','Estimated Value *','Notes']],
            ['23_Sales_Orders.xlsx','Sales and CRM','Sales Orders','CRM-ORDER',['Order Number *','Customer *','Sales lead','Sales contract','Sales price list','Order Date *','Requested Delivery Date *','Notes','Item *','Unit of measure *','Quantity *','Discount Percent']],
            ['23B_Dispatch_Delivery_POD.xlsx','Sales and CRM','Dispatch & POD','DSP-POD',['Shipment Number *','Sales Order Number *','Customer *','Dispatch Date *','Vehicle Number *','Transporter','Driver Name','Item (SKU) *','FG Lot Code','Dispatched Quantity *','Delivery / POD Date','Delivered Quantity','Notes']],
            ['24_Returns_Claims.xlsx','Sales and CRM','Returns & Claims','RET-CASE',['Claim Number *','Shipment *','Claim Type *','Requested Resolution *','Reason *','Shipment line *','Quantity *']],
            ['24B_Customer_Sales_Invoices.xlsx','Sales and CRM','Customer Invoices','FIN-AR',['Invoice Number *','Invoice Date *','Due Date *','Customer *','Sales Order Number','Shipment Number','Item (SKU) *','Unit of measure *','Quantity *','Unit Price *','Discount Percent','Tax Rate % *','Invoice Total *','Payment Status','Notes']],
            ['25_Customer_Payments.xlsx','Sales and CRM','Customer Payments','FIN-AR',['Receipt Number *','Customer *','Receipt Date *','Payment Method *','Bank Reference *','Total Amount *','Allocation Invoice *','Allocation Amount *']],
            ['26_Supplier_Invoices.xlsx','Finance and Accounts','Supplier Invoices','FIN-AP',['AP number *','Supplier invoice *','Issued purchase order *','Invoice date *','Due date *','Notes','SKU (from PO/QC accepted) *','Invoice quantity *','Invoice unit price *','Tax rate % *']],
            ['27_Payment_Proposals.xlsx','Finance and Accounts','Payment Proposals','FIN-AP',['Proposal number *','Payment date *','Approved invoice *','Proposed amount *','Notes']],
            ['28_Bank_Accounts.xlsx','Finance and Accounts','Bank Accounts','FIN-AP',['Account Code *','Bank Name *','Account Name *','Masked Account Number *','IFSC code *']],
            ['29_Expenses.xlsx','Finance and Accounts','Expenses','FIN-EXP',['Expense Number *','Employee or claimant *','Expense Date *','Category *','Description *','Line Expense account *','Line Description *','Net Amount *','Tax Rate *']],
            ['30_Journal_Entries.xlsx','Finance and Accounts','Journal Entries','FIN-GL',['Journal Number *','Accounting period *','Posting Date *','Description *','Source Reference','Ledger account *','Party','Line Description *','Debit Amount *','Credit Amount *']],
            ['31_Overhead_Costs.xlsx','Finance and Accounts','Overhead Costs','COST-OH',['Pool Code *','Name *','Expense account *','Allocation Basis *','Rate *']],
            ['32_Fixed_Assets.xlsx','Finance and Accounts','Fixed Assets','ASSET-REG',['Asset Number *','Name *','Category *','Acquisition Date *','Acquisition Cost *','Residual Value *','Useful Life Months *','Asset account *','Accumulated depreciation account *','Depreciation expense account *']],
            ['33_Employees.xlsx','HR and Payroll','Employees','HR-PAY',['Employee number *','Name *','Department *','Monthly gross pay *','Monthly deductions *','Expense account *','Payroll payable account *']],
            ['34_Payroll.xlsx','HR and Payroll','Payroll','HR-PAY',['Run Number *','Period Start *','Period End *','Employees included *']],
            ['35_Opening_Balances.xlsx','Migration and Archive','Opening Balances','FIN-OPEN',['Batch Number *','Opening Date *','Notes','Ledger account *','Party','Description *','Debit Amount *','Credit Amount *']],
            ['36_Historical_Import.xlsx','Migration and Archive','Historical Import','FIN-LEGACY',['Batch Number *','Source System *','Posting Date *','Legacy Account Code *','Ledger account','Description *','Debit Amount *','Credit Amount *']],
            ['37_Bill_Archive.xlsx','Migration and Archive','Bill Archive','FIN-ARCH',['Document number *','Document type *','Document date *','Retain until *','Related invoice ID','Notes','Local PDF/Scan File Path *']],
        ];

        $templates = [];
        foreach ($raw as [$filename, $module, $name, $screen, $headers]) {
            $key = strtolower(pathinfo($filename, PATHINFO_FILENAME));
            $templates[$key] = compact('key','filename','module','name','screen','headers') + [
                'version' => '1.0',
                'description' => "$name import/export format from the supplied ERP workbook package.",
                'import_status' => in_array($screen, ['MD-PARTY', 'MD-BRAND', 'MD-ITEM', 'MD-SKU', 'MD-REC', 'MD-ROUTE', 'PUR-REQ', 'INV-COUNT', 'INV-ISS', 'INV-TRF', 'INV-EXP', 'CRM-PRICE', 'CON-WORK', 'FIN-GL', 'FIN-AP', 'FIN-OPEN', 'FIN-LEGACY'], true) || in_array($filename, ['11_Purchase_Orders.xlsx', '12_Gate_Entry.xlsx', '13_GRN.xlsx', '18_Demand_Plan.xlsx', '19_Production_Orders.xlsx', '20_Packing.xlsx', '21_Production_Cost.xlsx', '22_Sales_Leads.xlsx', '23_Sales_Orders.xlsx', '23B_Dispatch_Delivery_POD.xlsx', '24_Returns_Claims.xlsx', '24B_Customer_Sales_Invoices.xlsx', '25_Customer_Payments.xlsx', '28_Bank_Accounts.xlsx', '29_Expenses.xlsx', '31_Overhead_Costs.xlsx', '32_Fixed_Assets.xlsx', '33_Employees.xlsx', '34_Payroll.xlsx', '37_Bill_Archive.xlsx'], true) ? 'AVAILABLE' : 'ADAPTER_PENDING',
                'export_status' => in_array($filename, ['01_Customers_Suppliers.xlsx', '02_Brands.xlsx', '03_Items_Units.xlsx', '04_Products_SKUs.xlsx', '05_Recipes.xlsx', '06_Production_Steps.xlsx', '07_Price_List.xlsx', '08_Sales_Contracts.xlsx', '09_Customer_Credit.xlsx', '10_Purchase_Requisition.xlsx', '11_Purchase_Orders.xlsx', '12_Gate_Entry.xlsx', '13_GRN.xlsx', '14_Stock_Count.xlsx', '15_Stock_Issue_Return.xlsx', '16_Stock_Transfer.xlsx', '17_Expiry_Disposal.xlsx', '18_Demand_Plan.xlsx', '19_Production_Orders.xlsx', '20_Packing.xlsx', '21_Production_Cost.xlsx', '22_Sales_Leads.xlsx', '23_Sales_Orders.xlsx', '23B_Dispatch_Delivery_POD.xlsx', '24_Returns_Claims.xlsx', '24B_Customer_Sales_Invoices.xlsx', '25_Customer_Payments.xlsx', '26_Supplier_Invoices.xlsx', '27_Payment_Proposals.xlsx', '28_Bank_Accounts.xlsx', '29_Expenses.xlsx', '30_Journal_Entries.xlsx', '31_Overhead_Costs.xlsx', '32_Fixed_Assets.xlsx', '33_Employees.xlsx', '34_Payroll.xlsx', '35_Opening_Balances.xlsx', '36_Historical_Import.xlsx', '37_Bill_Archive.xlsx'], true) ? 'AVAILABLE' : 'ADAPTER_PENDING',
                'required_permissions' => ["SCREEN:EXCEL-CENTRE:VIEW", 'ACTION:EXCEL-CENTRE:UPLOAD', "SCREEN:{$screen}:VIEW"],
            ];
        }

        $templates['all_erp_data_formats'] = [
            'key' => 'all_erp_data_formats', 'filename' => 'All_ERP_Data_Formats.xlsx', 'module' => 'Consolidated workbook',
            'name' => 'All ERP Data Formats', 'screen' => 'EXCEL-CENTRE', 'headers' => ['No.','Sheet Name','File Name','Details'],
            'version' => '1.0', 'description' => 'Permission-filtered catalogue workbook. Individual data sheets are validated independently.',
            'import_status' => 'AVAILABLE', 'export_status' => 'AVAILABLE',
            'required_permissions' => ['SCREEN:EXCEL-CENTRE:VIEW', 'ACTION:EXCEL-CENTRE:UPLOAD'],
        ];
        return $templates;
    }

    public static function find(string $key): ?array
    {
        return self::all()[strtolower($key)] ?? null;
    }
}
