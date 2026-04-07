# 节点入口分组插件

## 📖 功能说明

为不同用户分配不同的节点入口域名，防止攻击者通过单个账号获取所有节点入口，提高系统安全性。

### 核心特性

- ✅ **零数据库修改** - 完全使用Redis存储，不修改核心数据库
- ✅ **自动均匀分配** - 基于用户ID哈希算法，保证分布均匀
- ✅ **手动覆盖支持** - 可为VIP用户手动指定特定入口
- ✅ **批量管理** - 支持批量分配和重置
- ✅ **完整备份** - 可选的自动/手动备份功能
- ✅ **实时统计** - 查看各入口的用户分布情况

## 🚀 快速开始

### 1. 准备入口域名

准备3-5个域名，全部解析到你的服务器：

```
a1.example.com  → 你的服务器IP
b2.example.com  → 你的服务器IP
c3.example.com  → 你的服务器IP
```

### 2. 安装插件

1. 在管理后台进入「系统设置」→「插件管理」
2. 找到「节点入口分组」插件
3. 点击「安装」并「启用」

### 3. 配置插件

#### 基础配置

| 配置项 | 说明 | 推荐值 |
|--------|------|--------|
| 入口域名列表 | 每行一个域名 | 3-5个域名 |
| 分配方式 | hash/round_robin/random | **hash** (推荐) |
| Redis数据库序号 | 独立DB | **3** |
| 缓存过期时间 | 0=永不过期 | **0** |

#### 备份配置（可选）

| 配置项 | 说明 | 推荐值 |
|--------|------|--------|
| 启用自动备份 | 每天定时备份 | **是**（生产环境） |
| 备份时间 | 每天备份时间 | **03:00** |
| 备份保留天数 | 自动清理旧备份 | **30** |

### 4. Redis持久化配置（重要！）

编辑 `redis.conf`：

```bash
# 启用AOF持久化
appendonly yes
appendfsync everysec

# 或使用混合持久化（推荐）
aof-use-rdb-preamble yes

# 内存淘汰策略（重要）
maxmemory-policy noeviction
```

重启Redis：
```bash
systemctl restart redis
# 或
docker restart redis
```

## 🎯 工作原理

### 分配算法

使用Hash算法基于用户ID自动分配：

```
用户ID % 域名数量 = 域名索引

例如：3个域名
用户1: 1 % 3 = 1 → b2.example.com
用户2: 2 % 3 = 2 → c3.example.com
用户3: 3 % 3 = 0 → a1.example.com
用户4: 4 % 3 = 1 → b2.example.com
...
```

### 用户视角

**用户A访问订阅链接后获得的配置**：

```yaml
proxies:
  - name: 香港节点
    server: a1.example.com    # 分配的入口域名
    port: 443
    
  - name: 美国节点
    server: a1.example.com    # 所有节点都使用同一入口
    port: 443
```

**用户B看到的完全不同**：

```yaml
proxies:
  - name: 香港节点
    server: b2.example.com    # 不同的入口域名
    port: 443
```

### 安全效果

- 攻击者购买1个账号 → 只能获取1/N的入口（N=域名数量）
- 攻击者DDoS某个入口 → 只影响1/N的用户
- 获取所有入口需要购买N个账号 → 成本增加N倍

## 🎛️ 管理功能

### API接口

#### 1. 查看统计信息

```bash
GET /api/v2/admin/entry-group/statistics

# 返回
{
  "data": [
    {
      "domain": "a1.example.com",
      "index": 0,
      "manual_count": 5,      // 手动分配的用户数
      "auto_count": 328,      // 自动分配的用户数
      "total_count": 333,
      "percentage": 33.3
    },
    ...
  ]
}
```

#### 2. 搜索用户

```bash
GET /api/v2/admin/entry-group/search?keyword=user@example.com

# 返回
{
  "data": [
    {
      "user_id": 123,
      "email": "user@example.com",
      "assigned_domain": "a1.example.com",
      "assignment_type": "auto",  // 或 "manual"
      "assigned_by": null,
      "assigned_at": "2025-01-01 12:00:00",
      "note": null
    }
  ]
}
```

