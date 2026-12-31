<?php

use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\Erp405\DMSCommonController as ErpDMSCommonController;
use App\Http\Controllers\Api\Erp405\DMSRecieverController as ErpDMSRecieverController;
use App\Http\Controllers\Api\Erp405\DMSSenderController as ErpDMSSenderController;
use App\Http\Controllers\Api\BalanceStockController;

use App\Http\Controllers\Api\DashboardController;
use App\Http\Controllers\Api\ProfileController;

use Illuminate\Support\Facades\Route;

use App\Http\Controllers\Api\OpeningStockController;
use App\Http\Controllers\Api\ChallanController;
use App\Http\Controllers\Api\ChallanHelperController;
use App\Http\Controllers\Api\SalesOrderController;
use App\Http\Controllers\Api\StockImportController;


use App\Http\Controllers\Api\DgrClaimController;
use App\Http\Controllers\Api\InvoiceController;
use App\Http\Controllers\Api\IrnController;
use App\Http\Controllers\Api\IrnRequestController;


use App\Http\Controllers\Api\PurchaseOrderController;

use App\Http\Controllers\Api\MenuController;

use App\Http\Controllers\Api\RetailerController;

use App\Http\Controllers\Api\LookupController;
use App\Http\Controllers\Api\VanController;
use App\Http\Controllers\Api\ThresholdController;

use App\Http\Controllers\Api\CatalogProductController;

use App\Http\Controllers\Api\DispatchController;

use App\Http\Controllers\Api\SaleWiseInvoiceController;
use App\Http\Controllers\Api\QuickOrderController;

use App\Http\Controllers\Api\DealerPaymentController;

use App\Http\Controllers\Api\DamageInvoiceController;
use App\Http\Controllers\Api\DamageLookupController;


use App\Http\Controllers\Api\DepotDamageInvoiceController;

use App\Http\Controllers\Api\DepotDamageLookupController;


use App\Http\Controllers\Api\ChangePasswordController;
use App\Http\Controllers\Api\FeedbackController;
use App\Http\Controllers\Api\KeyboardShortcutController;
use App\Http\Controllers\Api\VoiceAbbreviationController;


use App\Http\Controllers\Api\Reports\SalesReportController;
use App\Http\Controllers\Api\Reports\PerformanceReportController;

use App\Http\Controllers\Api\Reports\StockReportController;      
use App\Http\Controllers\Api\Reports\GstReportController;
use App\Http\Controllers\Api\Reports\Gstr1Controller;         
use App\Http\Controllers\Api\Reports\LedgerReportController;
use App\Http\Controllers\Api\Reports\VanReportController;
use App\Http\Controllers\Api\Reports\ClaimReportController;

use App\Http\Controllers\Api\SsVanSalesReportController;
use App\Http\Controllers\Api\MainReportApiController;

use App\Http\Controllers\Api\TallyViewController;

use App\Http\Controllers\Api\DmsReportController;
use App\Http\Controllers\Api\DbExportController;
use App\Http\Controllers\Api\Sfa\ClaimController;
use App\Http\Controllers\Api\SchemeController;
use App\Http\Controllers\Api\BillingAgainstOrderController;
use App\Http\Controllers\Api\CompanyPaymentController;
use App\Http\Controllers\Api\Admin\AdminDashboardController;
use App\Http\Controllers\Api\Admin\AdminLogViewerController;
use App\Http\Controllers\Api\Admin\AdminDistributorController;
use App\Http\Controllers\Api\Admin\AdminProductMasterController;
use App\Http\Controllers\Api\Admin\AdminSchemeController;
use App\Http\Controllers\Api\BaidyanathChallanImportController;
use App\Http\Controllers\Api\BaidyanathStockImportController;
use App\Http\Controllers\Api\Admin\AdminOrderController;
use App\Http\Controllers\Api\Admin\AdminPaymentController;
use App\Http\Controllers\Api\Admin\AdminOrderLifeCycleController;
use App\Http\Controllers\Api\Admin\AdminSaleStatementController;
use App\Http\Controllers\Api\Admin\AdminQuarterlyController;
use App\Http\Controllers\Api\Reports\OrderEditController;
// ============================================================
// PUBLIC (no auth)
// ============================================================
// MENU: Login screen
Route::post('/login', [AuthController::class, 'login'])->middleware('throttle:login');

Route::middleware('erp405')->prefix('erp405')->group(function () {
    Route::post('parent_receive_function_erp', [ErpDMSRecieverController::class, 'parent_receive_function']);
    Route::post('count_details_server', [ErpDMSRecieverController::class, 'count_details_server']);
    Route::post('erp_request_delete_status', [ErpDMSRecieverController::class, 'erp_request_delete_status']);
    Route::post('send_order_details_erp', [ErpDMSSenderController::class, 'send_order_details_erp']);
    Route::post('send_order_status_erp', [ErpDMSSenderController::class, 'recieve_order_status_erp']);
    Route::post('return_order_date_div_wise', [ErpDMSCommonController::class, 'return_order_date_div_wise']);
});
Route::get('/dev/db-export/download/{id}', [DbExportController::class, 'download'])->middleware('signed:relative')->name('db-export.download');

