# Xiuno BBS 4.0.6.6（SQLite 单文件版）

纯 PHP 静态函数风格论坛。PHP 8.6.1 + SQLite 单文件 + 模板编译缓存 + 自研前端库。零第三方 PHP/JS 依赖。

## 1. 项目简介

### 1.1 组件清单

| 组件 | 路径 | 职责 |
|---|---|---|
| 入口 | `index.php`、`index.inc.php` | 加载配置与框架、启动会话、校验 CSRF、预取缓存、分发路由 |
| 框架层 | `xiunophp/` | 13 个文件、2287 行：数据库驱动、缓存、HTTP、文件、加密、HTML 过滤、分页、杂项工具 |
| 模型层 | `model/` | 20 个文件、3731 行、248 个函数：主题、回帖、用户、版块、权限、附件、会话、缓存、运行时 |
| 路由层 | `route/` | 8 个前台路由：首页、版块、主题、用户、个人中心、回帖、附件、版主操作 |
| 后台 | `admin/` | 12 个文件、1314 行：版块、用户组、用户、主题、插件、设置、清理 |
| 模板 | `view/htm/` | 30 个模板，编译为 PHP 缓存文件后执行 |
| 前端库 | `view/js/ui.js`、`xiuno.js`、`bbs.js` | DOM、事件、弹窗、上传、表单错误定位。无 jQuery/Bootstrap |
| 安装与工具 | `install/`、`tool/` | 安装向导、SQLite 建表脚本、重置密码、远程图片本地化 |
| 测试 | `test/` | 14 个默认测试套件（含纯函数/分页/模型写路径模糊测试、会话与 runtime 并发）、压力测试 `stress_test.php`、写基准 `bench_sqlite.php` |
 | 测试 | `test/` | 15 个默认测试套件（含纯函数/分页/模型写路径模糊测试、会话/runtime/队列并发）、压力测试 `stress_test.php`、写基准 `bench_sqlite.php` |

### 1.2 主题页请求数据流

`HTTP 请求` → `index.php` → `xiunophp.php`（配置、超全局变量、数据库实例） → `index.inc.php`（会话、CSRF、缓存预取） → `route/thread.php`（原始主题行） → `post_find_page()`（回帖纯游标分页） → `post_format_page()`（用户轻量预取、引用帖预取、正文渲染） → `thread_format_cache()`（主题格式化并回写请求级缓存） → `view/htm/thread.htm` 输出。

### 1.3 核心机制

- 正文单存：`bbs_post` 只存原文 `message`。展示 HTML 由 `post_message_render()` 在读取时按 `doctype` 生成，引用块在 `post_format()` 拼接。
- 纯游标分页：主题列表按 `lastpid`、回帖列表按 `pid` 键集翻页，多取一条判断方向边界。旧式数字页码仅在需要时走深偏移延迟关联。
- 缓存体系：`bbs_cache` 持久化缓存 + 请求级缓存池 + `cache_prefetch()` 批量读取。用户、引用帖、置顶映射、附件均支持批量预取。
- 写路径：SQLite 事务统一经 `model_tx_commit()` / `model_tx_rollback()` 收尾。用户计数更新使用 `UPDATE ... RETURNING`。`runtime` 仅在数据变化时落库。
- 模板编译缓存：编译结果写入 `tmp/`，以依赖清单 `.deps` 与修改时间判定过期。生产模式免清 realpath 缓存。
- 模型合并文件：非 DEBUG 模式将 17 个模型文件合并为 `model.min.php`，源文件变更检测每 2 秒最多比对一次。
- 静态风格：六条约束——不变量 `include`、不用 `eval()`/正则 `e`、不用 autoload、不用 `$$var`、不用魔术方法、函数封装并用模块前缀区分。

## 2. 构建与运行

### 2.1 环境

| 项目 | 要求 |
|---|---|
| PHP | 8.6.1+，自带 `_php861/` 运行时 |
| 扩展 | `pdo_sqlite`、`mbstring`、`gd`、`openssl`、`curl`、`fileinfo`、`sodium` |
| 数据库 | SQLite 3.35+（实测 3.54.1，支持 `RETURNING` 与 WAL） |
| 前端 | 无构建步骤，无 npm/Composer 依赖 |

### 2.2 安装

1. 启动内置服务器或任意 PHP Web 服务，访问 `/install/` 完成安装，生成 `conf/conf.php` 与 `db/xiuno.sqlite`。
2. 或复制 `conf/conf.default.php` 为 `conf/conf.php`，调整 `db`、`cache`、`upload_path` 等参数。建表脚本为 `install/install_sqlite.sql`。
3. CLI 工具（重置密码、远程图片本地化）复用项目入口引导，不受前台运行级别限制。

### 2.3 验证命令

```bash
# 使用项目自带 PHP 运行时
./_php861/php.exe test/run.php

# 语法检查（示例，Windows Git Bash）
find . -name "*.php" -not -path "./_php861/*" -not -path "./tmp/*" \
  -not -path "./.git/*" -print0 | xargs -0 -n1 ./_php861/php.exe -l

# 前端脚本语法检查
node --check view/js/ui.js && node --check view/js/xiuno.js && node --check view/js/bbs.js
```

压力测试与写基准不纳入默认套件：

