<?php

namespace Plugin\EntryGroup\Controllers\Admin;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Plugin\EntryGroup\Services\EntryGroupService;
use Plugin\EntryGroup\Services\BackupService;

class EntryGroupController extends Controller
{
    private EntryGroupService $service;
    private ?BackupService $backupService = null;

    public function __construct()
    {
        // 从插件实例获取配置
        $plugin = app(\App\Services\Plugin\PluginManager::class)
            ->getEnabledPlugins()['entry_group'] ?? null;

        if (!$plugin) {
            abort(400, '入口分组插件未启用');
        }

        $domains = array_filter(
            array_map('trim', explode("\n", $plugin->getConfig('entry_domains', '')))
        );

        if (empty($domains)) {
            abort(400, '插件未配置入口域名');
        }

        // 解析权限组配置
        $enableGroupMode = $plugin->getConfig('enable_group_mode', false);
        $groupDomains = [];

        if ($enableGroupMode) {
            $groupConfig = $plugin->getConfig('group_domains', '');
            $groupDomains = $this->parseGroupDomains($groupConfig);
        }

        $this->service = new EntryGroupService(
            $domains,
            $plugin->getConfig('allocation_method', 'hash'),
            $plugin->getConfig('redis_db', 3),
            $plugin->getConfig('cache_ttl', 0),
            $enableGroupMode,
            $groupDomains
        );

        // 如果启用备份，初始化备份服务
        if ($plugin->getConfig('enable_backup', false)) {
            $this->backupService = new BackupService($this->service);
        }
    }

    /**
     * 获取统计信息
     */
    public function statistics(Request $request)
    {
        $useCache = $request->input('cache', true);
        $stats = $this->service->getStatistics($useCache);

        return response()->json([
            'data' => $stats
        ]);
    }

    /**
     * 获取按权限组分类的统计信息
     */
    public function groupStatistics(Request $request)
    {
        $useCache = $request->input('cache', true);
        $stats = $this->service->getGroupStatistics($useCache);

        if (empty($stats)) {
            return response()->json([
                'message' => '权限组模式未启用或无数据'
            ], 400);
        }

        return response()->json([
            'data' => $stats
        ]);
    }

    /**
     * 搜索用户
     */
    public function searchUsers(Request $request)
    {
        $keyword = $request->input('keyword', '');
        $limit = $request->input('limit', 20);

        if (empty($keyword)) {
            return response()->json([
                'message' => '请提供搜索关键词'
            ], 400);
        }

        $users = $this->service->searchUsers($keyword, $limit);

        return response()->json([
            'data' => $users
        ]);
    }

    /**
     * 获取指定域名下的所有用户
     */
    public function getUsersByDomain(Request $request, string $domain)
    {
        $page = max(1, (int)$request->input('page', 1));
        $pageSize = max(1, min(100, (int)$request->input('page_size', 50)));

        try {
            $result = $this->service->getUsersByDomain($domain, $page, $pageSize);

            return response()->json($result);
        } catch (\Exception $e) {
            return response()->json([
                'message' => $e->getMessage()
            ], 400);
        }
    }

    /**
     * 手动分配用户到指定域名
     */
    public function assignUser(Request $request)
    {
        $request->validate([
            'user_id' => 'required|integer|exists:v2_user,id',
            'domain' => 'required|string',
            'note' => 'nullable|string|max:500'
        ]);

        try {
            $this->service->assignUserToDomain(
                $request->input('user_id'),
                $request->input('domain'),
                $request->user()->id,
                $request->input('note')
            );

            return response()->json([
                'message' => '分配成功'
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'message' => $e->getMessage()
            ], 400);
        }
    }