Route::middleware('auth:sanctum')->group(function () {

Route::get('/dev/db-export', [DbExportController::class, 'access']);
Route::get('/dev/db-export/tables', [DbExportController::class, 'tables']);
Route::get('/dev/db-export/definition', [DbExportController::class, 'definition']);
Route::post('/dev/db-export', [DbExportController::class, 'prepare'])->middleware('throttle:20,60');
Route::get('/dev/db-export/progress/{id}', [DbExportController::class, 'progress']);

Route::prefix('tally-view')->group(function () {
    // Route::get('stock',    [TallyViewController::class, 'tallyStockView']);
    // Route::get('purchase', [TallyViewController::class, 'tallyPurchase']);
    // Route::get('sale',     [TallyViewController::class, 'tallySale']);
});

    Route::get('/claims/sfa',                [ClaimController::class, 'sfaClaims']);
    Route::get('/claims/sfa/{replaceid}',    [ClaimController::class, 'sfaClaimDetails']);

Route::prefix('dms-reports')->group(function () {
    // Route::get('to-tally',           [DmsReportController::class, 'dmsToTallyReport']);
    // Route::post('to-tally/data',     [DmsReportController::class, 'dmsToTally']);

    // Route::get('invoice-summary',        [DmsReportController::class, 'dmsInvoiceSummaryReport']);
    // Route::post('invoice-summary/data',  [DmsReportController::class, 'dmsInvoiceSummary']);

    // Route::get('purchase',           [DmsReportController::class, 'dmsPurchaseReport']);
    // Route::post('purchase/data',     [DmsReportController::class, 'dmsPurchase']);

    // Route::post('common-section',    [DmsReportController::class, 'dmsCommonReportSection']);
});
    // ========================================================
    // AUTH  → MENU: App boot / Session
    // ========================================================
    // Route::get('/me',      [AuthController::class, 'me']);       // app load pe user info
    Route::post('/logout', [AuthController::class, 'logout']);   // MENU: Logout button
    Route::post('/change-password', [ChangePasswordController::class, 'update']);
    Route::get('/feedback/types', [FeedbackController::class, 'types']);
    Route::get('/feedback', [FeedbackController::class, 'index']);
    Route::post('/feedback', [FeedbackController::class, 'store']);
    Route::put('/feedback/{id}', [FeedbackController::class, 'update'])->whereNumber('id');
    Route::get('/keyboard-shortcuts', [KeyboardShortcutController::class, 'index']);
    Route::put('/keyboard-shortcuts', [KeyboardShortcutController::class, 'update']);
    Route::delete('/keyboard-shortcuts', [KeyboardShortcutController::class, 'reset']);
    Route::get('/voice-abbreviations', [VoiceAbbreviationController::class, 'index']);
    Route::get('/voice-abbreviations/items', [VoiceAbbreviationController::class, 'items']);
    Route::put('/voice-abbreviations', [VoiceAbbreviationController::class, 'update']);

    // ========================================================
    // MENU  → MENU: Sidebar / Hamburger
    // ========================================================
    Route::get('/menu', [MenuController::class, 'index']);       // sidebar items (role-wise)

    // ========================================================
    // DASHBOARD  → MENU: Dashboard / Home
    // ========================================================
    Route::get('/dashboard',     [DashboardController::class, 'index']);  // cards, today's sale
    Route::get('/dashboard/mtd', [DashboardController::class, 'mtd']);    // month-to-date view
    Route::get('/dashboard/payment-collection', [DashboardController::class, 'paymentCollection']);

    // ========================================================
    // PROFILE  → MENU: My Profile
    // ========================================================
    Route::get('/profile',  [ProfileController::class, 'show']);    // profile screen load
    Route::post('/profile', [ProfileController::class, 'update']);  // save button

    // ========================================================
    // MASTER DATA
    // ========================================================

    // --------------------------------------------------------
    // VAN  → MENU: Master → Supply vehicle
    // --------------------------------------------------------
    Route::get   ('/vans',      [VanController::class, 'index']);   // van list
    // Route::get   ('/vans/{id}', [VanController::class, 'show']);    // van detail
    Route::post  ('/vans',      [VanController::class, 'store']);   // add van
    Route::put   ('/vans/{id}', [VanController::class, 'update']);  // edit van
    // Route::delete('/vans/{id}', [VanController::class, 'destroy']); // delete van

    // --------------------------------------------------------
    // THRESHOLD  → MENU: Master → Threshold / Low-stock alert
    // --------------------------------------------------------
    Route::get   ('/thresholds',          [ThresholdController::class, 'index']);    // list
    Route::get   ('/thresholds/products', [ThresholdController::class, 'products']); // product dropdown
    Route::get   ('/thresholds/low-stock', [ThresholdController::class, 'lowStock']); // header low stock list
    // Route::get   ('/thresholds/{id}',     [ThresholdController::class, 'show']);     // detail
    Route::post  ('/thresholds',          [ThresholdController::class, 'store']);    // create
    Route::put   ('/thresholds/{id}',     [ThresholdController::class, 'update']);   // edit
    // Route::delete('/thresholds/{id}',     [ThresholdController::class, 'destroy']);  // delete

    // --------------------------------------------------------
    // CATALOG PRODUCT  → MENU: Master → Products
    // --------------------------------------------------------
    Route::get   ('/catalog-products',         [CatalogProductController::class, 'index']);   // product list
    // Route::get   ('/catalog-products/filters', [CatalogProductController::class, 'filters']); // filter dropdowns
    // Route::get   ('/catalog-products/{id}',    [CatalogProductController::class, 'show']);    // product detail
    // Route::post  ('/catalog-products',         [CatalogProductController::class, 'store']);   // add product
    // Route::put   ('/catalog-products/{id}',    [CatalogProductController::class, 'update']);  // edit
    // Route::delete('/catalog-products/{id}',    [CatalogProductController::class, 'destroy']); // delete

    // --------------------------------------------------------
    // RETAILER  → MENU: Master → Retailers
    // --------------------------------------------------------
    Route::prefix('retailers')->group(function () {

    // ── List / lookups ──
    Route::get   ('/',                 [RetailerController::class, 'index']);
    Route::get   ('/form-data',        [RetailerController::class, 'formData']);
    Route::get   ('/locations',        [RetailerController::class, 'locations']);        // ✅ enabled — method exists
    Route::get   ('/claim-retailers',  [RetailerController::class, 'claimRetailers']);   // ✅ enabled — method added

    // ── Credit limits ──
    Route::get   ('/credit-limits',    [RetailerController::class, 'creditLimits']);
    Route::put   ('/credit-limits',    [RetailerController::class, 'saveCreditLimits']);

    // ── CRUD ──
    Route::post  ('/',                 [RetailerController::class, 'store']);
    Route::get   ('/{id}',             [RetailerController::class, 'show'])->whereNumber('id');
    Route::put   ('/{id}',             [RetailerController::class, 'update'])->whereNumber('id');
    Route::delete('/{id}',             [RetailerController::class, 'destroy'])->whereNumber('id');

    // ── Query (dynamic filter) ──
    // Requires a `filterRequest` trait/helper on the base Controller.
    // Enable only after that helper is confirmed present.
    // Route::post('/query', [RetailerController::class, 'query']);
});

    // ========================================================
    // STOCK
    // ========================================================

    // --------------------------------------------------------
    // BALANCE STOCK  → MENU: Reports → Current Stock / Balance Stock
    // --------------------------------------------------------
    Route::get('/reports/balance-stock',                 [BalanceStockController::class, 'index']);          // main report
    // Route::get('/reports/balance-stock/filters',         [BalanceStockController::class, 'filters']);        // all filters
    Route::get('/filters/classifications',               [BalanceStockController::class, 'classifications']); // filter: class
    Route::get('/filters/categories',                    [BalanceStockController::class, 'categories']);      // filter: category
    Route::get('/filters/product-names',                 [BalanceStockController::class, 'productNames']);    // filter: name
    Route::get('/filters/skus',                          [BalanceStockController::class, 'skus']);            // filter: SKU
    Route::delete('/reports/balance-stock/{id}', [BalanceStockController::class, 'destroy']);// delete stock
    Route::post('/reports/balance-stock/edit', [BalanceStockController::class, 'bulkUpdate']);//  edit stock
    Route::post('/reports/current-stock/{id}', [BalanceStockController::class, 'currentStockUpdate'])->whereNumber('id');
    Route::post('/reports/balance-stock/delete', [BalanceStockController::class, 'destroyMany']);

    // --------------------------------------------------------
    // IMPORT  → MENU: Stock → Import (Bulk upload)
    // --------------------------------------------------------
     // Route::get('/opening-stocks/import-format', [StockImportController::class,'importFormat']);  // Export Excel 
    Route::post('/opening-stocks/import',          [StockImportController::class, 'openingStock']);  // Excel upload → opening stock
    Route::post('/purchase-orders/import-receive', [StockImportController::class, 'receiveStock']);  // Excel upload → receive stock

    // --------------------------------------------------------
    // OPENING STOCK  → MENU: Stock → Opening Stock
    // --------------------------------------------------------
    Route::get   ('/opening-stocks/products', [OpeningStockController::class, 'products']); // product picker
    Route::get   ('/opening-stocks',          [OpeningStockController::class, 'index']);    // opening stock list
    // Route::get   ('/opening-stocks/{id}',     [OpeningStockController::class, 'show']);     // detail
    Route::post  ('/opening-stocks',          [OpeningStockController::class, 'store']);    // add opening stock
    Route::delete('/opening-stocks/{id}',     [OpeningStockController::class, 'delete'])->whereNumber('id');
    Route::post  ('/opening-stocks/delete',   [OpeningStockController::class, 'deleteMany']);
    // Route::put   ('/opening-stocks/{id}',     [OpeningStockController::class, 'update']);   // edit
    // Route::delete('/opening-stocks/{id}',     [OpeningStockController::class, 'destroy']);  // delete
    // Route::post  ('/opening-stocks/query',    [OpeningStockController::class, 'query']);    // filtered search

    

    // --------------------------------------------------------
    // PURCHASE ORDER / RECEIVE STOCK  → MENU: Purchase → Purchase Order, Receive Stock
    // --------------------------------------------------------
    Route::prefix('purchase-orders')->group(function () {
        Route::get ('/',              [PurchaseOrderController::class, 'index']);     // PO list
        Route::get ('/form-data',     [PurchaseOrderController::class, 'formData']);  // supplier/product dropdowns
        Route::post('/',              [PurchaseOrderController::class, 'store']);     // create PO
        Route::get ('/{id}',          [PurchaseOrderController::class, 'show']);      // PO detail
        // Route::put ('/{id}',          [PurchaseOrderController::class, 'update']);    // edit PO
        Route::post('/{id}/receive',  [PurchaseOrderController::class, 'receive']);   // receive → stock in
        // Route::post('/query',         [PurchaseOrderController::class, 'query']);     // filtered search
    });

    // ========================================================
    // CHALLAN / INVOICE (Direct sale)
    // ========================================================

    // --------------------------------------------------------
    // CHALLAN HELPERS  → MENU: Invoice → Direct Invoice (form load helpers)
    // --------------------------------------------------------
    Route::get ('/challans/next-number',            [ChallanController::class, 'nextNumber']);        // auto inv. no.
    Route::get ('/challans/form-data',              [ChallanController::class, 'formData']);          // retailer, salesman, beat dropdowns
    Route::post('/challans/scheme-qty',             [ChallanHelperController::class, 'schemeQty']);   // scheme qty calc
    Route::get ('/challans/product-stock/{id}',     [ChallanHelperController::class, 'productStock']);// batch + mrp + rate + stock
    // Route::post('/challans/query',                  [ChallanController::class, 'query']);             // filtered challan search

    // --------------------------------------------------------
    // CHALLAN CRUD  → MENU: Invoice → Direct Invoice
    // --------------------------------------------------------
    // Route::get   ('/challans',                [ChallanController::class, 'index']);   // challan list
    // Route::get   ('/challans/{id}',           [ChallanController::class, 'show']);    // challan detail
    Route::post  ('/challans',                [ChallanController::class, 'store']);   // create direct invoice
    // Route::put   ('/challans/{id}',           [ChallanController::class, 'update']);  // edit invoice
    // Route::post  ('/challans/{id}/cancel',    [ChallanController::class, 'cancel']);  // cancel (move to _cancel table)
    Route::post('/challans/process-claim', [ChallanController::class, 'takeActionOnProcessChallanClaim']);

    // ========================================================
    // SALES ORDER  → MENU: Order → Sales Order
    // ========================================================
    Route::get ('/sales-orders',           [SalesOrderController::class, 'index']);  // order list
    Route::get ('/sales-orders/cancel-reasons', [SalesOrderController::class, 'cancelReasons']); // cancel reason list
    Route::get ('/sales-orders/{orderId}', [SalesOrderController::class, 'show']);   // order detail
    // Route::post('/sales-orders/query',     [SalesOrderController::class, 'query']);  // filtered search
    Route::post('/sales-orders/cancel',    [SalesOrderController::class, 'cancel']); // cancel order

    // Route::get ('/sale-wise-invoice/orders',      [SaleWiseInvoiceController::class, 'orders']);
// Route::get ('/sale-wise-invoice/mrp-options', [SaleWiseInvoiceController::class, 'mrpOptions']);
// Route::get ('/sale-wise-invoice/next-ch-no',  [SaleWiseInvoiceController::class, 'nextChNo']);
Route::get ('/sale-wise-invoice/outstanding', [SaleWiseInvoiceController::class, 'outstanding']);
// Route::post('/sale-wise-invoice/save',        [SaleWiseInvoiceController::class, 'save']);

    // --------------------------------------------------------
    // CHALLAN FROM ORDERS  → MENU: Order → Convert to Invoice
    // --------------------------------------------------------
    // Route::post('/challans/from-orders', [ChallanController::class, 'fromOrders']);  // selected orders → invoices
    Route::get ('/billing/against-order',                [BillingAgainstOrderController::class, 'index']);
    Route::post('/billing/against-order/cancel',         [BillingAgainstOrderController::class, 'cancel']);
    Route::get ('/billing/against-order/{orderId}',      [BillingAgainstOrderController::class, 'show'])->where('orderId', '[0-9]+');
    Route::post('/billing/against-order/{orderId}/bill', [BillingAgainstOrderController::class, 'bill'])->where('orderId', '[0-9]+');
    Route::get ('/billing/against-super-order', [BillingAgainstOrderController::class, 'index'])->defaults('mode', 'super');
    Route::post('/billing/against-super-order/cancel', [BillingAgainstOrderController::class, 'cancel'])->defaults('mode', 'super');
    Route::get ('/billing/against-super-order/{orderId}', [BillingAgainstOrderController::class, 'show'])->where('orderId', '[0-9]+')->defaults('mode', 'super');
    Route::post('/billing/against-super-order/{orderId}/bill', [BillingAgainstOrderController::class, 'bill'])->where('orderId', '[0-9]+')->defaults('mode', 'super');
    Route::get ('/company-payments',       [CompanyPaymentController::class, 'index']);
    Route::get ('/company-payments/banks', [CompanyPaymentController::class, 'banks']);
    Route::post('/company-payments',       [CompanyPaymentController::class, 'store']);
    Route::get ('/admin/dashboard',                     [AdminDashboardController::class, 'index']);
    Route::get ('/admin/dashboard/details',             [AdminDashboardController::class, 'details']);
    Route::get ('/admin/logs',                          [AdminLogViewerController::class, 'index']);
    Route::get ('/admin/logs/download',                 [AdminLogViewerController::class, 'download']);
    Route::get ('/admin/distributors/options',          [AdminDistributorController::class, 'options']);
    Route::get ('/admin/distributors',                  [AdminDistributorController::class, 'index']);
    Route::post('/admin/distributors/{dealerId}/status', [AdminDistributorController::class, 'setStatus'])->where('dealerId', '[0-9]+');
    Route::get ('/admin/distributors/form-options',     [AdminDistributorController::class, 'formOptions']);
    Route::post('/admin/distributors',                  [AdminDistributorController::class, 'store']);
    Route::get ('/admin/distributors/{dealerId}',       [AdminDistributorController::class, 'show'])->where('dealerId', '[0-9]+');
    Route::put ('/admin/distributors/{dealerId}',       [AdminDistributorController::class, 'update'])->where('dealerId', '[0-9]+');
    Route::post('/admin/distributors/{dealerId}/send-credentials', [AdminDistributorController::class, 'sendCredentials'])->where('dealerId', '[0-9]+');
    Route::match(['get', 'post'], '/admin/block-order-date', [AdminDistributorController::class, 'blockOrderDate']);
    Route::match(['get', 'post'], '/admin/dms-message',      [AdminDistributorController::class, 'message']);
    Route::match(['get', 'post'], '/admin/banner-images',    [AdminDistributorController::class, 'bannerImages']);
    Route::delete('/admin/banner-images/{name}',             [AdminDistributorController::class, 'deleteBannerImage']);
    Route::get ('/dms-message',                         [AdminDistributorController::class, 'banner']);
    Route::get ('/admin/items',                         [AdminProductMasterController::class, 'items']);
    Route::put ('/admin/items/{id}',                    [AdminProductMasterController::class, 'updateItem'])->whereNumber('id');
    Route::get ('/admin/catg-masters/{type}',           [AdminProductMasterController::class, 'masters'])->whereIn('type', ['prod', 'mktg']);
    Route::post('/admin/catg-masters/{type}',           [AdminProductMasterController::class, 'saveMaster'])->whereIn('type', ['prod', 'mktg']);
    Route::put ('/admin/catg-masters/{type}/{id}',      [AdminProductMasterController::class, 'saveMaster'])->whereIn('type', ['prod', 'mktg'])->whereNumber('id');
    Route::get ('/admin/schemes',                       [AdminSchemeController::class, 'index']);
    Route::get ('/admin/schemes/options',               [AdminSchemeController::class, 'options']);
    Route::post('/admin/schemes',                       [AdminSchemeController::class, 'store']);
    Route::get ('/admin/schemes/distributors',          [AdminSchemeController::class, 'distributors']);
    Route::get ('/admin/schemes/distributor-wise',      [AdminSchemeController::class, 'distributorScheme']);
    Route::post('/migration/baidyanath-challans',       BaidyanathChallanImportController::class);
    Route::post('/migration/baidyanath-stock',          BaidyanathStockImportController::class);
    Route::get ('/admin/orders',                        [AdminOrderController::class, 'index']);
    Route::get ('/admin/payments',                      [AdminPaymentController::class, 'adminIndex']);
    Route::get ('/admin/payments/banks',                [AdminPaymentController::class, 'adminBanks']);
    Route::post('/admin/payments',                      [AdminPaymentController::class, 'adminStore']);
    Route::get ('/admin/order-life-cycle',              [AdminOrderLifeCycleController::class, 'index']);
    Route::get ('/admin/order-life-cycle/items',        [AdminOrderLifeCycleController::class, 'items']);
    Route::get ('/orders/life-cycle',                   [AdminOrderLifeCycleController::class, 'index']);
    Route::get ('/orders/life-cycle/items',             [AdminOrderLifeCycleController::class, 'items']);
    Route::get ('/admin/sale-statement/territories',    [AdminSaleStatementController::class, 'territories']);
    Route::get ('/admin/sale-statement/{type}',         [AdminSaleStatementController::class, 'report'])->whereIn('type', ['mainline', 'ethical']);
    Route::get ('/admin/quarterly/options',             [AdminQuarterlyController::class, 'options']);
    Route::get ('/admin/quarterly',                     [AdminQuarterlyController::class, 'report']);
    Route::get ('/admin/irn-requests',                  [IrnRequestController::class, 'adminIndex']);
    Route::post('/admin/irn-requests/{id}/{action}',    [IrnRequestController::class, 'adminDecide'])->whereNumber('id')->whereIn('action', ['approve', 'reject']);

    // ========================================================
    // INVOICE (rich list)  → MENU: Invoice → Invoice Details
    // (Ye /challans ka replacement hai invoice page ke liye)
    // ========================================================
    Route::get   ('/invoices',              [InvoiceController::class, 'index']);   // invoice list with items+claim
    Route::get   ('/invoices/{id}',         [InvoiceController::class, 'show']);    // invoice detail
    // Route::post  ('/invoices/query',        [InvoiceController::class, 'query']);   // filtered search
    Route::match(['PUT','PATCH'], 'invoices/{id}', [InvoiceController::class, 'update']); // edit invoice
    Route::post  ('invoices/{id}/cancel',   [InvoiceController::class, 'cancel']);  // cancel (challan_order → _cancel)
    Route::delete('invoices/{id}',          [InvoiceController::class, 'destroy']); // delete (challan_order → _cancel with DELETE)
    Route::get('/invoices/{id}/displayclaim', [InvoiceController::class, 'claimDetails']);
    Route::post('/invoices/{id}/displayclaim', [InvoiceController::class, 'storeClaim']);

    // ========================================================
    // E-INVOICE (IRN)  → MENU: Invoice → Generate IRN
    // ========================================================
    // Route::post('/invoices/{challanId}/irn', [IrnController::class, 'generate']);   // GST portal IRN
    Route::get ('/irn-request',       [IrnRequestController::class, 'status']);
    Route::post('/irn-request',       [IrnRequestController::class, 'raise']);
    Route::post('/invoices/{id}/irn', [IrnRequestController::class, 'generate']);

    // ========================================================
    // DGR CLAIM  → MENU: Claims → DGR Claim
    // ========================================================
    // Route::get  ('/dgr-claims',          [DgrClaimController::class, 'index']);   // claim list
    // Route::get  ('/dgr-claims/check',    [DgrClaimController::class, 'check']);   // eligibility check
    // Route::get  ('/dgr-claims/details',  [DgrClaimController::class, 'details']); // line detail
    // Route::post ('/dgr-claims',          [DgrClaimController::class, 'store']);   // create claim
    // Route::post ('/dgr-claims/process',  [DgrClaimController::class, 'process']); // process claim
    // Route::post ('/dgr-claims/approve',  [DgrClaimController::class, 'approve']); // approve claim
    // Route::post ('/dgr-claims/query',    [DgrClaimController::class, 'query']);   // filtered search

    //===================================================
    // Dialy Dispatch
    //===================================================
    Route::get   ('/dispatches',            [DispatchController::class, 'index']);
Route::get   ('/dispatches/challans',   [DispatchController::class, 'searchChallans']);
Route::get   ('/dispatches/next-no',    [DispatchController::class, 'nextNo']);
Route::get   ('/dispatches/report/products', [DispatchController::class, 'products']);
Route::get   ('/dispatches/report/invoices', [DispatchController::class, 'invoices']);
Route::post  ('/dispatches',            [DispatchController::class, 'store']);
// Route::get   ('/dispatches/{id}',       [DispatchController::class, 'show']);
// Route::put   ('/dispatches/{id}',       [DispatchController::class, 'update']);
// Route::delete('/dispatches/{id}',       [DispatchController::class, 'destroy']);



    // ========================================================
    // LOOKUP  → MENU: Generic (dropdowns, autocompletes)
    // ========================================================
    Route::prefix('lookup')->group(function () {
        // Route::get ('/',                [LookupController::class, 'directory']); // all entities list
        // Route::get ('/{entity}/schema', [LookupController::class, 'schema']);    // column definitions
        // Route::post('/',                [LookupController::class, 'run']);       // run dynamic query
    });
// Old Dues
Route::get ('dealer/old-payment/retailers', [DealerPaymentController::class, 'oldPaymentRetailers']);
Route::get ('dealer/old-payment/list',      [DealerPaymentController::class, 'oldPaymentList']);
Route::post('dealer/old-payment/save',      [DealerPaymentController::class, 'oldPaymentSave']);

// Payment Collection
Route::get ('dealer/payment-collection/beats', [DealerPaymentController::class, 'paymentCollectionBeats']);
Route::get ('dealer/payment-collection/list',  [DealerPaymentController::class, 'paymentCollectionList']);
Route::get ('dealer/payment-collection/dues',  [DealerPaymentController::class, 'paymentCollectionRetailerDues']);
// Route::get('dealer/payment-collection/dues/{retailer_id}', [DealerPaymentController::class, 'paymentCollectionRetailerDues']);
Route::post('dealer/payment-collection/save',  [DealerPaymentController::class, 'paymentCollectionSave']);

// Challan Payment Reports
// Route::get ('dealer/challan-payment/list',      [DealerPaymentController::class, 'challanPaymentList']);
// Route::get ('dealer/challan-payment/paid-list', [DealerPaymentController::class, 'paidChallanList']);

// Route::post('dealer/payment-collection/save-legacy', [DealerPaymentController::class, 'paymentCollectionSaveLegacy']);


// Route::get('/ss-van-sales',        [SsVanSalesReportController::class, 'index']);
// Route::get('/ss-van-sales/report', [SsVanSalesReportController::class, 'report']);



  /* ------------- Damage Invoices ------------- */
    Route::get   ('damage-invoices/next-number', [DamageInvoiceController::class, 'nextNumber']);
    Route::post  ('damage-invoices/calculate',   [DamageInvoiceController::class, 'calculate']);
    Route::get   ('damage-invoices',             [DamageInvoiceController::class, 'index']);
    Route::post  ('damage-invoices',             [DamageInvoiceController::class, 'store']);
    Route::get   ('damage-invoices/{id}',        [DamageInvoiceController::class, 'show']);
    // Route::put   ('damage-invoices/{id}',        [DamageInvoiceController::class, 'update']);
    // Route::delete('damage-invoices/{id}',        [DamageInvoiceController::class, 'destroy']);

    /* ------------- Lookups ------------- */
    Route::prefix('damage-lookups')->group(function () {
        Route::get('retailers',                        [DamageLookupController::class, 'retailers']);
        // Route::get('retailers/{id}/location',          [DamageLookupController::class, 'retailerLocation']);
        Route::get('products',                         [DamageLookupController::class, 'products']);
        Route::get('products/{id}/mrp',                [DamageLookupController::class, 'productMrp']);
        Route::get('products/{id}/rate-stock',         [DamageLookupController::class, 'productRateStock']);
        // Route::get('products/{id}/dealer-rate',        [DamageLookupController::class, 'productDealerRate']);
        // Route::get('products/{id}/gst',                [DamageLookupController::class, 'productGst']);
        Route::get('saleable-non-saleable',            [DamageLookupController::class, 'saleableNonSaleable']);
    });


     /* ------------- Depot Damage Invoices ------------- */
    Route::get   ('depot-damage-invoices/next-number', [DepotDamageInvoiceController::class, 'nextNumber']);
    Route::post  ('depot-damage-invoices/calculate',   [DepotDamageInvoiceController::class, 'calculate']);
    Route::get   ('depot-damage-invoices',             [DepotDamageInvoiceController::class, 'index']);
    Route::post  ('depot-damage-invoices',             [DepotDamageInvoiceController::class, 'store']);
    Route::get   ('depot-damage-invoices/{id}',        [DepotDamageInvoiceController::class, 'show']);
    // Route::put   ('depot-damage-invoices/{id}',        [DepotDamageInvoiceController::class, 'update']);
    // Route::delete('depot-damage-invoices/{id}',        [DepotDamageInvoiceController::class, 'destroy']);

    /* ------------- Depot Lookups ------------- */
    Route::prefix('depot-damage-lookups')->group(function () {
        Route::get('csas',                          [DepotDamageLookupController::class, 'csas']);
        Route::get('products',                      [DepotDamageLookupController::class, 'products']);
        Route::get('products/{id}/mrp',             [DepotDamageLookupController::class, 'productMrp']);
        Route::get('products/{id}/rate-stock',      [DepotDamageLookupController::class, 'productRateStock']);
        // Route::get('products/{id}/dealer-rate',     [DepotDamageLookupController::class, 'productDealerRate']);
        // Route::get('products/{id}/gst',             [DepotDamageLookupController::class, 'productGst']);
        // Route::get('saleable-non-saleable',         [DepotDamageLookupController::class, 'saleableNonSaleable']);
    });


    
// ========================================================
// REPORTS → MENU: Reports (grouped by domain)
// ========================================================
Route::prefix('reports')->group(function () {

    // ---------- SALES ----------
    Route::get('/sales/item-wise',                    [SalesReportController::class, 'itemWise']);
    Route::get('/sales/item-summary',                 [SalesReportController::class, 'itemSummary']);
    Route::get('/sales/product-sale',                 [SalesReportController::class, 'productSale']);
    // Route::get('/sales/item-sale',                    [SalesReportController::class, 'itemSale']);
    // Route::get('/sales/item-challan',                 [SalesReportController::class, 'itemChallan']);
    Route::get('/sales/retailer-bill-summary',        [SalesReportController::class, 'retailerBillSummary']);
    Route::get('/sales/retailer-dues-ageing',         [SalesReportController::class, 'retailerDuesAgeing']);
    // Route::get('/sales/sales-purchase-performance',   [SalesReportController::class, 'salesPurchasePerformance']);
    // Route::get('/sales/sales-purchase-list',          [SalesReportController::class, 'salesPurchaseList']);
    Route::get('/sales/retailer-category',            [SalesReportController::class, 'retailerCategorySale']);
    Route::get('/sales/challan-vs-sale',              [SalesReportController::class, 'challanVsSale']);
    Route::get('/sales/dsr',                          [SalesReportController::class, 'dsr']);
    Route::get('/sales/filters',                      [SalesReportController::class, 'filters']);

    // ---------- PERFORMANCE ----------
    // Route::get('/performance/user-sales',             [PerformanceReportController::class, 'userSales']);
    // Route::get('/performance/user-bill',              [PerformanceReportController::class, 'userBill']);
    Route::get('/performance/retailer-sales',         [PerformanceReportController::class, 'retailerSales']);
    Route::get('/performance/secondary-sales-book',   [PerformanceReportController::class, 'secondarySalesBook']);
       // ---------- STOCK ----------
    // Route::get('/stock/balance',                 [StockReportController::class, 'balanceStock']);
    // Route::get('/stock/balance/edit',            [StockReportController::class, 'balanceStockEdit']);
    // Route::get('/stock/primary',                 [StockReportController::class, 'primaryStock']);
    // Route::get('/stock/item-opening',            [StockReportController::class, 'itemOpeningStock']);
    Route::get('/stock/summary',                 [StockReportController::class, 'stockSummary']);
    Route::get('/stock/opening-closing',         [StockReportController::class, 'openingClosingStock']);
    // Route::get('/stock/ledger',                  [StockReportController::class, 'stockLedger']);
    // Route::get('/stock/category-qty-value',      [StockReportController::class, 'categoryQtyValue']);

    // ---------- GST ----------
    Route::get('/gst/return-summary',            [GstReportController::class, 'gstReturnSummary']);
    Route::get('/gst/gstr-3b',                   [GstReportController::class, 'gstr3b']);
    Route::get('/gst/hsn-summary',               [GstReportController::class, 'hsnSummary']);
    // Route::get('/gst/hsn-detail',                [GstReportController::class, 'hsnDetail']);
    Route::get('/gst/bill-detailed',             [GstReportController::class, 'billDetailed']);
    Route::get('/gst/purchase-detailed',         [GstReportController::class, 'purchaseDetailed']);
    // Route::get('/gst/book-wise',                 [GstReportController::class, 'bookWise']);
    Route::get('/gst/book-wise-doc',             [GstReportController::class, 'bookWiseDoc']);
    Route::get('/gst/gstr1-return',              [Gstr1Controller::class, 'index']);
    Route::get('/gst/gstr1-return/json',         [Gstr1Controller::class, 'json']);
    Route::get('/gst/gstr1-return/excel',        [Gstr1Controller::class, 'excel']);

    // ---------- LEDGER ----------
    // Route::get('/ledger/party',                  [LedgerReportController::class, 'partyLedger']);
    Route::get('/ledger/retailer',               [LedgerReportController::class, 'retailerLedger']);
    Route::get('/ledger/retailer-payment',       [LedgerReportController::class, 'retailerPayment']);
    Route::get('/ledger/distributor',            [LedgerReportController::class, 'distributorLedger']);
    Route::get('/van/ss-sales',                  [VanReportController::class, 'ssVanSales']);
Route::get('/van/sales',                   [VanReportController::class, 'vanSales']);
Route::get('/van/sales/filters',           [VanReportController::class, 'vanSalesFilters']);
    Route::get('/van/retailer-ledger',           [VanReportController::class, 'retailerLedger']);
    Route::get('/van/retailer-wise-sales',       [VanReportController::class, 'retailerWiseSales']);
Route::get('/van/retailer-wise-sales/filters', [VanReportController::class, 'retailerWiseSalesFilters']);
    Route::get('/van/retailer-wise-sales/product-rate', [VanReportController::class, 'productRate']);
    Route::get('/van/retailer-wise-sales/retailers-by-user', [VanReportController::class, 'retailersByUser']);
    Route::get('/van/retailer-wise',             [VanReportController::class, 'retailerWise']);
    Route::get('/claim/display',                 [ClaimReportController::class, 'display']);
    Route::get('/claim/display/{id}/download',   [ClaimReportController::class, 'download'])->whereNumber('id');

    // Order edit module
    Route::get('/van/retailer-wise-sales/{orderId}/edit-data', [OrderEditController::class, 'editData']);
    Route::post('/van/retailer-wise-sales/{orderId}/van-sale-update', [OrderEditController::class, 'updateVanSale']);
    Route::post('/van/retailer-wise-sales/{orderId}/revert', [OrderEditController::class, 'revertEdit']);
    Route::post('/van/van-load/{loadId}/update', [OrderEditController::class, 'updateVanLoad']);
    Route::get('/van/retailer-wise-sales/retailers-by-user', [OrderEditController::class, 'orderByRetailers']);

     });
    // Dispatch Order
    // Route::get ('reports/dispatch-order',          [MainReportApiController::class, 'dispatchOrderIndex']);
    // Route::post('reports/dispatch-order/data',     [MainReportApiController::class, 'dispatchOrderAjax']);

    // Dispatch Amount
    // Route::get ('reports/dispatch-amount',         [MainReportApiController::class, 'dispatchAmountIndex']);
    // Route::post('reports/dispatch-amount/data',    [MainReportApiController::class, 'dispatchAmountAjax']);

    // Dashboard zero-order
    // Route::get ('dashboard/zero-order',            [MainReportApiController::class, 'dashboardZeroOrder']);
    // Route::post('dashboard/zero-order/chart',      [MainReportApiController::class, 'dashboardZeroOrderChart']);
    // Route::post('dashboard/zero-order/users',      [MainReportApiController::class, 'dashboardUserZeroOrder']);
    // Route::post('dashboard/zero-order/reason-bar', [MainReportApiController::class, 'dashboardUserZeroOrderReasonBar']);

    // Competitor
    // Route::get ('competitor/analysis',             [MainReportApiController::class, 'competitorAnalysisReport']);
    // Route::get ('competitor/products/{visitId}',   [MainReportApiController::class, 'getProducts']);
    // Route::get ('competitor/images/{visitId}',     [MainReportApiController::class, 'getImages']);

    // Attendance export
    // Route::post('reports/attendance/export',       [MainReportApiController::class, 'simpleExport']);


    // DGR
    // Route::get ('reports/dgr-claim',               [MainReportApiController::class, 'dgrClaimReport']);
    // Route::post('reports/dgr-claim/data',          [MainReportApiController::class, 'dgrClaimAjax']);

    // Sales score card
    // Route::get ('reports/sales-score-card',        [MainReportApiController::class, 'salesScoreCard']);
    // Route::post('reports/sales-score-card/data',   [MainReportApiController::class, 'salesScoreCardData']);

    // Complaint
    // Route::get   ('complaint/form',                [MainReportApiController::class, 'complaintForm']);
    // Route::post  ('complaint',                     [MainReportApiController::class, 'storeComplaint']);
    // Route::post  ('complaint/running',             [MainReportApiController::class, 'getRunningCase']);
    // Route::post  ('complaint/list',                [MainReportApiController::class, 'complaintList']);
    // Route::post  ('complaint/show',                [MainReportApiController::class, 'showComplaint']);
    // Route::put   ('complaint',                     [MainReportApiController::class, 'updateComplaint']);
    // Route::delete('complaint',                     [MainReportApiController::class, 'deleteComplaint']);

    

});



