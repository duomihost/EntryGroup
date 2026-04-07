<?php

use Illuminate\Support\Facades\Route;
use Plugin\EntryGroup\Controllers\Admin\EntryGroupController;

// 管理端API
Route::group([
    'prefix' => 'api/v2/admin/entry-group',
    'middleware' => ['auth:sanctum', 'admin']
], function () {
    // 统计信息
    Route::get('/statistics', [EntryGroupController::class, 'statistics']);
    
    // 按权限组分类的统计信息
    Route::get('/group-statistics', [EntryGroupController::class, 'groupStatistics']);
    
    // 搜索用户
    Route::get('/search', [EntryGroupController::class, 'searchUsers']);
    
    // 获取指定域名下的用户（分页）
    Route::get('/domain/{domain}/users', [EntryGroupController::class, 'getUsersByDomain']);
    
    // 手动分配用户
    Route::post('/assign', [EntryGroupController::class, 'assignUser']);
    
    // 批量分配
    Route::post('/batch-assign', [EntryGroupController::class, 'batchAssign']);
    
    // 重置为自动分配
    Route::post('/reset', [EntryGroupController::class, 'resetUser']);
    
    // 导出手动分配记录
    Route::get('/export', [EntryGroupController::class, 'export']);
    
    // 清空所有数据（危险操作，需要确认）
    Route::post('/clear-all', [EntryGroupController::class, 'clearAll']);
    
    // 备份管理
    Route::post('/backup', [EntryGroupController::class, 'createBackup']);
    Route::get('/backups', [EntryGroupController::class, 'listBackups']);
    Route::post('/restore', [EntryGroupController::class, 'restoreBackup']);
    Route::delete('/backup', [EntryGroupController::class, 'deleteBackup']);
});