```bash
# 千万级压测（模型层 + 查询计划；首次造数耗时较长，需预留磁盘）
./_php861/php.exe -n -d extension_dir=./_php861/ext \
  -d extension=php_pdo_sqlite.dll -d extension=php_mbstring.dll \
  -d extension=php_gd.dll -d extension=php_curl.dll \
  -d extension=php_openssl.dll -d extension=php_fileinfo.dll \
  -d extension=php_sodium.dll -d memory_limit=2048M \
  test/stress_test.php --posts=10000000 --threads=1000000 \
  --users=20000 --forums=10 --seed=20261220 \
  --msgmin=500 --msgmax=5000 \
  --dir=C:/Users/aa/AppData/Local/Temp/xiuno_perf_long_10m --reuse --no-http

# 复用已生成数据：保留 --reuse；去掉 --no-http 以包含 HTTP 端到端
./_php861/php.exe test/bench_sqlite.php all
```

## 3. 数据文件与结构

> `conf/conf.php`、数据库文件与上传目录内容不进仓库，在安装或首次运行时生成。

### 3.1 存储文件

| 路径 | 说明 |
|---|---|
| `db/xiuno.sqlite` | 主数据库，SQLite 单文件。WAL 模式产生 `-wal`、`-shm` 伴随文件 |
| `tmp/` | 模板/源码编译缓存、模型合并文件、节流标记。生产模式自动重建 |
| `upload/` | 头像、附件、版块图标 |
| `log/` | 错误与调试日志（按年月分目录） |

### 3.2 表清单（14 张）

| 表 | 用途 |
|---|---|
| `bbs_user` | 用户、密码散列、发帖/主题计数、IP、登录时间 |
| `bbs_group` | 用户组及组级权限 |
| `bbs_forum` | 版块、统计计数、SEO 字段、版主 UID 列表 |
| `bbs_forum_access` | 版块级权限覆写 |
| `bbs_thread` | 主题、首帖/末帖 ID、最后回复时间、置顶与关闭状态 |
| `bbs_thread_top` | 置顶映射（全站 `top=3`、版块 `top=1`） |
| `bbs_post` | 帖子原始正文、`doctype`、引用帖 ID、附件计数 |
| `bbs_attach` | 附件元数据与下载次数 |
| `bbs_mythread` | 用户发布主题索引 |
| `bbs_session` | 数据库会话（会话 ID、版本号 CAS、数据） |
| `bbs_modlog` | 版主操作日志 |
| `bbs_kv` | 键值存储（带过期时间） |
| `bbs_cache` | 持久化缓存表（键、JSON 值、过期时间） |
| `bbs_queue` | 轻量队列（过期清理） |

### 3.3 关键表结构（`bbs_post`）

```sql
CREATE TABLE bbs_post (
  tid INTEGER NOT NULL DEFAULT 0,
  pid INTEGER PRIMARY KEY AUTOINCREMENT,
  uid INTEGER NOT NULL DEFAULT 0,
  isfirst INTEGER NOT NULL DEFAULT 0,
  create_date INTEGER NOT NULL DEFAULT 0,
  userip INTEGER NOT NULL DEFAULT 0,
  images INTEGER NOT NULL DEFAULT 0,
  files INTEGER NOT NULL DEFAULT 0,
  doctype INTEGER NOT NULL DEFAULT 0,
  quotepid INTEGER NOT NULL DEFAULT 0,
  message TEXT NOT NULL DEFAULT ''
);
CREATE INDEX bbs_post_tid_pid ON bbs_post(tid, pid);
CREATE INDEX bbs_post_uid ON bbs_post(uid);
```

`bbs_post` 无 `message_fmt` 列。展示 HTML 在读取时由 `post_format()` 生成。`bbs_post_tid_pid` 用于主题内按 `pid` 顺序扫描与游标翻页。

### 3.4 SQLite 连接参数

| PRAGMA | 值 | 作用 |
|---|---|---|
| `journal_mode` | `WAL` | 读写并发，短事务不阻塞读 |
| `synchronous` | `NORMAL` | 写性能与持久性折中 |
| `busy_timeout` | `5000ms` | 降低锁冲突失败 |
| `temp_store` | `MEMORY` | 临时排序/中间结果驻留内存 |
| `cache_size` | `-16000`（约 16 MB） | 页缓存 |
| `mmap_size` | `268435456`（256 MB） | 内存映射读取 |
| `journal_size_limit` | `67108864`（64 MB） | 限制 WAL 文件增长 |

Web SAPI 默认持久连接复用同一 SQLite 连接；CLI 默认非持久连接。

### 3.5 设计取舍

1. **正文单存原文**：旧结构 `message` + `message_fmt` 双份存储，千万级长文压测库中 96% 空间为两份正文。改为只存原文、读取时渲染后，库从 **154.60 GiB → 58.73 GiB（-62%）**。渲染走 `xn_html_safe()` / `xn_txt_to_html()` 快速路径，纯文本无特殊字符时直接返回。
2. **纯游标分页替代深偏移**：主题列表与回帖列表按键集定位，翻页成本与页码无关。保留数字页码 URL 时，深偏移使用延迟关联（子查询只取主键再回表），`offset>=1000` 启用。
3. **请求级缓存与批量预取**：同一请求内重复读取的用户、主题、置顶映射、引用帖、附件只查一次。列表只查询展示所需列并跳过 IP/日期格式化（轻量预取）。
4. **模板编译缓存**：模板与源码编译结果写入 `tmp/`，依赖清单记录 `<template include>` 依赖的修改时间。生产模式每请求不调用 `clearstatcache(TRUE)`，依赖 PHP 请求级 stat 缓存。
5. **写放大收敛**：`runtime_save()` 仅在内存快照变化时写缓存；计数键在数据库缓存驱动下用单条 `UPDATE … json_set(...)` 原子合并增量（区分增量与绝对归零），避免多进程覆盖写丢计数，其他驱动回退整段写入。用户计数更新经 `UPDATE ... RETURNING` 一次取回。`attach_delete_batch()` 等批量删除把磁盘文件登记为事务待删，只有最外层提交成功才真正删除，回滚则保留文件与记录。
6. **会话安全与 CSRF**：数据库会话以版本号 CAS 更新，同一会话并发写入冲突时最多快速重试 10 次（仅冲突路径），避免少量重试耗尽后静默丢失变更。改密/重置密码后调用 `sess_delete_by_uid()` 使其他会话失效。`POST` 等写方法统一校验 CSRF 令牌。