Route::middleware('auth:sanctum')->prefix('quick-orders')->group(function () {

    // ---------- CORE ----------
    Route::get   ('/',                [QuickOrderController::class, 'index']);            // order list
    Route::get   ('/create-data',     [QuickOrderController::class, 'createData']);       // create screen data
    Route::post  ('/store',           [QuickOrderController::class, 'store']);            // add to cart
    Route::post  ('/store-final',     [QuickOrderController::class, 'storeFinal']);       // cart → demand_order
    Route::post  ('/cart-data',       [QuickOrderController::class, 'cartDataForModal']); // cart modal
    Route::delete('/cart-item',       [QuickOrderController::class, 'deleteCartItem']);   // delete row from cart
    Route::get   ('/invoice-details', [QuickOrderController::class, 'invoiceDetails']);
    Route::get   ('/tax-invoice',     [QuickOrderController::class, 'taxInvoice']);
    Route::get   ('/tax-invoice/pdf', [QuickOrderController::class, 'taxInvoicePdf']);
    Route::get   ('/tax-invoice/csv', [QuickOrderController::class, 'taxInvoiceCsv']);
    Route::get('/current-status', [QuickOrderController::class, 'legacyCurrentStatus']);             // perfoma / view order
    Route::post('/legacy/send-to-erp', [QuickOrderController::class, 'legacySendOrderToErp']);
    // Route::get   ('/{id}/pdf',        [QuickOrderController::class, 'downloadPdf']);      // perfoma PDF

    // ---------- HELPERS ----------
    Route::get   ('/helpers/product-rate',       [QuickOrderController::class, 'productRate']);
    // Route::post  ('/helpers/check-scheme',       [QuickOrderController::class, 'checkScheme']);
    Route::get   ('/helpers/scheme-autocomplete',[QuickOrderController::class, 'schemeAutocomplete']);

    // ---------- REPORTS ----------
    Route::get('/reports/otc',                    [QuickOrderController::class, 'otc']);
    Route::get('/reports/ot2',                    [QuickOrderController::class, 'ot2']);
    Route::get('/reports/ethical',                [QuickOrderController::class, 'ethical']);
    Route::get('/reports/fmcg',                   [QuickOrderController::class, 'fmcg']);
    Route::get('/reports/jps',                    [QuickOrderController::class, 'jps']);
    Route::get('/reports/jp2',                    [QuickOrderController::class, 'jp2']);
    Route::get('/reports/sale-statement',         [QuickOrderController::class, 'saleStatement']);
    Route::get('/reports/sale-statement-ethical', [QuickOrderController::class, 'saleStatementEthical']);
    Route::get('/reports/dms-to-tally',           [QuickOrderController::class, 'dmsToTally']);
    Route::get('/reports/invoice-summary',        [QuickOrderController::class, 'invoiceSummary']);
    Route::get('/reports/purchase',               [QuickOrderController::class, 'purchaseReport']);
    Route::get('/reports/dealer-dashboard',       [QuickOrderController::class, 'dealerDashboard']);
    // Route::post('/reports/common',                [QuickOrderController::class, 'commonReportSection']);

    // ---------- CSV FORMATS ----------
    Route::get('/formats/order',        [QuickOrderController::class, 'orderFormat']);
    Route::get('/formats/dms-challan',  [QuickOrderController::class, 'dmsChallanFormat']);
    Route::get   ('/{id}',            [QuickOrderController::class, 'edit']);
});