#### 3. 手动分配用户

```bash
POST /api/v2/admin/entry-group/assign
Content-Type: application/json

{
  "user_id": 123,
  "domain": "a1.example.com",
  "note": "VIP用户专用入口"
}

# 返回
{
  "message": "分配成功"
}
```

#### 4. 批量分配

```bash
POST /api/v2/admin/entry-group/batch-assign
Content-Type: application/json

{
  "user_ids": [101, 102, 103, 104],
  "domain": "a1.example.com"
}

# 返回
{
  "message": "成功分配 4 个用户"
}
```

#### 5. 重置为自动分配

```bash
POST /api/v2/admin/entry-group/reset
Content-Type: application/json

{
  "user_id": 123
}

# 返回
{
  "message": "重置成功，已恢复为自动分配"
}
```

#### 6. 查看域名下的用户

```bash
GET /api/v2/admin/entry-group/domain/a1.example.com/users?page=1&page_size=50

# 返回
{
  "manual": [
    {
      "user_id": 123,
      "email": "vip@example.com",
      "type": "manual"
    }
  ],
  "auto": [
    {
      "user_id": 3,
      "email": "user3@example.com",
      "type": "auto"
    }
  ],
  "pagination": {
    "page": 1,
    "page_size": 50,
    "total": 334
  }
}
```

#### 7. 导出分配记录

```bash
GET /api/v2/admin/entry-group/export

# 返回
{
  "data": [
    {
      "user_id": 123,
      "email": "user@example.com",
      "domain": "a1.example.com",
      "type": "manual",
      "assigned_by": 1,
      "assigned_at": "2025-01-01 12:00:00",
      "note": "VIP用户"
    }
  ],
  "total": 50
}
```

### 备份管理（可选功能）

#### 创建手动备份

```bash
POST /api/v2/admin/entry-group/backup

# 返回
{
  "message": "备份创建成功",
  "path": "backups/entry_group/entry_group_backup_2025-01-01_120000.json"
}
```

#### 列出所有备份

```bash
GET /api/v2/admin/entry-group/backups

# 返回
{
  "data": [
    {
      "path": "backups/entry_group/entry_group_backup_2025-01-01_120000.json",
      "name": "entry_group_backup_2025-01-01_120000.json",
      "size": 1024,
      "size_human": "1.00 KB",
      "time": 1735660800,
      "time_human": "2025-01-01 12:00:00"
    }
  ],
  "total": 5
}
```

#### 从备份恢复

```bash
POST /api/v2/admin/entry-group/restore
Content-Type: application/json

{
  "path": "backups/entry_group/entry_group_backup_2025-01-01_120000.json"
}

# 返回
{
  "message": "恢复完成",
  "result": {
    "total": 50,
    "success": 48,
    "failed": 2,
    "errors": [...]
  }
}
```

#### 删除备份

```bash
DELETE /api/v2/admin/entry-group/backup
Content-Type: application/json

{
  "path": "backups/entry_group/entry_group_backup_2025-01-01_120000.json"
}
```

## 📋 使用场景

### 场景1：VIP用户专用入口

```bash
# 将VIP用户分配到优质入口
POST /api/v2/admin/entry-group/batch-assign
{
  "user_ids": [101, 102, 103],
  "domain": "vip.example.com",
  "note": "VIP专线"
}
```

### 场景2：紧急迁移

```bash
# 某个入口被攻击，临时迁移用户

# 1. 查看受影响的用户
GET /api/v2/admin/entry-group/domain/attacked.example.com/users

# 2. 批量迁移到其他入口
POST /api/v2/admin/entry-group/batch-assign
{
  "user_ids": [1, 4, 7, 10, ...],
  "domain": "safe.example.com"
}
```

### 场景3：新用户测试期

```bash
# 新注册用户使用测试入口7天
# 可以在Plugin.php中添加钩子实现

$this->listen('user.register.after', function($user) {
    $this->service->assignUserToDomain(
        $user->id,
        'test.example.com',
        0,
        '新用户测试期'
    );
});
```