    /**
     * 批量分配用户
     */
    public function batchAssign(Request $request)
    {
        $request->validate([
            'user_ids' => 'required|array|min:1',
            'user_ids.*' => 'integer|exists:v2_user,id',
            'domain' => 'required|string'
        ]);

        try {
            $count = $this->service->batchAssignUsers(
                $request->input('user_ids'),
                $request->input('domain'),
                $request->user()->id
            );

            return response()->json([
                'message' => "成功分配 {$count} 个用户"
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'message' => $e->getMessage()
            ], 400);
        }
    }

    /**
     * 重置用户为自动分配
     */
    public function resetUser(Request $request)
    {
        $request->validate([
            'user_id' => 'required|integer|exists:v2_user,id'
        ]);

        try {
            $this->service->resetUserToAuto($request->input('user_id'));

            return response()->json([
                'message' => '重置成功，已恢复为自动分配'
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'message' => $e->getMessage()
            ], 400);
        }
    }

    /**
     * 导出手动分配记录
     */
    public function export(Request $request)
    {
        try {
            $assignments = $this->service->exportManualAssignments();

            return response()->json([
                'data' => $assignments,
                'total' => count($assignments)
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'message' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * 清空所有分配数据（危险操作）
     */
    public function clearAll(Request $request)
    {
        // 需要二次确认
        $confirm = $request->input('confirm');
        if ($confirm !== 'YES_CLEAR_ALL') {
            return response()->json([
                'message' => '需要确认参数：confirm=YES_CLEAR_ALL'
            ], 400);
        }

        try {
            $this->service->clearAllAssignments();

            return response()->json([
                'message' => '已清空所有分配数据'
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'message' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * 创建手动备份
     */
    public function createBackup(Request $request)
    {
        if (!$this->backupService) {
            return response()->json([
                'message' => '备份功能未启用'
            ], 400);
        }

        try {
            $path = $this->backupService->backupToFile();

            return response()->json([
                'message' => '备份创建成功',
                'path' => $path
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'message' => '备份失败：' . $e->getMessage()
            ], 500);
        }
    }

    /**
     * 列出所有备份
     */
    public function listBackups(Request $request)
    {
        if (!$this->backupService) {
            return response()->json([
                'message' => '备份功能未启用'
            ], 400);
        }

        try {
            $backups = $this->backupService->listBackups();

            return response()->json([
                'data' => $backups,
                'total' => count($backups)
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'message' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * 从备份恢复
     */
    public function restoreBackup(Request $request)
    {
        if (!$this->backupService) {
            return response()->json([
                'message' => '备份功能未启用'
            ], 400);
        }

        $request->validate([
            'path' => 'required|string'
        ]);

        try {
            $result = $this->backupService->restoreFromFile($request->input('path'));

            return response()->json([
                'message' => '恢复完成',
                'result' => $result
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'message' => '恢复失败：' . $e->getMessage()
            ], 400);
        }
    }

    /**
     * 删除备份
     */
    public function deleteBackup(Request $request)
    {
        if (!$this->backupService) {
            return response()->json([
                'message' => '备份功能未启用'
            ], 400);
        }

        $request->validate([
            'path' => 'required|string'
        ]);

        try {
            $this->backupService->deleteBackup($request->input('path'));

            return response()->json([
                'message' => '备份已删除'
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'message' => $e->getMessage()
            ], 400);
        }
    }

    /**
     * 解析权限组域名配置
     */
    private function parseGroupDomains(string $config): array
    {
        $groupDomains = [];
        $lines = array_filter(array_map('trim', explode("\n", $config)));

        foreach ($lines as $line) {
            if (empty($line) || str_starts_with($line, '#')) {
                continue;
            }

            if (!str_contains($line, ':')) {
                continue;
            }

            list($groupIdStr, $domainsStr) = explode(':', $line, 2);
            $groupId = (int)trim($groupIdStr);
            
            if ($groupId <= 0) {
                continue;
            }

            $domains = array_filter(
                array_map('trim', explode(',', $domainsStr))
            );

            if (!empty($domains)) {
                $groupDomains[$groupId] = $domains;
            }
        }

        return $groupDomains;
    }
}

