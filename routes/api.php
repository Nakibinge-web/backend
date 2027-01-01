<?php

use Illuminate\Support\Facades\Route;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\TenantController;
use App\Http\Controllers\UserController;
use App\Http\Controllers\CategoryController;
use App\Http\Controllers\SupplierController;
use App\Http\Controllers\CustomerController;
use App\Http\Controllers\ProductController;
use App\Http\Controllers\SaleController;
use App\Http\Controllers\PurchaseController;
use App\Http\Controllers\StockMovementController;

use App\Http\Controllers\RoleController;
use App\Http\Controllers\PermissionController;
use App\Http\Controllers\InvoiceController;
use App\Http\Controllers\QuotationController;
use App\Http\Controllers\ContactController;
use App\Http\Controllers\MomoPaymentController;
use App\Http\Controllers\NexumPayController;

// Public routes — no token required
Route::post('/login', [AuthController::class, 'login']);
Route::post('/register', [AuthController::class, 'register'])
    ->middleware('throttle:auth-register')
    ->name('api.register');
Route::post('/contact', [ContactController::class, 'submit'])
    ->middleware('throttle:contact');

// Public tenant branding & product media assets — works without storage symlink & on ephemeral production hosts
Route::middleware('throttle:media')->group(function () {
    Route::get('/media/tenants/{tenant}/{type}', [\App\Http\Controllers\SettingsController::class, 'serveTenantMedia'])
        ->whereIn('type', ['logo', 'signature']);
    Route::get('/media/products/{productId}', [\App\Http\Controllers\ProductController::class, 'serveProductMedia'])
        ->whereNumber('productId');
    Route::get('/media/public/{path}', [\App\Http\Controllers\SettingsController::class, 'servePublicMedia'])
        ->where('path', '(logos|signatures|products)/[A-Za-z0-9._-]+');
});

// Owner Forgot Password (Multi-step OTP flow with Tenant Isolation)
Route::prefix('forgot-password')->middleware('throttle:auth-otp')->group(function () {
    Route::post('/send-otp', [AuthController::class, 'sendForgotPasswordOtp']);
    Route::post('/verify-otp', [AuthController::class, 'verifyForgotPasswordOtp']);
    Route::post('/reset-password', [AuthController::class, 'resetForgotPassword']);
});

// NexumPay Payment Gateway routes (Subscription & Mobile Money Collections)
// All customer payment endpoints require an authenticated user session; only
// server-to-server gateway callbacks (/webhook) remain public.
Route::prefix('nexumpay')->group(function () {
    Route::middleware(['auth:sanctum', 'tenant'])->group(function () {
        Route::middleware('throttle:payments-status')->group(function () {
            Route::get('/plans', [NexumPayController::class, 'plans']);
            Route::get('/config-check', [NexumPayController::class, 'configCheck']);
            Route::get('/status/{reference}', [NexumPayController::class, 'status']);
        });
        Route::middleware('throttle:payments-initiate')->group(function () {
            Route::post('/initiate', [NexumPayController::class, 'initiate']);
            Route::post('/fail/{reference}', [NexumPayController::class, 'markFailed']);
            Route::post('/simulate/{reference}', [NexumPayController::class, 'simulate']);
        });
    });
    Route::post('/webhook', [NexumPayController::class, 'webhook'])
        ->middleware('throttle:payments-webhook');
});

// MTN MoMo Direct Payment Gateway routes (authenticated user actions; public gateway webhook)
Route::prefix('momo')->group(function () {
    Route::middleware(['auth:sanctum', 'tenant'])->group(function () {
        Route::middleware('throttle:payments-status')->group(function () {
            Route::get('/plans', [MomoPaymentController::class, 'plans']);
            Route::get('/config-check', [MomoPaymentController::class, 'configCheck']);
            Route::get('/status/{referenceId}', [MomoPaymentController::class, 'status']);
        });
        Route::post('/initiate', [MomoPaymentController::class, 'initiate'])
            ->middleware('throttle:payments-initiate');
    });
    Route::post('/webhook', [MomoPaymentController::class, 'webhook'])
        ->middleware('throttle:payments-webhook');
});