## ⚠️ 注意事项

### 1. DNS配置

确保所有入口域名都正确解析：

```bash
# 检查DNS解析
nslookup a1.example.com
nslookup b2.example.com
nslookup c3.example.com
```

### 2. SSL证书

如果使用HTTPS，需要为所有域名配置证书：

```bash
# 使用通配符证书（推荐）
certbot certonly --dns-cloudflare -d "*.example.com"

# 或为每个域名单独申请
certbot certonly -d a1.example.com
certbot certonly -d b2.example.com
certbot certonly -d c3.example.com
```

### 3. Redis持久化

**强烈建议**开启Redis持久化，否则Redis重启后数据会丢失：

```bash
# 检查Redis配置
redis-cli CONFIG GET appendonly
redis-cli CONFIG GET appendfsync

# 如果未开启，手动开启
redis-cli CONFIG SET appendonly yes
redis-cli CONFIG SET appendfsync everysec
```

### 4. 数据可靠性

- ✅ 手动分配数据存储在Redis中
- ✅ 即使Redis数据丢失，用户仍可正常使用（自动Hash分配）
- ✅ 建议开启自动备份功能
- ⚠️ 最坏情况：手动分配丢失，用户回退到自动分配

### 5. 性能影响

- 每次用户获取订阅时会查询一次Redis（极快）
- 统计功能会有5分钟缓存
- 对系统性能影响可忽略不计

## 🔍 故障排查

### 问题1：插件无效，用户仍看到原始域名

**检查清单**：

1. 插件是否已启用
2. 配置中是否填写了入口域名
3. 查看日志：`storage/logs/laravel.log`

### 问题2：Redis连接失败

```bash
# 检查Redis是否运行
redis-cli ping

# 检查Redis DB是否正确
redis-cli
SELECT 3
KEYS entry_group:*
```

### 问题3：部分用户无法访问

可能是该用户被分配的入口域名出现问题：

```bash
# 1. 查询用户分配的域名
GET /api/v2/admin/entry-group/search?keyword=用户邮箱

# 2. 检查该域名是否可访问
curl -I https://分配的域名

# 3. 如果域名有问题，临时分配到其他入口
POST /api/v2/admin/entry-group/assign
{
  "user_id": 用户ID,
  "domain": "其他可用域名"
}
```

### 问题4：备份功能不工作

检查：

1. 配置中是否启用了自动备份
2. Laravel定时任务是否正常运行：`php artisan schedule:list`
3. 存储目录是否有写入权限：`storage/app/backups/entry_group/`

## 📊 数据结构

### Redis Keys

```
# DB 3（默认）

entry_group:user:{userId}                    # Hash：用户分配信息
entry_group:domain:{domain}:manual           # Set：手动分配到该域名的用户ID
entry_group:manual_users                     # Set：所有手动分配的用户ID
entry_group:stats                            # String：统计信息缓存（5分钟）
```

### 示例数据

```bash
# 用户123的分配信息
redis> HGETALL entry_group:user:123
1) "domain"
2) "a1.example.com"
3) "type"
4) "manual"
5) "assigned_by"
6) "1"
7) "assigned_at"
8) "1735660800"
9) "note"
10) "VIP用户"

# 手动分配到a1.example.com的所有用户
redis> SMEMBERS entry_group:domain:a1.example.com:manual
1) "101"
2) "102"
3) "123"
```

## 🆘 技术支持

如遇到问题：

1. 查看日志：`storage/logs/laravel.log`
2. 检查Redis：`redis-cli -n 3 KEYS "entry_group:*"`
3. 提交Issue到项目仓库

## 📝 更新日志

### v1.0.0 (2025-01-01)

- ✨ 初始版本发布
- ✅ 基于Redis的入口分组功能
- ✅ 自动Hash分配算法
- ✅ 手动分配和批量管理
- ✅ 完整的统计和搜索功能
- ✅ 可选的自动备份功能

## 📄 许可证

MIT License

