<?php

namespace Plugin\EntryGroup\Services;

use App\Models\User;
use Illuminate\Support\Facades\Log;

class EntryGroupService
{
    private array $entryDomains;
    private string $allocationMethod;
    private $redis;
    private int $cacheTtl;
    private bool $enableGroupMode;
    private array $groupDomains;

    // Redis Key 前缀
    private const KEY_USER = 'entry_group:user:';           // entry_group:user:{userId}
    private const KEY_DOMAIN_MANUAL = 'entry_group:domain:';// entry_group:domain:{domain}:manual
    private const KEY_MANUAL_USERS = 'entry_group:manual_users';
    private const KEY_STATS = 'entry_group:stats';
    private const KEY_GROUP_STATS = 'entry_group:group_stats'; // 权限组统计缓存

    public function __construct(
        array $entryDomains, 
        string $allocationMethod = 'hash',
        int $redisDb = 3,
        int $cacheTtl = 0,
        bool $enableGroupMode = false,
        array $groupDomains = []
    ) {
        $this->entryDomains = $entryDomains;
        $this->allocationMethod = $allocationMethod;
        $this->cacheTtl = $cacheTtl;
        $this->enableGroupMode = $enableGroupMode;
        $this->groupDomains = $groupDomains;
        
        // 连接到指定的Redis DB
        $connection = new RedisConnection($redisDb);
        $this->redis = $connection->getClient();
    }

    /**
     * 获取用户分配的域名（优先级：手动 > 权限组自动 > 全局自动）
     *
     * @param bool $persistAutoAssignment 为 false 时：仅按传入的 groupId 计算自动分配结果，不写 Redis（用于 UA 等「仅本次请求」覆盖，避免与客户端订阅缓存打架）
     */
    public function getUserDomain(int $userId, ?int $groupId = null, bool $persistAutoAssignment = true): ?string
    {
        // 如果没有传入groupId，尝试从数据库获取
        if ($groupId === null) {
            $user = User::find($userId);
            $groupId = $user?->group_id;
        }

        // 检查是否有手动分配
        $userKey = self::KEY_USER . $userId;
        $assignment = $this->redis->hGetAll($userKey);
        
        // hGetAll 在phpredis中返回array或false
        // 确保类型安全
        if ($assignment === false || !is_array($assignment)) {
            $assignment = [];
        }

        if (!empty($assignment) && isset($assignment['type']) && $assignment['type'] === 'manual') {
            $domain = $assignment['domain'] ?? null;
            
            // 验证域名是否还在配置中（检查全局和分组）
            if ($domain && $this->isDomainValid($domain)) {
                return $domain;
            } else {
                // 域名已不在配置中，删除旧记录
                $this->resetUserToAuto($userId);
                $assignment = []; // 重置为空，触发下面的自动分配
            }
        }

        // 仅本次请求使用指定权限组池：不读、不写自动分配的 Redis 记录
        if (!$persistAutoAssignment) {
            return $this->allocateByHashWithGroup($userId, $groupId);
        }

        // 自动分配（考虑权限组）
        $domain = $this->allocateByHashWithGroup($userId, $groupId);
        
        // 如果没有记录，创建自动分配记录
        if (empty($assignment)) {
            $data = [
                'domain' => $domain,
                'type' => 'auto',
                'assigned_at' => (string)time()
            ];
            
            if ($groupId !== null) {
                $data['group_id'] = (string)$groupId;
            }
            
            $this->redis->hMSet($userKey, $data);
            
            if ($this->cacheTtl > 0) {
                $this->redis->expire($userKey, $this->cacheTtl);
            }
        }

        return $domain;
    }

    /**
     * 是否为后台手动指定的单一入口（所有节点应使用同一域名，不参与按节点分散）
     */
    public function isManualEntryAssignment(int $userId): bool
    {
        $userKey = self::KEY_USER . $userId;
        $assignment = $this->redis->hGetAll($userKey);

        if ($assignment === false || !is_array($assignment)) {
            return false;
        }

        return ($assignment['type'] ?? '') === 'manual';
    }

