<?php

use App\Http\Controllers\Api\AcceptStaffInvitationController;
use App\Http\Controllers\Api\AdministratorPasswordController;
use App\Http\Controllers\Api\AttachmentController;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\ClientAccountController;
use App\Http\Controllers\Api\ClientController;
use App\Http\Controllers\Api\ClientDirectoryController;
use App\Http\Controllers\Api\CompanyController;
use App\Http\Controllers\Api\CompanyDocumentSettingsController;
use App\Http\Controllers\Api\CompanyLogoController;
use App\Http\Controllers\Api\CompanyRegistrationController;
use App\Http\Controllers\Api\DailySiteReportCollectionController;
use App\Http\Controllers\Api\DailySiteReportController;
use App\Http\Controllers\Api\DailySiteReportPdfController;
use App\Http\Controllers\Api\DepartmentController;
use App\Http\Controllers\Api\InventoryCollectionController;
use App\Http\Controllers\Api\InventoryReportController;
use App\Http\Controllers\Api\InventoryTransferController;
use App\Http\Controllers\Api\MaterialCategoryController;
use App\Http\Controllers\Api\MaterialConsumptionController;
use App\Http\Controllers\Api\MaterialController;
use App\Http\Controllers\Api\MaterialDeliveryController;
use App\Http\Controllers\Api\MaterialRequestController;
use App\Http\Controllers\Api\MaterialStockAdjustmentController;
use App\Http\Controllers\Api\MeasurementUnitController;
use App\Http\Controllers\Api\MilestoneController;
use App\Http\Controllers\Api\PasswordRecoveryController;
use App\Http\Controllers\Api\PermissionController;
use App\Http\Controllers\Api\PlatformCompanyController;
use App\Http\Controllers\Api\ProfileController;
use App\Http\Controllers\Api\ProjectController;
use App\Http\Controllers\Api\ProjectInventoryController;
use App\Http\Controllers\Api\ProjectPhaseController;
use App\Http\Controllers\Api\ProjectTeamController;
use App\Http\Controllers\Api\RoleController;
use App\Http\Controllers\Api\SitePhotoCollectionController;
use App\Http\Controllers\Api\SitePhotoController;
use App\Http\Controllers\Api\StaffInvitationController;
use App\Http\Controllers\Api\SupplierController;
use App\Http\Controllers\Api\TaskChecklistController;
use App\Http\Controllers\Api\TaskCommentController;
use App\Http\Controllers\Api\TaskController;
use App\Http\Controllers\Api\UserController;
use App\Http\Controllers\Api\UserDepartmentController;
use App\Http\Controllers\Api\UserRoleController;
use Illuminate\Support\Facades\Route;