## 4. 函数图谱

规模统计（不含 `_php861`、测试与运行时目录）：

| 模块 | 文件数 | 行数 | 函数数 |
|---|---:|---:|---:|
| `model/` | 20 | 3731 | 248 |
| `xiunophp/` | 13 | 2287 | 120 |
| `admin/` | 12 | 1314 | 14 |
| `route/` | 8 | 1241 | 0 |
| 模板 `view/htm/` | 30 | — | — |
| 测试 `test/` | 13 | 4414 | 29 |

### 4.1 模块级依赖

```mermaid
flowchart TD
  A[index.php 入口] --> B[index.inc.php 引导]
  B --> C[xiunophp 框架层]
  B --> D[model 模型层]
  B --> E[route 前台路由]
  B --> F[admin 后台路由]
  E --> D
  F --> D
  D --> C
  E --> G[view/htm 模板]
  F --> H[admin/view/htm 模板]
  G --> C
  H --> C
  C --> I[(SQLite 数据库)]
  C --> J[bbs_cache 持久化缓存]
  C --> K[tmp 编译缓存]
```

### 4.2 主题页热路径

```mermaid
flowchart LR
  A[thread_read_cache_raw] --> B[post_find_page]
  B --> C[post__find 游标查询]
  B --> D[post_format_page]
  D --> E[user_read_cache_multi 轻量预取]
  D --> F[attach_prefetch_by_pids]
  D --> G[post_raw_prefetch 引用帖预取]
  D --> H[post_format]
  H --> I[post_message_render]
  H --> J[post_quote]
  B --> K[thread_format_cache]
  K --> L[thread_format]
  L --> M[view/htm/thread.htm]
```

### 4.3 回帖与写路径

```mermaid
flowchart LR
  A[route/post.php] --> B[post_message_check]
  B --> C[post_create]
  C --> D[post__create]
  C --> E[thread__update 计数+最后回复]
  C --> F[user__update 计数 RETURNING]
  C --> G[forum__update]
  C --> H[attach_assoc_post]
  C --> I[model_tx_commit]
  I --> J[runtime_save]
```

## 5. 测试方法与工具

### 5.1 默认测试套件（14 个）
 ### 5.1 默认测试套件（15 个）

| 套件 | 文件 | 覆盖内容 |
|---|---|---|
| 冒烟测试 | `smoke_test.php` | URL 解析、路由文件、参数与分页工具、密码与表单转义 |
| 加载期告警检测 | `load_test.php` | 真实框架引导加载全部模型，捕获弃用/警告 |
| 行为回归 | `regression_test.php` | 密码散列、表单转义、可信代理 IP、缓存过期判定、CLI 守卫 |
| 生产模式合并测试 | `rebuild_test.php` | `model.min.php` 首次生成、源码更新重建、节流标记 |
| 收敛回归 | `compat_test.php` | 公共函数收敛、模板编译缓存、路由与前端行为等价、六条约束扫描 |
| SQLite 集成测试 | `sqlite_test.php` | 建表、WAL/NORMAL、CRUD、事务、缓存、游标分页、引用预取、模型失败分支 |
| 安全与边界测试 | `security_test.php` | 加密、CSRF、HTML 过滤、SSRF、同步登录、文件与配置边界 |
| 分支覆盖测试 | `branch_test.php` | 驱动/缓存/工具/会话/模型失败路径与各函数分支 |
| 模糊测试 | `fuzz_test.php` | 固定种子随机输入与 HTML 病理集合：过滤契约、二次过滤稳定、转义、URL/伪静态往返、分页、文件后缀、JSON/加密、SQL 条件、IP、正文渲染、输入校验 |
| 分页模糊测试 | `fuzz_db_test.php` | 真实 SQLite 上主题/回帖游标与数字页码契约：不重不漏、连续切片、前后翻页往返、反向深页、楼层号 |
| 模型写路径模糊测试 | `fuzz_model_test.php` | 随机发主题/回帖/编辑/移动/删除后，校验 forum/thread/user/runtime 计数与 lastpid/last_date 一致 |
| 会话并发测试 | `session_concurrency_test.php` | 4 个进程对同一会话交替 CAS 写入：写入不丢失、版本号与成功数一致、data 与 useragent 不撕裂 |
| runtime 并发测试 | `runtime_concurrency_test.php` | 4 个进程同时回帖/建主题/注册及同名注册竞态：runtime 计数必须与数据库、版块/用户/今日计数一致，失败请求不得增加计数 |
 | 队列并发测试 | `queue_concurrency_test.php` | 8 个进程同时弹出同一队列：每个值只能被弹出一次，弹出总数等于入队数且队列最终为空 |