// ============================================================
// SCHEME API  (new)
// ============================================================
Route::middleware(['auth:sanctum', 'legacy.only'])->prefix('scheme')->group(function () {

    Route::get   ('/index',                [SchemeController::class, 'index']);
    Route::get   ('/create-data',          [SchemeController::class, 'createData']);
    Route::post  ('/store',                [SchemeController::class, 'store']);
    Route::get   ('/admin-scheme-details', [SchemeController::class, 'adminSchemeDetails']);
    Route::get   ('/dealer-scheme',        [SchemeController::class, 'dealerScheme']);
});

//------------ Claim Api's --------------

use App\Http\Controllers\Api\DmsDgrCreditNoteApiController;

Route::middleware('auth:sanctum')->prefix('dms/credit-note')->group(function () {

    // 1. Listing + filter data
    Route::post('index',           [DmsDgrCreditNoteApiController::class, 'index']);       // retailer claim list (dealer claims)
    // Route::post('create',          [DmsDgrCreditNoteApiController::class, 'create']);      // new claim form data
    // Route::post('store',           [DmsDgrCreditNoteApiController::class, 'store']);       // create claim
    // Route::get ('edit/{id}',       [DmsDgrCreditNoteApiController::class, 'edit']);        // edit claim by encrypted id
    // Route::put ('update/{id}',     [DmsDgrCreditNoteApiController::class, 'update']);      // fulfill retailer claim

    // 2. Product rates
    // Route::post('claim-product-rates',           [DmsDgrCreditNoteApiController::class, 'claimProductRates']);
    // Route::post('non-saleable-qty',              [DmsDgrCreditNoteApiController::class, 'getNonSaleableQty']);
    // Route::post('rasna-scheme-qty',              [DmsDgrCreditNoteApiController::class, 'getRasnaSchemeQty']);

    // 3. PDF
    // Route::post('pdf/retailer-claim',            [DmsDgrCreditNoteApiController::class, 'pdfGenerationRetailerClaim']);

    // 4. Dealer claims — credit note
    Route::post('generate-credit-note',          [DmsDgrCreditNoteApiController::class, 'takeActionGenerateCreditNote']);

    // 5. Retailer images/amount claim
    // Route::post('mt-images',                     [DmsDgrCreditNoteApiController::class, 'creditNoteMtImages']);
    // Route::post('mt-images/details',             [DmsDgrCreditNoteApiController::class, 'mtRetailerClaimDetailsDms']);
    // Route::post('mt-images/update',              [DmsDgrCreditNoteApiController::class, 'mtRetailerClaimUpdateDms']); // multipart
    // Route::post('mt-images/generate-credit-note',[DmsDgrCreditNoteApiController::class, 'takeActionGenerateCreditNoteDms']);

    // 6. Challan claim
    // Route::post('challan/process',               [DmsDgrCreditNoteApiController::class, 'takeActionOnProcessChallanClaim']);
    // Route::post('challan/list',                  [DmsDgrCreditNoteApiController::class, 'creditNoteChallan']);
    // Route::post('challan/details',               [DmsDgrCreditNoteApiController::class, 'mtChallanClaimDetailsSs']);
    // Route::post('challan/update',                [DmsDgrCreditNoteApiController::class, 'mtChallanClaimUpdateSs']);
    // Route::post('challan/generate-credit-note',  [DmsDgrCreditNoteApiController::class, 'takeActionGenerateChallanCreditNote']);
    
});



