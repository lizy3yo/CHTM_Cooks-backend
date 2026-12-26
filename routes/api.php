<?php

use Illuminate\Support\Facades\Route;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\InventoryController;
use App\Http\Controllers\RealtimeController;
use App\Http\Controllers\ClassCodeController;
use App\Http\Controllers\BorrowRequestController;
use App\Http\Controllers\DonationAndObligationController;
use App\Http\Controllers\SupportTicketController;
use App\Http\Controllers\NotificationController;
use App\Http\Controllers\UserController;
use App\Http\Controllers\StudentStatisticsController;
use App\Http\Controllers\AnalyticsReportController;
use App\Http\Controllers\AiChatController;
use App\Http\Controllers\CartController;
use App\Http\Controllers\WalkInTransactionController;
use App\Http\Controllers\OperationsDashboardController;
use App\Http\Controllers\StudentIncidentReportController;
use App\Http\Controllers\ReportTablesController;
use App\Http\Controllers\InventoryReportsController;
use App\Http\Controllers\DataImportController;
use App\Http\Controllers\SecurityAuditController;
use App\Http\Controllers\RoleDashboardController;
use App\Http\Controllers\SystemDataController;

Route::prefix('auth')->group(function () {
    // Rate limits: see AppServiceProvider::defineRateLimiters().
    Route::post('/login', [AuthController::class, 'login'])->middleware('throttle:login');
    Route::post('/2fa/verify', [AuthController::class, 'verifyTwoFactor'])->middleware('throttle:two-factor');
    Route::post('/2fa/resend', [AuthController::class, 'resendTwoFactor'])->middleware('throttle:two-factor');
    // Public self-registration is disabled: accounts are created by staff or the roster import.
    Route::post('/refresh', [AuthController::class, 'refresh']);
    Route::post('/auto-login', [AuthController::class, 'autoLogin']);
    Route::get('/verify-email', [AuthController::class, 'verifyEmail']);
    Route::post('/resend-verification', [AuthController::class, 'resendVerification'])->middleware('throttle:auth-email');
    Route::post('/forgot-password', [AuthController::class, 'forgotPassword'])->middleware('throttle:auth-email');
    Route::post('/reset-password', [AuthController::class, 'resetPassword'])->middleware('throttle:password-reset');
    // Outside jwt.auth so an expired access token can still sign out: the
    // session is found from the refresh or remember-me token instead.
    Route::match(['post', 'delete'], '/logout', [AuthController::class, 'logout']);

    // Protected auth/profile routes
    Route::middleware('jwt.auth')->group(function () {
        Route::get('/me', [AuthController::class, 'me']);

        // Guided-tour completion, stored per account so it follows the user
        // across devices and applies to newly created / imported users.
        Route::post('/onboarding/complete', [AuthController::class, 'completeOnboarding']);
        Route::delete('/onboarding/complete', [AuthController::class, 'resetOnboarding']);

        Route::get('/profile', [UserController::class, 'getProfile']);
        Route::patch('/profile', [UserController::class, 'updateProfile']);
        Route::post('/profile/photo', [UserController::class, 'uploadProfilePhoto']);
        Route::delete('/profile/photo', [UserController::class, 'removeProfilePhoto']);
        Route::patch('/profile/password', [UserController::class, 'changePassword']);
        Route::get('/profile/stream', [UserController::class, 'profileStream']);
    });
});

