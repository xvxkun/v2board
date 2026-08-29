# 飞速 V2Board 自维护分支

本分支保存飞速面板已经投入使用或完成面板侧接入的协议改动，目的是让新面板能够从自己的 GitHub 分支安装，不再依赖服务器上的临时补丁。

- 仓库：`https://github.com/xvxkun/v2board`
- 维护分支：`agent/feisu-protocols`
- 上游：`https://github.com/wyx2685/v2board`

## 安装

沿用上游 V2Board 的安装环境和安装流程，只把克隆命令替换为：

```bash
git clone --branch agent/feisu-protocols --single-branch \
  https://github.com/xvxkun/v2board.git /www/wwwroot/v2board
```

安装完成后确认：

```bash
cd /www/wwwroot/v2board
git branch --show-current
git remote -v
```

当前分支应为 `agent/feisu-protocols`，`origin` 应指向 `xvxkun/v2board`。本分支的 `update.sh` 默认更新当前分支；需要显式指定时可设置 `V2BOARD_UPDATE_BRANCH`。

## 已接入的协议

| 协议 | 面板侧能力 | 重要说明 |
| --- | --- | --- |
| Mieru | 后台新增/编辑校验、订阅 URI、Clash Meta/Nyanpasu/Verge 输出 | 节点端必须安装支持 Mieru 的后端 |
| NaiveProxy | 后台新增/编辑校验、通用订阅 URI、Sing-box 输出 | 强制可信 TLS、HTTP/2 over TCP；节点端实现不在本仓库 |
| Mundo X（MX） | 后台新增/编辑、`mx://`、MC1/Mundo RDP、v2node 配置输出、兼容客户端过滤 | 需要飞速客户端和对应节点端实现 |
| Sudoku | 后台新增/编辑、节点 API 配置、Clash Meta/Nyanpasu/Verge 输出、旧客户端过滤 | 本仓库不包含 Sudoku 节点程序 |
| Nowhere | 隐藏节点、专用订阅、按用户端口和密钥、流量配额下发 | 需要外部 Nowhere 服务、每用户配置管理器和独立密钥文件 |
| FS-Ninja | 隐藏节点、能力头灰度订阅、按用户派生密钥 | 不在后台协议下拉框中；需要外部 FS-Ninja 服务和独立密钥文件 |

同时保留上游的 `trusted_x_forwarded_for` 后台字段和 API 数据结构。

## Nowhere 与 FS-Ninja 配置

这两个协议默认关闭，避免尚未部署外部服务时误发订阅。按实际环境在 `.env` 中配置：

```dotenv
FSNINJA_SUBSCRIPTION_ENABLED=false
FSNINJA_SUBSCRIPTION_NODE_ID=0
FSNINJA_SUBSCRIPTION_TEST_USER_IDS=
FSNINJA_USER_KEY_SECRET_FILE=/etc/fsninja/user-key-secret

NOWHERE_SUBSCRIPTION_ENABLED=false
NOWHERE_SUBSCRIPTION_NODE_ID=0
NOWHERE_SUBSCRIPTION_NODE_IDS=
NOWHERE_SUBSCRIPTION_TEST_USER_IDS=
NOWHERE_USER_PORT_BASE=32400
NOWHERE_USER_KEY_SECRET_FILE=/absolute/path/to/nowhere-user-key-secret
```

约束：

- `*_SUBSCRIPTION_NODE_ID` 必须指向 `show=0` 的隐藏节点；Nowhere 可用逗号分隔的 `NOWHERE_SUBSCRIPTION_NODE_IDS` 下发多个隐藏节点，并保留单节点字段作为兼容回退。
- Nowhere 隐藏节点的协议必须为 `nowhere`；FS-Ninja 隐藏节点的协议必须为 `fsninja`。
- `*_SUBSCRIPTION_TEST_USER_IDS` 是逗号分隔的用户 ID 灰度名单，仓库不保存生产用户 ID。
- 密钥文件不能提交到 Git；本仓库只保存路径和派生逻辑。
- Nowhere 官方客户端使用专用 `User-Agent: anywhere`，飞速客户端通过 `X-Feisu-Protocol-Capabilities: nowhere/1` 声明能力；FS-Ninja 客户端通过同一请求头的 `fsninja/1` 声明能力。

修改 `.env` 后刷新配置缓存：

```bash
php artisan config:clear
php artisan config:cache
php artisan horizon:terminate
```

## 更新上游

仓库同时保留 `origin`（自己的 fork）和 `upstream`（wyx2685）。维护时使用合并方式，避免重写已经发布的协议分支历史：

```bash
git fetch upstream
git checkout master
git merge --ff-only upstream/master
git push origin master
git checkout agent/feisu-protocols
git merge master
```

处理冲突后必须重新验证后台表单、订阅输出和节点 API，再推送协议分支。

## 发布前检查

至少完成以下检查：

1. 所有修改过的 PHP 文件通过 `php -l`。
2. 后台 `umi.js` 可被 JavaScript 解析，并且包含 Mieru、NaiveProxy、MX、Nowhere、Sudoku 和 `trusted_x_forwarded_for`。
3. `umi.js.gz` 解压后与 `umi.js` 字节完全一致。
4. 后台新增和编辑节点均能保存，条件字段不会污染其他协议。
5. 支持的客户端能看到新协议；不支持的客户端不会收到无法解析的节点。
6. 仓库中没有 `.env`、密钥、API Token、生产用户 ID 或私钥。

## 维护边界

本仓库只维护 V2Board 面板侧代码与已编译后台资源。Nowhere、FS-Ninja、Mundo X、Sudoku、Mieru 和 NaiveProxy 的节点程序、系统服务、证书、密钥及部署脚本需要在各自项目中维护，不能仅靠安装本分支自动获得。
