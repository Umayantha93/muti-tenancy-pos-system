<?php

use App\Http\Controllers\ApplianceTypeController;
use App\Http\Controllers\AttendanceController;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\BalanceSheetController;
use App\Http\Controllers\BayController;
use App\Http\Controllers\BillController;
use App\Http\Controllers\BillItemController;
use App\Http\Controllers\BillPaymentController;
use App\Http\Controllers\BillProfitController;
use App\Http\Controllers\BillRefundController;
use App\Http\Controllers\BillShareController;
use App\Http\Controllers\BillSmsController;
use App\Http\Controllers\BranchController;
use App\Http\Controllers\CashUpController;
use App\Http\Controllers\ClothingController;
use App\Http\Controllers\CommissionController;
use App\Http\Controllers\ContactController;
use App\Http\Controllers\CottageRoomController;
use App\Http\Controllers\CottageStayController;
use App\Http\Controllers\CustomerController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\DeliveryBillingController;
use App\Http\Controllers\DeliveryOrderController;
use App\Http\Controllers\DeliveryYardController;
use App\Http\Controllers\DiscountTypeController;
use App\Http\Controllers\EmployeeController;
use App\Http\Controllers\EmployeeLeaveController;
use App\Http\Controllers\EmployeeTargetController;
use App\Http\Controllers\ExpenseController;
use App\Http\Controllers\FinanceReportController;
use App\Http\Controllers\JobAlertController;
use App\Http\Controllers\JobBoardController;
use App\Http\Controllers\JobBookingController;
use App\Http\Controllers\JobPhotoController;
use App\Http\Controllers\JobProgressController;
use App\Http\Controllers\JobVideoController;
use App\Http\Controllers\LaborCatalogController;
use App\Http\Controllers\LocaleController;
use App\Http\Controllers\MeController;
use App\Http\Controllers\OweInReportController;
use App\Http\Controllers\PartCategoryController;
use App\Http\Controllers\PartController;
use App\Http\Controllers\PartSaleController;
use App\Http\Controllers\PartSerialController;
use App\Http\Controllers\PayrollController;
use App\Http\Controllers\PhotoBookingController;
use App\Http\Controllers\PhotoPackageController;
use App\Http\Controllers\ProductController;
use App\Http\Controllers\ReportController;
use App\Http\Controllers\RetailSaleController;
use App\Http\Controllers\ServiceAddonController;
use App\Http\Controllers\SoldInventoryReportController;
use App\Http\Controllers\ServiceOpsReportController;
use App\Http\Controllers\ServiceReminderController;
use App\Http\Controllers\ServiceVehicleClassController;
use App\Http\Controllers\StationConsumableController;
use App\Http\Controllers\StockReceiptController;
use App\Http\Controllers\StockTransferController;
use App\Http\Controllers\SuperAdminBillController;
use App\Http\Controllers\SuperAdminBranchController;
use App\Http\Controllers\SuperAdminIncomeController;
use App\Http\Controllers\SuperAdminNotificationController;
use App\Http\Controllers\SuperAdminInventoryController;
use App\Http\Controllers\SuperAdminTenantController;
use App\Http\Controllers\SuperAdminUserController;
use App\Http\Controllers\SupplierController;
use App\Http\Controllers\TenantProfileController;
use App\Http\Controllers\TenantStaffController;
use App\Http\Controllers\VehicleController;
use App\Http\Controllers\WarrantyController;
use App\Http\Controllers\WholesaleController;
use App\Http\Controllers\WorkShiftController;
use App\Support\SessionPayload;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

Route::post('/auth/login', [AuthController::class, 'login'])->middleware('throttle:10,1');
Route::get('/auth/branding', [AuthController::class, 'branding'])->middleware('throttle:30,1');
Route::get('/translations', [LocaleController::class, 'show'])->middleware('throttle:60,1');
Route::post('/attendance/ingest', [AttendanceController::class, 'ingest'])->middleware('throttle:120,1');
Route::post('/contact', [ContactController::class, 'store'])->middleware('throttle:5,1');
Route::get('/bills/shared/{token}/progress', [JobProgressController::class, 'shared'])->middleware('throttle:60,1');
Route::get('/bills/shared/{token}/progress-photos/{progressPhoto}/file', [JobProgressController::class, 'sharedPhoto'])->middleware('throttle:60,1');
Route::get('/bills/shared/{token}', [BillShareController::class, 'show'])->middleware('throttle:60,1');
Route::get('/bills/shared/{token}/photos/{photo}/file', [BillShareController::class, 'photo'])->middleware('throttle:60,1');
Route::get('/bills/shared/{token}/videos/{video}/file', [BillShareController::class, 'video'])->middleware('throttle:60,1');

