# API使用示例

本文档提供了节点入口分组插件的完整API调用示例。

## 🔑 认证

所有API都需要管理员认证。在请求头中添加：

```bash
Authorization: Bearer YOUR_ADMIN_TOKEN
```

## 📊 统计与查询

### 1. 查看整体统计

查看各入口域名的用户分布情况。

```bash
curl -X GET "https://你的域名/api/v2/admin/entry-group/statistics" \
  -H "Authorization: Bearer YOUR_TOKEN"
```

**响应示例**：
```json
{
  "data": [
    {
      "domain": "a1.example.com",
      "index": 0,
      "manual_count": 5,
      "auto_count": 328,
      "total_count": 333,
      "percentage": 33.3
    },
    {
      "domain": "b2.example.com",
      "index": 1,
      "manual_count": 2,
      "auto_count": 332,
      "total_count": 334,
      "percentage": 33.4
    },
    {
      "domain": "c3.example.com",
      "index": 2,
      "manual_count": 0,
      "auto_count": 333,
      "total_count": 333,
      "percentage": 33.3
    }
  ]
}
```

**参数说明**：
- `cache`: 是否使用缓存，默认true（可选）
  ```bash
  GET /api/v2/admin/entry-group/statistics?cache=false
  ```

### 2. 搜索用户

根据邮箱或用户ID搜索用户的分配情况。

```bash
# 按邮箱搜索
curl -X GET "https://你的域名/api/v2/admin/entry-group/search?keyword=user@example.com" \
  -H "Authorization: Bearer YOUR_TOKEN"

# 按用户ID搜索
curl -X GET "https://你的域名/api/v2/admin/entry-group/search?keyword=123" \
  -H "Authorization: Bearer YOUR_TOKEN"
```

**响应示例**：
```json
{
  "data": [
    {
      "user_id": 123,
      "email": "user@example.com",
      "assigned_domain": "a1.example.com",
      "assignment_type": "manual",
      "assigned_by": 1,
      "assigned_at": "2025-01-01 12:00:00",
      "note": "VIP用户专用线路"
    }
  ]
}
```

**参数说明**：
- `keyword`: 搜索关键词，支持邮箱或用户ID（必填）
- `limit`: 返回结果数量，默认20（可选）

### 3. 查看指定域名下的用户

查看使用某个入口域名的所有用户（分页）。

```bash
curl -X GET "https://你的域名/api/v2/admin/entry-group/domain/a1.example.com/users?page=1&page_size=50" \
  -H "Authorization: Bearer YOUR_TOKEN"
```

**响应示例**：
```json
{
  "manual": [
    {
      "user_id": 123,
      "email": "vip@example.com",
      "domain": "a1.example.com",
      "type": "manual",
      "assigned_by": 1,
      "assigned_at": 1735660800,
      "note": "VIP专线"
    }
  ],
  "auto": [
    {
      "user_id": 3,
      "email": "user3@example.com",
      "domain": "a1.example.com",
      "type": "auto",
      "assigned_by": null,
      "assigned_at": null,
      "note": null
    }
  ],
  "pagination": {
    "page": 1,
    "page_size": 50,
    "total": 334
  }
}
```

**参数说明**：
- `page`: 页码，默认1（可选）
- `page_size`: 每页数量，默认50，最大100（可选）

## ✏️ 分配管理

### 4. 手动分配单个用户

将用户手动分配到指定入口域名。

```bash
curl -X POST "https://你的域名/api/v2/admin/entry-group/assign" \
  -H "Authorization: Bearer YOUR_TOKEN" \
  -H "Content-Type: application/json" \
  -d '{
    "user_id": 123,
    "domain": "a1.example.com",
    "note": "VIP用户专用线路"
  }'
```

**请求参数**：
- `user_id`: 用户ID（必填）
- `domain`: 入口域名（必填，必须在配置的域名列表中）
- `note`: 备注信息（可选，最长500字符）

**响应示例**：
```json
{
  "message": "分配成功"
}
```

### 5. 批量分配用户

批量将多个用户分配到同一入口域名。

```bash
curl -X POST "https://你的域名/api/v2/admin/entry-group/batch-assign" \
  -H "Authorization: Bearer YOUR_TOKEN" \
  -H "Content-Type: application/json" \
  -d '{
    "user_ids": [101, 102, 103, 104, 105],
    "domain": "vip.example.com"
  }'
```

