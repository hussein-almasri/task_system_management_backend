
<?php

use App\Http\Controllers\AuthController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\DepartmentController;
use App\Http\Controllers\NotificationController;
use App\Http\Controllers\ReportController;
use App\Http\Controllers\RoleController;
use App\Http\Controllers\TaskArchiveController;
use App\Http\Controllers\TaskAssignmentController;
use App\Http\Controllers\TaskAttachmentController;
use App\Http\Controllers\TaskCommentController;
use App\Http\Controllers\TaskController;
use App\Http\Controllers\UserController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

// Login - does not require authentication
Route::post('/login', [AuthController::class, 'login'])->middleware('throttle:5,1');

// Password reset - does not require authentication
Route::post('/password/email', [AuthController::class, 'sendResetLinkEmail'])->middleware('throttle:password.email');
Route::post('/password/reset', [AuthController::class, 'reset'])->middleware('throttle:password.reset');

Route::middleware(['auth:sanctum', 'active', 'throttle:auth.api'])->group(function () {
    Route::post('/logout', [AuthController::class, 'logout']);

    Route::get('/me', function (Request $request) {
        return $request->user()->load(['role', 'department']);
    });

    Route::middleware('role:admin,department_manager')->group(function () {
        Route::get('/users', [UserController::class, 'index']);
        Route::get('/users/{user}', [UserController::class, 'show'])->whereNumber('user');
    });

    Route::middleware('role:admin')->group(function () {
        Route::post('/users', [UserController::class, 'store']);
        Route::put('/users/{user}', [UserController::class, 'update'])->whereNumber('user');
        Route::patch('/users/{user}/status', [UserController::class, 'updateStatus'])->whereNumber('user');

        Route::get('/departments', [DepartmentController::class, 'index']);
        Route::post('/departments', [DepartmentController::class, 'store']);
        Route::get('/departments/{department}', [DepartmentController::class, 'show'])->whereNumber('department');
        Route::put('/departments/{department}', [DepartmentController::class, 'update'])->whereNumber('department');
        Route::delete('/departments/{department}', [DepartmentController::class, 'destroy'])->whereNumber('department');

        Route::get('/roles', [RoleController::class, 'index']);

        Route::get('/dashboard/recent-activities', [DashboardController::class, 'recentActivities']);
    });

    Route::middleware('role:admin,department_manager,employee')->group(function () {
        Route::get('/reports', [ReportController::class, 'index']);
        Route::get('/tasks', [TaskController::class, 'index']);
        Route::get('/tasks/upcoming', [TaskController::class, 'upcoming']);
        Route::get('/tasks/{task}', [TaskController::class, 'show'])->whereNumber('task');
        Route::get('/tasks/{task}/history', [TaskController::class, 'history'])->whereNumber('task');
        Route::get('/tasks/{task}/assignments', [TaskAssignmentController::class, 'index'])->whereNumber('task');
        Route::patch('/tasks/{task}/status', [TaskController::class, 'updateStatus'])->whereNumber('task');
        Route::get('/tasks/{task}/comments', [TaskCommentController::class, 'index'])->whereNumber('task');
        Route::post('/tasks/{task}/comments', [TaskCommentController::class, 'store'])->whereNumber('task');
        Route::patch('/tasks/{task}/comments/{comment}', [TaskCommentController::class, 'update'])->whereNumber('task')->whereNumber('comment');
        Route::delete('/tasks/{task}/comments/{comment}', [TaskCommentController::class, 'destroy'])->whereNumber('task')->whereNumber('comment');
        Route::get('/notifications', [NotificationController::class, 'index']);
        Route::patch('/notifications/read-all', [NotificationController::class, 'markAllAsRead']);
        Route::patch('/notifications/{notification}/read', [NotificationController::class, 'markAsRead'])->whereNumber('notification');
        Route::get('/tasks/{task}/attachments', [TaskAttachmentController::class, 'index'])->whereNumber('task');
        Route::post('/tasks/{task}/attachments', [TaskAttachmentController::class, 'store'])->whereNumber('task');
        Route::get('/tasks/{task}/attachments/{attachment}/download', [TaskAttachmentController::class, 'download'])
            ->whereNumber('task')
            ->whereNumber('attachment');
    });

    Route::middleware('role:admin,department_manager')->group(function () {
        Route::get('/tasks/trash', [TaskController::class, 'trash']);
        Route::patch('/tasks/{task}/restore', [TaskController::class, 'restore'])->whereNumber('task');
        Route::delete('/tasks/{task}/force', [TaskController::class, 'forceArchive'])->whereNumber('task');
        Route::post('/tasks', [TaskController::class, 'store']);
        Route::put('/tasks/{task}', [TaskController::class, 'update'])->whereNumber('task');
        Route::delete('/tasks/{task}', [TaskController::class, 'destroy'])->whereNumber('task');
        Route::post('/tasks/{task}/assignments', [TaskAssignmentController::class, 'store'])->whereNumber('task');
        Route::delete('/tasks/{task}/assignments/{user}', [TaskAssignmentController::class, 'destroy'])->whereNumber('task')->whereNumber('user');
        Route::get('/task-archives', [TaskArchiveController::class, 'index']);
        Route::get('/task-archives/{archive}', [TaskArchiveController::class, 'show'])->whereNumber('archive');
    });
});
