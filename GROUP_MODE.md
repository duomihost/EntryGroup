# 权限组差异化入口功能

## 📖 功能说明

为不同权限组（ServerGroup）的用户分配不同的入口域名池，实现更精细化的入口管理。

### 使用场景

```
VIP组（group_id=1）   → 高质量专线：vip1.com, vip2.com
普通组（group_id=2）   → 标准线路：  node1.com, node2.com, node3.com
试用组（group_id=3）   → 试用线路：  trial.com
未分组用户            → 默认线路：  default1.com, default2.com
```

## 🎯 工作原理

### 分配优先级

```
1. 手动分配（最高优先级）
   ↓ 未手动分配时
2. 权限组专属入口池
   ↓ 该组未配置专属入口时
3. 全局默认入口池
```

### 分配逻辑

```php
// VIP组用户（group_id=1）
配置：1:vip1.com,vip2.com

用户1（group_id=1）: 1 % 2 = 1 → vip2.com
用户2（group_id=1）: 2 % 2 = 0 → vip1.com
用户3（group_id=1）: 3 % 2 = 1 → vip2.com

// 普通组用户（group_id=2）
配置：2:node1.com,node2.com,node3.com

用户4（group_id=2）: 4 % 3 = 1 → node2.com
用户5（group_id=2）: 5 % 3 = 2 → node3.com
用户6（group_id=2）: 6 % 3 = 0 → node1.com
```

## 🚀 配置步骤

### 1. 启用权限组模式

在插件配置中：

```
启用权限组模式：是  ✅
```

### 2. 配置全局入口（兜底）

```
全局入口域名列表：
default1.example.com
default2.example.com
```

**作用**：
- 权限组模式关闭时：所有用户共用
- 权限组模式开启时：未配置权限组的用户使用

### 3. 配置权限组入口

```
权限组入口配置：
1:vip1.example.com,vip2.example.com
2:node1.example.com,node2.example.com,node3.example.com
3:trial.example.com
```

**格式说明**：
- 每行一个权限组配置
- 格式：`group_id:domain1,domain2,domain3`
- group_id 必须是正整数
- 域名用英文逗号分隔
- 支持 `#` 开头的注释行

**完整示例**：
```
# VIP组 - 高质量专线
1:vip1.example.com,vip2.example.com

# 普通组 - 标准线路
2:node1.example.com,node2.example.com,node3.example.com

# 试用组 - 单一试用线路
3:trial.example.com

# 企业组 - 企业专线
10:biz1.example.com,biz2.example.com,biz3.example.com,biz4.example.com
```

## 📊 查看统计

### 全局统计（所有入口）

```bash
GET /api/v2/admin/entry-group/statistics

# 返回
{
  "data": [
    {
      "domain": "vip1.example.com",
      "index": 0,
      "manual_count": 2,
      "auto_count": 150,
      "total_count": 152,
      "percentage": 15.2
    },
    ...
  ]
}
```

### 按权限组统计（推荐）

```bash
GET /api/v2/admin/entry-group/group-statistics

# 返回
{
  "data": [
    {
      "group_id": 1,
      "group_name": "VIP会员组",
      "total_count": 300,
      "domains": [
        {
          "domain": "vip1.example.com",
          "index": 0,
          "manual_count": 2,
          "auto_count": 148,
          "total_count": 150
        },
        {
          "domain": "vip2.example.com",
          "index": 1,
          "manual_count": 0,
          "auto_count": 150,
          "total_count": 150
        }
      ]
    },
    {
      "group_id": 2,
      "group_name": "普通用户组",
      "total_count": 600,
      "domains": [
        {
          "domain": "node1.example.com",
          "index": 0,
          "manual_count": 0,
          "auto_count": 200,
          "total_count": 200
        },
        {
          "domain": "node2.example.com",
          "index": 1,
          "manual_count": 0,
          "auto_count": 200,
          "total_count": 200
        },
        {
          "domain": "node3.example.com",
          "index": 2,
          "manual_count": 0,
          "auto_count": 200,
          "total_count": 200
        }
      ]
    },
    {
      "group_id": null,
      "group_name": "默认组",
      "total_count": 100,
      "domains": [
        {
          "domain": "default1.example.com",
          "index": 0,
          "manual_count": 0,
          "auto_count": 50,
          "total_count": 50
        },
        {
          "domain": "default2.example.com",
          "index": 1,
          "manual_count": 0,
          "auto_count": 50,
          "total_count": 50
        }
      ]
    }
  ]
}
```

## 🎬 完整示例

### 场景：三级用户体系

#### 1. 准备域名

```bash
# VIP专线（2个）
vip1.example.com     → 香港CN2 GIA
vip2.example.com     → 美国CN2 GIA

# 普通线路（3个）
node1.example.com    → 香港BGP
node2.example.com    → 美国BGP
node3.example.com    → 日本BGP

# 试用线路（1个）
trial.example.com    → 共享线路

# 默认兜底
default.example.com  → 基础线路
```

#### 2. 查看权限组ID

访问管理后台 → 权限组管理，查看各组的ID：