Route::middleware('jwt.auth')->group(function () {
    // Realtime: one multiplexed stream per client, instead of one per domain.
    Route::get('/stream', [RealtimeController::class, 'stream']);
    Route::get('/stream/signature', [RealtimeController::class, 'signature']);

    // Inventory Catalog (unified read-only endpoint for borrow flow)
    Route::get('/inventory/catalog', [InventoryController::class, 'getCatalog']);

    // Inventory: everyone signed in reads categories (the catalog's filter)
    // and the change stream; the rest is staff-only (groups below).
    Route::get('/inventory/categories', [InventoryController::class, 'getCategories']);
    Route::get('/inventory/stream', [InventoryController::class, 'stream']);

    // Class Codes
    Route::get('/class-codes/stream', [ClassCodeController::class, 'stream']);
    Route::get('/class-codes/my-classes', [ClassCodeController::class, 'getMyClasses']);

    // Laboratory courses (from the prospectus) that classes are opened for
    Route::get('/courses', [ClassCodeController::class, 'getCourses']);

    // Borrow Requests
    Route::get('/borrow-requests', [BorrowRequestController::class, 'list']);
    Route::get('/borrow-requests/stream', [BorrowRequestController::class, 'stream']);
    Route::get('/borrow-requests/{id}', [BorrowRequestController::class, 'getById']);
    Route::post('/borrow-requests', [BorrowRequestController::class, 'create']);
    Route::get('/borrow-requests/{id}/availability', [BorrowRequestController::class, 'availability']);
    Route::post('/borrow-requests/{id}/approve', [BorrowRequestController::class, 'approve']);
    Route::post('/borrow-requests/{id}/reject', [BorrowRequestController::class, 'reject']);
    Route::delete('/borrow-requests/{id}', [BorrowRequestController::class, 'cancel']);
    Route::post('/borrow-requests/{id}/appeal', [BorrowRequestController::class, 'appeal']);
    Route::post('/borrow-requests/{id}/release', [BorrowRequestController::class, 'release']);
    Route::post('/borrow-requests/{id}/pickup', [BorrowRequestController::class, 'pickup']);
    Route::post('/borrow-requests/{id}/return', [BorrowRequestController::class, 'markReturned']);
    Route::post('/borrow-requests/{id}/missing', [BorrowRequestController::class, 'markMissing']);
    Route::post('/borrow-requests/{id}/send-reminder', [BorrowRequestController::class, 'sendOverdueReminder']);
    Route::post('/borrow-requests/{id}/inspect-items', [BorrowRequestController::class, 'inspectItems']);
    Route::patch('/borrow-requests/{id}/due-date', [BorrowRequestController::class, 'updateReplacementDueDate']);

    // Donations
    Route::get('/donations', [DonationAndObligationController::class, 'getDonations']);
    Route::get('/donations/stream', [DonationAndObligationController::class, 'streamDonations']);
    Route::get('/donations/{id}', [DonationAndObligationController::class, 'getDonationById']);
    Route::post('/donations/import', [DonationAndObligationController::class, 'importDonations']);
    Route::post('/donations/deeds', [DonationAndObligationController::class, 'createDeed']);
    Route::post('/donations/{id}/deed', [DonationAndObligationController::class, 'attachDeed']);
    Route::post('/donations', [DonationAndObligationController::class, 'createDonation']);
    Route::patch('/donations/{id}', [DonationAndObligationController::class, 'addDonationQuantity']);
    Route::put('/donations/{id}', [DonationAndObligationController::class, 'updateDonation']);
    Route::delete('/donations/{id}', [DonationAndObligationController::class, 'deleteDonation']);

    // Replacement Obligations
    Route::get('/replacement-obligations', [DonationAndObligationController::class, 'getObligations']);
    Route::get('/replacement-obligations/stream', [DonationAndObligationController::class, 'streamObligations']);
    Route::post('/replacement-obligations/reconcile', [DonationAndObligationController::class, 'reconcile']);
    Route::get('/replacement-obligations/{id}', [DonationAndObligationController::class, 'getObligationById']);
    Route::patch('/replacement-obligations/{id}', [DonationAndObligationController::class, 'resolveObligation']);
    // Any staff following the class: change the ratio or price, ping the student.
    Route::patch('/replacement-obligations/{id}/ratio', [DonationAndObligationController::class, 'changeRatio']);
    Route::patch('/replacement-obligations/{id}/price', [DonationAndObligationController::class, 'changePrice']);
    Route::post('/replacement-obligations/{id}/ping', [DonationAndObligationController::class, 'pingStudent']);

    // Support Tickets
    Route::get('/support', [SupportTicketController::class, 'getTickets']);
    Route::post('/support', [SupportTicketController::class, 'createTicket']);
    Route::patch('/support', [SupportTicketController::class, 'updateTicket']);
    Route::post('/support/ai-reply', [SupportTicketController::class, 'aiReply']);
    Route::get('/support/stream', [SupportTicketController::class, 'stream']);

    // Notifications
    Route::get('/notifications', [NotificationController::class, 'getNotifications']);
    Route::post('/notifications/{id}/read', [NotificationController::class, 'markAsRead']);
    Route::patch('/notifications', [NotificationController::class, 'markAllAsRead']);

    // Student Statistics
    Route::get('/student-statistics', [StudentStatisticsController::class, 'getStats']);
    Route::get('/dashboard/stats', [StudentStatisticsController::class, 'getDashboardStats']);
    Route::get('/dashboard/operations', [OperationsDashboardController::class, 'overview']);

    // Walk-in (Alternative) Transactions
    Route::get('/walk-in-transactions', [WalkInTransactionController::class, 'index']);
    Route::post('/walk-in-transactions', [WalkInTransactionController::class, 'store']);
    Route::post('/walk-in-transactions/{reference}/return', [WalkInTransactionController::class, 'markReturned']);

    // Analytics Reports
    Route::get('/reports/analytics', [AnalyticsReportController::class, 'getReport']);
    Route::get('/reports/analytics/summary', [AnalyticsReportController::class, 'getSummary']);
    Route::get('/reports/analytics/stream', [AnalyticsReportController::class, 'stream']);
    Route::get('/reports/analytics/signature', [AnalyticsReportController::class, 'signature']);
    Route::get('/reports/analytics/export', [AnalyticsReportController::class, 'export']);
    Route::get('/reports/student-incidents', [StudentIncidentReportController::class, 'index']);
    Route::get('/reports/inventory-variance', [InventoryReportsController::class, 'variance']);
    Route::get('/reports/returned-items', [InventoryReportsController::class, 'returnedItems']);
    Route::get('/reports/student-incidents/{studentId}', [StudentIncidentReportController::class, 'show']);
    Route::get('/reports/register', [ReportTablesController::class, 'register']);
    Route::get('/reports/outstanding', [ReportTablesController::class, 'outstanding']);
    Route::get('/reports/damage', [ReportTablesController::class, 'damage']);
    Route::get('/reports/people', [ReportTablesController::class, 'people']);
    Route::get('/reports/donations', [ReportTablesController::class, 'donations']);

    // Student Cart
    Route::get('/cart/stream', [CartController::class, 'stream']);
    Route::get('/cart', [CartController::class, 'getCart']);
    Route::post('/cart', [CartController::class, 'addItem']);
    Route::post('/cart/batch', [CartController::class, 'addItems']);
    Route::patch('/cart', [CartController::class, 'updateQuantity']);
    Route::delete('/cart', [CartController::class, 'deleteFromCart']);
});