// All other routes require a valid Sanctum token + per-user API rate limit + tenant resolution
Route::middleware(['auth:sanctum', 'throttle:api', 'tenant'])->group(function () {

    // Auth
    Route::post('/logout', [AuthController::class, 'logout']);

    // Test
    Route::get('/test', function () {
        return response()->json(['success' => true, 'message' => 'API is working!', 'timestamp' => now()]);
    });

    // Health Check
    Route::get('/health', function () {
        return response()->json([
            'success' => true,
            'message' => 'Inventory & Sales Management API',
            'version' => '1.0.0',
            'status' => 'healthy',
            'timestamp' => now(),
            'endpoints' => [
                'tenants'         => '/api/tenants',
                'users'           => '/api/users',
                'categories'      => '/api/categories',
                'suppliers'       => '/api/suppliers',
                'products'        => '/api/products',
                'sales'           => '/api/sales',
                'purchases'       => '/api/purchases',
                'stock-movements' => '/api/stock-movements',
            ],
        ]);
    });

    // Roles
    Route::prefix('roles')->group(function () {
        Route::get('/', [RoleController::class, 'index']);
        Route::get('/{role}', [RoleController::class, 'show']);

        // Only owners can create, modify, or assign custom roles
        Route::middleware('role:owner')->group(function () {
            Route::post('/', [RoleController::class, 'store']);
            Route::post('/assign', [RoleController::class, 'assign']);
            Route::post('/with-permissions', [RoleController::class, 'storeWithPermissions']);
            Route::delete('/revoke', [RoleController::class, 'revoke']);
            Route::put('/{role}', [RoleController::class, 'update']);
            Route::delete('/{role}', [RoleController::class, 'destroy']);
        });
    });

    // Permissions
    Route::prefix('permissions')->group(function () {
        Route::get('/', [PermissionController::class, 'index']);
        Route::post('/', [PermissionController::class, 'store']);
        Route::post('/assign', [PermissionController::class, 'assign']);
        Route::delete('/revoke', [PermissionController::class, 'revoke']);
        Route::get('/{permission}', [PermissionController::class, 'show']);
        Route::put('/{permission}', [PermissionController::class, 'update']);
        Route::delete('/{permission}', [PermissionController::class, 'destroy']);
    });

    // Tenants
    Route::prefix('tenants')->group(function () {
        Route::get('/', [TenantController::class, 'index']);
        Route::post('/', [TenantController::class, 'store']);
        Route::get('/{tenant}', [TenantController::class, 'show']);
        Route::put('/{tenant}', [TenantController::class, 'update']);
        Route::delete('/{tenant}', [TenantController::class, 'destroy']);
    });

    // Users
    Route::prefix('users')->group(function () {
        Route::get('/',         [UserController::class, 'index']);
        Route::get('/me',       [UserController::class, 'me']);
        Route::get('/by-role',  [UserController::class, 'getUsersByRole']);
        Route::get('/{user}',   [UserController::class, 'show']);

        // Only owners and admins can create, update, or delete users,
        // OR users who have the relevant granular permission.
        // Permission checks are handled inside the controller.
        Route::post('/',          [UserController::class, 'store']);
        Route::put('/{user}',     [UserController::class, 'update']);
        Route::delete('/{user}',  [UserController::class, 'destroy']);

        // Only owners can create users with custom roles or modify custom role permissions
        Route::middleware('role:owner')->group(function () {
            Route::post('/with-custom-role',                    [UserController::class, 'storeWithCustomRole']);
            Route::put('/{user}/custom-role-permissions',       [UserController::class, 'updateCustomRolePermissions']);
            Route::post('/{id}/disable',                        [UserController::class, 'disable']);
            Route::post('/{id}/enable',                         [UserController::class, 'enable']);
        });
    });

    // Categories
    Route::prefix('categories')->group(function () {
        Route::get('/', [CategoryController::class, 'index']);
        Route::post('/', [CategoryController::class, 'store']);
        Route::get('/{category}', [CategoryController::class, 'show']);
        Route::put('/{category}', [CategoryController::class, 'update']);
        Route::delete('/{category}', [CategoryController::class, 'destroy']);
    });

    // Suppliers
    Route::prefix('suppliers')->middleware('module:suppliers')->group(function () {
        Route::get('/', [SupplierController::class, 'index']);
        Route::post('/', [SupplierController::class, 'store']);
        Route::get('/{supplier}', [SupplierController::class, 'show']);
        Route::put('/{supplier}', [SupplierController::class, 'update']);
        Route::delete('/{supplier}', [SupplierController::class, 'destroy']);
    });

    // Customers
    Route::prefix('customers')->middleware('module:customers')->group(function () {
        Route::get('/', [CustomerController::class, 'index']);
        Route::post('/', [CustomerController::class, 'store']);
        Route::get('/{customer}', [CustomerController::class, 'show']);
        Route::put('/{customer}', [CustomerController::class, 'update']);
        Route::delete('/{customer}', [CustomerController::class, 'destroy']);
    });

    // Products
    Route::prefix('products')->group(function () {
        Route::get('/generate-sku', [ProductController::class, 'generateSku']);
        Route::get('/low-stock',    [ProductController::class, 'getLowStock']);
        Route::get('/lookup-code',  [ProductController::class, 'lookupByCode']);
        Route::get('/',             [ProductController::class, 'index']);
        Route::post('/',            [ProductController::class, 'store']);
        Route::post('/bulk',        [ProductController::class, 'bulkStore'])->middleware('throttle:api-writes');
        Route::get('/{product}',    [ProductController::class, 'show']);
        Route::put('/{product}',    [ProductController::class, 'update']);
        Route::delete('/{product}', [ProductController::class, 'destroy']);
    });

    // Sales
    // No route-level role middleware — the SaleController handles all permission
    // checks itself, supporting both built-in roles and custom permission grants
    // (sales.create, sales.view, sales.report).
    Route::prefix('sales')->group(function () {
        // Report routes must be declared before /{sale} wildcard
        Route::get('/daily-report',    [SaleController::class, 'getDailyReport']);
        Route::get('/weekly-report',   [SaleController::class, 'getWeeklyReport']);
        Route::get('/monthly-report',  [SaleController::class, 'getMonthlySalesReport']);
        Route::get('/yearly-report',   [SaleController::class, 'getYearlyReport']);
        Route::get('/revenue-profit',  [SaleController::class, 'getRevenueProfitAnalytics']);

        Route::post('/bulk',   [SaleController::class, 'bulkStore'])->middleware('throttle:api-writes');
        Route::get('/',        [SaleController::class, 'index']);
        Route::post('/',       [SaleController::class, 'store']);
        Route::get('/{sale}',  [SaleController::class, 'show']);
        Route::put('/{sale}',  [SaleController::class, 'update']);
        Route::delete('/{sale}', [SaleController::class, 'destroy']);
    });

    // Purchases
    Route::prefix('purchases')->middleware('module:purchases')->group(function () {
        Route::get('/', [PurchaseController::class, 'index']);
        Route::post('/', [PurchaseController::class, 'store']);
        Route::get('/monthly-report', [PurchaseController::class, 'getMonthlyReport']);
        Route::get('/daily-report',   [PurchaseController::class, 'getDailyReport']);
        Route::get('/{purchase}', [PurchaseController::class, 'show']);
        Route::put('/{purchase}', [PurchaseController::class, 'update']);
        Route::delete('/{purchase}', [PurchaseController::class, 'destroy']);
    });

    // Invoices (custom / proforma invoices stored in DB)
    Route::prefix('invoices')->middleware('module:invoices')->group(function () {
        Route::get('/',             [InvoiceController::class, 'index']);
        Route::post('/',            [InvoiceController::class, 'store']);
        Route::get('/{invoice}',    [InvoiceController::class, 'show']);
        Route::put('/{invoice}',    [InvoiceController::class, 'update']);
        Route::delete('/{invoice}', [InvoiceController::class, 'destroy']);
    });

    // Quotations (price estimates / quotes stored in DB)
    Route::prefix('quotations')->middleware('module:quotations,invoices')->group(function () {
        Route::get('/',                     [QuotationController::class, 'index']);
        Route::post('/',                    [QuotationController::class, 'store']);
        Route::get('/{quotation}',          [QuotationController::class, 'show']);
        Route::put('/{quotation}',          [QuotationController::class, 'update']);
        Route::patch('/{quotation}/status', [QuotationController::class, 'updateStatus']);
        Route::post('/{quotation}/convert', [QuotationController::class, 'convertToInvoice']);
        Route::delete('/{quotation}',       [QuotationController::class, 'destroy']);
    });

    // AI Assistant
    Route::middleware('module:ai')->group(function () {
        Route::get('/ai/status',    [\App\Http\Controllers\AiController::class, 'status']);
        Route::put('/ai/provider',  [\App\Http\Controllers\AiController::class, 'updateProvider'])->middleware('throttle:ai');
        Route::get('/ai/chats',     [\App\Http\Controllers\AiController::class, 'history']);
        Route::delete('/ai/chats',  [\App\Http\Controllers\AiController::class, 'clearHistory']);
        Route::post('/ai/chat',     [\App\Http\Controllers\AiController::class, 'chat'])->middleware('throttle:ai');
    });

    // Stock Movements
    Route::prefix('stock-movements')->middleware('module:stock-movements')->group(function () {
        Route::get('/', [StockMovementController::class, 'index']);
        Route::post('/', [StockMovementController::class, 'store']);
        Route::get('/product/{productId}', [StockMovementController::class, 'getByProduct']);
        Route::get('/by-type', [StockMovementController::class, 'getByType']);
        Route::get('/date-range', [StockMovementController::class, 'getByDateRange']);
        Route::get('/{stockMovement}', [StockMovementController::class, 'show']);
    });

    // Report Preferences & Automation
    Route::middleware('module:reports')->group(function () {
        Route::post('report-preferences/check-due', [\App\Http\Controllers\ReportPreferenceController::class, 'checkDue']);
        Route::post('report-preferences/{id}/run-now', [\App\Http\Controllers\ReportPreferenceController::class, 'runNow'])->middleware('throttle:api-writes');
        Route::post('report-preferences/{id}/execute-due', [\App\Http\Controllers\ReportPreferenceController::class, 'executeDue'])->middleware('throttle:api-writes');
        Route::apiResource('report-preferences', \App\Http\Controllers\ReportPreferenceController::class);

        // Saved / Generated Reports Archive
        Route::prefix('generated-reports')->group(function () {
            Route::get('/',     [\App\Http\Controllers\GeneratedReportController::class, 'index']);
            Route::get('/{id}', [\App\Http\Controllers\GeneratedReportController::class, 'show']);
            Route::delete('/{id}', [\App\Http\Controllers\GeneratedReportController::class, 'destroy']);
        });
    });

    // Report Exports
    Route::prefix('reports')->group(function () {
        Route::get('/revenue-profit', [SaleController::class, 'getRevenueProfitAnalytics']);
        Route::get('/generated', [\App\Http\Controllers\ReportExportController::class, 'listGeneratedReports']);
        Route::middleware('throttle:exports')->group(function () {
            Route::get('/generated/{id}/export', [\App\Http\Controllers\ReportExportController::class, 'exportGeneratedReport'])->name('reports.export-generated');
            Route::match(['get', 'post'], '/overview/export', [\App\Http\Controllers\ReportExportController::class, 'exportOverviewReport']);
            Route::match(['get', 'post'], '/sold-items/export', [\App\Http\Controllers\ReportExportController::class, 'exportSoldItemsReport']);
            Route::match(['get', 'post'], '/sales/export', [\App\Http\Controllers\ReportExportController::class, 'exportSalesReport']);
            Route::match(['get', 'post'], '/purchases/export', [\App\Http\Controllers\ReportExportController::class, 'exportPurchasesReport']);
        });
    });

    // Business Settings
    Route::prefix('settings')->group(function () {
        Route::get('/business', [\App\Http\Controllers\SettingsController::class, 'getBusinessInfo']);
        Route::match(['put', 'post'], '/business', [\App\Http\Controllers\SettingsController::class, 'updateBusinessInfo']);
        Route::match(['put', 'post'], '/modules', [\App\Http\Controllers\SettingsController::class, 'updateModules']);

        // Owner Application Feedback Submission (write-only for tenants; only developers review feedback)
        Route::prefix('feedback')->middleware('role:owner,developer')->group(function () {
            Route::post('/', [\App\Http\Controllers\FeedbackController::class, 'store']);
        });
    });
});