```
VIP会员组   → group_id = 1
普通用户组  → group_id = 2
试用用户组  → group_id = 3
```

#### 3. 配置插件

```
启用权限组模式：✅ 是

全局入口域名列表：
default.example.com

权限组入口配置：
1:vip1.example.com,vip2.example.com
2:node1.example.com,node2.example.com,node3.example.com
3:trial.example.com
```

#### 4. 验证效果

**VIP用户（user_id=101, group_id=1）**：
```bash
# 获取订阅
GET /api/v1/client/subscribe?token=vip_user_token

# 订阅配置中的节点
proxies:
  - name: 香港节点
    server: vip1.example.com    # VIP专线
    
  - name: 美国节点
    server: vip1.example.com    # VIP专线
```

**普通用户（user_id=102, group_id=2）**：
```bash
# 订阅配置中的节点
proxies:
  - name: 香港节点
    server: node2.example.com   # 普通线路
    
  - name: 美国节点
    server: node2.example.com   # 普通线路
```

**试用用户（user_id=103, group_id=3）**：
```bash
# 订阅配置中的节点
proxies:
  - name: 香港节点
    server: trial.example.com   # 试用线路
    
  - name: 美国节点
    server: trial.example.com   # 试用线路
```

## 📋 使用技巧

### 1. 阶梯式入口数量

根据权限组质量配置不同数量的入口：

```
VIP组（高级）   → 2个入口（精品专线）
普通组（标准）  → 3-5个入口（均衡分布）
试用组（基础）  → 1个入口（共享线路）
```

### 2. 动态调整

**升级用户权限组时**：
```bash
# 用户从普通组升级到VIP组
# 下次获取订阅时自动切换到VIP入口
# 无需手动操作
```

**降级用户权限组时**：
```bash
# 用户从VIP组降级到普通组
# 自动使用普通组入口
```

### 3. 临时调整

即使启用权限组模式，仍可手动分配用户到特定入口：

```bash
# 临时给普通用户分配VIP入口
POST /api/v2/admin/entry-group/assign
{
  "user_id": 102,
  "domain": "vip1.example.com",
  "note": "客服补偿，临时使用VIP线路7天"
}

# 手动分配优先级最高，会覆盖权限组自动分配
```

### 4. 紧急切换

某个权限组的入口出问题时：

```bash
# 方案1：批量手动分配到其他入口
GET /api/v2/admin/entry-group/group-statistics
# 找到受影响的用户

POST /api/v2/admin/entry-group/batch-assign
{
  "user_ids": [受影响的用户ID列表],
  "domain": "备用入口"
}

# 方案2：修改配置文件，更新该组的入口列表
# 重启插件或清除缓存
```

## ⚠️ 注意事项

### 1. 权限组ID必须匹配

配置中的group_id必须与数据库中的权限组ID完全一致：

```sql
SELECT id, name FROM v2_server_group;
-- 查看所有权限组ID
```

### 2. 域名必须可访问

所有配置的入口域名都必须：
- ✅ DNS正确解析
- ✅ SSL证书配置（如需HTTPS）
- ✅ 指向正确的服务器

### 3. 配置格式严格

```
✅ 正确：
1:vip1.com,vip2.com
2:node1.com,node2.com,node3.com

❌ 错误：
1 : vip1.com , vip2.com          # 多余空格
1:vip1.com;vip2.com              # 错误分隔符
group1:vip1.com                  # group_id必须是数字
```

### 4. 缓存刷新

修改配置后，统计缓存需要5分钟刷新，或手动清除：

```bash
redis-cli -n 3 DEL entry_group:stats entry_group:group_stats
```

## 🔄 迁移指南

### 从全局模式切换到权限组模式

1. **备份当前配置**
   ```bash
   POST /api/v2/admin/entry-group/backup
   ```

2. **规划权限组入口**
   - 确定各权限组的域名分配
   - 准备足够的域名

3. **启用权限组模式**
   - 修改配置：启用权限组模式 = 是
   - 填写权限组入口配置
   - 保存配置

4. **验证效果**
   ```bash
   GET /api/v2/admin/entry-group/group-statistics
   ```

5. **测试不同权限组用户**
   - 分别测试各权限组用户的订阅
   - 确认入口域名正确

### 从权限组模式回退到全局模式

1. **关闭权限组模式**
   - 修改配置：启用权限组模式 = 否
   - 保存配置

2. **所有用户恢复使用全局入口**
   - 自动生效，无需其他操作
   - 手动分配的用户不受影响

## 💡 最佳实践

1. **合理规划入口数量**
   - VIP组：2-3个高质量入口
   - 普通组：3-5个标准入口
   - 试用组：1-2个基础入口

2. **定期检查统计**
   ```bash
   # 每周检查一次各组分布情况
   GET /api/v2/admin/entry-group/group-statistics
   ```

3. **保持配置文档**
   - 记录各权限组的入口域名
   - 记录域名用途和质量
   - 便于后续维护

4. **监控入口质量**
   - 定期测试各入口的连通性
   - 根据反馈调整权限组配置

5. **预留兜底方案**
   - 全局入口列表保持可用
   - 作为紧急情况的备用