    /**
     * 根据权限组获取域名池
     */
    private function getDomainsForGroup(?int $groupId): array
    {
        // 如果未启用权限组模式，返回全局入口池
        if (!$this->enableGroupMode) {
            return $this->entryDomains;
        }

        // 如果启用了权限组模式，但用户没有group_id，使用全局入口作为默认
        if ($groupId === null) {
            return $this->entryDomains;
        }

        // 查找该权限组的专属入口池
        if (isset($this->groupDomains[$groupId])) {
            return $this->groupDomains[$groupId];
        }

        // 如果该权限组没有配置专属入口，使用全局入口作为兜底
        return $this->entryDomains;
    }

    /**
     * 验证域名是否在配置中（检查全局和所有分组）
     */
    private function isDomainValid(string $domain): bool
    {
        // 检查全局入口
        if (in_array($domain, $this->entryDomains)) {
            return true;
        }

        // 检查所有权限组入口
        foreach ($this->groupDomains as $domains) {
            if (in_array($domain, $domains)) {
                return true;
            }
        }

        return false;
    }

    /**
     * 基于Hash和权限组分配域名
     */
    private function allocateByHashWithGroup(int $userId, ?int $groupId): string
    {
        $domains = $this->getDomainsForGroup($groupId);
        
        if (empty($domains)) {
            Log::warning('EntryGroup: No domains available', [
                'user_id' => $userId,
                'group_id' => $groupId
            ]);
            return $this->entryDomains[0] ?? 'error.example.com';
        }

        $index = $userId % count($domains);
        return $domains[$index];
    }

    /**
     * 订阅输出时：按「分配方式」为单个节点解析入口域名。
     * - hash：全节点与用户级 Redis 记录一致（userId % n）
     * - random：多域名时按 userId+nodeId 稳定伪随机，节点间可不同
     * - round_robin：多域名时按节点在列表中的顺序轮询域名池
     */
    public function resolveSubscriptionDomain(
        int $userId,
        ?int $groupId,
        mixed $nodeId,
        int $serverIndex
    ): ?string {
        $domains = $this->getDomainsForGroup($groupId);

        if (empty($domains)) {
            Log::warning('EntryGroup: No domains available', [
                'user_id' => $userId,
                'group_id' => $groupId,
            ]);

            return $this->entryDomains[0] ?? null;
        }

        $n = count($domains);
        $method = strtolower(trim($this->allocationMethod));

        if ($method === 'round_robin') {
            return $domains[$serverIndex % $n];
        }

        if ($method === 'random') {
            $key = ($nodeId !== null && $nodeId !== '')
                ? ((string) $userId . ':' . (string) $nodeId)
                : ((string) $userId . ':i:' . (string) $serverIndex);

            return $domains[abs(crc32($key)) % $n];
        }

        // hash（默认）：与 allocateByHashWithGroup 一致
        return $domains[$userId % $n];
    }