Route::prefix('v1')->group(function () {
    Route::get('/health', function () {
        return response()->json([
            'success' => true,
            'message' => 'Construction ERP API is running',
            'version' => 'v1',
        ]);
    });

    Route::post('/login', [AuthController::class, 'login'])
        ->middleware('throttle:5,1');
    Route::post('/forgot-password', [PasswordRecoveryController::class, 'request'])
        ->middleware('throttle:5,1');
    Route::post('/reset-password', [PasswordRecoveryController::class, 'reset'])
        ->middleware('throttle:5,1');
    Route::post('/administrator/password/setup', [AdministratorPasswordController::class, 'store'])
        ->middleware('throttle:5,1');
    Route::post('/staff-invitations/inspect', [AcceptStaffInvitationController::class, 'inspect'])
        ->middleware('throttle:staff-invitations-inspect');
    Route::post('/staff-invitations/accept', [AcceptStaffInvitationController::class, 'accept'])
        ->middleware('throttle:staff-invitations-accept');
    Route::get('/verify-email/{id}/{hash}', [CompanyRegistrationController::class, 'verify'])->middleware('throttle:company-verification')->name('verification.verify');
    Route::post('/resend-verification', [CompanyRegistrationController::class, 'resend'])->middleware('throttle:company-verification-resend');

    Route::middleware('auth:sanctum')->group(function () {
        Route::post('/logout', [AuthController::class, 'logout']);
        Route::get('/me', [AuthController::class, 'me']);

        Route::prefix('platform')->middleware('platform.admin')->group(function () {
            Route::get('/dashboard', [PlatformCompanyController::class, 'dashboard']);
            Route::get('/companies', [PlatformCompanyController::class, 'index']);
            Route::post('/companies', [PlatformCompanyController::class, 'store']);
            Route::get('/companies/{company}', [PlatformCompanyController::class, 'show']);
            Route::patch('/companies/{company}', [PlatformCompanyController::class, 'update']);
            Route::patch('/companies/{company}/status', [PlatformCompanyController::class, 'status']);
            Route::patch('/companies/{company}/administrators/{user}/status', [PlatformCompanyController::class, 'administratorStatus']);
        });

        Route::middleware('account.access')->group(function () {
            Route::put('/me', [ProfileController::class, 'update']);
            Route::put('/me/password', [ProfileController::class, 'password'])->middleware('throttle:5,1');
            Route::middleware('company.context')->group(function () {
                Route::post('/company/document-settings/daily_site_report/preview', [CompanyDocumentSettingsController::class, 'preview'])
                    ->middleware('throttle:daily-site-report-pdf');
                Route::get('/company/document-settings/{documentType}', [CompanyDocumentSettingsController::class, 'show']);
                Route::put('/company/document-settings/{documentType}', [CompanyDocumentSettingsController::class, 'update']);
                Route::delete('/company/document-settings/{documentType}', [CompanyDocumentSettingsController::class, 'destroy']);
                Route::get('/company/logo', [CompanyLogoController::class, 'show']);
                Route::post('/company/logo', [CompanyLogoController::class, 'store']);
                Route::delete('/company/logo', [CompanyLogoController::class, 'destroy']);
                Route::get('/company', [CompanyController::class, 'show']);
                Route::match(['put', 'patch'], '/company', [CompanyController::class, 'update']);
                Route::get('/clients/account-options', [ClientController::class, 'accountOptions']);
                Route::get('/clients/directory', ClientDirectoryController::class);
                Route::post('/clients/{id}/account', [ClientController::class, 'createLoginAccount']);
                Route::get('/clients/accounts', ClientAccountController::class);
                Route::get('/clients/lookup', [ClientController::class, 'lookup']);
                Route::get('/clients', [ClientController::class, 'index']);
                Route::post('/clients', [ClientController::class, 'store']);
                Route::get('/clients/{id}', [ClientController::class, 'show']);
                Route::match(['put', 'patch'], '/clients/{id}', [ClientController::class, 'update']);
                Route::delete('/clients/{id}', [ClientController::class, 'destroy']);
                Route::get('/users', [UserController::class, 'index']);
                Route::post('/users', [UserController::class, 'store']);
                Route::get('/users/{id}', [UserController::class, 'show']);
                Route::match(['put', 'patch'], '/users/{id}', [UserController::class, 'update']);
                Route::patch('/users/{id}/status', [UserController::class, 'status']);
                Route::delete('/users/{id}', [UserController::class, 'destroy']);
                Route::put('/users/{id}/roles', [UserRoleController::class, 'update']);
                Route::put('/users/{id}/department', [UserDepartmentController::class, 'update']);
                Route::get('/staff-invitations', [StaffInvitationController::class, 'index']);
                Route::post('/staff-invitations', [StaffInvitationController::class, 'store'])
                    ->middleware('throttle:staff-invitations-manage');
                Route::post('/staff-invitations/{id}/resend', [StaffInvitationController::class, 'resend'])
                    ->middleware('throttle:staff-invitations-manage');
                Route::post('/staff-invitations/{id}/cancel', [StaffInvitationController::class, 'cancel'])
                    ->middleware('throttle:staff-invitations-manage');
                Route::get('/departments', [DepartmentController::class, 'index']);
                Route::post('/departments', [DepartmentController::class, 'store']);
                Route::get('/departments/{id}', [DepartmentController::class, 'show']);
                Route::match(['put', 'patch'], '/departments/{id}', [DepartmentController::class, 'update']);
                Route::patch('/departments/{id}/status', [DepartmentController::class, 'status']);
                Route::delete('/departments/{id}', [DepartmentController::class, 'destroy']);
                Route::get('/departments/{id}/users', [DepartmentController::class, 'users']);
                Route::get('/projects', [ProjectController::class, 'index']);
                Route::get('/projects/managers', [ProjectController::class, 'managers']);
                Route::get('/projects/archived', [ProjectController::class, 'archived']);
                Route::post('/projects', [ProjectController::class, 'store']);
                Route::get('/projects/{id}', [ProjectController::class, 'show']);
                Route::match(['put', 'patch'], '/projects/{id}', [ProjectController::class, 'update']);
                Route::delete('/projects/{id}', [ProjectController::class, 'destroy']);
                Route::post('/projects/{id}/restore', [ProjectController::class, 'restore']);
                Route::patch('/projects/{id}/status', [ProjectController::class, 'status']);
                Route::patch('/projects/{id}/progress', [ProjectController::class, 'progress']);
                Route::get('/projects/{id}/team', [ProjectTeamController::class, 'show']);
                Route::put('/projects/{id}/team', [ProjectTeamController::class, 'update']);
                Route::get('/projects/{id}/overview', [ProjectController::class, 'overview']);
                Route::get('/projects/{id}/phases', [ProjectPhaseController::class, 'index'])->whereNumber('id');
                Route::post('/projects/{id}/phases', [ProjectPhaseController::class, 'store'])->whereNumber('id');
                Route::patch('/projects/{id}/phases/reorder', [ProjectPhaseController::class, 'reorder'])->whereNumber('id');
                Route::post('/projects/{id}/phases/apply-defaults', [ProjectPhaseController::class, 'applyDefaults'])->whereNumber('id');
                Route::patch('/projects/{id}/phases/{phaseId}', [ProjectPhaseController::class, 'update'])->whereNumber(['id', 'phaseId']);
                Route::delete('/projects/{id}/phases/{phaseId}', [ProjectPhaseController::class, 'destroy'])->whereNumber(['id', 'phaseId']);
                Route::get('/projects/{id}/milestones', [MilestoneController::class, 'index'])->whereNumber('id');
                Route::post('/projects/{id}/milestones', [MilestoneController::class, 'store'])->whereNumber('id');
                Route::get('/projects/{id}/milestones/{milestoneId}', [MilestoneController::class, 'show'])->whereNumber(['id', 'milestoneId']);
                Route::patch('/projects/{id}/milestones/{milestoneId}', [MilestoneController::class, 'update'])->whereNumber(['id', 'milestoneId']);
                Route::delete('/projects/{id}/milestones/{milestoneId}', [MilestoneController::class, 'destroy'])->whereNumber(['id', 'milestoneId']);
                Route::get('/projects/{id}/tasks', [TaskController::class, 'index'])->whereNumber('id');
                Route::post('/projects/{id}/tasks', [TaskController::class, 'store'])->whereNumber('id');
                Route::get('/tasks', [TaskController::class, 'index']);
                Route::get('/tasks/{taskId}/activity', [TaskController::class, 'activity'])->whereNumber('taskId');
                Route::get('/tasks/{taskId}', [TaskController::class, 'show'])->whereNumber('taskId');
                Route::match(['put', 'patch'], '/tasks/{taskId}', [TaskController::class, 'update'])->whereNumber('taskId');
                Route::delete('/tasks/{taskId}', [TaskController::class, 'destroy'])->whereNumber('taskId');
                Route::patch('/tasks/{taskId}/status', [TaskController::class, 'status'])->whereNumber('taskId');
                Route::get('/tasks/{taskId}/checklist', [TaskChecklistController::class, 'index'])->whereNumber('taskId');
                Route::post('/tasks/{taskId}/checklist', [TaskChecklistController::class, 'store'])->whereNumber('taskId');
                Route::patch('/tasks/{taskId}/checklist/reorder', [TaskChecklistController::class, 'reorder'])->whereNumber('taskId');
                Route::patch('/tasks/{taskId}/checklist/{itemId}', [TaskChecklistController::class, 'update'])->whereNumber(['taskId', 'itemId']);
                Route::delete('/tasks/{taskId}/checklist/{itemId}', [TaskChecklistController::class, 'destroy'])->whereNumber(['taskId', 'itemId']);
                Route::prefix('/tasks/{taskId}/attachments')->whereNumber('taskId')->group(function () {
                    Route::get('/', [AttachmentController::class, 'index']);
                    Route::post('/', [AttachmentController::class, 'store']);
                    Route::get('/{attachmentId}', [AttachmentController::class, 'show'])->whereNumber('attachmentId');
                    Route::get('/{attachmentId}/preview', [AttachmentController::class, 'preview'])->whereNumber('attachmentId');
                    Route::get('/{attachmentId}/download', [AttachmentController::class, 'download'])->whereNumber('attachmentId');
                    Route::delete('/{attachmentId}', [AttachmentController::class, 'destroy'])->whereNumber('attachmentId');
                });
                Route::get('/tasks/{taskId}/comments', [TaskCommentController::class, 'index'])->whereNumber('taskId');
                Route::post('/tasks/{taskId}/comments', [TaskCommentController::class, 'store'])->whereNumber('taskId');
                Route::patch('/tasks/{taskId}/comments/{commentId}', [TaskCommentController::class, 'update'])->whereNumber(['taskId', 'commentId']);
                Route::delete('/tasks/{taskId}/comments/{commentId}', [TaskCommentController::class, 'destroy'])->whereNumber(['taskId', 'commentId']);
                Route::get('/projects/{id}/inventory/overview', [ProjectInventoryController::class, 'overview']);
                Route::get('/projects/{id}/inventory', [ProjectInventoryController::class, 'index']);
                Route::post('/projects/{id}/inventory', [ProjectInventoryController::class, 'store']);
                Route::get('/projects/{id}/inventory/{inventoryId}', [ProjectInventoryController::class, 'show']);
                Route::patch('/projects/{id}/inventory/{inventoryId}', [ProjectInventoryController::class, 'update']);
                Route::post('/projects/{id}/inventory/{inventoryId}/opening-stock', [ProjectInventoryController::class, 'openingStock']);
                Route::get('/projects/{id}/inventory/{inventoryId}/transactions', [ProjectInventoryController::class, 'transactions']);
                Route::get('/projects/{id}/inventory-reports/overview', [InventoryReportController::class, 'overview']);
                Route::get('/projects/{id}/inventory-reports/current-stock', [InventoryReportController::class, 'currentStock']);
                Route::get('/projects/{id}/inventory-reports/alerts', [InventoryReportController::class, 'alerts']);
                Route::get('/projects/{id}/inventory-reports/movements', [InventoryReportController::class, 'movements']);
                Route::get('/projects/{id}/inventory-reports/reconciliation', [InventoryReportController::class, 'reconciliation']);
                Route::get('/projects/{id}/inventory-reports/received-vs-consumed', [InventoryReportController::class, 'receivedVsConsumed']);
                Route::get('/projects/{id}/inventory-reports/wastage', [InventoryReportController::class, 'wastage']);
                Route::get('/projects/{id}/material-deliveries', [MaterialDeliveryController::class, 'index']);
                Route::post('/projects/{id}/material-deliveries', [MaterialDeliveryController::class, 'store']);
                Route::get('/projects/{id}/material-deliveries/{deliveryId}', [MaterialDeliveryController::class, 'show']);
                Route::patch('/projects/{id}/material-deliveries/{deliveryId}', [MaterialDeliveryController::class, 'update']);
                Route::post('/projects/{id}/material-deliveries/{deliveryId}/receive', [MaterialDeliveryController::class, 'receive']);
                Route::post('/projects/{id}/material-deliveries/{deliveryId}/cancel', [MaterialDeliveryController::class, 'cancel']);
                Route::get('/projects/{id}/material-consumptions/summary', [MaterialConsumptionController::class, 'summary']);
                Route::get('/projects/{id}/material-consumptions', [MaterialConsumptionController::class, 'index']);
                Route::post('/projects/{id}/material-consumptions', [MaterialConsumptionController::class, 'store']);
                Route::get('/projects/{id}/material-consumptions/{consumptionId}', [MaterialConsumptionController::class, 'show']);
                Route::patch('/projects/{id}/material-consumptions/{consumptionId}', [MaterialConsumptionController::class, 'update']);
                Route::post('/projects/{id}/material-consumptions/{consumptionId}/post', [MaterialConsumptionController::class, 'post']);
                Route::post('/projects/{id}/material-consumptions/{consumptionId}/cancel', [MaterialConsumptionController::class, 'cancel']);
                Route::get('/projects/{id}/material-consumptions/{consumptionId}/transactions', [MaterialConsumptionController::class, 'transactions']);
                Route::get('/projects/{id}/stock-adjustments/history', [MaterialStockAdjustmentController::class, 'history']);
                Route::get('/projects/{id}/stock-adjustments/summary', [MaterialStockAdjustmentController::class, 'summary']);
                Route::get('/projects/{id}/stock-adjustments', [MaterialStockAdjustmentController::class, 'index']);
                Route::post('/projects/{id}/stock-adjustments', [MaterialStockAdjustmentController::class, 'store']);
                Route::get('/projects/{id}/stock-adjustments/{adjustmentId}', [MaterialStockAdjustmentController::class, 'show']);
                Route::match(['put', 'patch'], '/projects/{id}/stock-adjustments/{adjustmentId}', [MaterialStockAdjustmentController::class, 'update']);
                Route::post('/projects/{id}/stock-adjustments/{adjustmentId}/post', [MaterialStockAdjustmentController::class, 'post']);
                Route::post('/projects/{id}/stock-adjustments/{adjustmentId}/cancel', [MaterialStockAdjustmentController::class, 'cancel']);
                Route::get('/inventory', InventoryCollectionController::class);
                Route::get('/site-photos', SitePhotoCollectionController::class);
                Route::get('/daily-reports', DailySiteReportCollectionController::class);
                Route::get('/projects/{id}/daily-reports', [DailySiteReportController::class, 'index']);
                Route::post('/projects/{id}/daily-reports', [DailySiteReportController::class, 'store']);
                Route::get('/projects/{id}/daily-reports/{reportId}', [DailySiteReportController::class, 'show']);
                Route::get('/projects/{id}/daily-reports/{reportId}/pdf', DailySiteReportPdfController::class)
                    ->whereNumber(['id', 'reportId'])->middleware('throttle:daily-site-report-pdf');
                Route::get('/projects/{id}/daily-reports/{reportId}/history', [DailySiteReportController::class, 'history']);
                Route::match(['put', 'patch'], '/projects/{id}/daily-reports/{reportId}', [DailySiteReportController::class, 'update']);
                Route::post('/projects/{id}/daily-reports/{reportId}/submit', [DailySiteReportController::class, 'submit']);
                Route::post('/projects/{id}/daily-reports/{reportId}/review', [DailySiteReportController::class, 'review']);
                Route::patch('/projects/{id}/daily-reports/{reportId}/visibility', [DailySiteReportController::class, 'visibility']);
                Route::delete('/projects/{id}/daily-reports/{reportId}', [DailySiteReportController::class, 'destroy']);
                Route::get('/projects/{id}/daily-reports/{reportId}/photos', [SitePhotoController::class, 'reportPhotos']);
                Route::get('/projects/{id}/photos', [SitePhotoController::class, 'index']);
                Route::post('/projects/{id}/photos', [SitePhotoController::class, 'store']);
                Route::post('/projects/{id}/photos/batch', [SitePhotoController::class, 'batch']);
                Route::get('/projects/{id}/photos/{photoId}', [SitePhotoController::class, 'show']);
                Route::get('/projects/{id}/photos/{photoId}/file', [SitePhotoController::class, 'file']);
                Route::get('/projects/{id}/photos/{photoId}/file/{variant}', [SitePhotoController::class, 'variantFile'])
                    ->whereIn('variant', ['thumbnail', 'preview']);
                Route::match(['put', 'patch'], '/projects/{id}/photos/{photoId}', [SitePhotoController::class, 'update']);
                Route::post('/projects/{id}/photos/{photoId}/review', [SitePhotoController::class, 'review']);
                Route::post('/projects/{id}/photos/{photoId}/resubmit', [SitePhotoController::class, 'resubmit']);
                Route::patch('/projects/{id}/photos/{photoId}/visibility', [SitePhotoController::class, 'visibility']);
                Route::delete('/projects/{id}/photos/{photoId}', [SitePhotoController::class, 'destroy']);
                Route::get('/permissions', [PermissionController::class, 'index']);
                Route::get('/measurement-units', [MeasurementUnitController::class, 'index']);
                Route::post('/measurement-units', [MeasurementUnitController::class, 'store']);
                Route::get('/measurement-units/{id}', [MeasurementUnitController::class, 'show']);
                Route::match(['put', 'patch'], '/measurement-units/{id}', [MeasurementUnitController::class, 'update']);
                Route::delete('/measurement-units/{id}', [MeasurementUnitController::class, 'destroy']);
                Route::get('/material-categories', [MaterialCategoryController::class, 'index']);
                Route::post('/material-categories', [MaterialCategoryController::class, 'store']);
                Route::get('/material-categories/{id}', [MaterialCategoryController::class, 'show']);
                Route::match(['put', 'patch'], '/material-categories/{id}', [MaterialCategoryController::class, 'update']);
                Route::patch('/material-categories/{id}/status', [MaterialCategoryController::class, 'status']);
                Route::delete('/material-categories/{id}', [MaterialCategoryController::class, 'destroy']);
                Route::get('/materials', [MaterialController::class, 'index']);
                Route::post('/materials', [MaterialController::class, 'store']);
                Route::get('/materials/{id}', [MaterialController::class, 'show']);
                Route::match(['put', 'patch'], '/materials/{id}', [MaterialController::class, 'update']);
                Route::patch('/materials/{id}/status', [MaterialController::class, 'status']);
                Route::delete('/materials/{id}', [MaterialController::class, 'destroy']);
                Route::get('/material-requests', [MaterialRequestController::class, 'index']);
                Route::post('/material-requests', [MaterialRequestController::class, 'store']);
                Route::get('/material-requests/{requestId}', [MaterialRequestController::class, 'show']);
                Route::patch('/material-requests/{requestId}', [MaterialRequestController::class, 'update']);
                Route::post('/material-requests/{requestId}/submit', [MaterialRequestController::class, 'submit']);
                Route::post('/material-requests/{requestId}/approve', [MaterialRequestController::class, 'approve']);
                Route::post('/material-requests/{requestId}/reject', [MaterialRequestController::class, 'reject']);
                Route::post('/material-requests/{requestId}/cancel', [MaterialRequestController::class, 'cancel']);
                Route::post('/material-requests/{requestId}/issue', [MaterialRequestController::class, 'issue']);
                Route::post('/material-requests/{requestId}/return', [MaterialRequestController::class, 'returnStock']);
                Route::get('/suppliers', [SupplierController::class, 'index']);
                Route::post('/suppliers', [SupplierController::class, 'store']);
                Route::get('/suppliers/{id}', [SupplierController::class, 'show']);
                Route::match(['put', 'patch'], '/suppliers/{id}', [SupplierController::class, 'update']);
                Route::patch('/suppliers/{id}/status', [SupplierController::class, 'status']);
                Route::delete('/suppliers/{id}', [SupplierController::class, 'destroy']);
                Route::get('/inventory-reports/overview', [InventoryReportController::class, 'companyOverview']);
                Route::get('/inventory-reports/projects', [InventoryReportController::class, 'companyProjects']);
                Route::get('/inventory-reports/alerts', [InventoryReportController::class, 'companyAlerts']);
                Route::post('/inventory-transfers', [InventoryTransferController::class, 'store']);
                Route::apiResource('roles', RoleController::class)->except(['edit']);
            });
        });
    });
});

// Legacy API endpoints retained for backward compatibility.
Route::post('/login', [AuthController::class, 'login'])
    ->middleware('throttle:5,1');

Route::middleware('auth:sanctum')->group(function () {
    Route::post('/logout', [AuthController::class, 'logout']);

    Route::middleware('account.access')->group(function () {
        Route::get('/user', [AuthController::class, 'me']);

        Route::middleware('company.context')->group(function () {
            Route::get('/users', [UserController::class, 'index']);
            Route::post('/users', [UserController::class, 'store']);
            Route::delete('/users/{id}', [UserController::class, 'destroy']);
        });
    });
});