// Developer Portal Routes — guarded by Sanctum, rate limiter, and EnsureDeveloper (bypasses EnsureTenantMiddleware)
Route::prefix('developer')->middleware(['auth:sanctum', 'throttle:developer', 'developer'])->group(function () {
    Route::get('/ping', function () {
        return response()->json(['success' => true, 'message' => 'Developer portal authorized.']);
    });

    // Aggregated Dashboard Metrics
    Route::get('/dashboard/stats', [\App\Http\Controllers\Developer\DeveloperDashboardController::class, 'stats']);

    // Customer Reviews & Feedback Management (developer-only read, review & delete)
    Route::get('/feedback', [\App\Http\Controllers\Developer\DeveloperFeedbackController::class, 'index']);
    Route::get('/feedback/{id}', [\App\Http\Controllers\Developer\DeveloperFeedbackController::class, 'show'])->whereNumber('id');
    Route::patch('/feedback/{id}/review', [\App\Http\Controllers\Developer\DeveloperFeedbackController::class, 'review'])->whereNumber('id');
    Route::delete('/feedback/{id}', [\App\Http\Controllers\Developer\DeveloperFeedbackController::class, 'destroy'])->whereNumber('id');

    // Request Telemetry Logs (requires developer.telemetry.view)
    Route::middleware('developer:developer.telemetry.view')->group(function () {
        Route::get('/requests', [\App\Http\Controllers\Developer\DeveloperTelemetryController::class, 'index']);
        Route::get('/requests/{id}', [\App\Http\Controllers\Developer\DeveloperTelemetryController::class, 'show']);
    });

    // Activity & Audit Logs (requires developer.activity.view)
    Route::middleware('developer:developer.activity.view')->group(function () {
        Route::get('/activity', [\App\Http\Controllers\Developer\DeveloperActivityController::class, 'index']);
        Route::get('/activity/{id}', [\App\Http\Controllers\Developer\DeveloperActivityController::class, 'show']);
    });

    // Tenant Directory & Details (requires developer.tenants.view)
    Route::middleware('developer:developer.tenants.view')->group(function () {
        Route::get('/tenants', [\App\Http\Controllers\Developer\DeveloperTenantController::class, 'index']);
        Route::get('/tenants/{id}', [\App\Http\Controllers\Developer\DeveloperTenantController::class, 'show']);
    });

    // Tenant Status Management (requires developer.tenants.manage)
    Route::middleware('developer:developer.tenants.manage')->group(function () {
        Route::patch('/tenants/{id}/status', [\App\Http\Controllers\Developer\DeveloperTenantController::class, 'updateStatus']);
    });

    // Tenant Subscriptions & History (requires developer.subscriptions.view)
    Route::middleware('developer:developer.subscriptions.view')->group(function () {
        Route::get('/subscriptions', [\App\Http\Controllers\Developer\DeveloperSubscriptionController::class, 'index']);
        Route::get('/subscriptions/{id}', [\App\Http\Controllers\Developer\DeveloperSubscriptionController::class, 'show']);
        Route::get('/tenants/{id}/subscription', [\App\Http\Controllers\Developer\DeveloperSubscriptionController::class, 'tenantSubscription']);
        Route::get('/payments', [\App\Http\Controllers\Developer\DeveloperPaymentController::class, 'index']);
    });

    // Subscription Mutations: Trial Extension & Plan Change (requires developer.subscriptions.manage)
    Route::middleware('developer:developer.subscriptions.manage')->group(function () {
        Route::post('/tenants/{id}/subscription/extend-trial', [\App\Http\Controllers\Developer\DeveloperSubscriptionController::class, 'extendTrial']);
        Route::post('/subscriptions/{id}/extend-trial', [\App\Http\Controllers\Developer\DeveloperSubscriptionController::class, 'extendTrial']);
        Route::post('/tenants/{id}/subscription/change-plan', [\App\Http\Controllers\Developer\DeveloperSubscriptionController::class, 'changePlan']);
        Route::post('/subscriptions/{id}/change-plan', [\App\Http\Controllers\Developer\DeveloperSubscriptionController::class, 'changePlan']);
    });
});