    /**
     * 手动分配用户到指定域名
     */
    public function assignUserToDomain(
        int $userId, 
        string $domain, 
        int $adminId, 
        ?string $note = null
    ): bool {
        // 验证域名（检查全局和权限组配置）
        if (!$this->isDomainValid($domain)) {
            throw new \InvalidArgumentException("域名 {$domain} 不在配置的入口列表中");
        }

        // 验证用户
        $user = User::find($userId);
        if (!$user) {
            throw new \InvalidArgumentException("用户 ID {$userId} 不存在");
        }

        // 获取旧的分配信息
        $userKey = self::KEY_USER . $userId;
        $oldAssignment = $this->redis->hGetAll($userKey);
        
        // 确保类型安全
        if ($oldAssignment === false || !is_array($oldAssignment)) {
            $oldAssignment = [];
        }
        
        $oldDomain = $oldAssignment['domain'] ?? null;
        $oldType = $oldAssignment['type'] ?? null;

        // 如果之前是手动分配到其他域名，需要从旧域名的集合中移除
        if ($oldDomain && $oldType === 'manual' && $oldDomain !== $domain) {
            $oldDomainKey = self::KEY_DOMAIN_MANUAL . $oldDomain . ':manual';
            $this->redis->sRem($oldDomainKey, (string)$userId);
        }

        // 保存新的分配信息
        $data = [
            'domain' => $domain,
            'type' => 'manual',
            'assigned_by' => (string)$adminId,
            'assigned_at' => (string)time()
        ];
        
        if ($note) {
            $data['note'] = $note;
        }

        $this->redis->hMSet($userKey, $data);
        
        if ($this->cacheTtl > 0) {
            $this->redis->expire($userKey, $this->cacheTtl);
        }

        // 添加到域名的手动分配集合
        $domainKey = self::KEY_DOMAIN_MANUAL . $domain . ':manual';
        $this->redis->sAdd($domainKey, (string)$userId);

        // 添加到手动用户索引
        $this->redis->sAdd(self::KEY_MANUAL_USERS, (string)$userId);

        // 清除统计缓存
        $this->redis->del(self::KEY_STATS);

        Log::info('EntryGroup: Manual assignment', [
            'user_id' => $userId,
            'domain' => $domain,
            'admin_id' => $adminId
        ]);

        return true;
    }

    /**
     * 批量分配用户
     */
    public function batchAssignUsers(array $userIds, string $domain, int $adminId): int
    {
        if (!in_array($domain, $this->entryDomains)) {
            throw new \InvalidArgumentException("域名 {$domain} 不在配置的入口列表中");
        }

        $count = 0;
        foreach ($userIds as $userId) {
            try {
                $this->assignUserToDomain($userId, $domain, $adminId);
                $count++;
            } catch (\Exception $e) {
                Log::warning("EntryGroup: Failed to assign user {$userId}", [
                    'error' => $e->getMessage()
                ]);
            }
        }

        return $count;
    }

    /**
     * 重置用户为自动分配
     */
    public function resetUserToAuto(int $userId): bool
    {
        $userKey = self::KEY_USER . $userId;
        $oldAssignment = $this->redis->hGetAll($userKey);
        
        // 确保类型安全
        if ($oldAssignment === false || !is_array($oldAssignment)) {
            $oldAssignment = [];
        }

        // 如果之前是手动分配，需要清理相关数据
        if (!empty($oldAssignment) && isset($oldAssignment['type']) && $oldAssignment['type'] === 'manual') {
            $oldDomain = $oldAssignment['domain'] ?? null;
            
            if ($oldDomain) {
                // 从域名集合中移除
                $domainKey = self::KEY_DOMAIN_MANUAL . $oldDomain . ':manual';
                $this->redis->sRem($domainKey, (string)$userId);
            }
            
            // 从手动用户索引中移除
            $this->redis->sRem(self::KEY_MANUAL_USERS, (string)$userId);
        }

        // 计算自动分配的域名
        $autoDomain = $this->allocateByHash($userId);

        // 保存自动分配信息
        $this->redis->hMSet($userKey, [
            'domain' => $autoDomain,
            'type' => 'auto',
            'assigned_at' => (string)time()
        ]);

        if ($this->cacheTtl > 0) {
            $this->redis->expire($userKey, $this->cacheTtl);
        }

        // 清除统计缓存
        $this->redis->del(self::KEY_STATS);

        Log::info('EntryGroup: Reset to auto', [
            'user_id' => $userId,
            'domain' => $autoDomain
        ]);

        return true;
    }