**请求参数**：
- `user_ids`: 用户ID数组（必填）
- `domain`: 入口域名（必填）

**响应示例**：
```json
{
  "message": "成功分配 5 个用户"
}
```

### 6. 重置用户为自动分配

取消用户的手动分配，恢复为自动Hash分配。

```bash
curl -X POST "https://你的域名/api/v2/admin/entry-group/reset" \
  -H "Authorization: Bearer YOUR_TOKEN" \
  -H "Content-Type: application/json" \
  -d '{
    "user_id": 123
  }'
```

**请求参数**：
- `user_id`: 用户ID（必填）

**响应示例**：
```json
{
  "message": "重置成功，已恢复为自动分配"
}
```

## 📤 数据导出

### 7. 导出所有手动分配记录

导出所有手动分配的用户记录（JSON格式）。

```bash
curl -X GET "https://你的域名/api/v2/admin/entry-group/export" \
  -H "Authorization: Bearer YOUR_TOKEN" \
  > entry_group_export.json
```

**响应示例**：
```json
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
    },
    {
      "user_id": 124,
      "email": "user2@example.com",
      "domain": "vip.example.com",
      "type": "manual",
      "assigned_by": 1,
      "assigned_at": "2025-01-02 15:30:00",
      "note": ""
    }
  ],
  "total": 50
}
```

## 💾 备份管理（可选功能）

### 8. 创建手动备份

立即创建一个备份文件。

```bash
curl -X POST "https://你的域名/api/v2/admin/entry-group/backup" \
  -H "Authorization: Bearer YOUR_TOKEN"
```

**响应示例**：
```json
{
  "message": "备份创建成功",
  "path": "backups/entry_group/entry_group_backup_2025-01-01_120000.json"
}
```

### 9. 列出所有备份

查看所有已创建的备份文件。

```bash
curl -X GET "https://你的域名/api/v2/admin/entry-group/backups" \
  -H "Authorization: Bearer YOUR_TOKEN"
```

**响应示例**：
```json
{
  "data": [
    {
      "path": "backups/entry_group/entry_group_backup_2025-01-01_120000.json",
      "name": "entry_group_backup_2025-01-01_120000.json",
      "size": 2048,
      "size_human": "2.00 KB",
      "time": 1735660800,
      "time_human": "2025-01-01 12:00:00"
    },
    {
      "path": "backups/entry_group/entry_group_backup_2025-01-02_030000.json",
      "name": "entry_group_backup_2025-01-02_030000.json",
      "size": 2100,
      "size_human": "2.05 KB",
      "time": 1735747200,
      "time_human": "2025-01-02 03:00:00"
    }
  ],
  "total": 2
}
```

### 10. 从备份恢复

从指定备份文件恢复数据。

```bash
curl -X POST "https://你的域名/api/v2/admin/entry-group/restore" \
  -H "Authorization: Bearer YOUR_TOKEN" \
  -H "Content-Type: application/json" \
  -d '{
    "path": "backups/entry_group/entry_group_backup_2025-01-01_120000.json"
  }'
```

**请求参数**：
- `path`: 备份文件路径（必填，从列表接口获取）

**响应示例**：
```json
{
  "message": "恢复完成",
  "result": {
    "total": 50,
    "success": 48,
    "failed": 2,
    "errors": [
      {
        "user_id": 999,
        "error": "用户 ID 999 不存在"
      },
      {
        "user_id": 888,
        "error": "域名 old.example.com 不在配置的入口列表中"
      }
    ]
  }
}
```

### 11. 删除备份

删除指定的备份文件。

```bash
curl -X DELETE "https://你的域名/api/v2/admin/entry-group/backup" \
  -H "Authorization: Bearer YOUR_TOKEN" \
  -H "Content-Type: application/json" \
  -d '{
    "path": "backups/entry_group/entry_group_backup_2025-01-01_120000.json"
  }'
```

**响应示例**：
```json
{
  "message": "备份已删除"
}
```

## 🔥 危险操作

### 12. 清空所有分配数据

清空所有手动分配记录（需要二次确认）。

```bash
curl -X POST "https://你的域名/api/v2/admin/entry-group/clear-all" \
  -H "Authorization: Bearer YOUR_TOKEN" \
  -H "Content-Type: application/json" \
  -d '{
    "confirm": "YES_CLEAR_ALL"
  }'
```

**⚠️ 警告**：此操作会删除所有手动分配记录，所有用户将回退到自动Hash分配！

