<?php

namespace Plugin\EntryGroup;

use App\Services\Plugin\AbstractPlugin;
use Illuminate\Support\Facades\Log;
use Plugin\EntryGroup\Services\EntryGroupService;
use Plugin\EntryGroup\Services\BackupService;
use Illuminate\Console\Scheduling\Schedule;

class Plugin extends AbstractPlugin
{
    private array $entryDomains = [];
    private ?EntryGroupService $service = null;

    /**
     * ✅ 新增：节点ID固定域名映射
     * 读取自 group_domains 文本框里的规则：
     * $12:zlxgzx.trafficmanager.net
     * $15:zljp.trafficmanager.net
     */
    private array $fixedNodeIdDomains = [];

    public function boot(): void
    {
        // 解析全局入口域名列表
        $domains = $this->getConfig('entry_domains', '');
        $this->entryDomains = array_filter(
            array_map('trim', explode("\n", $domains))
        );

        if (empty($this->entryDomains)) {
            Log::warning('EntryGroup: No entry domains configured');
            return;
        }

        // ===== ✅ 新增：无论是否启用权限组模式，都解析 $id:domain 规则 =====
        $groupConfigAll = $this->getConfig('group_domains', '');
        $this->fixedNodeIdDomains = $this->parseFixedNodeIdDomains($groupConfigAll);

        // 解析权限组入口配置
        $enableGroupMode = $this->getConfig('enable_group_mode', false);
        $groupDomains = [];

        if ($enableGroupMode) {
            $groupDomains = $this->parseGroupDomains($groupConfigAll);
        }

        // 初始化Redis服务
        try {
            $this->service = new EntryGroupService(
                $this->entryDomains,
                $this->getConfig('allocation_method', 'hash'),
                $this->getConfig('redis_db', 3),
                $this->getConfig('cache_ttl', 0),
                $enableGroupMode,
                $groupDomains
            );

            // 注册核心钩子
            $this->filter('protocol.servers.filtered', [$this, 'replaceServerHosts'], 10);

            if ($this->getConfig('enable_logging', true)) {
                Log::info('EntryGroup: Plugin booted successfully', [
                    'global_domains_count' => count($this->entryDomains),
                    'group_mode_enabled' => $enableGroupMode,
                    'configured_groups' => count($groupDomains),
                    'fixed_node_rules_count' => count($this->fixedNodeIdDomains),
                    'redis_db' => $this->getConfig('redis_db', 3),
                    'allocation_method' => $this->getConfig('allocation_method', 'hash')
                ]);
            }
        } catch (\Exception $e) {
            Log::error('EntryGroup: Failed to initialize plugin', [
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString()
            ]);
        }
    }

    /**
     * ✅ 新增：解析节点ID固定域名规则
     * 格式：
     * $12:example.com
     * $15:example.com
     */
    private function parseFixedNodeIdDomains(string $config): array
    {
        $map = [];
        $lines = array_filter(array_map('trim', explode("\n", (string)$config)));

        foreach ($lines as $line) {
            if ($line === '' || str_starts_with($line, '#')) {
                continue;
            }
            if (!str_starts_with($line, '$')) {
                continue;
            }

            $line = ltrim($line, '$');

            if (!str_contains($line, ':')) {
                Log::warning('EntryGroup: Invalid fixed node-id config line', ['line' => $line]);
                continue;
            }

            [$idStr, $domain] = explode(':', $line, 2);
            $idStr = trim($idStr);
            $domain = trim($domain);

            if ($idStr === '' || !ctype_digit($idStr) || $domain === '') {
                Log::warning('EntryGroup: Invalid fixed node-id rule', ['line' => $line]);
                continue;
            }

            $map[(int)$idStr] = $domain;
        }

        return $map;
    }