    /**
     * 获取某个域名下的所有用户
     */
    public function getUsersByDomain(string $domain, int $page = 1, int $pageSize = 50): array
    {
        // 验证域名
        if (!$this->isDomainValid($domain)) {
            throw new \InvalidArgumentException("域名 {$domain} 不在配置的入口列表中");
        }
        
        $result = [
            'manual' => [],
            'auto' => [],
            'pagination' => [
                'page' => $page,
                'page_size' => $pageSize,
                'total' => 0
            ]
        ];

        // 1. 获取手动分配到该域名的用户
        $domainKey = self::KEY_DOMAIN_MANUAL . $domain . ':manual';
        $manualUserIds = $this->redis->sMembers($domainKey);
        
        // 确保返回值是数组
        if (!is_array($manualUserIds)) {
            $manualUserIds = [];
        }

        if (!empty($manualUserIds)) {
            // 转换为整数
            $manualUserIds = array_map('intval', $manualUserIds);
            
            $users = User::whereIn('id', $manualUserIds)
                ->select('id', 'email', 'created_at')
                ->get();

            foreach ($users as $user) {
                $userKey = self::KEY_USER . $user->id;
                $assignment = $this->redis->hGetAll($userKey);
                
                // 确保类型安全
                if ($assignment === false || !is_array($assignment)) {
                    $assignment = [];
                }
                
                $result['manual'][] = [
                    'user_id' => $user->id,
                    'email' => $user->email,
                    'domain' => $domain,
                    'type' => 'manual',
                    'assigned_by' => isset($assignment['assigned_by']) ? (int)$assignment['assigned_by'] : null,
                    'assigned_at' => isset($assignment['assigned_at']) ? (int)$assignment['assigned_at'] : null,
                    'note' => $assignment['note'] ?? null
                ];
            }
        }

        // 2. 获取自动分配到该域名的用户（分页）
        $domainIndex = array_search($domain, $this->entryDomains);
        if ($domainIndex !== false) {
            // 获取所有手动分配的用户ID（用于排除）
            $allManualUserIds = $this->redis->sMembers(self::KEY_MANUAL_USERS);
            
            // 确保返回值是数组
            if (!is_array($allManualUserIds)) {
                $allManualUserIds = [];
            }
            
            $allManualUserIds = array_map('intval', $allManualUserIds);

            // 查询自动分配的用户
            $query = User::whereRaw("id % ? = ?", [
                count($this->entryDomains),
                $domainIndex
            ]);

            if (!empty($allManualUserIds)) {
                $query->whereNotIn('id', $allManualUserIds);
            }

            $total = $query->count();
            $autoUsers = $query->select('id', 'email', 'created_at')
                ->skip(($page - 1) * $pageSize)
                ->take($pageSize)
                ->get();

            foreach ($autoUsers as $user) {
                $result['auto'][] = [
                    'user_id' => $user->id,
                    'email' => $user->email,
                    'domain' => $domain,
                    'type' => 'auto',
                    'assigned_by' => null,
                    'assigned_at' => null,
                    'note' => null
                ];
            }

            $result['pagination']['total'] = $total + count($manualUserIds);
        }

        return $result;
    }

    /**
     * 获取统计信息
     */
    public function getStatistics(bool $useCache = true): array
    {
        // 尝试从缓存获取
        if ($useCache) {
            $cached = $this->redis->get(self::KEY_STATS);
            if ($cached) {
                return json_decode($cached, true);
            }
        }

        $stats = [];
        $totalUsers = User::count();
        
        // 获取所有手动分配的用户ID
        $allManualUserIds = $this->redis->sMembers(self::KEY_MANUAL_USERS);
        
        // 确保返回值是数组
        if (!is_array($allManualUserIds)) {
            $allManualUserIds = [];
        }
        
        $allManualUserIds = array_map('intval', $allManualUserIds);

        foreach ($this->entryDomains as $index => $domain) {
            // 手动分配到该域名的用户数
            $domainKey = self::KEY_DOMAIN_MANUAL . $domain . ':manual';
            $manualCount = $this->redis->sCard($domainKey);

            // 自动分配到该域名的用户数
            $autoQuery = User::whereRaw("id % ? = ?", [
                count($this->entryDomains),
                $index
            ]);

            if (!empty($allManualUserIds)) {
                $autoQuery->whereNotIn('id', $allManualUserIds);
            }

            $autoCount = $autoQuery->count();
            $totalCount = $manualCount + $autoCount;

            $stats[] = [
                'domain' => $domain,
                'index' => $index,
                'manual_count' => $manualCount,
                'auto_count' => $autoCount,
                'total_count' => $totalCount,
                'percentage' => $totalUsers > 0 ? round(($totalCount / $totalUsers) * 100, 2) : 0
            ];
        }

        // 缓存统计结果（5分钟）
        $this->redis->setex(self::KEY_STATS, 300, json_encode($stats));

        return $stats;
    }