Route::middleware(['auth:sanctum', 'user.active', 'tenant.active', 'branch.context'])->group(function () {
    Route::get('/user', fn (Request $request) => SessionPayload::for($request->user()));
    Route::post('/auth/logout', [AuthController::class, 'logout']);
    Route::put('/locale', [LocaleController::class, 'update']);

    Route::prefix('super-admin')->middleware('role:super_admin')->group(function () {
        Route::get('/dashboard', [SuperAdminTenantController::class, 'dashboard']);
        Route::get('/notifications', [SuperAdminNotificationController::class, 'index']);
        Route::post('/notifications/{contactMessage}/open', [SuperAdminNotificationController::class, 'open']);
        Route::get('/me', [SuperAdminUserController::class, 'me']);
        Route::put('/me', [SuperAdminUserController::class, 'updateMe']);
        Route::get('/income', SuperAdminIncomeController::class);
        Route::get('/feature-catalog', [SuperAdminTenantController::class, 'catalog']);
        Route::apiResource('tenants', SuperAdminTenantController::class);
        Route::post('/tenants/{tenant}', [SuperAdminTenantController::class, 'update']);
        Route::post('/tenants/{tenant}/activate', [SuperAdminTenantController::class, 'activate']);
        Route::post('/tenants/{tenant}/deactivate', [SuperAdminTenantController::class, 'deactivate']);
        Route::post('/tenants/{tenant}/demo', [SuperAdminTenantController::class, 'grantDemo']);
        Route::post('/tenants/{tenant}/reset-bill-numbers', [SuperAdminTenantController::class, 'resetBillNumbers']);
        Route::get('/tenants/{tenant}/features', [SuperAdminTenantController::class, 'features']);
        Route::put('/tenants/{tenant}/features', [SuperAdminTenantController::class, 'updateFeatures']);
        Route::get('/tenants/{tenant}/users', [SuperAdminTenantController::class, 'users']);
        Route::post('/tenants/{tenant}/users', [SuperAdminTenantController::class, 'storeUser']);
        Route::get('/tenants/{tenant}/branches', [SuperAdminBranchController::class, 'index']);
        Route::post('/tenants/{tenant}/branches', [SuperAdminBranchController::class, 'store']);
        Route::put('/tenants/{tenant}/branches/{branch}', [SuperAdminBranchController::class, 'update']);
        Route::post('/tenants/{tenant}/branches/{branch}/deactivate', [SuperAdminBranchController::class, 'deactivate']);
        Route::post('/tenants/{tenant}/branches/{branch}/activate', [SuperAdminBranchController::class, 'activate']);
        Route::put('/tenants/{tenant}/dual-financial-view', [SuperAdminTenantController::class, 'updateDualFinancialView']);
        Route::get('/tenants/{tenant}/fee-payments', [SuperAdminTenantController::class, 'feePayments']);
        Route::put('/tenants/{tenant}/fee-payments/{year}/{month}', [SuperAdminTenantController::class, 'updateFeePayment']);
        Route::put('/tenants/{tenant}/fee-banner', [SuperAdminTenantController::class, 'updateFeeBanner']);
        Route::get('/tenants/{tenant}/setup-fee-payments', [SuperAdminTenantController::class, 'setupFeePayments']);
        Route::post('/tenants/{tenant}/setup-fee-payments', [SuperAdminTenantController::class, 'storeSetupFeePayment']);
        Route::delete('/tenants/{tenant}/setup-fee-payments/{setupFeePayment}', [SuperAdminTenantController::class, 'destroySetupFeePayment']);
        Route::get('/tenants/{tenant}/bills', [SuperAdminBillController::class, 'index']);
        Route::get('/tenants/{tenant}/parts', [SuperAdminBillController::class, 'parts']);
        Route::get('/tenants/{tenant}/inventory/parts', [SuperAdminInventoryController::class, 'indexParts']);
        Route::put('/tenants/{tenant}/inventory/parts/{part}', [SuperAdminInventoryController::class, 'updatePart']);
        Route::get('/tenants/{tenant}/inventory/products', [SuperAdminInventoryController::class, 'indexProducts']);
        Route::put('/tenants/{tenant}/inventory/products/{product}', [SuperAdminInventoryController::class, 'updateProduct']);
        Route::get('/tenants/{tenant}/bills/{bill}', [SuperAdminBillController::class, 'show']);
        Route::put('/tenants/{tenant}/bills/{bill}', [SuperAdminBillController::class, 'update']);
        Route::post('/tenants/{tenant}/bills/{bill}/reopen', [SuperAdminBillController::class, 'reopen']);
        Route::post('/tenants/{tenant}/bills/{bill}/close', [SuperAdminBillController::class, 'close']);
        Route::delete('/tenants/{tenant}/bills/{bill}', [SuperAdminBillController::class, 'destroy']);
        Route::post('/tenants/{tenant}/bills/{bill}/items', [SuperAdminBillController::class, 'storeItem']);
        Route::put('/tenants/{tenant}/bills/{bill}/items/{item}', [SuperAdminBillController::class, 'updateItem']);
        Route::delete('/tenants/{tenant}/bills/{bill}/items/{item}', [SuperAdminBillController::class, 'destroyItem']);
        Route::post('/tenants/{tenant}/bills/{bill}/payments', [SuperAdminBillController::class, 'storePayment']);
        Route::delete('/tenants/{tenant}/bills/{bill}/payments/{payment}', [SuperAdminBillController::class, 'destroyPayment']);
        Route::post('/users/{user}/activate', [SuperAdminUserController::class, 'activate']);
        Route::post('/users/{user}/deactivate', [SuperAdminUserController::class, 'deactivate']);
        Route::delete('/users/{user}', [SuperAdminUserController::class, 'destroy']);
    });

    Route::middleware('role:business_owner,staff,sales_ref')->middleware('block.secondary.writes')->group(function () {
        Route::get('/dashboard', DashboardController::class);

        Route::middleware('feature:admit_vehicle,admit_site')->group(function () {
            Route::apiResource('vehicles', VehicleController::class)->except('destroy');
        });

        Route::middleware('feature:customers,admit_vehicle,photo_bookings,retail_pos,cottage_stays')->group(function () {
            Route::get('/customers/outstanding', [CustomerController::class, 'outstanding']);
            Route::get('/customers/outstanding/pdf', [\App\Http\Controllers\WholesaleTradeController::class, 'outstandingPdf']);
            Route::get('/customers/{customer}/statement', [CustomerController::class, 'statement']);
            Route::get('/customers/{customer}/statement/pdf', [CustomerController::class, 'statementPdf']);
            Route::get('/customers/{customer}/last-prices', [CustomerController::class, 'lastPrices']);
            Route::apiResource('customers', CustomerController::class)->except('destroy');
        });

        Route::middleware('feature:admit_vehicle,billing')->group(function () {
            Route::post('/bills', [BillController::class, 'store']);
            Route::post('/bills/from-vehicle', [BillController::class, 'storeFromVehicle']);
        });

        Route::middleware('feature:billing')->group(function () {
            Route::get('/job-alerts', [JobAlertController::class, 'index']);
            Route::post('/job-alerts/read-all', [JobAlertController::class, 'readAll']);
            Route::post('/job-alerts/{jobCardAlert}/read', [JobAlertController::class, 'read']);
            Route::apiResource('bills', BillController::class)->only(['index', 'show', 'update']);
            Route::post('/bills/instant', [BillController::class, 'storeInstant']);
            Route::post('/bills/quick', [BillController::class, 'storeQuick']);
            Route::post('/bills/{bill}/close', [BillController::class, 'close']);
            Route::put('/bills/{bill}/free', [BillController::class, 'markFree'])->middleware('feature:free_service');
            Route::put('/bills/{bill}/comeback', [BillController::class, 'markComeback'])->middleware('feature:comeback_repair');
            Route::post('/bills/{bill}/owe-in', [BillController::class, 'oweIn']);
            Route::post('/bills/{bill}/move-branch', [BillController::class, 'moveBranch']);
            Route::put('/bills/{bill}/employees', [BillController::class, 'syncEmployees']);
            Route::post('/bills/{bill}/items', [BillItemController::class, 'store']);
            Route::post('/bills/{bill}/items/panel', [BillItemController::class, 'storePanel']);
            Route::put('/bills/{bill}/items/{item}', [BillItemController::class, 'update']);
            Route::delete('/bills/{bill}/items/{item}', [BillItemController::class, 'destroy']);
            Route::post('/bills/{bill}/payments', [BillPaymentController::class, 'store']);
            Route::post('/bills/{bill}/payments/{payment}/clear', [BillPaymentController::class, 'clear']);
            Route::post('/bills/{bill}/payments/{payment}/bounce', [BillPaymentController::class, 'bounce']);
            Route::delete('/bills/{bill}/payments/{payment}', [BillPaymentController::class, 'destroy']);
            Route::get('/bills/{bill}/refunds', [BillRefundController::class, 'index']);
            Route::post('/bills/{bill}/refunds', [BillRefundController::class, 'store']);
            Route::get('/appliance-types', [ApplianceTypeController::class, 'index']);
            Route::post('/appliance-types', [ApplianceTypeController::class, 'store']);
            Route::get('/service-addons', [ServiceAddonController::class, 'index']);
            Route::get('/service-vehicle-classes', [ServiceVehicleClassController::class, 'index']);
            Route::get('/discount-types', [DiscountTypeController::class, 'index']);
            Route::get('/labor-catalog', [LaborCatalogController::class, 'index']);
            Route::post('/service-addons', [ServiceAddonController::class, 'store']);
            Route::put('/service-addons/{addon}', [ServiceAddonController::class, 'update']);
            Route::delete('/service-addons/{addon}', [ServiceAddonController::class, 'destroy']);
            Route::put('/service-addons/{addon}/vehicle-classes/{service_vehicle_class}', [ServiceAddonController::class, 'saveVehicleSetting']);
            Route::post('/service-vehicle-classes', [ServiceVehicleClassController::class, 'store']);
            Route::put('/service-vehicle-classes/{service_vehicle_class}', [ServiceVehicleClassController::class, 'update']);
            Route::delete('/service-vehicle-classes/{service_vehicle_class}', [ServiceVehicleClassController::class, 'destroy']);
            Route::post('/discount-types', [DiscountTypeController::class, 'store']);
            Route::put('/discount-types/{discount_type}', [DiscountTypeController::class, 'update']);
            Route::delete('/discount-types/{discount_type}', [DiscountTypeController::class, 'destroy']);
            Route::post('/labor-categories', [LaborCatalogController::class, 'storeCategory']);
            Route::put('/labor-categories/{labor_category}', [LaborCatalogController::class, 'updateCategory']);
            Route::delete('/labor-categories/{labor_category}', [LaborCatalogController::class, 'destroyCategory']);
            Route::post('/labor-categories/{labor_category}/items', [LaborCatalogController::class, 'storeItem']);
            Route::put('/labor-items/{labor_item}', [LaborCatalogController::class, 'updateItem']);
            Route::delete('/labor-items/{labor_item}', [LaborCatalogController::class, 'destroyItem']);
            Route::post('/bills/{bill}/commissions/{employee}', [BillController::class, 'deductCommission'])->middleware('feature:job_commissions');
        });

        Route::post('/bills/{bill}/send-sms', BillSmsController::class)->middleware('feature:bill_sms');
        Route::middleware('feature:job_bookings')->group(function () {
            Route::get('/bays', [BayController::class, 'index']);
            Route::post('/bays', [BayController::class, 'store']);
            Route::put('/bays/{bay}', [BayController::class, 'update']);
            Route::delete('/bays/{bay}', [BayController::class, 'destroy']);
            Route::get('/job-bookings', [JobBookingController::class, 'index']);
            Route::post('/job-bookings', [JobBookingController::class, 'store']);
            Route::put('/job-bookings/{job_booking}', [JobBookingController::class, 'update']);
            Route::delete('/job-bookings/{job_booking}', [JobBookingController::class, 'destroy']);
            Route::post('/job-bookings/{job_booking}/open-job', [JobBookingController::class, 'openJob']);
        });
        Route::middleware('feature:job_board')->group(function () {
            Route::get('/job-board', [JobBoardController::class, 'index']);
            Route::put('/bills/{bill}/floor-status', [JobBoardController::class, 'update']);
        });
        Route::middleware('feature:service_reminders')->group(function () {
            Route::get('/service-reminders', [ServiceReminderController::class, 'index']);
            Route::post('/service-reminders/{bill}/send', [ServiceReminderController::class, 'send']);
        });
        Route::middleware('feature:job_videos')->group(function () {
            Route::get('/bills/{bill}/videos', [JobVideoController::class, 'index']);
            Route::post('/bills/{bill}/videos', [JobVideoController::class, 'store']);
            Route::get('/bills/{bill}/videos/{video}/file', [JobVideoController::class, 'file']);
            Route::delete('/bills/{bill}/videos/{video}', [JobVideoController::class, 'destroy']);
        });
        Route::middleware('feature:job_progress')->group(function () {
            Route::get('/bills/{bill}/progress', [JobProgressController::class, 'show']);
            Route::put('/bills/{bill}/progress', [JobProgressController::class, 'update']);
            Route::post('/bills/{bill}/progress/photos', [JobProgressController::class, 'storePhoto']);
            Route::delete('/bills/{bill}/progress/photos/{progressPhoto}', [JobProgressController::class, 'destroyPhoto']);
        });
        Route::middleware('feature:job_photos,admit_photos')->group(function () {
            Route::get('/bills/{bill}/photos', [JobPhotoController::class, 'index']);
            Route::post('/bills/{bill}/photos', [JobPhotoController::class, 'store']);
            Route::get('/bills/{bill}/photos/{photo}/file', [JobPhotoController::class, 'file']);
            Route::delete('/bills/{bill}/photos/{photo}', [JobPhotoController::class, 'destroy']);
        });

        Route::get('/parts', [PartController::class, 'index'])->middleware('feature:parts_inventory,billing');

        Route::middleware('feature:warranties')->group(function () {
            Route::get('/warranties', [WarrantyController::class, 'index']);
            Route::put('/bills/{bill}/warranty', [WarrantyController::class, 'updateBill']);
            Route::put('/bills/{bill}/items/{item}/warranty', [WarrantyController::class, 'update']);
        });

        Route::middleware('feature:parts_inventory')->group(function () {
            Route::get('/part-categories', [PartCategoryController::class, 'index']);
            Route::post('/part-categories', [PartCategoryController::class, 'store']);
            Route::post('/part-categories/{part_category}/subcategories', [PartCategoryController::class, 'storeSubcategory']);
            Route::post('/parts/restock/bulk', [PartController::class, 'restockBulk']);
            Route::post('/parts', [PartController::class, 'store']);
            Route::get('/parts/import/template', [PartController::class, 'importTemplate']);
            Route::post('/parts/import', [PartController::class, 'import']);
            Route::get('/stock-receipts/report', [StockReceiptController::class, 'report']);
            Route::get('/stock-receipts', [StockReceiptController::class, 'index']);
            Route::put('/stock-receipts/{stock_receipt}', [StockReceiptController::class, 'update']);
            Route::get('/parts/{part}', [PartController::class, 'show']);
            Route::post('/parts/{part}/restock', [PartController::class, 'restock']);
            Route::post('/parts/{part}/ensure-barcode', [PartController::class, 'ensureBarcode']);
            Route::put('/parts/{part}', [PartController::class, 'update']);
            Route::post('/parts/{part}', [PartController::class, 'update']);
            Route::delete('/parts/{part}', [PartController::class, 'destroy']);
            Route::post('/parts/{part}/image', [PartController::class, 'image']);
            Route::get('/part-sales', [PartSaleController::class, 'index']);
            Route::post('/part-sales', [PartSaleController::class, 'store']);
            Route::get('/part-sales/{sale}', [PartSaleController::class, 'show']);
        });

        Route::middleware('feature:serial_inventory')->group(function () {
            Route::get('/serials', [PartSerialController::class, 'index']);
            Route::get('/serials/lookup', [PartSerialController::class, 'lookup']);
            Route::post('/parts/{part}/serials', [PartSerialController::class, 'store']);
        });

        Route::middleware('feature:photo_packages')->group(function () {
            Route::get('/photo-packages', [PhotoPackageController::class, 'index']);
            Route::post('/photo-packages', [PhotoPackageController::class, 'store']);
            Route::put('/photo-packages/{package}', [PhotoPackageController::class, 'update']);
            Route::delete('/photo-packages/{package}', [PhotoPackageController::class, 'destroy']);
        });

        Route::middleware('feature:photo_bookings')->group(function () {
            Route::get('/photo-bookings', [PhotoBookingController::class, 'index']);
            Route::post('/photo-bookings', [PhotoBookingController::class, 'store']);
            Route::get('/photo-bookings/{booking}', [PhotoBookingController::class, 'show']);
            Route::put('/photo-bookings/{booking}', [PhotoBookingController::class, 'update']);
        });

        Route::middleware('feature:product_catalog')->group(function () {
            Route::get('/product-categories', [PartCategoryController::class, 'index']);
            Route::post('/product-categories', [PartCategoryController::class, 'store']);
            Route::post('/product-categories/{part_category}/subcategories', [PartCategoryController::class, 'storeSubcategory']);
            Route::get('/products/size-stock', [ProductController::class, 'sizeStock']);
            Route::get('/products/import/template', [ProductController::class, 'importTemplate']);
            Route::post('/products/import', [ProductController::class, 'import']);
            Route::post('/products/restock/bulk', [ProductController::class, 'restockBulk']);
            Route::get('/products/stock-receipts', [StockReceiptController::class, 'products']);
            Route::get('/products', [ProductController::class, 'index']);
            Route::post('/products', [ProductController::class, 'store']);
            Route::get('/products/{product}', [ProductController::class, 'show']);
            Route::put('/products/{product}', [ProductController::class, 'update']);
            Route::post('/products/{product}', [ProductController::class, 'update']);
            Route::post('/products/{product}/image', [ProductController::class, 'image']);
            Route::delete('/products/{product}', [ProductController::class, 'destroy']);
            Route::post('/products/{product}/restock', [ProductController::class, 'restock']);
        });

        Route::middleware('feature:retail_pos')->group(function () {
            Route::get('/retail-sales', [RetailSaleController::class, 'index']);
            Route::post('/retail-sales', [RetailSaleController::class, 'store']);
            Route::get('/retail-sales/{sale}', [RetailSaleController::class, 'show']);
            Route::get('/clothing/insights', [ClothingController::class, 'insights']);
        });

        Route::middleware('feature:customer_display')->group(function () {
            Route::get('/clothing/display', [ClothingController::class, 'showDisplay']);
            Route::put('/clothing/display', [ClothingController::class, 'updateDisplay']);
        });

        Route::middleware('feature:delivery_orders')->group(function () {
            Route::get('/delivery/today', [DeliveryOrderController::class, 'today']);
            Route::get('/delivery/orders', [DeliveryOrderController::class, 'index']);
            Route::post('/delivery/orders', [DeliveryOrderController::class, 'store']);
            Route::get('/delivery/orders/{order}', [DeliveryOrderController::class, 'show']);
            Route::put('/delivery/orders/{order}', [DeliveryOrderController::class, 'update']);
            Route::post('/delivery/orders/{order}/status', [DeliveryOrderController::class, 'status']);
            Route::post('/delivery/orders/{order}/start', [DeliveryOrderController::class, 'start']);
            Route::post('/delivery/orders/{order}/stop', [DeliveryOrderController::class, 'stop']);
            Route::post('/delivery/orders/{order}/complete', [DeliveryOrderController::class, 'complete']);
            Route::post('/delivery/orders/{order}/payments', [DeliveryOrderController::class, 'pay']);
            Route::get('/delivery/driver-pay', [DeliveryOrderController::class, 'driverPay']);
            Route::put('/delivery/driver-pay', [DeliveryOrderController::class, 'saveDriverRate']);
            Route::get('/delivery/billing', [DeliveryBillingController::class, 'index']);
            Route::get('/delivery/billing/{customer}', [DeliveryBillingController::class, 'show']);
            Route::post('/delivery/billing/{customer}', [DeliveryBillingController::class, 'store']);
            Route::get('/delivery/billing/{customer}/lorries/{lorry}', [DeliveryBillingController::class, 'showLorry']);
            Route::post('/delivery/billing/{customer}/lorries/{lorry}', [DeliveryBillingController::class, 'storeLorry']);
        });

        Route::middleware('feature:delivery_lorries')->group(function () {
            Route::get('/delivery/lorries', [DeliveryYardController::class, 'lorries']);
            Route::post('/delivery/lorries', [DeliveryYardController::class, 'storeLorry']);
            Route::put('/delivery/lorries/{lorry}', [DeliveryYardController::class, 'updateLorry']);
        });

        Route::middleware('feature:delivery_rates')->group(function () {
            Route::get('/delivery/rates', [DeliveryYardController::class, 'rates']);
            Route::put('/delivery/rates/{band}', [DeliveryYardController::class, 'updateRate']);
        });

        Route::middleware('feature:cottage_rooms')->group(function () {
            Route::get('/cottage-rooms', [CottageRoomController::class, 'index']);
            Route::post('/cottage-rooms', [CottageRoomController::class, 'store']);
            Route::put('/cottage-rooms/{room}', [CottageRoomController::class, 'update']);
            Route::delete('/cottage-rooms/{room}', [CottageRoomController::class, 'destroy']);
        });

        Route::middleware('feature:cottage_stays')->group(function () {
            Route::get('/cottage-stays', [CottageStayController::class, 'index']);
            Route::get('/cottage-stays/calendar', [CottageStayController::class, 'calendar']);
            Route::post('/cottage-stays', [CottageStayController::class, 'store']);
            Route::get('/cottage-stays/{stay}', [CottageStayController::class, 'show']);
            Route::put('/cottage-stays/{stay}', [CottageStayController::class, 'update']);
        });

        Route::get('/me', [MeController::class, 'show']);
        Route::put('/me', [MeController::class, 'update']);
        Route::put('/me/password', [MeController::class, 'updatePassword']);
        Route::post('/me/active-branch', [BranchController::class, 'activate']);
        Route::get('/me/leaves', [MeController::class, 'leaves']);
        Route::post('/me/leaves', [MeController::class, 'applyLeave']);
        Route::get('/me/shifts', [MeController::class, 'shifts']);

        Route::get('/branches', [BranchController::class, 'index']);
        Route::get('/branches/{branch}', [BranchController::class, 'summary']);
        Route::put('/branches/{branch}', [BranchController::class, 'update']);
        Route::get('/stock-transfers', [StockTransferController::class, 'index']);
        Route::get('/stock-transfers/{stock_transfer}', [StockTransferController::class, 'show']);
        Route::post('/stock-transfers', [StockTransferController::class, 'store'])->middleware('role:business_owner');
        Route::post('/stock-transfers/{stock_transfer}/receive', [StockTransferController::class, 'receive']);
        Route::delete('/stock-transfers/{stock_transfer}', [StockTransferController::class, 'destroy'])->middleware('role:business_owner');

        Route::get('/wholesale/reorder', [WholesaleController::class, 'reorder'])->middleware('feature:parts_inventory');
        Route::get('/wholesale/sales-refs', [\App\Http\Controllers\WholesaleTradeController::class, 'salesRefs']);
        Route::put('/wholesale/bills/{bill}/delivery-date', [\App\Http\Controllers\WholesaleTradeController::class, 'updateDeliveryDate'])->middleware('feature:billing');
        Route::post('/wholesale/bills/{bill}/approve', [\App\Http\Controllers\WholesaleTradeController::class, 'approve'])->middleware('feature:billing');
        Route::post('/wholesale/bills/{bill}/reject', [\App\Http\Controllers\WholesaleTradeController::class, 'reject'])->middleware('feature:billing');
        Route::post('/wholesale/bills/{bill}/resubmit', [\App\Http\Controllers\WholesaleTradeController::class, 'resubmit'])->middleware('feature:billing');
        Route::post('/wholesale/bills/{bill}/returns', [\App\Http\Controllers\WholesaleTradeController::class, 'storeReturn'])->middleware('feature:billing');
        Route::get('/wholesale/returns/{returnInvoice}', [\App\Http\Controllers\WholesaleTradeController::class, 'showReturn'])->middleware('feature:billing');
        Route::get('/wholesale/targets', [\App\Http\Controllers\WholesaleTradeController::class, 'targets'])->middleware('feature:billing');
        Route::get('/wholesale/targets/details', [\App\Http\Controllers\WholesaleTradeController::class, 'targetDetails'])->middleware('feature:billing');
        Route::post('/wholesale/targets', [\App\Http\Controllers\WholesaleTradeController::class, 'storeTarget'])->middleware(['feature:billing', 'role:business_owner']);
        Route::delete('/wholesale/targets/{target}', [\App\Http\Controllers\WholesaleTradeController::class, 'destroyTarget'])->middleware(['feature:billing', 'role:business_owner']);
        Route::get('/wholesale/salaries', [\App\Http\Controllers\WholesaleSalaryController::class, 'index'])->middleware('feature:employees_management');
        Route::put('/wholesale/salaries', [\App\Http\Controllers\WholesaleSalaryController::class, 'save'])->middleware(['feature:employees_management', 'role:business_owner']);
        Route::post('/wholesale/salaries/pay', [\App\Http\Controllers\WholesaleSalaryController::class, 'pay'])->middleware(['feature:employees_management', 'role:business_owner']);
        Route::middleware('role:business_owner')->group(function () {
            Route::get('/wholesale/partners', [WholesaleController::class, 'partners']);
            Route::put('/wholesale/partners', [WholesaleController::class, 'syncPartners']);
            Route::get('/wholesale/profit', [WholesaleController::class, 'profit']);
        });

        Route::prefix('tenant')->middleware('role:business_owner')->group(function () {
            Route::get('/profile', [TenantProfileController::class, 'show']);
            Route::post('/profile', [TenantProfileController::class, 'update']);
            Route::get('/staff', [TenantStaffController::class, 'index']);
            Route::post('/staff', [TenantStaffController::class, 'store']);
            Route::get('/staff/{user}/permissions', [TenantStaffController::class, 'permissions']);
            Route::put('/staff/{user}/permissions', [TenantStaffController::class, 'updatePermissions']);
            Route::post('/staff/{user}/deactivate', [TenantStaffController::class, 'deactivate']);
            Route::post('/staff/{user}/activate', [TenantStaffController::class, 'activate']);
        });

        Route::middleware('role:business_owner')->group(function () {
            Route::delete('/customers/{customer}', [CustomerController::class, 'destroy'])->middleware('feature:customers,admit_vehicle,photo_bookings,retail_pos,cottage_stays');
            Route::delete('/vehicles/{vehicle}', [VehicleController::class, 'destroy'])->middleware('feature:admit_vehicle,admit_site');
        });

        Route::get('/employees/options', [EmployeeController::class, 'options'])
            ->middleware('feature:admit_vehicle,employees_management,attendance,billing');
        Route::middleware('feature:employees_management,attendance')->group(function () {
            Route::get('/employees', [EmployeeController::class, 'index']);
            Route::get('/employees/{employee}', [EmployeeController::class, 'show']);
        });
        Route::middleware('feature:employees_management')->group(function () {
            Route::post('/employees', [EmployeeController::class, 'store']);
            Route::put('/employees/{employee}', [EmployeeController::class, 'update']);
            Route::post('/employees/{employee}/activate', [EmployeeController::class, 'activate']);
            Route::post('/employees/{employee}/photo', [EmployeeController::class, 'uploadPhoto']);
            Route::post('/employees/{employee}/license', [EmployeeController::class, 'uploadLicense']);
            Route::delete('/employees/{employee}', [EmployeeController::class, 'destroy']);
        });
        Route::middleware('feature:attendance')->group(function () {
            Route::get('/attendance', [AttendanceController::class, 'index']);
            Route::get('/attendance/pay', [AttendanceController::class, 'paySheet']);
            Route::put('/attendance/pay', [AttendanceController::class, 'savePay']);
            Route::post('/attendance', [AttendanceController::class, 'store']);
            Route::post('/attendance/punch', [AttendanceController::class, 'punch']);
        });
        Route::get('/commissions/month', [CommissionController::class, 'month'])->middleware('feature:job_commissions');
        Route::get('/commissions/month/{employee}', [CommissionController::class, 'days'])->middleware('feature:job_commissions');
        Route::get('/commissions/day', [PayrollController::class, 'commissionBoard'])->middleware('feature:job_commissions');
        Route::middleware('feature:payroll')->group(function () {
            Route::get('/payroll', [PayrollController::class, 'index']);
            Route::get('/payroll/day-wages', [PayrollController::class, 'dayWages']);
            Route::post('/payroll/day-wages', [PayrollController::class, 'payDayWage']);
            Route::get('/payroll/{payroll}', [PayrollController::class, 'show']);
            Route::post('/payroll/generate', [PayrollController::class, 'generate']);
        });
        Route::middleware('feature:reports')->group(function () {
            Route::get('/reports', [ReportController::class, 'show']);
        });
        Route::middleware('feature:service_ops_report')->group(function () {
            Route::get('/reports/service-ops', [ServiceOpsReportController::class, 'show']);
        });
        Route::middleware('feature:sold_inventory_report')->group(function () {
            Route::get('/reports/sold-inventory', [SoldInventoryReportController::class, 'show']);
            Route::get('/reports/sold-inventory/export', [SoldInventoryReportController::class, 'export']);
        });
        Route::middleware(['role:business_owner', 'feature:station_consumables'])->group(function () {
            Route::get('/station-consumables', [StationConsumableController::class, 'index']);
            Route::post('/station-consumables', [StationConsumableController::class, 'store']);
            Route::post('/station-consumables/{stock_issue}/close', [StationConsumableController::class, 'close']);
            Route::delete('/station-consumables/{stock_issue}', [StationConsumableController::class, 'destroy']);
        });
        Route::middleware('feature:suppliers')->group(function () {
            Route::get('/suppliers', [SupplierController::class, 'index']);
            Route::get('/suppliers/{supplier}', [SupplierController::class, 'show']);
            Route::post('/suppliers', [SupplierController::class, 'store']);
            Route::put('/suppliers/{supplier}', [SupplierController::class, 'update']);
            Route::delete('/suppliers/{supplier}', [SupplierController::class, 'destroy']);
        });
        Route::middleware('feature:employees_management')->group(function () {
            Route::get('/work-shifts', [WorkShiftController::class, 'index']);
            Route::post('/work-shifts', [WorkShiftController::class, 'store']);
            Route::put('/work-shifts/{work_shift}', [WorkShiftController::class, 'update']);
            Route::delete('/work-shifts/{work_shift}', [WorkShiftController::class, 'destroy']);
            Route::get('/shift-assignments', [WorkShiftController::class, 'assignments']);
            Route::post('/shift-assignments', [WorkShiftController::class, 'assign']);
            Route::delete('/shift-assignments/{assignment}', [WorkShiftController::class, 'destroyAssignment']);
            Route::get('/employee-leaves', [EmployeeLeaveController::class, 'index']);
            Route::post('/employee-leaves', [EmployeeLeaveController::class, 'store']);
            Route::post('/employee-leaves/{leave}/approve', [EmployeeLeaveController::class, 'approve']);
            Route::post('/employee-leaves/{leave}/reject', [EmployeeLeaveController::class, 'reject']);
            Route::delete('/employee-leaves/{leave}', [EmployeeLeaveController::class, 'destroy']);
            Route::get('/employee-targets', [EmployeeTargetController::class, 'index']);
            Route::post('/employee-targets', [EmployeeTargetController::class, 'store']);
            Route::put('/employee-targets/{target}', [EmployeeTargetController::class, 'update']);
            Route::post('/employee-targets/{target}/progress', [EmployeeTargetController::class, 'logProgress']);
            Route::delete('/employee-targets/{target}', [EmployeeTargetController::class, 'destroy']);
        });
        Route::middleware('feature:bill_profits')->group(function () {
            Route::get('/bill-profits', [BillProfitController::class, 'index']);
            Route::get('/bill-profits/{bill}', [BillProfitController::class, 'show']);
        });
        Route::middleware('feature:cash_up')->group(function () {
            Route::get('/cash-up', [CashUpController::class, 'show']);
            Route::post('/cash-up', [CashUpController::class, 'store']);
        });
        Route::middleware('feature:balance_sheet')->group(function () {
            Route::get('/expenses/cheques/due', [ExpenseController::class, 'dueCheques']);
            Route::post('/expenses/{expense}/cheques', [ExpenseController::class, 'issueCheque']);
            Route::post('/expenses/cheques/{cheque}/clear', [ExpenseController::class, 'clearCheque']);
            Route::post('/expenses/cheques/{cheque}/bounce', [ExpenseController::class, 'bounceCheque']);
            Route::apiResource('expenses', ExpenseController::class)->except('show');
            Route::post('/expenses/{expense}/settle', [ExpenseController::class, 'settle']);
            Route::get('/balance-sheet', BalanceSheetController::class);
            Route::get('/balance-sheet/export', FinanceReportController::class)->middleware('feature:finance_report_export');
            Route::get('/finance/owe-in', [OweInReportController::class, 'index'])->middleware('feature:owe_in_register');
            Route::get('/finance/owe-in/pdf', [OweInReportController::class, 'pdf'])->middleware('feature:owe_in_register');
        });
    });
});