/*
|--------------------------------------------------------------------------
| Public Routes (no authentication required)
|--------------------------------------------------------------------------
*/

// AI Chat (ARIA) — accessible to authenticated users and guests alike.
// Authentication is optional: the controller enriches the prompt with user
// context when a valid JWT is present, and falls back to guest mode otherwise.
Route::post('/ai-chat', [AiChatController::class, 'chat'])->middleware('throttle:ai-chat');

// Superadmin Security and Audit pages.
// ── People and classes ──────────────────────────────────────────────────────
// Staff can look people and classes up (reports, walk-ins, history).
Route::middleware('jwt.auth:superadmin,admin,custodian,instructor')->group(function () {
    Route::get('/users', [UserController::class, 'getAll']);
    Route::get('/users/stream', [UserController::class, 'stream']);
    Route::get('/users/{id}', [UserController::class, 'getById']);
    Route::get('/class-codes', [ClassCodeController::class, 'getAll']);
    Route::get('/class-codes/stats', [ClassCodeController::class, 'getStats']);
    Route::get('/class-codes/{id}', [ClassCodeController::class, 'getById'])->where('id', '[0-9]+');
});

// Only the superadmin creates, changes or removes accounts and classes.
Route::middleware('jwt.auth:superadmin')->group(function () {
    Route::post('/users/import', [DataImportController::class, 'users']);
    Route::post('/users', [UserController::class, 'create']);
    Route::patch('/users', [UserController::class, 'update']);
    Route::delete('/users', [UserController::class, 'delete']);
    Route::post('/class-codes/import', [DataImportController::class, 'classCodes']);
    Route::post('/class-codes', [ClassCodeController::class, 'create']);
    Route::patch('/class-codes/{id}', [ClassCodeController::class, 'update']);
    Route::delete('/class-codes/{id}', [ClassCodeController::class, 'delete']);
    Route::post('/class-codes/{id}/enrollments', [ClassCodeController::class, 'enrollStudents']);
    Route::delete('/class-codes/{id}/enrollments', [ClassCodeController::class, 'unenrollStudents']);
});

// ── Inventory: who may do what ──────────────────────────────────────────────
// Every staff role can look (items, stock cards, history, borrowers, export).
Route::middleware('jwt.auth:superadmin,admin,custodian,instructor')->group(function () {
    Route::get('/inventory/items', [InventoryController::class, 'getItems']);
    Route::get('/inventory/items/{id}', [InventoryController::class, 'getItemById']);
    Route::get('/inventory/items/{id}/movements', [InventoryController::class, 'getItemMovements']);
    Route::get('/inventory/movements', [InventoryController::class, 'getMovements']);
    Route::get('/inventory/required', [InventoryController::class, 'getRequiredItems']);
    Route::get('/inventory/archived', [InventoryController::class, 'getArchivedItems']);
    Route::get('/inventory/deleted', [InventoryController::class, 'getDeletedItems']);
    Route::get('/inventory/activity-logs', [InventoryController::class, 'getActivityLogs']);
    Route::get('/inventory/export', [InventoryController::class, 'export']);
    Route::get('/inventory/borrowers', [InventoryController::class, 'getAllBorrowers']);
    Route::get('/inventory/counts', [\App\Http\Controllers\StockCountController::class, 'index']);
    Route::get('/inventory/counts/{id}', [\App\Http\Controllers\StockCountController::class, 'show'])->where('id', '[0-9]+');
});