    /**
     * 解析权限组域名配置
     * 格式：group_id:domain1,domain2,domain3
     */
    private function parseGroupDomains(string $config): array
    {
        $groupDomains = [];
        $lines = array_filter(array_map('trim', explode("\n", $config)));

        foreach ($lines as $line) {
            // 跳过注释和空行
            if (empty($line) || str_starts_with($line, '#')) {
                continue;
            }

            // ✅ 新增：跳过节点ID固定域名规则行（$12:xxx），避免误判为 group 配置
            if (str_starts_with($line, '$')) {
                continue;
            }

            // 解析格式：group_id:domain1,domain2,domain3
            if (!str_contains($line, ':')) {
                Log::warning('EntryGroup: Invalid group domain config line', ['line' => $line]);
                continue;
            }

            [$groupIdStr, $domainsStr] = explode(':', $line, 2);
            $groupId = (int)trim($groupIdStr);

            if ($groupId <= 0) {
                Log::warning('EntryGroup: Invalid group ID', ['line' => $line]);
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

    /**
     * 替换节点列表中的Host
     * 这是插件的核心功能：让不同用户看到不同的节点入口域名
     */
    public function replaceServerHosts(array $servers): array
    {
        if (!$this->service) {
            return $servers;
        }

        $user = auth()->user();
        if (!$user) {
            return $servers;
        }

        try {
            $ua = request()->header('User-Agent', '') ?? '';
            $mozillaGroup = (int) $this->getConfig('ua_mozilla_override_group_id', 0);
            $useMozillaPool = $mozillaGroup > 0 && stripos($ua, 'Mozilla') !== false;

            if ($useMozillaPool) {
                $assignedDomain = $this->service->getUserDomain($user->id, $mozillaGroup, false);
                $poolGroupId = $mozillaGroup;
            } else {
                $assignedDomain = $this->service->getUserDomain($user->id);
                $poolGroupId = $user->group_id ?? null;
            }

            if (!$assignedDomain) {
                return $servers;
            }

            $manualSingle = $this->service->isManualEntryAssignment($user->id);

            $originalHosts = [];
            $fixedApplied = [];
            $poolIndex = 0;
            $groupId = is_numeric($poolGroupId) ? (int) $poolGroupId : null;

            foreach ($servers as &$server) {
                if (!isset($server['host'])) {
                    continue;
                }

                // 记录原始host（用于调试）
                if (!in_array($server['host'], $originalHosts, true)) {
                    $originalHosts[] = $server['host'];
                }
                $server['_original_host'] = $server['host'];

                // ===== ✅ 新增：按节点ID固定域名（最高优先级）=====
                // 注意：是否存在这些字段，取决于面板输出的 server 结构
                $nodeId = $server['id'] ?? $server['server_id'] ?? $server['node_id'] ?? null;

                if ($nodeId !== null) {
                    $nodeIdInt = (int)$nodeId;
                    if (isset($this->fixedNodeIdDomains[$nodeIdInt])) {
                        $server['host'] = $this->fixedNodeIdDomains[$nodeIdInt];
                        $server['_entry_group_type'] = 'fixed_node_id';
                        $fixedApplied[] = $nodeIdInt;
                        continue;
                    }
                }

                // 手动分配：全节点同一入口，不按 random/round_robin 打散
                if ($manualSingle) {
                    $server['host'] = $assignedDomain;
                    $server['_entry_group_type'] = 'user_assigned';
                    continue;
                }

                // 自动：按分配方式解析本节点入口（多域名时 random/round_robin 可节点间分散）
                $perNodeDomain = $this->service->resolveSubscriptionDomain(
                    $user->id,
                    is_numeric($groupId) ? (int) $groupId : null,
                    $nodeId,
                    $poolIndex
                );
                $poolIndex++;

                if ($perNodeDomain === null || $perNodeDomain === '') {
                    $server['host'] = $assignedDomain;
                } else {
                    $server['host'] = $perNodeDomain;
                }
                $server['_entry_group_type'] = 'user_assigned';
            }

            if ($this->getConfig('enable_logging', true)) {
                Log::debug('EntryGroup: Replaced server hosts', [
                    'user_id' => $user->id,
                    'assigned_domain' => $assignedDomain,
                    'ua_mozilla_override' => $useMozillaPool ? $mozillaGroup : null,
                    'allocation_method' => $this->getConfig('allocation_method', 'hash'),
                    'fixed_rules_count' => count($this->fixedNodeIdDomains),
                    'fixed_applied_node_ids' => array_values(array_unique($fixedApplied)),
                    'original_hosts' => $originalHosts,
                    'server_count' => count($servers)
                ]);
            }

            return $servers;
        } catch (\Exception $e) {
            Log::error('EntryGroup: Failed to replace server hosts', [
                'user_id' => $user->id,
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString()
            ]);

            // 出错时返回原始数据，不影响用户使用
            return $servers;
        }
    }

    /**
     * 注册定时任务
     */
    public function schedule(Schedule $schedule): void
    {
        // 检查是否启用自动备份
        if (!$this->getConfig('enable_backup', false)) {
            return;
        }

        if (!$this->service) {
            return;
        }

        $backupTime = $this->getConfig('backup_time', '03:00');
        $retentionDays = $this->getConfig('backup_retention_days', 30);

        // 定时备份任务
        $schedule->call(function () {
            try {
                $backup = new BackupService($this->service);
                $path = $backup->backupToFile();

                Log::info('EntryGroup: Automatic backup created', [
                    'path' => $path,
                    'time' => date('Y-m-d H:i:s')
                ]);
            } catch (\Exception $e) {
                Log::error('EntryGroup: Automatic backup failed', [
                    'error' => $e->getMessage()
                ]);
            }
        })->dailyAt($backupTime);

        // 清理旧备份任务
        if ($retentionDays > 0) {
            $schedule->call(function () use ($retentionDays) {
                try {
                    $backup = new BackupService($this->service);
                    $deleted = $backup->cleanOldBackups($retentionDays);

                    if ($deleted > 0) {
                        Log::info('EntryGroup: Cleaned old backups', [
                            'deleted_count' => $deleted,
                            'retention_days' => $retentionDays
                        ]);
                    }
                } catch (\Exception $e) {
                    Log::error('EntryGroup: Failed to clean old backups', [
                        'error' => $e->getMessage()
                    ]);
                }
            })->daily();
        }
    }
}
