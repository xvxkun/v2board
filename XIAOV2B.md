# xiaov2b 分支维护说明

## 分支定位

- 上游仓库：<https://github.com/wyx2685/v2board>
- 维护仓库：<https://github.com/xvxkun/v2board>
- 长期维护分支：`xiaov2b`
- 建立基准：上游 `master` 提交 `3cfb3f0d318e7158a0394e247e1479622cd21d3e`
- 原则：保留上游功能，所有自有功能必须默认安全、可关闭、可验证，并在本文件持续追加记录。

`xiaov2b` 是面板代码分支，不包含代理节点核心、Portal/manager、systemd 服务、TLS 私钥或生产凭据。
“面板支持某协议”不等于节点端已经部署，也不等于协议已经可以公开销售。

## 自有功能清单

| 编号 | 日期 | 功能 | 默认状态 | 说明 |
| --- | --- | --- | --- | --- |
| 1 | 2026-08-20 | Nowhere 协议面板支持 | 关闭 | 后台编辑、严格参数校验、隐藏灰度订阅、逐用户端口与密钥、manager 配额字段 |

## 功能 1：Nowhere 协议支持

### 1. 后台节点编辑

- V2node 协议列表增加 `Nowhere`。
- 选择 Nowhere 时自动使用同端口 `TLS + QUIC (Mix)`：
  - `protocol=nowhere`
  - `network=mix`
  - `up=udp`
  - `down=udp`
  - `pool=0`
  - `alpn=now/1`
  - `tls=1`
- 从 Nowhere 切换到其他协议时，自动把专用的 `mix` 传输恢复为普通 `tcp`，避免错误配置泄漏到其他协议。
- 后台资源带 `xiaov2b-nowhere-20260820` 缓存标记，并同步维护 `umi.js.gz`。

### 2. 后端严格校验

- `network=mix` 只允许 Nowhere 使用；其他协议提交 `mix` 会被拒绝。
- Nowhere 必须使用 `mix`，不能保存为 TCP、WS、gRPC、HTTPUpgrade 或 XHTTP。
- 上下行载体只允许 `tcp` 或 `udp`。
- 任一方向不是 TCP 时，连接池强制归零；双 TCP 时连接池只允许 0～9。
- ALPN 必须为 1～255 字节，默认 `now/1`。
- 必须填写受信任证书对应的 SNI，并强制：
  - `tls=1`
  - `allow_insecure=0`
  - `disable_sni=0`
- 上游 `self` 和 `remote` 自签证书模式仍供其他协议使用，但 Nowhere 会明确拒绝这两种模式；当前 `nowhere://` 不携带上游自签证书指纹，不能把“面板下发证书”冒充为公开受信任 TLS。
- Nowhere 保存时会清除 `tls_cert`、`tls_key` 和 `pinned_peer_cert_sha256`，避免不兼容的自签材料残留。
- 自动清除 Nowhere 不兼容的 flow、VLESS encryption 和 encryption settings。

### 3. 隐藏灰度订阅

- 普通客户端始终过滤 Nowhere 节点，防止不兼容客户端收到未知协议。
- 只有同时满足以下条件才下发 Nowhere：
  1. `NOWHERE_SUBSCRIPTION_ENABLED=true`
  2. User-Agent 精确为 `Anywhere`
  3. 用户 ID 在内部测试名单中
  4. 节点 ID 在允许名单中
  5. 节点为 `show=0` 且 `protocol=nowhere`
- 支持同时配置多个隐藏 Nowhere 节点，并保持配置中的节点顺序。
- Nowhere URI 追加在普通 Base64 订阅末尾；功能关闭时原订阅内容不变。

### 4. 逐用户端口与密钥

- 用户端口计算方式：`NOWHERE_USER_PORT_BASE + 用户 ID`，默认基数为 `32400`。
- 用户密钥使用 HMAC-SHA256 从用户 UUID 派生。
- HMAC 原始密钥只从服务器本地文件读取，不进入数据库、Git、订阅配置或日志。
- 每个面板必须配置独立的 `NOWHERE_USER_KEY_CONTEXT` 和独立密钥文件，不得跨面板复用。
- 默认上下文 `xiaov2b-nowhere-v1:` 只适合模板和测试；生产必须改为该面板独有值。

### 5. manager 用户配额字段

- 普通 v2node 用户接口保持原字段集合。
- 仅当节点为 Nowhere 时，UniProxy 用户列表额外返回 `u`、`d`、`transfer_enable`，供 Portal/manager 执行流量配额。
- 该改动不会自动安装或启动 Nowhere Portal/manager。