// Physical counts: the custodian submits; custodian, superadmin or admin approve.
Route::middleware('jwt.auth:superadmin,admin,custodian')->group(function () {
    Route::post('/inventory/counts/{id}/approve', [\App\Http\Controllers\StockCountController::class, 'approve'])->where('id', '[0-9]+');
    Route::post('/inventory/counts/{id}/reject', [\App\Http\Controllers\StockCountController::class, 'reject'])->where('id', '[0-9]+');
});

// Instructors may also edit an item's details (name, category, specification,
// description); updateItem refuses anything else from them.
Route::middleware('jwt.auth:superadmin,admin,custodian,instructor')->group(function () {
    Route::patch('/inventory/items/{id}', [InventoryController::class, 'updateItem']);
});

// The custodian, admin and superadmin change items, categories and stock.
Route::middleware('jwt.auth:superadmin,admin,custodian')->group(function () {
    Route::post('/inventory/categories', [InventoryController::class, 'createCategory']);
    Route::patch('/inventory/categories/{id}', [InventoryController::class, 'updateCategory']);
    Route::delete('/inventory/categories/{id}', [InventoryController::class, 'deleteCategory']);

    Route::post('/inventory/items', [InventoryController::class, 'createItem']);
    Route::post('/inventory/items/bulk', [InventoryController::class, 'bulkCreateItems']);
    Route::delete('/inventory/items/bulk-delete', [InventoryController::class, 'bulkDeleteItems']);
    Route::delete('/inventory/items/{id}', [InventoryController::class, 'deleteItem']);
    Route::post('/inventory/items/{id}/adjust', [InventoryController::class, 'adjustStock']);
    Route::post('/inventory/items/{id}/reconcile-stock', [InventoryController::class, 'reconcileStock']);
    Route::post('/inventory/items/{id}/condition', [InventoryController::class, 'changeCondition']);
    Route::post('/inventory/counts', [\App\Http\Controllers\StockCountController::class, 'store']);

    Route::patch('/inventory/required', [InventoryController::class, 'bulkUpdateRequired']);
    Route::post('/inventory/archived', [InventoryController::class, 'restoreArchivedItem']);
    Route::post('/inventory/deleted', [InventoryController::class, 'restoreDeletedItem']);
    Route::delete('/inventory/deleted', [InventoryController::class, 'permanentlyDelete']);
    Route::post('/inventory/upload', [InventoryController::class, 'uploadImage']);
});

Route::middleware('jwt.auth:superadmin')->group(function () {
    Route::get('/security/settings', [SecurityAuditController::class, 'getSecuritySettings']);
    Route::put('/security/settings', [SecurityAuditController::class, 'updateSecuritySettings']);
    Route::get('/security/sessions', [SecurityAuditController::class, 'getSessions']);
    Route::post('/security/sessions/{userId}/revoke', [SecurityAuditController::class, 'revokeSessions']);
    Route::get('/security/audit', [SecurityAuditController::class, 'getAuditReport']);
    Route::post('/security/audit', [SecurityAuditController::class, 'runAuditReport']);
    Route::get('/security/failed-logins', [SecurityAuditController::class, 'getFailedLogins']);
    Route::delete('/security/failed-logins', [SecurityAuditController::class, 'clearFailedLogins']);
    Route::get('/auth/audit-events', [SecurityAuditController::class, 'getAuthEvents']);
    Route::get('/audit/request-events', [SecurityAuditController::class, 'getRequestEvents']);
});

// Sample data and reset (superadmin Settings).
Route::middleware('jwt.auth:superadmin')->prefix('system-data')->group(function () {
    Route::get('/', [SystemDataController::class, 'status']);
    Route::post('/sample', [SystemDataController::class, 'sampleOn']);
    Route::delete('/sample', [SystemDataController::class, 'sampleOff']);
    Route::get('/reset-preview', [SystemDataController::class, 'resetPreview']);
    Route::get('/backup/{table}', [SystemDataController::class, 'backup']);
    Route::post('/reset', [SystemDataController::class, 'reset']);
});

// Role dashboards: read-only figures no other endpoint provides, one per role.
Route::middleware('jwt.auth:superadmin')->get('/dashboard/superadmin', [RoleDashboardController::class, 'superadmin']);
Route::middleware('jwt.auth:instructor')->get('/dashboard/instructor', [RoleDashboardController::class, 'instructor']);
Route::middleware('jwt.auth:student')->get('/dashboard/student', [RoleDashboardController::class, 'student']);

// Borrowing policy: read by any signed-in user (Transactions), changed by staff.
Route::middleware('jwt.auth')->get('/borrow-settings', [SecurityAuditController::class, 'getBorrowSettings']);
Route::middleware('jwt.auth:admin,superadmin,custodian')->patch('/borrow-settings', [SecurityAuditController::class, 'updateBorrowSettings']);