use App\Http\Controllers\Api\MtImagesClaimApiController;

Route::middleware('auth:sanctum')->prefix('mt-images-claim')->group(function () {

    // Listing / form data
    // Route::post('index',                  [MtImagesClaimApiController::class, 'index']);
    // Route::post('create',                 [MtImagesClaimApiController::class, 'create']);
    // Route::post('store',                  [MtImagesClaimApiController::class, 'store']);           // multipart
    // Route::get ('edit/{id}',              [MtImagesClaimApiController::class, 'edit']);
    // Route::put ('update/{id}',            [MtImagesClaimApiController::class, 'update']);

    // Product rates & stock
    // Route::post('claim-product-rates',    [MtImagesClaimApiController::class, 'claimProductRates']);
    // Route::post('non-saleable-qty',       [MtImagesClaimApiController::class, 'getNonSaleableQty']);

    // PDF + credit note
    // Route::post('pdf/retailer-claim',     [MtImagesClaimApiController::class, 'pdfGenerationRetailerClaim']);
    // Route::post('generate-credit-note',   [MtImagesClaimApiController::class, 'takeActionGenerateCreditNote']);

    // New MT images (samplingclaim)
    Route::post('new/create',             [MtImagesClaimApiController::class, 'newMtImages']);
    Route::post('new/store',              [MtImagesClaimApiController::class, 'storingNewImagesClaim']); // multipart
    Route::post('new/index',              [MtImagesClaimApiController::class, 'newMtImagesIndex']);

    // DGR claim (invoice + claim)
    // Route::post('dgr/details',            [MtImagesClaimApiController::class, 'getDgrClaimDetails']);
    // Route::post('dgr/submit',             [MtImagesClaimApiController::class, 'submitDgrClaim']);        // multipart
    // Route::post('dgr/invoice-details',    [MtImagesClaimApiController::class, 'getInvoiceDetails']);
});