| HTTP 端到端测试 | `http_e2e_test.php` | 临时站点副本 + 内置服务器：安装与重装保护、插件启停/脚本执行/启用时清缓存、runlevel 0–4 矩阵、语言切换、登录、发帖、附件全链路（含 HEAD 语义与文件名转义）与已存附件删除、用户主页/我的主页/头像上传/关键词高亮/版块独立权限、后台 CRUD/用户组批量迁移/批量队列/搜索、版主（含数组参数拒绝）、CLI、游标分页、畸形请求 fuzz、长会话 WAL 资源断言 |

各套件在独立子进程运行，隔离 `DEBUG` 常量与请求级全局状态。HTTP 端到端测试使用临时站点副本与独立 SQLite 文件，不污染工作区。

模糊测试全部用例由 `--seed` 决定的随机源生成，失败输入可原地复现；违约项写入 `log/fuzz_findings.log`（JSONL，含种子与输入），并在标准输出打印 `BUG` 行。默认种子 `20261230`、每目标 60 轮，可用 `./_php861/php.exe test/fuzz_test.php --seed=1 --iters=400` 做更长时间搜索。

### 5.2 分支覆盖口径

以 `phpdbg` 的 `phpdbg_start_oplog()` / `phpdbg_get_executable()` 统计可执行行命中。失败与异常分支通过临时数据库、SQLite 触发器与替身对象注入。统计结果（仅计被测试加载的模块）：

| 文件 | 行覆盖 |
|---|---:|
| `xiunophp/db_pdo_sqlite.class.php` | 100%（217/217） |
| `xiunophp/db.func.php` | 100%（154/154） |
| `xiunophp/cache_db.class.php` | 100%（44/44） |
| `xiunophp/array.func.php` | 100%（29/29） |
| `model/session.func.php` | 98.3% |
| `xiunophp/cache.func.php` | 97.8% |
| `xiunophp/xn_html_safe.func.php` | 97.6% |
| `model/post.func.php` | 95.7% |
| `xiunophp/misc.func.php` | 93.6% |
| `model/forum.func.php` / `xiunophp/file.func.php` | 92.9% |
| `model/thread.func.php` | 87.0% |
| `model/attach.func.php` | 84.0% |
| `model/user.func.php` | 81.6% |
| 被统计模块合计 | 83.5% |

未覆盖项：不可达防御分支（真实 `conf.php` 改写保护、DOM 加载失败、`http_location()` 直接退出、`DEBUG` 常量分支）、需真实服务的 `cache_redis`/`cache_memcached` 网络分支、由 HTTP 子进程执行而不计入 phpdbg 的路由与后台页面。

### 5.3 静态风格六条约束

1. 不使用变量 `include`
2. 不使用 `eval()` 与正则 `e` 修饰符
3. 不使用 autoload
4. 不使用 `$$var` 多重变量
5. 不使用 `__call`/`__set`/`__get` 等魔术方法
6. 功能以函数封装，用模块前缀区分模块

`compat_test.php` 以 token 级扫描与源码断言验证上述约束无违反。

## 6. 性能数据

### 6.1 千万级压测数据口径

| 项目 | 值 |
|---|---|
| 运行环境 | Windows 宿主机，PHP 8.6.1，SQLite 3.54.1 |
| 数据集 | 主题 1,000,000，回帖+首帖 10,000,000，用户 20,000，版块 10 |
| 随机种子 | `20261220` |
| 正文长度 | 500–5000 字符随机，均值约 2774 字符 / 5611 字节 |
| 正文生成权重 | 汉语 41%、英语 40%、日语 8%、韩语 5%、法德西俄合计 6% |
| 正文字符抽样 | 2000 帖：汉字 49.5%、拉丁字母 44.7%、韩文 3.9%、其他 1.9% |
| 压测库体积 | **58.73 GiB（63,060,107,264 字节）**，空闲页 2 |
| 种子耗时 | 785.74 秒：主题+首帖 49.87s、回帖 726.15s、汇总 7.51s |
| 行数 | `bbs_post` 10,000,132（含基准新增）、`bbs_thread` 1,000,053 |
| 改造前体积 | 154.60 GiB（双份正文存储），单存原文后减少 62% |

造数阶段关闭逐次提交 fsync 并放大页缓存。正文为随机多语言长文。写基准与读基准使用独立主题，互不影响。

### 6.2 模型层基准（10M 长文库，`--reuse --no-http`）

| 操作 | p50（ms） | p95（ms） | SQL/次 |
|---|---:|---:|---:|
| 首页列表 page=1 | 0.08 | 0.08 | 2 |
| 首页列表深翻页 page=25000（数字页码） | 2.93 | 3.41 | 2 |
| 首页列表末页 page=50000 | 0.11 | 0.13 | 2 |
| 首页列表游标下一页 | 0.10 | 0.13 | 2 |
| 首页列表游标上一页 | 0.10 | 0.13 | 2 |
| 版块列表 page=1 | 0.07 | 0.10 | 2 |
| 版块列表中间页（2506/5011） | 1.30 | 1.47 | 2 |
| 版块列表末页 | 0.06 | 0.06 | 2 |
| 版块列表游标下一页 | 0.09 | 0.11 | 2 |
| 主题页普通帖（约 10 楼） | 0.06 | 0.08 | 3 |
| 主题页热帖第 1 页（100 楼） | 0.61 | 0.69 | 3 |
| 主题页热帖翻页（第 3 页） | 0.62 | 0.68 | 3 |
| 主题页热帖游标深页（第 25 页） | 0.57 | 0.69 | 3 |
| 用户主题列表 | 0.10 | 0.11 | 4 |
| 缓存读取 `cache_get('runtime')` | 0.00 | 0.00 | 1 |
| 回帖（普通会员，HTML 正文） | 0.17 | 0.31 | 6 |
| 发主题（普通会员，HTML 正文） | 0.21 | 0.38 | 8 |

