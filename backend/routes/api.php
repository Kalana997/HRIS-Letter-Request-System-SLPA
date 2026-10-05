<?php

use App\Http\Controllers\Admin\AuditLogController;
use App\Http\Controllers\Admin\EmployeeAccountController;
use App\Http\Controllers\Admin\LetterPreviewController;
use App\Http\Controllers\Admin\LetterRequestController;
use App\Http\Controllers\Admin\LetterTemplateController;
use App\Http\Controllers\AdminPasswordResetController;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\DashboardSummaryController;
use App\Http\Controllers\EmailVerificationController;
use App\Http\Controllers\Employee\LetterRequestController as EmployeeLetterRequestController;
use App\Http\Controllers\Employee\LetterTypeController;
use App\Http\Controllers\Employee\ProfilePhotoController;
use App\Http\Controllers\Employee\TemplateRequirementController;
use App\Http\Controllers\EmployeePasswordResetController;
use App\Http\Controllers\EmployeeRegistrationController;
use App\Http\Controllers\LetterDocumentController;
use App\Http\Controllers\NotificationController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

Route::post('/login', [AuthController::class, 'login'])
    ->middleware('throttle:login');

Route::post('/admin/password/forgot', [AdminPasswordResetController::class, 'requestLink'])->middleware('throttle:admin-password-forgot');
Route::post('/admin/password/reset', [AdminPasswordResetController::class, 'reset'])->middleware('throttle:admin-password-reset');
Route::post('/employee/password/forgot', [EmployeePasswordResetController::class, 'requestLink'])->middleware('throttle:employee-password-forgot');
Route::post('/employee/password/reset', [EmployeePasswordResetController::class, 'reset'])->middleware('throttle:employee-password-reset');

Route::post('/login/otp', [AuthController::class, 'verifyOtp'])->middleware('throttle:otp-verify');
Route::post('/login/otp/resend', [AuthController::class, 'resendOtp'])->middleware('throttle:otp-resend');
Route::get('/email/verify/{id}/{hash}', [EmailVerificationController::class, 'verify'])->middleware(['signed:relative', 'throttle:20,1,email-verify'])->name('email.verify');
Route::post('/email/verification/resend', [EmailVerificationController::class, 'resend'])->middleware('throttle:verification-resend');

Route::post('/employee/register', [EmployeeRegistrationController::class, 'store'])
    ->middleware('throttle:5,1,employee-registration')->name('employee.register');
Route::post('/employee/application', [EmployeeRegistrationController::class, 'application'])->middleware('throttle:5,1,employee-application');
Route::post('/employee/application/resubmit', [EmployeeRegistrationController::class, 'resubmit'])->middleware('throttle:5,1,employee-resubmission');

Route::middleware('auth.token')->group(function () {
    Route::get('/user', function (Request $request) {
        return response()->json([
            'user' => $request->user()->role === 'employee' ? $request->user()->sessionData() : $request->user(),
        ]);
    });

    Route::post('/logout', [AuthController::class, 'logout']);

    Route::middleware('role:employee')->group(function () {
        Route::get('/employee/profile/photo', ProfilePhotoController::class);
        Route::get('/employee/dashboard/summary', [DashboardSummaryController::class, 'employee']);
        Route::get('/employee/notifications', [NotificationController::class, 'index']);
        Route::get('/employee/notifications/unread-count', [NotificationController::class, 'unreadCount']);
        Route::patch('/employee/notifications/read-all', [NotificationController::class, 'markAllRead']);
        Route::patch('/employee/notifications/{id}/read', [NotificationController::class, 'markRead']);
        Route::get('/employee/letter-types', [LetterTypeController::class, 'index']);
        Route::get('/employee/letter-types/{id}/requirements', [TemplateRequirementController::class, 'show']);
        Route::post('/employee/letter-types/requirements', [TemplateRequirementController::class, 'combined']);
        Route::get('/employee/letter-requests', [EmployeeLetterRequestController::class, 'index']);
        Route::post('/employee/letter-requests', [EmployeeLetterRequestController::class, 'store']);
        Route::get('/employee/letter-requests/{requestId}/documents/{documentId}/pdf', [LetterDocumentController::class, 'pdf']);
        Route::get('/employee/test', function () {
            return response()->json([
                'message' => 'Employee access granted.',
            ]);
        });
    });

    Route::middleware('role:admin')->group(function () {
        Route::get('/admin/audit-logs', [AuditLogController::class, 'index']);
        Route::get('/admin/letter-templates', [LetterTemplateController::class, 'index']);
        Route::get('/admin/letter-templates/{id}', [LetterTemplateController::class, 'show']);
        Route::put('/admin/letter-templates/{id}', [LetterTemplateController::class, 'update']);
        Route::post('/admin/letter-templates/import', [LetterTemplateController::class, 'import']);
        Route::post('/admin/letter-templates', [LetterTemplateController::class, 'store']);
        Route::put('/admin/employee-accounts/{id}/templates', [EmployeeAccountController::class, 'templates']);
        Route::get('/admin/employee-accounts', [EmployeeAccountController::class, 'index']);
        Route::get('/admin/employee-accounts/{id}', [EmployeeAccountController::class, 'show']);
        Route::put('/admin/employee-accounts/{id}', [EmployeeAccountController::class, 'update']);
        Route::get('/admin/employee-accounts/{id}/photo', [EmployeeAccountController::class, 'photo']);
        Route::post('/admin/employee-accounts/{id}/approve', [EmployeeAccountController::class, 'approve']);
        Route::post('/admin/employee-accounts/{id}/reject', [EmployeeAccountController::class, 'reject']);
        Route::get('/admin/dashboard/summary', [DashboardSummaryController::class, 'admin']);
        Route::get('/admin/notifications', [NotificationController::class, 'index']);
        Route::get('/admin/notifications/unread-count', [NotificationController::class, 'unreadCount']);
        Route::patch('/admin/notifications/read-all', [NotificationController::class, 'markAllRead']);
        Route::patch('/admin/notifications/{id}/read', [NotificationController::class, 'markRead']);
        Route::get('/admin/letter-requests', [LetterRequestController::class, 'index']);
        Route::get('/admin/letter-requests/{id}', [LetterRequestController::class, 'show']);
        Route::post('/admin/letter-requests/{id}/preview', [LetterPreviewController::class, 'store']);
        Route::get('/admin/letter-requests/{id}/preview/{previewId}', [LetterPreviewController::class, 'download']);
        Route::post('/admin/letter-requests/{id}/approve', [LetterRequestController::class, 'approve']);
        Route::post('/admin/letter-requests/{id}/reject', [LetterRequestController::class, 'reject']);
        Route::get('/admin/letter-requests/{requestId}/documents/{documentId}/pdf', [LetterDocumentController::class, 'pdf']);
        Route::get('/admin/test', function () {
            return response()->json([
                'message' => 'Admin access granted.',
            ]);
        });
    });
});