use App\Http\Controllers\Api\DmsClaimOrderApiController;

Route::middleware('auth:sanctum')->prefix('dms/claim-order')->group(function () {

    Route::post('index',                    [DmsClaimOrderApiController::class, 'index']);
    // Route::post('create',                   [DmsClaimOrderApiController::class, 'create']);
    // Route::post('store',                    [DmsClaimOrderApiController::class, 'store']);           // multipart
    Route::get ('edit/{id}',                [DmsClaimOrderApiController::class, 'edit']);
    Route::put ('update/{id}',              [DmsClaimOrderApiController::class, 'update']);

    Route::post('claim-product-rates',      [DmsClaimOrderApiController::class, 'claimProductRates']);
    // Route::post('non-saleable-qty',         [DmsClaimOrderApiController::class, 'getNonSaleableQty']);

    Route::post('pdf/retailer-claim',       [DmsClaimOrderApiController::class, 'pdfGenerationRetailerClaim']);

    Route::post('process-claim-preview',    [DmsClaimOrderApiController::class, 'processClaimPreview']);
    Route::post('save-sra-generate-pdf',    [DmsClaimOrderApiController::class, 'saveSraGeneratePdf']);
    Route::post('sra-report',               [DmsClaimOrderApiController::class, 'sraReport']);
    Route::post('generate-sra-pdf',         [DmsClaimOrderApiController::class, 'generateSraPdf']);
    Route::post('dealer-generate-sra-pdf',  [DmsClaimOrderApiController::class, 'dealerGenerateSraPdf']);
    // Route::post('take-action-generate-sra', [DmsClaimOrderApiController::class, 'takeActionGenerateSra']);

    // Route::post('new-claim-details',        [DmsClaimOrderApiController::class, 'newClaimDetails']);
    Route::post('create-multiple-batch',    [DmsClaimOrderApiController::class, 'createMultipleBatch']);
    Route::post('multiple-batch-claim',     [DmsClaimOrderApiController::class, 'multipleBatchClaim']); // multipart

    // Route::post('scheme-details',           [DmsClaimOrderApiController::class, 'schemeDetails']);
    // Route::post('stock-check',              [DmsClaimOrderApiController::class, 'stockCheckDms']);
});