### 6.3 单次请求与热路径拆解

| 指标 | 读数 | 口径 |
|---|---:|---|
| 热帖 100 楼模型层合计 | 0.61 ms | `post_find_page()` 含查询、预取、格式化 |
| 其中 `post__find` 取 100 条长文 | 约 0.30 ms | 约 100 × 5.5 KB 正文读取 |
| 其中用户轻量预取 100 人 | 约 0.13 ms | 只取展示字段，跳过 IP/日期格式化 |
| 热帖整页 `index.inc`（临时站点） | 约 3 ms | 启动约 0.5 ms + 路由/模型约 1.3 ms + 模板约 1.0 ms |
| 模板渲染输出 | 628 KB / 约 1.0 ms | 100 楼长文主题页 |
| 模板包含过期检查（11 次） | 约 0.44 ms | 生产模式免 `clearstatcache(TRUE)` 后 |
| `xn_html_safe` 100 条 5 KB 正文 | 0.107 → 0.063 ms | `strpbrk` 改逐字符 `str_contains` 短路 |
| `xn_txt_to_html` 100 条长文 | 3.89 → 0.56 ms | 快速路径跳过 `htmlspecialchars` 与无条件替换 |
| `form_esc` 渲染 99 楼模板 | 0.755 → 0.410 ms | 无待转义字符且合法 UTF-8 直接返回 |
| 模板渲染阶段（含过期检查） | 1.9 → 1.06 ms | 生产模式免 realpath 缓存清理 |
| 模型合并文件源变更检查 | 17 次 → 2 次 `filemtime` | 2 秒节流标记，约 0.20 → 0.02 ms |
| `url()` 300 次 | 0.064 → 0.041 ms | 默认模式无路径无附加参数直接拼接 |
| `user_format` 100 个用户（轻量） | 0.029 → 0.0185 ms | 仅已上传头像才计算分桶目录 |
| HTTP 端到端 p50（Windows 内置服务器） | 约 4.0–4.3 ms | 受宿主进程调度波动影响，仅作趋势参考 |

### 6.4 边界说明

- 数字深翻页约 2.9 ms 属 `O(offset)` 覆盖索引扫描的固有成本。页面翻页走游标（约 0.10 ms），不触发深偏移。
- 热帖页剩余成本来自数据量本身：100 条 5.5 KB 正文读取、628 KB HTML 输出、模板编译缓存过期检查。
- 进一步压缩模板过期检查需引入节流状态，增加模板更新延迟与缓存一致性复杂度，实测收益低于 0.25 ms，不做。
- `redis`/`memcached` 缓存驱动已实现跨请求共享读取，当前压测使用数据库缓存驱动。其他驱动的绝对值需各自实测。

- 正文上限约 2 MB：纯文本走快速路径（约 0.3 ms），标签密集的 1.6 MB HTML 单次白名单过滤约 0.32 s，属 DOM 过滤的固有上限；主题页按楼层渲染，未做逐帖缓存。

### 6.5 本轮修复性能复核

同机加载修复前提交（`b56a82d`）与当前实现，交替跑 5 组、每组取最优，单位 ns/次；天级相对时间是未改分支，其波动即测量噪声底：

| 路径 | 修复前 | 当前 | 结论 |
|---|---:|---:|---|
| `humandate` 秒级 | 290.4 | 298.4 | 仅多一次负数钳制比较 |
| `humandate` 天级 | 367.1 | 386.5 | 分支未改，差异属噪声 |
| `humannumber` | 296.2 | 326.5 | `ceil`→`round`，同价原语 |
| `humansize` | 247.9 | 238.5 | `>`→`>=`，同价比较 |
| `url()` 模式 0 | 286.3 | 285.3 | 不变 |
| `xn_url_parse` 模式 0 | 1112.4 | 1109.6 | 分支不变 |
| `xn_url_parse` 模式 2/3 | 原模式 2 路由错误 | 正常 | 仅多一次整数比较 |
| `file_put_contents_atomic` 写入预检 | `is_dir` + `is_writable` | 仅 `is_dir` | 每次写入少约 10.3 µs |

写入路径另做全量树对照（`b56a82d` 与当前实现，共用同一临时磁盘目录，7 组交替，每组 120 建主题、300 回帖、100 删帖）：

- 同实现对照（旧对旧）单组耗时波动：建主题 59–163 ms、回帖 138–290 ms、删帖 51–115 ms，说明本机噪声底约 2 倍；
- 当前与旧实现的最优值处于同一量级（建主题 58.9 vs 59.1 ms、回帖 135 vs 118 ms、删帖 99 vs 47 ms，后者仍在同实现对照区间内），无统计意义上的退化；
- 写入路径唯一新增开销是 `model_tx_commit()` 顶层提交时的空队列判断（纳秒级），附件文件 unlink 次数不变；
- 默认套件约 30 秒主要来自 20 MB 附件边界用例（测试侧构造大请求），产品请求路径不受影响。
`is_writable` 单次实测 10 318 ns，`is_dir` 78 ns；写入路径去掉预检后，安装、模板编译、插件状态写入每次少约 10.3 µs，且写操作本身才可能失败，改为由写入结果判定。移动主题的今日回帖转移只在低频管理操作多一次 `COUNT`，发帖与回帖热路径无变化。

