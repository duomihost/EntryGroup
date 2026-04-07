# 节点入口分组插件 - 安装指南

## 🚀 快速安装（5分钟）

### 步骤1：准备域名（DNS解析）

准备3-5个域名，全部解析到你的服务器：

```bash
# A记录示例
a1.example.com    →  你的服务器IP
b2.example.com    →  你的服务器IP
c3.example.com    →  你的服务器IP
```

**验证DNS**：
```bash
ping a1.example.com
ping b2.example.com
ping c3.example.com
```

### 步骤2：配置Redis持久化（重要！）

**Docker部署**：

编辑 `docker-compose.yml`，在redis服务添加：

```yaml
redis:
  image: redis:7
  command: redis-server --appendonly yes --appendfsync everysec
  volumes:
    - redis-data:/data  # 确保有数据卷
```

重启Redis：
```bash
docker-compose restart redis
```

**传统部署**：

编辑 `/etc/redis/redis.conf`：

```bash
# 找到以下配置并修改
appendonly yes
appendfsync everysec
maxmemory-policy noeviction

# 如果是Redis 4.0+，建议开启混合持久化
aof-use-rdb-preamble yes
```

重启Redis：
```bash
systemctl restart redis
# 或
service redis-server restart
```

**验证配置**：
```bash
redis-cli CONFIG GET appendonly
# 应该返回：1) "appendonly" 2) "yes"

redis-cli CONFIG GET appendfsync
# 应该返回：1) "appendfsync" 2) "everysec"
```

### 步骤3：安装插件

1. **将插件文件上传到服务器**
   ```bash
   # 确保插件在正确位置
   plugins/EntryGroup/
   ├── Plugin.php
   ├── config.json
   ├── Services/
   ├── Controllers/
   └── ...
   ```

2. **在管理后台安装**
   - 登录Xboard管理后台
   - 进入「系统设置」→「插件管理」
   - 找到「节点入口分组」插件
   - 点击「安装」按钮
   - 等待安装完成（约5秒）

3. **启用插件**
   - 点击「启用」按钮
   - 插件状态变为"已启用"

### 步骤4：配置插件

点击「配置」按钮，填写以下信息：

#### 必填配置

```
入口域名列表（每行一个）：
a1.example.com
b2.example.com
c3.example.com

分配方式：hash（保持默认）

Redis数据库序号：3（保持默认）

缓存过期时间：0（保持默认，表示永不过期）
```

#### 可选配置（推荐生产环境开启）

```
启用统计：是

启用自动备份：是
备份时间：03:00
备份保留天数：30

启用详细日志：是
```

点击「保存」。

### 步骤5：验证安装

#### 方法1：查看统计信息

```bash
# 使用API查看统计
curl -X GET "https://你的域名/api/v2/admin/entry-group/statistics" \
  -H "Authorization: Bearer 你的管理员Token"

# 应该返回类似：
{
  "data": [
    {
      "domain": "a1.example.com",
      "manual_count": 0,
      "auto_count": 333,
      "total_count": 333,
      "percentage": 33.3
    },
    ...
  ]
}
```

#### 方法2：测试用户订阅

1. 创建一个测试用户或使用现有用户
2. 获取该用户的订阅链接
3. 访问订阅链接，查看返回的配置
4. 检查节点的 `server` 字段是否已替换为分配的入口域名

**Clash配置示例**：
```yaml
proxies:
  - name: 香港节点
    type: trojan
    server: a1.example.com    # ← 已替换为入口域名
    port: 443
    password: xxx
```

#### 方法3：检查Redis数据

```bash
# 连接Redis
redis-cli

# 切换到插件使用的DB（默认3）
SELECT 3

# 查看插件的key
KEYS entry_group:*

# 查看某个用户的分配（假设用户ID=1）
HGETALL entry_group:user:1

# 应该返回类似：
# 1) "domain"
# 2) "b2.example.com"
# 3) "type"
# 4) "auto"
# 5) "assigned_at"
# 6) "1735660800"
```

## ✅ 安装成功标志

如果看到以下现象，说明安装成功：

1. ✅ 插件在后台显示"已启用"状态
2. ✅ 统计API返回正确的数据
3. ✅ 用户订阅配置中的server已替换为入口域名
4. ✅ Redis中有 `entry_group:*` 相关的key
5. ✅ 日志中没有错误信息

## 🎉 下一步

安装成功后，你可以：

1. **查看用户分布**：`GET /api/v2/admin/entry-group/statistics`
2. **手动分配VIP用户**：`POST /api/v2/admin/entry-group/assign`
3. **搜索用户信息**：`GET /api/v2/admin/entry-group/search?keyword=xxx`
4. **创建手动备份**：`POST /api/v2/admin/entry-group/backup`

详细使用方法请查看 [README.md](README.md)

## ❌ 常见安装问题

### 问题1：插件安装失败

**可能原因**：
- 文件权限不足
- 插件文件不完整

**解决方法**：
```bash
# 检查文件权限
ls -la plugins/EntryGroup/

# 确保www-data用户可读
chown -R www-data:www-data plugins/EntryGroup/
chmod -R 755 plugins/EntryGroup/
```

### 问题2：启用插件后报错

**检查日志**：
```bash
tail -f storage/logs/laravel.log
```

**常见错误**：
- `Redis connection refused` - Redis未启动
- `Class not found` - 文件路径或命名空间错误
- `Permission denied` - 文件权限问题

### 问题3：插件启用了但不生效

**检查清单**：
1. 配置中是否填写了入口域名？
2. 域名格式是否正确（每行一个）？
3. Redis是否正常运行？
4. Laravel缓存是否需要清理？

```bash
# 清理Laravel缓存
php artisan cache:clear
php artisan config:clear

# 重启服务（Docker）
docker-compose restart web

# 重启服务（传统部署）
systemctl restart php-fpm
systemctl restart nginx
```

### 问题4：用户订阅中域名未替换

**原因分析**：
- 钩子未正确注册
- 用户认证失败
- 插件初始化失败

**调试方法**：
```bash
# 查看详细日志
tail -f storage/logs/laravel.log | grep EntryGroup

# 应该看到类似：
# EntryGroup: Plugin booted successfully
# EntryGroup: Replaced server hosts for user xxx
```

### 问题5：Redis数据丢失

**原因**：Redis未开启持久化

**立即补救**：
```bash
# 1. 开启持久化
redis-cli CONFIG SET appendonly yes
redis-cli CONFIG SET appendfsync everysec

# 2. 手动保存
redis-cli BGSAVE

# 3. 验证
redis-cli CONFIG GET appendonly
```

## 📞 获取帮助

如果遇到无法解决的问题：

1. 查看完整文档：[README.md](README.md)
2. 检查日志：`storage/logs/laravel.log`
3. 提交Issue到项目仓库
4. 联系技术支持

## 🔄 卸载插件

如需卸载：

1. 在管理后台禁用插件
2. 点击「卸载」按钮
3. （可选）清理Redis数据：
   ```bash
   redis-cli
   SELECT 3
   KEYS entry_group:* | xargs redis-cli DEL
   ```

**注意**：卸载后，用户会立即失去入口分组功能，所有用户将看到节点的原始域名。