use App\Http\Controllers\Api\DMSReportDealerController;
use App\Http\Controllers\Api\DMSClaimReportController;

Route::middleware('auth:sanctum')->group(function () {

    /* ---------------- DMS Dealer Reports ---------------- */
    Route::prefix('dms-report-dealer')->group(function () {
        // Route::get('short-item-list',           [DMSReportDealerController::class, 'shortItemListReport']);
        // Route::post('short-item-list-ajax',     [DMSReportDealerController::class, 'shortItemListReportAjax']);
        // Route::post('item-detailer-short-item', [DMSReportDealerController::class, 'itemDetailerShortItem']);
        // Route::post('change-date',              [DMSReportDealerController::class, 'changeDate']);

        // Route::get('dealer-sale-details',       [DMSReportDealerController::class, 'dealerSaleDetailsReport']);
        // Route::post('dealer-sale-details-ajax', [DMSReportDealerController::class, 'dealerSaleDetailsReportAjax']);
    });

    /* ---------------- DMS Claim Reports ---------------- */
    Route::prefix('dms-claim')->group(function () {
        // Route::get('filters',            [DMSClaimReportController::class, 'dmsClaimReport']);
        Route::post('report',            [DMSClaimReportController::class, 'dmsClaim']);
        Route::post('rate-difference',   [DMSClaimReportController::class, 'rateDifferenceReport']);
        Route::post('approval/dealer',   [DMSClaimReportController::class, 'newClaimApproval']);
        Route::post('approval/sampling', [DMSClaimReportController::class, 'newClaimApproval1']);
        Route::post('approval/challan',  [DMSClaimReportController::class, 'newClaimApproval2']);
    });
});

