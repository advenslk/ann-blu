<?php

use Illuminate\Support\Facades\Route;
use HelzerX\Broadcast\Http\Controllers\Admin\BroadcastController;
use HelzerX\Broadcast\Http\Controllers\Admin\MaintenanceController;
use HelzerX\Broadcast\Http\Controllers\Admin\IntegrationController;

Route::prefix('admin/helzerx-broadcast')
    ->name('admin.helzerx.')
    ->middleware(['web', 'auth', \Pterodactyl\Http\Middleware\AdminAuthenticate::class])
    ->group(function () {
        Route::get('/', [BroadcastController::class, 'index'])->name('broadcast.index');
        Route::get('/create', [BroadcastController::class, 'create'])->name('broadcast.create');
        Route::post('/announcements', [BroadcastController::class, 'store'])->name('broadcast.store');
        Route::get('/announcements/{announcement}', [BroadcastController::class, 'show'])->name('broadcast.show');
        Route::post('/announcements/{announcement}/cancel', [BroadcastController::class, 'cancel'])->name('broadcast.cancel');
        Route::post('/preview-targets', [BroadcastController::class, 'previewTargets'])->name('broadcast.preview-targets');
        Route::post('/preview-render', [BroadcastController::class, 'previewRender'])->name('broadcast.preview-render');

        Route::get('/maintenance', [MaintenanceController::class, 'index'])->name('maintenance.index');
        Route::post('/maintenance', [MaintenanceController::class, 'store'])->name('maintenance.store');
        Route::post('/maintenance/{schedule}/cancel', [MaintenanceController::class, 'cancel'])->name('maintenance.cancel');
        Route::patch('/maintenance/{schedule}/reschedule', [MaintenanceController::class, 'reschedule'])->name('maintenance.reschedule');
        Route::post('/maintenance/{schedule}/abort', [MaintenanceController::class, 'emergencyAbort'])->name('maintenance.abort');

        Route::get('/integrations', [IntegrationController::class, 'index'])->name('integrations.index');
        Route::post('/integrations/{server}/provision', [IntegrationController::class, 'provision'])->name('integrations.provision');
        Route::post('/integrations/{server}/rotate', [IntegrationController::class, 'rotate'])->name('integrations.rotate');
        Route::post('/integrations/{server}/revoke', [IntegrationController::class, 'revoke'])->name('integrations.revoke');
        Route::patch('/integrations/{server}/adapter', [IntegrationController::class, 'updateAdapter'])->name('integrations.adapter');

        Route::get('/audit-logs', [BroadcastController::class, 'auditLogs'])->name('audit.index');
    });