**请求参数**：
- `confirm`: 必须为 `YES_CLEAR_ALL`（必填）

**响应示例**：
```json
{
  "message": "已清空所有分配数据"
}
```

## 📝 完整使用场景

### 场景1：为VIP用户设置专用入口

```bash
# 1. 搜索用户
curl -X GET "https://你的域名/api/v2/admin/entry-group/search?keyword=vip@example.com" \
  -H "Authorization: Bearer YOUR_TOKEN"

# 2. 分配到VIP入口
curl -X POST "https://你的域名/api/v2/admin/entry-group/assign" \
  -H "Authorization: Bearer YOUR_TOKEN" \
  -H "Content-Type: application/json" \
  -d '{
    "user_id": 123,
    "domain": "vip.example.com",
    "note": "VIP专用高速线路"
  }'

# 3. 验证分配
curl -X GET "https://你的域名/api/v2/admin/entry-group/search?keyword=123" \
  -H "Authorization: Bearer YOUR_TOKEN"
```

### 场景2：紧急迁移受攻击的入口

```bash
# 1. 查看受影响入口的用户
curl -X GET "https://你的域名/api/v2/admin/entry-group/domain/attacked.example.com/users" \
  -H "Authorization: Bearer YOUR_TOKEN"

# 2. 导出当前状态（备份）
curl -X POST "https://你的域名/api/v2/admin/entry-group/backup" \
  -H "Authorization: Bearer YOUR_TOKEN"

# 3. 批量迁移用户（假设是用户1,4,7,10）
curl -X POST "https://你的域名/api/v2/admin/entry-group/batch-assign" \
  -H "Authorization: Bearer YOUR_TOKEN" \
  -H "Content-Type: application/json" \
  -d '{
    "user_ids": [1, 4, 7, 10],
    "domain": "safe.example.com"
  }'

# 4. 验证统计
curl -X GET "https://你的域名/api/v2/admin/entry-group/statistics?cache=false" \
  -H "Authorization: Bearer YOUR_TOKEN"
```

### 场景3：定期数据维护

```bash
# 1. 查看统计
curl -X GET "https://你的域名/api/v2/admin/entry-group/statistics" \
  -H "Authorization: Bearer YOUR_TOKEN"

# 2. 创建备份
curl -X POST "https://你的域名/api/v2/admin/entry-group/backup" \
  -H "Authorization: Bearer YOUR_TOKEN"

# 3. 导出数据分析
curl -X GET "https://你的域名/api/v2/admin/entry-group/export" \
  -H "Authorization: Bearer YOUR_TOKEN" \
  > analysis_$(date +%Y%m%d).json

# 4. 列出历史备份
curl -X GET "https://你的域名/api/v2/admin/entry-group/backups" \
  -H "Authorization: Bearer YOUR_TOKEN"
```

## 🐛 调试技巧

### 查看详细日志

```bash
# 实时查看日志
tail -f storage/logs/laravel.log | grep EntryGroup

# 应该看到类似：
# [2025-01-01 12:00:00] local.INFO: EntryGroup: Plugin booted successfully
# [2025-01-01 12:01:00] local.INFO: EntryGroup: Manual assignment {"user_id":123,"domain":"a1.example.com"}
# [2025-01-01 12:02:00] local.DEBUG: EntryGroup: Replaced server hosts {"user_id":1,"assigned_domain":"b2.example.com"}
```

### 检查Redis数据

```bash
# 连接Redis
redis-cli

# 切换到插件DB
SELECT 3

# 查看所有key
KEYS entry_group:*

# 查看用户123的数据
HGETALL entry_group:user:123

# 查看a1域名下的手动分配用户
SMEMBERS entry_group:domain:a1.example.com:manual

# 查看所有手动分配的用户
SMEMBERS entry_group:manual_users
```

## ❓ 常见错误

### 错误1：插件未启用

```json
{
  "message": "入口分组插件未启用"
}
```

**解决**：在管理后台启用插件。

### 错误2：域名不在配置中

```json
{
  "message": "域名 xxx.com 不在配置的入口列表中"
}
```

**解决**：检查插件配置，确保域名在列表中。

### 错误3：用户不存在

```json
{
  "message": "用户 ID 123 不存在"
}
```

**解决**：检查用户ID是否正确。

### 错误4：需要确认参数

```json
{
  "message": "需要确认参数：confirm=YES_CLEAR_ALL"
}
```

**解决**：危险操作需要明确的确认参数。