use App\Http\Controllers\Api\QuickOrder\QoOrderController;
use App\Http\Controllers\Api\QuickOrder\QoCartController;
use App\Http\Controllers\Api\QuickOrder\QoProductController;
use App\Http\Controllers\Api\QuickOrder\QoSchemeController;
use App\Http\Controllers\Api\QuickOrder\QoDashboardController;
use App\Http\Controllers\Api\QuickOrder\QoReportController;

Route::middleware('auth:sanctum')->prefix('quick-order')->group(function () {

    // Orders
    Route::get  ('/orders',                     [QoOrderController::class, 'index']);
    Route::get  ('/orders/{orderNo}',           [QoOrderController::class, 'show']);
    Route::post ('/orders/{orderNo}/email',     [QoOrderController::class, 'email']);
    Route::post ('/orders/send-to-erp',         [QoOrderController::class, 'sendToErp']);

    // Cart
    Route::get  ('/cart',                       [QoCartController::class, 'show']);
    Route::get  ('/cart/modal',                 [QoCartController::class, 'modal']);
    Route::post ('/cart/items',                 [QoCartController::class, 'store']);
    Route::patch('/cart/items/{id}',            [QoCartController::class, 'update']);
    Route::delete('/cart/items/{id}',           [QoCartController::class, 'destroy']);
    Route::post ('/cart/finalize',              [QoCartController::class, 'finalize']);

    // Products
    Route::get  ('/products',                   [QoProductController::class, 'index']);
    Route::get  ('/products/{code}/rate',       [QoProductController::class, 'rate']);

    // Scheme slabs
    Route::post ('/products/{code}/slabs',      [QoSchemeController::class, 'calculate']);
    Route::post ('/products/{code}/slabs/legacy',[QoSchemeController::class, 'legacyCheck']);

    // Dashboards
    Route::get  ('/dashboards/dealer',          [QoDashboardController::class, 'dealer']);
    Route::get  ('/dashboards/{catg}',          [QoDashboardController::class, 'category']);

    // Reports
    Route::get  ('/reports/purchase-details',   [QoReportController::class, 'purchase']);
    Route::get  ('/reports/sale-statement',     [QoReportController::class, 'saleStatement']);
    Route::get  ('/reports/invoice-details',    [QoReportController::class, 'invoiceDetails']);
});

use App\Http\Controllers\Api\CreditDebitNoteController;
Route::middleware(['auth:sanctum', 'legacy.only'])->group(function () {
    Route::get   ('/credit-debit-notes',       [CreditDebitNoteController::class, 'index']);
    Route::delete('/credit-debit-notes/{id}',  [CreditDebitNoteController::class, 'destroy']);
});
use App\Http\Controllers\Api\PersonController;

use App\Http\Controllers\Api\LocationController;

Route::middleware('auth:sanctum')->group(function () {
   Route::middleware('legacy.only')->group(function(){
       
Route::get('/locations',      [LocationController::class, 'index']);
Route::get('/location-categories', [LocationController::class, 'categories']);
Route::put('/locations/{id}', [LocationController::class, 'update'])->whereNumber('id');
Route::put('/location-categories/{mtype}/{id}', [LocationController::class, 'updateCategory'])
    ->whereNumber('mtype')->whereNumber('id');
    Route::get   ('/persons',                    [PersonController::class, 'index']);
Route::get   ('/persons/form-data',          [PersonController::class, 'formData']);
   });
// Route::post  ('/persons',                    [PersonController::class, 'store']);
// Route::get   ('/persons/{id}',               [PersonController::class, 'show'])->whereNumber('id');
// Route::put   ('/persons/{id}',               [PersonController::class, 'update'])->whereNumber('id');
// Route::delete('/persons/{id}',               [PersonController::class, 'destroy'])->whereNumber('id');
// Route::post  ('/persons/{id}/toggle-status', [PersonController::class, 'toggleStatus'])->whereNumber('id');

});

Route::fallback(function () {
    return response()->json([
        'status'  => false,
        'message' => 'Not found',
    ], 404);
});

use App\Http\Controllers\Api\DirectChallanController;
Route::middleware(['auth:sanctum'])->prefix('direct-challans')->group(function () {
    Route::get ('/form',                [DirectChallanController::class, 'formData']);
    Route::get ('/next-number',         [DirectChallanController::class, 'nextNumber']);
    Route::get ('/retailers/{id}/location', [DirectChallanController::class, 'retailerLocation'])->whereNumber('id');
    Route::get ('/products/{id}/info',  [DirectChallanController::class, 'productInfo'])->whereNumber('id');
    Route::get ('/{id}',                [DirectChallanController::class, 'show'])->whereNumber('id');
    Route::post('/',                    [DirectChallanController::class, 'store']);
    Route::put ('/{id}',                [DirectChallanController::class, 'update'])->whereNumber('id');
    Route::post('/{id}/cancel',         [DirectChallanController::class, 'cancel'])->whereNumber('id');
});