    /**
     * 搜索用户的分配情况
     */
    public function searchUsers(string $keyword, int $limit = 20): array
    {
        $users = User::where(function($query) use ($keyword) {
            $query->where('email', 'like', "%{$keyword}%");
            if (is_numeric($keyword)) {
                $query->orWhere('id', $keyword);
            }
        })
        ->limit($limit)
        ->get();

        return $users->map(function ($user) {
            $domain = $this->getUserDomain($user->id, $user->group_id);
            
            $userKey = self::KEY_USER . $user->id;
            $assignment = $this->redis->hGetAll($userKey);
            
            // 确保类型安全
            if ($assignment === false || !is_array($assignment)) {
                $assignment = [];
            }

            return [
                'user_id' => $user->id,
                'email' => $user->email,
                'assigned_domain' => $domain,
                'assignment_type' => $assignment['type'] ?? 'auto',
                'assigned_by' => isset($assignment['assigned_by']) ? (int)$assignment['assigned_by'] : null,
                'assigned_at' => isset($assignment['assigned_at']) 
                    ? date('Y-m-d H:i:s', (int)$assignment['assigned_at']) 
                    : null,
                'note' => $assignment['note'] ?? null
            ];
        })->toArray();
    }

    /**
     * 清空所有分配数据（危险操作）
     */
    public function clearAllAssignments(): bool
    {
        // 获取所有相关的key
        $pattern = 'entry_group:*';
        $keys = $this->redis->keys($pattern);
        
        // 确保返回值是数组
        if (!is_array($keys)) {
            $keys = [];
        }
        
        if (!empty($keys)) {
            $this->redis->del(...$keys);
        }

        Log::warning('EntryGroup: All assignments cleared');

        return true;
    }

    /**
     * 导出所有手动分配记录
     */
    public function exportManualAssignments(): array
    {
        $manualUserIds = $this->redis->sMembers(self::KEY_MANUAL_USERS);
        
        // 确保返回值是数组
        if (!is_array($manualUserIds)) {
            $manualUserIds = [];
        }
        
        if (empty($manualUserIds)) {
            return [];
        }

        // 转换为整数
        $manualUserIds = array_map('intval', $manualUserIds);
        
        $users = User::whereIn('id', $manualUserIds)->get();
        $exports = [];

        foreach ($users as $user) {
            $userKey = self::KEY_USER . $user->id;
            $assignment = $this->redis->hGetAll($userKey);
            
            // 确保类型安全
            if ($assignment === false || !is_array($assignment)) {
                $assignment = [];
            }

            if (!empty($assignment)) {
                $exports[] = [
                    'user_id' => $user->id,
                    'email' => $user->email,
                    'domain' => $assignment['domain'] ?? 'N/A',
                    'type' => $assignment['type'] ?? 'auto',
                    'assigned_by' => isset($assignment['assigned_by']) ? (int)$assignment['assigned_by'] : null,
                    'assigned_at' => isset($assignment['assigned_at']) 
                        ? date('Y-m-d H:i:s', (int)$assignment['assigned_at']) 
                        : null,
                    'note' => $assignment['note'] ?? ''
                ];
            }
        }

        return $exports;
    }

    /**
     * Hash分配算法（兼容旧方法）
     */
    private function allocateByHash(int $userId): string
    {
        return $this->allocateByHashWithGroup($userId, null);
    }