## 配置

以下变量必须写入生产 `.env`；仓库只提供无秘密的 `.env.example`：

```env
NOWHERE_SUBSCRIPTION_ENABLED=false
NOWHERE_SUBSCRIPTION_NODE_IDS=
NOWHERE_SUBSCRIPTION_TEST_USER_IDS=
NOWHERE_USER_PORT_BASE=32400
NOWHERE_USER_KEY_SECRET_FILE=/absolute/path/to/nowhere-user-key-secret
NOWHERE_USER_KEY_CONTEXT=xiaov2b-nowhere-v1:
```

配置要求：

- 初次部署保持 `NOWHERE_SUBSCRIPTION_ENABLED=false`。
- 节点 ID 和测试用户 ID 使用逗号分隔的正整数。
- 密钥文件至少 32 字节，只允许服务账户读取；推荐权限 `0600`。
- 生产环境必须使用面板专用上下文，不能直接沿用示例值。
- 修改 `.env` 后执行 `php artisan config:clear`；如果原环境使用配置缓存，再执行 `php artisan config:cache`。

## 安装与更新

新装：

```bash
git clone --branch xiaov2b --single-branch https://github.com/xvxkun/v2board.git /www/wwwroot/v2board
```

已有 Git 部署切换前必须先备份代码和数据库，再执行：

```bash
git fetch origin xiaov2b
git switch xiaov2b
php artisan config:clear
php artisan view:clear
```

本分支的 `update.sh` 默认跟随当前分支，也可通过 `V2BOARD_UPDATE_BRANCH` 明确指定。不要在含有未提交生产定制的工作区直接运行硬重置更新。

## 上游同步流程

```bash
git fetch upstream master
git switch xiaov2b
git merge --no-ff upstream/master
```

同步要求：

1. 先查看上游与 `xiaov2b` 的文件交叉范围。
2. 保留上游新增功能，不以旧版 Nowhere 文件整包覆盖。
3. 冲突必须按语义合并，重点复核 V2node 控制器、ClientController、ServerService、UniProxy 和后台 `umi.js`。
4. 完成全部发布门禁后再提交和推送，不重写已经发布的 `xiaov2b` 历史。

## 发布门禁

每次发布至少完成：

- 所有改动 PHP/Blade 文件通过目标 PHP 版本语法检查。
- Nowhere 行为测试通过：多隐藏节点、逐用户端口、HMAC 密钥、TLS/SNI、上下行载体、连接池与 IPv6 authority。
- 仓库自带行为测试可用 `php tests/nowhere_behavior.php` 独立运行。
- 后台 `umi.js` 通过 JavaScript 语法检查。
- `umi.js.gz` 解压后与 `umi.js` 字节一致。
- `git diff --check` 通过。
- 改动范围不包含密码、Token、私钥、用户 UUID、生产节点 ID 或订阅正文。
- 功能关闭时，正式客户端和 Anywhere 的订阅状态、正文长度与哈希保持一致，Nowhere URI 数为 0。
- 启用灰度时，只允许内部用户通过 Anywhere 获得隐藏 Nowhere 节点；普通客户端仍为 0 条。
- 后台保存合法 Nowhere 配置成功，非法 `mix` 组合被拒绝，事务测试完成后数据库无测试节点残留。
- Nowhere 使用 `self` 或 `remote` 自签证书模式时必须被后端拒绝；其他协议的上游远端证书功能仍须保留。

## 主要改动文件

- `.env.example`
- `app/Http/Controllers/V1/Admin/Server/V2nodeController.php`
- `app/Http/Controllers/V1/Client/ClientController.php`
- `app/Http/Controllers/V1/Server/UniProxyController.php`
- `app/Protocols/Nowhere.php`
- `app/Services/ServerService.php`
- `config/nowhere.php`
- `public/assets/admin/umi.js`
- `public/assets/admin/umi.js.gz`
- `resources/views/admin.blade.php`
- `update.sh`
- `tests/nowhere_behavior.php`

## 当前未包含

- Nowhere 服务端或 Portal/manager 二进制。
- 节点部署、证书签发、防火墙端口开放和 systemd 服务。
- 生产节点、用户、密钥、Token 或其他凭据。
- 自动公开节点或自动开启订阅功能。

只有节点端、严格 TLS、同端口 TCP/UDP、防火墙、manager、订阅和真实客户端端到端出网全部通过后，才能把某个 Nowhere 节点标记为可用。