### 6.6 读游标阻塞 WAL 检查点（已修复）

逐操作计时发现写入延迟在运行中从约 0.4 ms 跳升并稳定在约 0.93 ms，同时 WAL 从 4 MB 持续增长到 21 MB 以上而主库文件停在 4 KB。根因是**单行查询使用了缓存预处理语句，取回一行后没有关闭游标**：打开的读快照会让 `PRAGMA wal_checkpoint` 直接报 `database table is locked`，被动检查点无法回收 WAL；超过 autocheckpoint 阈值后，每次提交都要重试检查点，形成稳定慢一档

- 修复：`sql_find_one()` 取回后 `closeCursor()`；`fetchAll()` 会耗尽结果集并自动释放读锁，无需额外关闭；
- 写入：WAL 稳定在约 4.1 MB、主库正常增长，分段写入 p50 由约 0.93 ms 回落到约 0.44 ms（修复前/后同机分段基准）；
- 读取：单行预处理查询 1.70–1.74 µs，与修复前持平；仅紧随其后的无参数 `query()` 路径会多一次读事务建立（约 1.3 µs），应用内主体查询走预处理，影响可忽略；
- `sqlite_test.php` 增加确定性回归：单行查询后 `PRAGMA wal_checkpoint(PASSIVE)` 必须可执行。
- `sqlite_test.php` 增加持续性资源断言：打开过单行查询游标后连续写入 1200 行，WAL 必须 ≤ 8 MB、主库 ≥ 64 KB，且 `wal_checkpoint(PASSIVE)` 的 `checkpointed == log`、`busy == 0`；
- `fuzz_model_test.php` 在套件末尾校验同一资源不变量：WAL 大小、主库大小与检查点计数；
- 负向验证：临时去掉 `closeCursor()` 时，模型 fuzz 报 `wal=26 MB、db=4 KB`，sqlite 资源断言失败；恢复后全部通过；
- 修复后复测：默认写路径 p50 稳定在约 340 µs、WAL 4.1 MB；剩余跨阶段约 2 倍波动来自宿主 CPU 频率状态——同进程纯算术校准在 1.85 ms 与 4.4–4.8 ms 间切换（`% Processor Performance` 峰值约 248%，低状态接近基频），应用延迟与算术耗时同比例变化，归一化后稳定。延迟类断言不适合本机，资源/状态断言才可靠。

### 6.7 插件脚本被函数作用域 include 后丢失全局变量（已修复）

上游在后台路由的全局作用域直接 include 插件的 `install.php` / `unstall.php` / `setting.php`。收敛时把 include 收进 `plugin_script_run()` 函数后，脚本虽然能执行，但 `$conf`、`$plugins`、`$user` 等全局变量在该函数作用域里全部不可见：依赖这些变量的插件设置页会空白，安装/卸载脚本也读不到站点配置。

- 修复：新增 `plugin_script_file()` 只做脚本名白名单与插件登记校验并返回路径，路由在全局作用域执行 `include plugin_include($file)`；插件脚本重新能访问 `$conf`、`$plugins`、`$user` 等全局变量；
- 回归：e2e 测试插件的 install/unstall/setting 三个脚本分别读取 `$conf['sitename']`、`$plugins['testmarker']`、`$user['username']`；修复前 3 项断言全部失败（脚本写出 `no-global` / 页面出现 `conf-missing`），修复后全部通过；
- 校验仍在 include 前完成（白名单 + 已登记插件），无新增查询，性能无变化；14 个套件全绿，约 36.3 秒。
### 6.8 删除 conf 后重装会清空既有数据库（已修复）

安装向导只在 `conf/conf.php` 存在时阻止重装；按提示删除该文件后，安装流程会对目标 SQLite 库执行安装脚本。收敛时安装脚本给每张表加了 `DROP TABLE IF EXISTS`，于是同一路径重装会把用户、主题、回帖、附件记录全部删除并重建默认站点，界面上却显示「安装成功」。

- 复现：站点已有 3 个用户、306 条帖子；临时移除 `conf.php` 后以原库路径 POST 安装 → 用户 3→1、帖子 306→0、`conf.php` 重新生成并提示安装成功；
- 修复：安装 SQL 去掉全部 14 条 `DROP TABLE IF EXISTS`（恢复上游非破坏语义）；连接成功后检查 `sqlite_master` 是否已有 `bbs_user` 表，有则直接返回「数据库文件已存在数据表，安装程序不会覆盖现有数据」；
- 回归：端到端新增「移除 conf → 原路径重装 → 被拒绝、用户/帖子数、管理员散列、最大 uid 均不变、conf 未被写入、恢复后站点可用」；修复前该断言失败（数据被重建），修复后通过；
- 重装仍可用：换新数据库路径或显式删除旧数据库文件即可；14 个套件全绿，约 36.0 秒。
### 6.9 后台版块批量保存静默级联删除非空版块（已修复）

版块列表的批量保存把「未提交的版块」视为删除并直接调用 `forum_delete()`，而该函数会级联删除版块下的所有主题；详情删除则先检查 `thread_count()`，有主题时拒绝。两条删除路径策略不一致：管理员在列表里移除一行并保存，会在没有提示的情况下删掉整个版块及全部主题。