    /**
     * 获取按权限组分类的统计信息
     */
    public function getGroupStatistics(bool $useCache = true): array
    {
        if (!$this->enableGroupMode) {
            return [];
        }

        // 尝试从缓存获取
        if ($useCache) {
            $cached = $this->redis->get(self::KEY_GROUP_STATS);
            if ($cached) {
                return json_decode($cached, true);
            }
        }

        $stats = [];
        
        // 统计每个权限组
        foreach ($this->groupDomains as $groupId => $domains) {
            $groupStats = [
                'group_id' => $groupId,
                'group_name' => $this->getGroupName($groupId),
                'domains' => [],
                'total_count' => 0
            ];

            // 获取所有手动分配的用户ID
            $allManualUserIds = $this->redis->sMembers(self::KEY_MANUAL_USERS);
            
            // 确保返回值是数组
            if (!is_array($allManualUserIds)) {
                $allManualUserIds = [];
            }
            
            $allManualUserIds = array_map('intval', $allManualUserIds);

            foreach ($domains as $index => $domain) {
                // 手动分配到该域名的用户数
                $domainKey = self::KEY_DOMAIN_MANUAL . $domain . ':manual';
                $manualCount = $this->redis->sCard($domainKey);

                // 自动分配到该域名的用户数
                $autoQuery = User::where('group_id', $groupId)
                    ->whereRaw("id % ? = ?", [count($domains), $index]);

                if (!empty($allManualUserIds)) {
                    $autoQuery->whereNotIn('id', $allManualUserIds);
                }

                $autoCount = $autoQuery->count();
                $totalCount = $manualCount + $autoCount;

                $groupStats['domains'][] = [
                    'domain' => $domain,
                    'index' => $index,
                    'manual_count' => $manualCount,
                    'auto_count' => $autoCount,
                    'total_count' => $totalCount
                ];

                $groupStats['total_count'] += $totalCount;
            }

            $stats[] = $groupStats;
        }

        // 统计使用全局入口的用户（无group_id或group_id未配置）
        $configuredGroupIds = array_keys($this->groupDomains);
        $defaultStats = [
            'group_id' => null,
            'group_name' => '默认组',
            'domains' => [],
            'total_count' => 0
        ];

        $allManualUserIds = $this->redis->sMembers(self::KEY_MANUAL_USERS);
        
        // 确保返回值是数组
        if (!is_array($allManualUserIds)) {
            $allManualUserIds = [];
        }
        
        $allManualUserIds = array_map('intval', $allManualUserIds);

        foreach ($this->entryDomains as $index => $domain) {
            $domainKey = self::KEY_DOMAIN_MANUAL . $domain . ':manual';
            $manualCount = $this->redis->sCard($domainKey);

            // 查询无group_id或group_id未配置的用户
            $autoQuery = User::where(function($query) use ($configuredGroupIds) {
                $query->whereNull('group_id')
                      ->orWhereNotIn('group_id', $configuredGroupIds);
            })->whereRaw("id % ? = ?", [count($this->entryDomains), $index]);

            if (!empty($allManualUserIds)) {
                $autoQuery->whereNotIn('id', $allManualUserIds);
            }

            $autoCount = $autoQuery->count();
            $totalCount = $manualCount + $autoCount;

            $defaultStats['domains'][] = [
                'domain' => $domain,
                'index' => $index,
                'manual_count' => $manualCount,
                'auto_count' => $autoCount,
                'total_count' => $totalCount
            ];

            $defaultStats['total_count'] += $totalCount;
        }

        if ($defaultStats['total_count'] > 0) {
            $stats[] = $defaultStats;
        }

        // 缓存统计结果（5分钟）
        $this->redis->setex(self::KEY_GROUP_STATS, 300, json_encode($stats));

        return $stats;
    }

    /**
     * 获取权限组名称
     */
    private function getGroupName(int $groupId): string
    {
        try {
            $group = \App\Models\ServerGroup::find($groupId);
            return $group ? $group->name : "权限组 #{$groupId}";
        } catch (\Exception $e) {
            return "权限组 #{$groupId}";
        }
    }
}