- 复现：批量创建版块 2 并在其中发主题；随后批量保存只提交版块 1（省略 2）→ 版块 2 与其主题被删除，再删除该主题报不存在；
- 修复：批量保存在任何写入前先计算待删版块并逐个 `thread_count()` 校验，非空版块立即拒绝，与详情删除一致；同时避免其他版块名称已被更新后中途退出造成半保存；
- 性能：只有确实删除版块时才执行 COUNT，未删除版块为 0 次查询；
- 回归：e2e 断言非空版块删除被拒绝、版块与主题保留、其他版块名称未被部分更新；清空主题后同一请求可正常删除版块；系统保留版块与不存在版块仍被拒绝；14 个套件全绿，约 37.2 秒。
### 6.10 附件下载 HEAD 探测也累加下载计数（已修复）

附件下载路由在权限校验后用 `attach_update(downloads+1)` 记账。`HEAD` 请求（浏览器预检、链接扫描器、下载工具探测）同样会执行这段代码：虽然响应没有正文，下载计数却 +1，长期使附件下载统计虚高；按 HTTP 语义 `HEAD` 不应产生副作用。

- 修复：仅当 `$method !== 'HEAD'` 时递增下载计数，`HEAD` 仍正常返回权限与文件存在性结果；
- 性能：仅增加一次方法比较，GET 下载路径不变；
- 回归：e2e 先两次 GET 下载断言计数 1→2，会员无权限下载不计数；`HEAD` 请求返回 200、空正文且计数保持 2；随后 GET 下载计数正常到 3；14 个套件全绿，约 36.9 秒。
### 6.11 后台队列并发弹出同一个值（已修复）

`queue_pop()` 原本先 `db_find_one()` 再 `queue_delete()`，读与删之间没有原子性。多个后台批量操作并发（双击、两个管理员同时处理、AJAX 重试）时，两个进程可能读到同一行并都返回同一个 tid：同一个主题被重复关闭或删除，第二个操作报「主题不存在」，队列值只消费一次却被处理多次。

- 复现：队列写入 300 个值，8 个 CLI 进程同时 `queue_pop()` 直到为空：总弹出 392–396 次、唯一 300、重复 56–65；
- 修复：改为单条 `DELETE ... WHERE rowid=(SELECT rowid ... LIMIT 1) RETURNING v`，取出即删除，原子弹出（依赖 SQLite 3.35+ 的 RETURNING，当前 3.54）；
- 验证：同压力连续两轮均为 300/300、0 重复、队列为空；负向改回「先查后删」时新套件必失败；
- 新增第 15 个默认套件 `queue_concurrency_test.php`：8 进程弹出 300 条，断言进程正常退出、无重复、队列最终为空；
- 15 个套件全绿，约 38.6 秒。
### 6.12 清理缓存后今日统计被清零（已修复）

`runtime_init()` 在缓存缺失时把 `todayusers/todayposts/todaythreads` 与 `cron_1_last_date/cron_2_last_date` 一律置 0。后台「清理缓存」（或缓存表被清空）后，下一次请求重建 runtime 得到今日 0；更严重的是 `cron_2_last_date=0` 让每日任务误判已跨天，立即把今日统计和所有版块的 `todayposts/todaythreads` 清零，首页今日数据要等到真实跨天才恢复。

- 复现：后台清缓存 → 首页请求重建缓存 → runtime 的 todayposts=0，而库中今日回帖 305、主题 26、注册 2；每日任务同时清空版块今日计数；
- 修复：缓存缺失时按 `create_date >= 今日零点` 从数据库重建三个今日计数；`cron_1_last_date` 初始化为当前时间、`cron_2_last_date` 初始化为今日零点，避免误触发每日重置；
- 回归：e2e 新增「清理缓存后 runtime 今日统计与数据库一致」；原有「清空持久缓存」「清空编译产物」「首页自愈」断言仍通过；15 个套件全绿，约 37.7 秒；
- 性能：重建只在缓存缺失时发生（安装首屏、后台清缓存），正常请求仍直接读缓存。
### 6.13 后台批量保存把标量字段当空数组清空名称（已修复）

`param('name', array(''))` 在字段以标量形式提交时会返回空数组，随后 `array_value(..., '')` 回落为空串：一次畸形的批量保存就能把版块名或用户组名清空。开启版块独立权限时，标量 `allowread` 同理会被当成“全部未勾选”，把整块授权写成 0。

- 复现：`POST forum-list` 携带 `fid[1]=1` 与标量 `name=SCALAR-NAME` → 返回成功且版块名变空；用户组批量保存同样；`forum-update` 开启 accesson 且 `allowread` 为标量 → 写入全 0 授权；
- 修复：读取前校验 `isset($_REQUEST[$field]) && !is_array($_REQUEST[$field])` 即返回 `data_malformation`；覆盖版块 `fid/name/rank/icon`、用户组 `_gid/name/creditsfrom/creditsto`、开启独立权限时的 `allowread/allowthread/allowpost/allowattach/allowdown`；
- 回归：e2e 新增 5 项断言，修复前「标量 name」两项失败（名称被清空），修复后全部拒绝且名称、授权行保持不变；15 个套件全绿，约 33.2 秒。
### 6.14 设置项以数组提交会把站点置为停站（已修复）

`param('runlevel', 0)` 收到数组时按默认值返回 0，而 0 是合法运行级别（停站），于是畸形提交可以通过白名单并写入 `conf.php`：首页立即变成维护提示，站名、分页大小等也会被清空或归零。

- 复现：`POST setting-base` 携带 `runlevel[]=5` 与 `sitename[]=原站名` → 返回成功，conf 的 runlevel 变 0、sitename 变空，首页进入 maintenance；
- 修复：设置项（sitename/sitebrief/runlevel/user_create_on/url_rewrite_on/cdn_on/pagesize/postlist_pagesize/lang）提交为非标量时直接拒绝；版块编辑（name/rank/brief/announcement/modnames/accesson）与用户组编辑（name/creditsfrom/creditsto/各权限）同样校验；
- 回归：e2e 新增设置数组、版块编辑数组 name、用户组编辑数组 name 三项，修复前设置项断言失败，修复后全部拒绝且配置不变、站点不停站；15 个套件全绿，约 35.8 秒。
### 6.15 后台用户编辑 `_gid` 以数组提交会把用户降为游客组（已修复）

`intval(param('_gid', 0))` 收到数组时按默认值返回 0，而 0 是合法的游客组：畸形编辑会把已有用户直接降到 0 组，创建用户也会把新用户建到 0 组，返回值仍是成功。

- 复现：`POST user-update-2` 携带 `_gid[]=1` → 用户 gid 从 101 变 0；`POST user-create` 携带 `_gid[]=101` → 新用户建在 0 组；
- 修复：用户创建/编辑的 `email/username/password/_gid` 提交为非标量时直接拒绝；
- 回归：e2e 新增两项断言，修复前两项失败，修复后拒绝且用户 gid 不变、不会创建新用户；15 个套件全绿，约 35.7 秒。

## 7. 术语表

| 术语 | 定义 |
|---|---|
| 主题 | `bbs_thread` 一行，帖子列表的顶层条目 |
| 回帖 | `bbs_post` 中 `isfirst=0` 的行，隶属于某个主题 |
| 首帖 | 主题的第一条帖子，`bbs_post.isfirst=1` |
| 正文 | `bbs_post.message` 保存的原始内容，唯一持久化的正文 |
| 内容类型 | `bbs_post.doctype`：`0` 为 HTML，`1` 为纯文本 |
| 展示 HTML | 读取时按内容类型生成的渲染结果，即 `post_format()` 输出的 `message_fmt`（不落库） |
| 引用块 | 引用其他回帖时由 `post_quote()` 生成的 `<blockquote>` 片段 |
| 楼层 | 回帖在主题内的序号，按 `page` 与 `pagesize` 计算 |
| 正文单存 | `bbs_post` 只保存原始正文、展示 HTML 读取时渲染的存储策略 |
| 游标 | 相邻页边界值（主题按 `lastpid`，回帖按 `pid`），由 URL 的 `cursor` 参数传递 |
| 纯游标分页 | 仅依赖游标定位相邻页，不使用页码与 `OFFSET` |
| 键集分页 | 按排序键比较定位下一页（`lastpid < 游标` 或 `pid > 游标`）的查询方式 |
| 深偏移 | 数字页码翻页产生的大 `OFFSET` 查询；`offset>=1000` 时走延迟关联 |
| 延迟关联 | 子查询先取主键、外层按主键取整行的深偏移写法 |
| 请求级缓存 | 单次请求生命周期内的全局数组缓存：用户、主题、帖子、附件、置顶映射 |
| 缓存预取 | `cache_prefetch()` 以多键读取将多个缓存值一次放入请求级缓存池 |
| 轻量预取 | `user_read_cache_multi($uids, TRUE)` 只查用户展示字段，跳过 IP/日期格式化 |
| 置顶映射 | `thread_top_map()` 按 `fid` 分组返回的置顶主题列表缓存 |
| 模板编译缓存 | `plugin_include()` 编译到 `tmp/` 的模板/源码 PHP 缓存文件 |
| 依赖清单 | 编译缓存旁的 `.deps` 文件，记录 `<template include>` 依赖路径与修改时间 |
| 模型合并文件 | 非 DEBUG 模式生成的 `tmp/model.min.php`，一次加载全部模型 |
| 重建节流 | `model.inc.php` 对模型源文件修改时间检查的 2 秒节流（`.check` 标记） |
| 事务收尾 | 由 `model_tx_commit()` / `model_tx_rollback()` 统一提交、回滚并同步运行时快照 |
| 写路径 | 发主题、回帖、编辑、删除等修改数据库的调用链 |
| RETURNING | SQLite 3.35+ 的 `UPDATE ... RETURNING`，写操作直接取回更新后的行 |
| 静态风格六条约束 | 第 5.3 节列出的项目编码约束 |
| 模型层基准 | 重置请求级缓存后循环执行模型层入口函数，得 p50/p95/p99、QPS 与 SQL 数 |
| 查询计划 | SQLite `EXPLAIN QUERY PLAN` 输出，用于核对索引与排序路径 |
| 压测库 | `stress_test.php` 在临时目录生成的 SQLite 数据库，可 `--reuse` 复用 |
| 测试套件 | `test/run.php` 调度的独立测试子进程，共 14 个 |
 | 测试套件 | `test/run.php` 调度的独立测试子进程，共 15 个 |
| 分支覆盖测试 | `branch_test.php`，覆盖驱动、缓存、工具与模型失败路径的测试套件 |
| 行覆盖率 | phpdbg 可执行行命中率；按被统计模块汇总，不代表全仓库覆盖率 |

## 8. 许可证与署名

- 代码许可证：MIT，见 `LICENSE.txt`。
- 项目基于 Xiuno BBS 4.0.6.6（Copyright (c) 2015 axiuno@gmail.com）演进，保留原许可证署名。
