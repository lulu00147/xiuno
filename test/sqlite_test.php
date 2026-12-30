<?php

// SQLite 集成测试：安装脚本、WAL/NORMAL、CRUD、转义、事务、缓存与运行时写放大
if(PHP_SAPI !== 'cli') exit('CLI only.');
include __DIR__.'/bootstrap.php';

$tmp = sys_get_temp_dir().'/xiuno_sqlite_'.getmypid().'/';
is_dir($tmp) || mkdir($tmp, 0777, TRUE);
$dbfile = $tmp.'xiuno.sqlite';

$conf = array(
	'db' => array(
		'type' => 'pdo_sqlite',
		'pdo_sqlite' => array(
			'master' => array('host' => $dbfile, 'tablepre' => 'bbs_'),
		),
	),
	'cache' => array('enable' => true, 'type' => 'db', 'db' => array('cachepre' => 'bbs_')),
	'tmp_path' => $tmp, 'log_path' => $tmp, 'timezone' => 'Asia/Shanghai',
	'postlist_pagesize' => 100, 'upload_url' => 'upload/', 'upload_path' => $tmp.'upload/',
);
include $root.'/xiunophp/xiunophp.php';

include $root.'/model/misc.func.php';
include $root.'/model/form.func.php';
include $root.'/install/install.func.php';
include $root.'/model/user.func.php';

ck('db_new 返回 SQLite 驱动', $db instanceof db_pdo_sqlite);

// 1. WAL、synchronous=NORMAL 与 busy_timeout
$jm = $db->sql_find_one('PRAGMA journal_mode');
$sync = $db->sql_find_one('PRAGMA synchronous');
$bt = $db->sql_find_one('PRAGMA busy_timeout');
ck('journal_mode = wal', strtolower((string)($jm['journal_mode'] ?? '')) === 'wal');
ck('synchronous = NORMAL(1)', (int)($sync['synchronous'] ?? -1) === 1);
ck('busy_timeout = 5000', (int)($bt['timeout'] ?? 0) === 5000);

// 2. 安装脚本建表（事务内执行）
install_sql_file($root.'/install/install_sqlite.sql');
$r = $db->sql_find_one("SELECT COUNT(*) AS n FROM sqlite_master WHERE type='table' AND name LIKE 'bbs_%'");
ck('安装脚本创建 14 张表', (int)($r['n'] ?? 0) === 14);
$r = $db->sql_find_one("SELECT COUNT(*) AS n FROM sqlite_master WHERE type='index' AND name = 'bbs_session_last_date'");
ck('会话过期清理字段有索引', (int)($r['n'] ?? 0) === 1);
$r = $db->sql_find_one("SELECT COUNT(*) AS n FROM bbs_group");
ck('用户组初始化 8 条', (int)($r['n'] ?? 0) === 8);
$u = db_find_one('user', array('uid' => 1));
ck('管理员初始记录存在', !empty($u) && $u['username'] === 'admin');

// 3. CRUD 与字符串转义（单引号、反斜杠、注入）
$tid = db_insert('thread', array('fid' => 1, 'uid' => 1, 'subject' => 'hello', 'create_date' => 100, 'last_date' => 100));
ck('db_insert 返回自增 tid=1', $tid === 1);
$weird = "O'Reilly\\path' OR '1'='1";
$n = db_update('thread', array('tid' => $tid), array('subject' => $weird, 'views+' => 2));
ck('db_update 更新 1 行', $n === 1);
$t = db_find_one('thread', array('tid' => $tid));
ck('单引号与反斜杠原样保存', $t['subject'] === $weird && (int)$t['views'] === 2);
ck('引号注入条件不命中', db_find_one('thread', array('subject' => "x' OR '1'='1")) === NULL);
ck('PDO::quote 转义正确', $db->quote("a'b\\c") === "'a''b\\c'");
$r = $db->sql_find_one('SELECT '.$db->quote($weird).' AS v');
ck('quote 字面量往返', $r['v'] === $weird);

// 预处理语句缓存：相同 SQL 复用同一个 PDOStatement
$before = count($db->stmts);
$a = $db->sql_find_one('SELECT * FROM bbs_thread WHERE tid=?', array(1));
$mid = count($db->stmts);
$b = $db->sql_find_one('SELECT * FROM bbs_thread WHERE tid=?', array(2));
ck('预处理语句缓存复用', !empty($a) && $mid === $before + 1 && count($db->stmts) === $mid && $b === NULL);

// 预处理语句缓存在 DDL 后失效（识别 DROP/ALTER 关键字）
$db->exec('CREATE TABLE bbs_tmp_ddl (id INTEGER)');
$db->sql_find_one('SELECT * FROM bbs_tmp_ddl WHERE id=?', array(1));
$cached = isset($db->stmts['SELECT * FROM bbs_tmp_ddl WHERE id=?']);
$db->exec('DROP TABLE bbs_tmp_ddl');
ck('DROP TABLE 清空预处理缓存', $cached && $db->stmts === array());
$db->exec('CREATE TABLE bbs_tmp_ddl (id INTEGER)');
$db->sql_find_one('SELECT id FROM bbs_tmp_ddl WHERE id=?', array(1));
$cached = isset($db->stmts['SELECT id FROM bbs_tmp_ddl WHERE id=?']);
$db->exec('ALTER TABLE bbs_tmp_ddl ADD COLUMN name TEXT');
ck('ALTER TABLE 清空预处理缓存', $cached && $db->stmts === array());
$db->exec('DROP TABLE bbs_tmp_ddl');

// 4. 计数、最大值、删除与清空重置自增
ck('db_count', db_count('thread') === 1);
ck('db_maxid', db_maxid('thread', 'tid') === 1);
ck('db_delete', db_delete('thread', array('tid' => $tid)) === 1);
$tid = db_insert('thread', array('fid' => 1, 'subject' => 'second'));
ck('删除后自增继续', $tid === 2);
db_truncate('thread');
ck('db_truncate 清空表', db_count('thread') === 0);
ck('db_truncate 重置自增序列', db_insert('thread', array('fid' => 1, 'subject' => 'third')) === 1);
ck('参数化条件比较符与 LIKE', db_count('thread', array('tid' => array('>' => 0))) === 1 && db_count('thread', array('subject' => array('LIKE' => 'thir'))) === 1);
db_replace('kv', array('k' => 'rk', 'v' => '1'));
db_replace('kv', array('k' => 'rk', 'v' => '2'));
$kv = db_find_one('kv', array('k' => 'rk'));
ck('db_replace 预处理写入', !empty($kv) && $kv['v'] === '2');

// 5. 事务提交与回滚
ck('db_begin', db_begin() === TRUE);
db_insert('thread', array('fid' => 1, 'subject' => 'rolled back'));
ck('db_rollback', db_rollback() === TRUE);
ck('回滚后数据不存在', db_count('thread', array('subject' => 'rolled back')) === 0);
db_begin();
db_insert('thread', array('fid' => 1, 'subject' => 'committed'));
ck('db_commit', db_commit() === TRUE);
ck('提交后数据存在', db_count('thread', array('subject' => 'committed')) === 1);

// 嵌套事务：SAVEPOINT 回滚内层、保留外层
db_begin();
db_insert('thread', array('fid' => 1, 'subject' => 'outer'));
db_begin();
db_insert('thread', array('fid' => 1, 'subject' => 'inner'));
db_rollback();
ck('嵌套事务内层回滚', db_count('thread', array('subject' => 'inner')) === 0);
db_commit();
ck('嵌套事务外层提交', db_count('thread', array('subject' => 'outer')) === 1 && $db->tx_depth === 0);

// 6. 官方密码散列完整存入 TEXT 字段
$hash = user_password_hash('SqliteTest-2026');
ck('password_hash 长度 > 32', strlen($hash) > 32);
db_update('user', array('uid' => 1), array('password' => $hash));
$u = db_find_one('user', array('uid' => 1));
ck('散列完整读回', $u['password'] === $hash);

// 7. 数据库缓存驱动的读写、过期与清空
cache_set('k1', array('a' => 1, 'b' => "x'y"), 60);
ck('cache_db set/get', cache_get('k1') === array('a' => 1, 'b' => "x'y"));
cache_set('k1', array('a' => 2), 60);
ck('cache_db upsert 覆盖旧值', cache_get('k1') === array('a' => 2));
cache_set('k2', 'v', -1);
ck('cache_db 过期返回 NULL', cache_get('k2') === NULL);
ck('cache_db delete', cache_delete('k1') === TRUE && cache_get('k1') === NULL);
cache_set('k3', 3);
ck('cache_db truncate', cache_truncate() === TRUE && cache_get('k3') === NULL);

// 缓存预取：单条查询取回多个键，命中请求级缓存池后不再回查
cache_set('pm1', array('a'=>1), 60);
cache_set('pm2', 'x', 60);
$GLOBALS['g_cache_prefetch'] = array();
$db->sqls = array();
$pf_ok = cache_prefetch(array('pm1', 'pm2', 'pm_missing')) === TRUE;
$pf_sqls = count($db->sqls);
ck('cache_prefetch 一次查询批量读取并命中内存池', $pf_ok && $pf_sqls === 1
	&& cache_get('pm1') === array('a'=>1) && cache_get('pm2') === 'x' && cache_get('pm_missing') === NULL
	&& count($db->sqls) === 1);
cache_set('pm1', 'new');
ck('预取池随 cache_set 更新、cache_delete 失效', cache_get('pm1') === 'new'
	&& cache_delete('pm1') === TRUE && cache_get('pm1') === NULL);
$GLOBALS['g_cache_prefetch'] = array();

// 8. 关闭连接后自动重连
$db->close();
ck('close 后自动重连查询', db_count('forum') === 1);

// 9. runtime_save 仅在数据变化时写缓存
include $root.'/model/runtime.func.php';
class cache_fake_runtime {
	public $cachepre = '';
	public $sets = 0;
	public function set($k, $v, $life = 0) { $this->sets++; return TRUE; }
}
$fake = new cache_fake_runtime();
$orig_cache = $_SERVER['cache'];
$_SERVER['cache'] = $fake;
$runtime = array('threads' => 1);
$g_runtime_saved = $runtime;
runtime_save();
ck('runtime 未变化不写库', $fake->sets === 0);
$runtime['threads'] = 2;
runtime_save();
ck('runtime 变化时写库一次', $fake->sets === 1);
$runtime = NULL;
runtime_save();
ck('runtime 为 NULL 时安全退出', $fake->sets === 1);
$_SERVER['cache'] = $orig_cache;

// 10. KV 过期与批量主题读取的键与顺序
include $root.'/model/kv.func.php';
include $root.'/model/group.func.php';
include $root.'/model/thread.func.php';
kv_set('kv_exp', 'v', -1);
ck('kv_set 过期后读取返回 NULL', kv_get('kv_exp') === NULL);
kv_set('kv_ok', array('a'=>1), 60);
ck('kv_set/get 往返', kv_get('kv_ok') === array('a'=>1));
kv_delete('kv_ok');
ck('kv_delete 后为 NULL', kv_get('kv_ok') === NULL);
$longkey = str_repeat('k', 40);
kv_set($longkey, array('long'=>1));
ck('kv 长键归一后读写一致', kv_get($longkey) === array('long'=>1) && db_find_one('kv', array('k'=>hash('sha256', $longkey))) !== NULL);
kv_delete($longkey);

$GLOBALS['forumlist'] = array(1 => array('fid'=>1, 'name'=>'Default'));
db_truncate('thread');
$t1 = db_insert('thread', array('fid'=>1, 'uid'=>1, 'subject'=>'t1', 'create_date'=>100, 'last_date'=>100));
$t2 = db_insert('thread', array('fid'=>1, 'uid'=>1, 'subject'=>'t2', 'create_date'=>200, 'last_date'=>200));
$t3 = db_insert('thread', array('fid'=>1, 'uid'=>1, 'subject'=>'t3', 'create_date'=>300, 'last_date'=>300));
$list = thread_find_by_tids(array($t3, $t1));
ck('thread_find_by_tids 按 tid 建键且保持输入顺序', array_keys($list) === array($t3, $t1) && $list[$t1]['subject'] === 't1');
$list2 = thread_find_by_tids(array($t1, $t2, $t3), array('tid'=>-1));
ck('thread_find_by_tids 支持自定义排序', array_keys($list2) === array($t3, $t2, $t1));
$top = array($t2 => $list2[$t2]);
$merged = $top + $list2;
ck('置顶合并按键去重', count($merged) === 3 && $merged[$t2]['tid'] === $t2 && array_keys($merged) === array($t2, $t3, $t1));

$GLOBALS['forumlist'] = array(1 => array('fid'=>1, 'name'=>'Default'), 2 => array('fid'=>2, 'name'=>'Other'));
$t4 = db_insert('thread', array('fid'=>2, 'uid'=>1, 'subject'=>'t4', 'create_date'=>400, 'last_date'=>400));
ck('thread_find_by_fids 部分版块保留 fid 过滤', count(thread_find_by_fids(array(1), 1, 20, 'lastpid')) === 3);
ck('thread_find_by_fids 可见全部版块走无 fid 条件路径', count(thread_find_by_fids(array(1, 2), 1, 20, 'lastpid')) === 4);
// 更新后请求级缓存原地合并：原始主题缓存同步计数，已格式化主题缓存失效重建
$GLOBALS['g_thread_cache'][$t2] = db_find_one('thread', array('tid'=>$t2));
$before_posts = intval($GLOBALS['g_thread_cache'][$t2]['posts']);
thread__update($t2, array('posts+'=>1));
ck('thread__update 原地合并原始主题缓存', intval($GLOBALS['g_thread_cache'][$t2]['posts']) === $before_posts + 1);
$GLOBALS['g_thread_cache'][$t2]['create_date_fmt'] = 'formatted';
thread__update($t2, array('posts+'=>1));
ck('thread__update 遇到已格式化主题缓存时失效重建', !isset($GLOBALS['g_thread_cache'][$t2]));
$GLOBALS['g_static_users'] = array();
db_update('user', array('uid'=>1), array('posts+'=>1));
$u_cache = user_read(1);
$u_posts_before = intval($u_cache['posts']);
user__update(1, array('posts+'=>1), TRUE);
ck('user__update 原地合并用户缓存并保留派生字段', intval($GLOBALS['g_static_users'][1]['posts']) === $u_posts_before + 1
	&& !empty($GLOBALS['g_static_users'][1]['avatar_url']) && isset($GLOBALS['g_static_users'][1]['groupname']));
$db->sqls = array();
$in_list = thread_find_by_tids(array($t1, $t3));
$in_thread_sql = implode("\n", array_filter($db->sqls, function($s) { return str_contains($s, 'FROM `bbs_thread`'); }));
ck('db_cond_to_params 多值列表生成 IN', str_contains($in_thread_sql, '`tid` IN (?,?)') && array_keys($in_list) === array($t1, $t3));
$db->sqls = array();
$single_n = db_count('thread', array('tid'=>array($t1)));
ck('db_cond_to_params 单值列表退化为等值', $single_n === 1 && str_contains(implode("\n", $db->sqls), '`tid`=?'));
// 游标索引提示仅用于 lastpid 排序，tid 排序不得强制走 lastpid 索引
$GLOBALS['forumlist'][3] = array('fid'=>3, 'name'=>'Third');
$db->sqls = array();
$cur_tid = thread_find_by_fids(array(1, 2), 2, 2, 'tid', 3, 'next');
$cur_tid_sql = implode("\n", array_filter($db->sqls, function($s) { return str_contains($s, 'FROM `bbs_thread`'); }));
ck('thread_find_by_fids tid 游标不强制 lastpid 索引', array_keys($cur_tid) === array($t2, $t1)
	&& str_contains($cur_tid_sql, '`fid` IN (?,?)') && !str_contains($cur_tid_sql, 'INDEXED BY'));
$db->sqls = array();
thread_find_by_fids(array(1, 2), 2, 2, 'lastpid', 10, 'next');
$cur_last_sql = implode("\n", array_filter($db->sqls, function($s) { return str_contains($s, 'FROM `bbs_thread`'); }));
ck('thread_find_by_fids lastpid 游标保留 lastpid 索引提示', str_contains($cur_last_sql, 'INDEXED BY `bbs_thread_lastpid`'));
unset($GLOBALS['forumlist'][3]);
// thread__find 单次查询返回完整行并按主题 ID 建键
$db->sqls = array();
$found = thread__find(array('fid' => 1), array('tid' => -1), 1, 20);
ck('thread__find 单次查询且字段完整', count($db->sqls) === 1 && count($found) === 3 && isset($found[$t3]) && $found[$t3]['subject'] === 't3');

// 取消置顶删除 thread_top 记录，不保留 top=0 行
include $root.'/model/thread_top.func.php';
thread_top_change($t3, 1);
ck('置顶写入 thread_top', (int)db_count('thread_top', array('tid' => $t3)) === 1 && (int)db_find_one('thread', array('tid' => $t3))['top'] === 1);
thread_top_change($t3, 0);
ck('取消置顶清除 thread_top 行', (int)db_count('thread_top', array('tid' => $t3)) === 0 && (int)db_find_one('thread', array('tid' => $t3))['top'] === 0);

$g_static_users = array();
user_read_cache_multi(array(1, 99999));
ck('user_read_cache_multi 批量预取并兜底游客', ($g_static_users[1]['uid'] ?? 0) === 1 && ($g_static_users[99999]['uid'] ?? -1) === 0);
$g_static_users = array();
user_read_cache_multi(array(1), TRUE);
ck('user_read_cache_multi lite 仅格式化列表展示字段', !empty($g_static_users[1]['avatar_url']) && isset($g_static_users[1]['groupname'])
	&& isset($g_static_users[1]['threads']) && !isset($g_static_users[1]['create_date_fmt']) && !isset($g_static_users[1]['create_ip']));
$g_static_users = array();

ck('thread_can_reply 关闭主题仅版主以上可回复', thread_can_reply(array('closed'=>0), 0) === TRUE
	&& thread_can_reply(array('closed'=>1), 0) === FALSE && thread_can_reply(array('closed'=>1), 6) === FALSE
	&& thread_can_reply(array('closed'=>1), 1) === TRUE && thread_can_reply(array('closed'=>1), 5) === TRUE);

include $root.'/model/forum_access.func.php';
$f_off = array('accesson'=>0);
$f_on = array('accesson'=>1, 'accesslist'=>array(101=>array('allowread'=>1)));
$grp_allow = array('allowread'=>1);
$grp_deny = array('allowread'=>0);
ck('forum_access_check 组权限与版块授权', forum_access_check($f_off, $grp_allow, 101, 'allowread') === TRUE
	&& forum_access_check($f_off, $grp_deny, 101, 'allowread') === FALSE
	&& forum_access_check($f_on, $grp_allow, 101, 'allowread') === TRUE
	&& forum_access_check($f_on, $grp_deny, 101, 'allowread') === FALSE
	&& forum_access_check($f_on, $grp_deny, 1, 'allowread') === TRUE);
db_insert('forum_access', array('fid'=>1, 'gid'=>101, 'allowread'=>1));
db_insert('forum_access', array('fid'=>1, 'gid'=>102, 'allowread'=>1));
ck('forum_access_delete_by_fid 按版块批量删除', forum_access_delete_by_fid(1) === 2 && db_count('forum_access', array('fid'=>1)) === 0);

include $root.'/model/post.func.php';
$uid = 0; $gid = 0;
$guest_post = array('uid'=>0, 'pid'=>1, 'tid'=>$t1, 'create_date'=>$_SERVER['time'], 'files'=>0);
post_format($guest_post);
ck('游客不能凭 uid=0 获得作者编辑删除权限', empty($guest_post['allowupdate']) && empty($guest_post['allowdelete']));
$uid = 1;
$own_post = $guest_post;
$own_post['uid'] = 1;
post_format($own_post);
ck('登录作者可编辑删除自己的帖子', !empty($own_post['allowupdate']) && !empty($own_post['allowdelete']));

// 11. 模型写入失败时不更新统计、权限与会话状态
include $root.'/model/mythread.func.php';
include $root.'/model/attach.func.php';
include $root.'/model/forum.func.php';
include $root.'/model/session.func.php';

$saved_forumlist_on_demand = $GLOBALS['forumlist'];
unset($GLOBALS['forumlist']);
$on_demand_forum = forum_read(1);
ck('forum_read 缓存开启且 $forumlist 未初始化时按需加载', is_array($GLOBALS['forumlist']) && !empty($on_demand_forum)
	&& intval($on_demand_forum['fid'] ?? 0) === 1);
$GLOBALS['forumlist'] = $saved_forumlist_on_demand;

$attach_pid = 777777;
db_insert('attach', array('tid'=>0, 'pid'=>$attach_pid, 'uid'=>1, 'filename'=>'cache-test.png', 'isimage'=>1));
attach_cache_clear();
$saved_db = $_SERVER['db'];
$_SERVER['db'] = NULL;
$failed = attach_find_by_pid($attach_pid);
$_SERVER['db'] = $saved_db;
$cached = attach_find_by_pid($attach_pid);
ck('attach_find_by_pid 查询失败不缓存空结果', $failed === FALSE && is_array($cached) && count($cached[0]) === 1);
$miss_attach = db_insert('attach', array('tid'=>0, 'pid'=>0, 'uid'=>1, 'filename'=>'delete-test.png', 'isimage'=>0));
$db->exec("CREATE TRIGGER xn_block_attach_delete BEFORE DELETE ON bbs_attach WHEN OLD.aid = $miss_attach BEGIN SELECT RAISE(ABORT, 'blocked'); END");
ck('attach_delete 失败回滚保留记录', attach_delete($miss_attach) === FALSE && db_find_one('attach', array('aid'=>$miss_attach)) !== NULL);
$db->exec('DROP TRIGGER xn_block_attach_delete');
$batch_aid = db_insert('attach', array('tid'=>0, 'pid'=>888888, 'uid'=>1, 'filename'=>'batch-test.png', 'isimage'=>1));
$batch_file = $conf['upload_path'].'attach/batch-test.png';
is_dir(dirname($batch_file)) OR mkdir(dirname($batch_file), 0777, TRUE);
file_put_contents($batch_file, 'x');
ck('attach_delete_batch 成功删除记录与磁盘文件', attach_delete_batch(array('pid'=>888888)) === 1
	&& empty(db_find_one('attach', array('aid'=>$batch_aid))) && !is_file($batch_file));
$keep_aid = db_insert('attach', array('tid'=>0, 'pid'=>888889, 'uid'=>1, 'filename'=>'batch-keep.png', 'isimage'=>1));
$keep_file = $conf['upload_path'].'attach/batch-keep.png';
file_put_contents($keep_file, 'x');
$db->exec("CREATE TRIGGER xn_block_batch_delete BEFORE DELETE ON bbs_attach WHEN OLD.aid = $keep_aid BEGIN SELECT RAISE(ABORT, 'blocked'); END");
ck('attach_delete_batch 失败回滚且保留磁盘文件', attach_delete_batch(array('pid'=>888889)) === FALSE
	&& db_find_one('attach', array('aid'=>$keep_aid)) !== NULL && is_file($keep_file));
$db->exec('DROP TRIGGER xn_block_batch_delete');
unlink($keep_file);

$runtime = array('users'=>10, 'todayusers'=>0);
$newuid = user_create(array('gid'=>101, 'email'=>'stats@example.com', 'username'=>'statsuser', 'password'=>user_password_hash('x')));
ck('user_create 成功更新统计', is_int($newuid) && $newuid > 0 && $runtime['users'] === 11 && $runtime['todayusers'] === 1);
$before = $runtime;
$dup = user_create(array('gid'=>101, 'email'=>'stats@example.com', 'username'=>'statsuser2'));
ck('user_create 失败不更新统计', $dup === FALSE && $runtime === $before);
ck('用户 UID/用户名批量互转', user_ids_to_names('1,'.$newuid) === 'admin,statsuser'
	&& user_names_to_ids('admin,statsuser') === '1,'.$newuid
	&& user_names_to_ids('admin,missing_user') === '1'
	&& user_ids_to_names('1,999999') === 'admin');
$db->exec("CREATE TRIGGER xn_block_user_delete BEFORE DELETE ON bbs_user WHEN OLD.uid = $newuid BEGIN SELECT RAISE(ABORT, 'blocked'); END");
$before = $runtime;
$del = user_delete($newuid);
ck('user_delete 失败不更新统计', $del === FALSE && $runtime === $before && db_find_one('user', array('uid'=>$newuid)) !== NULL);
$db->exec('DROP TRIGGER xn_block_user_delete');

db_update('forum', array('fid'=>1), array('accesson'=>1));
forum_list_cache_delete();
db_delete('forum_access', array('fid'=>1));
$r = group_create(array('gid'=>101, 'name'=>'dup'));
ck('group_create 失败不写权限表', $r === FALSE && db_count('forum_access', array('fid'=>1)) === 0);
$r = group_create(array('gid'=>888, 'name'=>'TempGroup'));
ck('group_create 成功填充权限表', $r !== FALSE && (int)db_count('forum_access', array('fid'=>1, 'gid'=>888)) === 1);
db_insert('forum_access', array('fid'=>1, 'gid'=>101, 'allowread'=>1));
forum_access_padding(101, TRUE);
$row = forum_access__read(1, 101);
ck('forum_access_padding 已存在权限行不冲突且保留权限', !empty($row) && (int)$row['allowread'] === 1 && (int)db_count('forum_access', array('fid'=>1, 'gid'=>101)) === 1);
$r = group_delete(888);
ck('group_delete 成功清理权限表', $r === 1 && (int)db_count('forum_access', array('gid'=>888)) === 0);
$db->exec("CREATE TRIGGER xn_block_group_delete BEFORE DELETE ON bbs_group WHEN OLD.gid = 101 BEGIN SELECT RAISE(ABORT, 'blocked'); END");
$r = group_delete(101);
ck('group_delete 失败保留权限表', $r === FALSE && (int)db_count('forum_access', array('fid'=>1, 'gid'=>101)) === 1);
$db->exec('DROP TRIGGER xn_block_group_delete');
db_insert('forum', array('fid'=>999, 'name'=>'TempForum', 'accesson'=>1));
db_insert('forum_access', array('fid'=>999, 'gid'=>101, 'allowread'=>1));
$db->exec("CREATE TRIGGER xn_block_forum_delete BEFORE DELETE ON bbs_forum WHEN OLD.fid = 999 BEGIN SELECT RAISE(ABORT, 'blocked'); END");
$r = forum_delete(999);
ck('forum_delete 失败保留权限表', $r === FALSE && (int)db_count('forum_access', array('fid'=>999)) === 1);
$db->exec('DROP TRIGGER xn_block_forum_delete');

$miss_pid = db_insert('post', array('tid'=>999999, 'uid'=>0, 'isfirst'=>0, 'create_date'=>0));
$warnings = array();
set_error_handler(function($no, $str) use (&$warnings) { $warnings[] = $str; return TRUE; });
$del = post_delete($miss_pid);
restore_error_handler();
ck('post_delete 缺失主题不告警', $del === 1 && empty($warnings));
$batch_tid = db_insert('thread', array('fid'=>1, 'uid'=>0, 'subject'=>'batch', 'create_date'=>0, 'last_date'=>0));
db_insert('post', array('tid'=>$batch_tid, 'uid'=>0, 'isfirst'=>0, 'create_date'=>0));
db_insert('post', array('tid'=>$batch_tid, 'uid'=>0, 'isfirst'=>0, 'create_date'=>0));
ck('post_delete_by_tid 批量删除回帖', post_delete_by_tid($batch_tid) === 2 && db_count('post', array('tid'=>$batch_tid)) === 0);
$uid_del = 54321;
db_insert('post', array('tid'=>999998, 'uid'=>$uid_del, 'isfirst'=>0, 'create_date'=>0));
db_insert('post', array('tid'=>999998, 'uid'=>$uid_del, 'isfirst'=>0, 'create_date'=>0));
ck('post_delete_by_uid 批量删除回帖', post_delete_by_uid($uid_del) === 2 && db_count('post', array('uid'=>$uid_del)) === 0);

$db->exec("CREATE TRIGGER xn_block_session_insert BEFORE INSERT ON bbs_session BEGIN SELECT RAISE(ABORT, 'blocked'); END");
$g_session = array('stale'=>1);
sess_new('sid_fail_test');
ck('sess_new 写入失败清空会话状态', $g_session === array());
$db->exec('DROP TRIGGER xn_block_session_insert');
sess_new('sid_ok_test');
ck('sess_new 成功记录会话', ($g_session['sid'] ?? '') === 'sid_ok_test' && (int)db_count('session', array('sid'=>'sid_ok_test')) === 1);

$qtid = db_insert('thread', array('fid'=>1, 'uid'=>1, 'subject'=>'quote-test', 'create_date'=>$_SERVER['time'], 'last_date'=>$_SERVER['time']));
$qpid = db_insert('post', array('tid'=>$qtid, 'uid'=>1, 'isfirst'=>1, 'create_date'=>$_SERVER['time'], 'message'=>'quoted body', 'files'=>0, 'images'=>0));
$rpid = db_insert('post', array('tid'=>$qtid, 'uid'=>1, 'isfirst'=>0, 'create_date'=>$_SERVER['time'], 'quotepid'=>$qpid, 'message'=>'reply', 'files'=>0, 'images'=>0));
$gid = 1;
$qup = post_update($rpid, array('doctype'=>0, 'message'=>'reply-new'));
$qraw = db_find_one('post', array('pid'=>$rpid));
$qrow = post_read($rpid);
ck('数据库只存正文原文', $qraw['message'] === 'reply-new' && !array_key_exists('message_fmt', $qraw));
ck('编辑回复保留引用并读取时重建引用块', $qup !== FALSE && str_contains($qrow['message_fmt'], '<blockquote') && str_contains($qrow['message_fmt'], 'reply-new') && (int)$qrow['quotepid'] === $qpid);
$txtpid = db_insert('post', array('tid'=>$qtid, 'uid'=>1, 'isfirst'=>0, 'create_date'=>$_SERVER['time'], 'doctype'=>1, 'message'=>"line1\nline2", 'files'=>0, 'images'=>0));
$txtrow = post_read($txtpid);
ck('读取时按 doctype 渲染纯文本正文', $txtrow['message_fmt'] === 'line1<br>line2' && $txtrow['message'] === "line1\nline2");
ck('xn_txt_to_html 快速路径与转义结果一致', xn_txt_to_html("a b") === 'a&nbsp;b'
	&& xn_txt_to_html("a\tb") === 'a &nbsp; &nbsp; &nbsp; &nbsp;b'
	&& xn_txt_to_html("a\r\nb") === 'a<br>b'
	&& xn_txt_to_html('a & <b>') === 'a&nbsp;&amp;&nbsp;&lt;b&gt;');
$gid = 0;

// 帖子附件批量预取：一次查询覆盖多楼附件，消除 N+1 查询
db_update('post', array('tid'=>$qtid), array('files'=>1));
db_insert('attach', array('tid'=>$qtid, 'pid'=>$qpid, 'uid'=>1, 'isimage'=>0, 'filename'=>'prefetch-a.zip', 'filesize'=>10));
db_insert('attach', array('tid'=>$qtid, 'pid'=>$rpid, 'uid'=>1, 'isimage'=>1, 'filename'=>'prefetch-b.png', 'filesize'=>10));
attach_cache_clear();
$db->sqls = array();
list($prefetch_list) = post_find_page($qtid, 10, 0, 'next', 1);
$prefetch_sqls = array_filter($db->sqls, function($s) { return str_contains($s, '`bbs_attach`'); });
ck('帖子列表附件批量预取避免逐楼查询', count($prefetch_sqls) === 1
	&& !empty($prefetch_list[$qpid]['filelist'][0]) && $prefetch_list[$qpid]['filelist'][0]['filename'] === 'prefetch-a.zip'
	&& empty($prefetch_list[$rpid]['filelist']) && !empty($GLOBALS['g_static_attach_by_pid'][$rpid][1]));

// 引用帖批量预取：多楼引用合并为一次查询，被引用帖更新后缓存失效
$q2pid = db_insert('post', array('tid'=>$qtid, 'uid'=>1, 'isfirst'=>0, 'create_date'=>$_SERVER['time'], 'message'=>'quoted body 2', 'files'=>0, 'images'=>0));
$r2pid = db_insert('post', array('tid'=>$qtid, 'uid'=>1, 'isfirst'=>0, 'create_date'=>$_SERVER['time'], 'quotepid'=>$q2pid, 'message'=>'reply 2', 'files'=>0, 'images'=>0));
$GLOBALS['g_post_raw_cache'] = array();
$GLOBALS['g_post_cache'] = array();
$GLOBALS['g_static_users'] = array();
$db->sqls = array();
list($qpage) = post_find_page($qtid, 10, 0, 'next', 1);
$quote_sqls = array_filter($db->sqls, function($s) { return str_contains($s, '`bbs_post`') && str_contains($s, '`pid` IN'); });
ck('引用帖批量预取并渲染引用块', count($quote_sqls) === 1
	&& str_contains($qpage[$rpid]['message_fmt'], '<blockquote') && str_contains($qpage[$rpid]['message_fmt'], 'quoted body')
	&& str_contains($qpage[$r2pid]['message_fmt'], '<blockquote') && str_contains($qpage[$r2pid]['message_fmt'], 'quoted body 2'));
$qup2 = post_update($q2pid, array('doctype'=>0, 'message'=>'quoted body 2 new'));
list($qpage2) = post_find_page($qtid, 10, 0, 'next', 1);
ck('被引用帖更新后引用块重新渲染', $qup2 !== FALSE && str_contains($qpage2[$r2pid]['message_fmt'], 'quoted body 2 new'));

// 回帖游标分页：准备 210 楼用于后续游标测试
$rev_tid = 424243;
db_begin();
for($ri = 0; $ri < 210; $ri++) {
	db_insert('post', array('tid'=>$rev_tid, 'uid'=>1, 'isfirst'=>0, 'create_date'=>$_SERVER['time'], 'message'=>'r'.$ri, 'files'=>0, 'images'=>0));
}
db_commit();

// 回帖纯游标分页：多取一条判定边界，prev 方向反取后翻转，楼层号按 page 计算
list($pp1, $pm1) = post_find_page($rev_tid, 2, 0, 'next', 1);
$pp1_msgs = array_map(function($p) { return $p['message']; }, array_values($pp1));
$pp1_floors = array_map(function($p) { return $p['floor']; }, array_values($pp1));
list($pp2, $pm2) = post_find_page($rev_tid, 2, intval(array_key_last($pp1)), 'next', 2);
$pp2_msgs = array_map(function($p) { return $p['message']; }, array_values($pp2));
list($pp_back, $pmb) = post_find_page($rev_tid, 2, intval(array_key_first($pp2)), 'prev', 1);
$pp_back_msgs = array_map(function($p) { return $p['message']; }, array_values($pp_back));
$last_rev = db_find('post', array('tid'=>$rev_tid), array('pid'=>-1), 1, 1, 'pid');
list($pp_tail, $pmt) = post_find_page($rev_tid, 2, intval(array_key_first($last_rev)), 'prev', 105);
$pp_tail_msgs = array_map(function($p) { return $p['message']; }, array_values($pp_tail));
$pp_tail_floors = array_map(function($p) { return $p['floor']; }, array_values($pp_tail));
ck('post_find_page 首页/下一页/上一页/末页游标与楼层号正确', $pp1_msgs === array('r0', 'r1') && $pp1_floors === array(1, 2) && $pm1 === TRUE
	&& $pp2_msgs === array('r2', 'r3') && $pm2 === TRUE
	&& $pp_back_msgs === array('r0', 'r1') && $pmb === FALSE
	&& $pp_tail_msgs === array('r207', 'r208') && $pp_tail_floors === array(209, 210) && $pmt === TRUE);
$tl_cursor = array(5=>array('lastpid'=>50, 'tid'=>5), 4=>array('lastpid'=>40, 'tid'=>4));
ck('列表游标翻页锚点计算收敛', thread_cursor_page($tl_cursor, 'lastpid', 45, 'next', TRUE) === array(50, 40)
	&& thread_cursor_page($tl_cursor, 'lastpid', 0, 'next', TRUE) === array(0, 40)
	&& thread_cursor_page($tl_cursor, 'lastpid', 45, 'prev', TRUE) === array(50, 40)
	&& thread_cursor_page($tl_cursor, 'lastpid', 45, 'prev', FALSE) === array(0, 40));

// 回归：主题移动校验、权限过滤与置顶扫描开关
$f1_before = db_find_one('forum', array('fid'=>1));
$t1_before = db_find_one('thread', array('tid'=>$t1));
$r_mv = thread_update($t1, array('fid'=>999999));
$f1_after = db_find_one('forum', array('fid'=>1));
$t1_after = db_find_one('thread', array('tid'=>$t1));
ck('thread_update 移动目标版块不存在拒绝且不改统计', $r_mv === FALSE
	&& (int)$f1_after['threads'] === (int)$f1_before['threads'] && (int)$t1_after['fid'] === (int)$t1_before['fid']);
$saved_forumlist = $GLOBALS['forumlist'];
$saved_grouplist = isset($GLOBALS['grouplist']) ? $GLOBALS['grouplist'] : NULL;
$GLOBALS['forumlist'] = array(1=>array('fid'=>1,'accesson'=>0,'accesslist'=>array()), 2=>array('fid'=>2,'accesson'=>0,'accesslist'=>array()));
$GLOBALS['grouplist'] = array(0=>array('allowread'=>0), 101=>array('allowread'=>1));
$tl_deny = array(101=>array('tid'=>101,'fid'=>1));
thread_list_access_filter($tl_deny, 0);
$tl_allow = array(101=>array('tid'=>101,'fid'=>1));
thread_list_access_filter($tl_allow, 101);
ck('thread_list_access_filter 未开启 accesson 版块也按组读权限过滤', $tl_deny === array() && isset($tl_allow[101]));
$GLOBALS['forumlist'] = $saved_forumlist;
if($saved_grouplist === NULL) unset($GLOBALS['grouplist']); else $GLOBALS['grouplist'] = $saved_grouplist;
$conf['order_default'] = 'lastpid';
db_update('thread', array('tid'=>$t1), array('lastpid'=>10));
db_update('thread', array('tid'=>$t2), array('lastpid'=>20));
db_update('thread', array('tid'=>$t3), array('lastpid'=>30));
db_update('thread', array('tid'=>$t4), array('lastpid'=>40));
$GLOBALS['forumlist'][1]['threads'] = 10;
$GLOBALS['forumlist'][2]['threads'] = 10;
thread_top_change($t1, 3);
$page_withtop = thread_find_by_fid(1, 1, 2, 'lastpid', TRUE);
$page_notop = thread_find_by_fid(1, 1, 2, 'lastpid', FALSE);
ck('thread_find_by_fid 可选跳过置顶注入供后台扫描', count($page_withtop) === 3 && count($page_notop) === 2
	&& isset($page_withtop[$t1]) && !isset($page_notop[$t1]));
thread_top_change($t1, 0);
// 游标（键集）翻页：按 lastpid 锚点直达相邻页，不依赖 OFFSET
$cur_next = thread_find_by_fids(array(1), 2, 2, 'lastpid', 20, 'next');
$cur_prev = thread_find_by_fids(array(1), 2, 2, 'lastpid', 10, 'prev');
ck('thread_find_by_fids 游标下一页与上一页定位正确', array_key_first($cur_next) === $t1 && !isset($cur_next[$t2]) && !isset($cur_next[$t3])
	&& array_keys($cur_prev) === array($t3, $t2));
$cur_fid_next = thread_find_by_fid(1, 2, 2, 'lastpid', TRUE, 20, 'next');
ck('thread_find_by_fid 游标下一页按 lastpid 取更早主题', array_key_first($cur_fid_next) === $t1
	&& !isset($cur_fid_next[$t2]) && !isset($cur_fid_next[$t3]));
$cursor_rows = array($t3 => array('lastpid'=>30), $t2 => array('lastpid'=>20), $t1 => array('lastpid'=>10));
$cur_anchor_last = thread_list_cursor($cursor_rows, 'lastpid', TRUE);
$cur_anchor_first = thread_list_cursor($cursor_rows, 'lastpid', FALSE);
ck('thread_list_cursor 取页首与页尾锚点', $cur_anchor_last === 10 && $cur_anchor_first === 30);
ck('thread_list_cursor 空列表与无排序值返回 NULL', thread_list_cursor(array(), 'lastpid', TRUE) === NULL
	&& thread_list_cursor(array(array('lastpid'=>0)), 'lastpid', FALSE) === NULL);
// 列表多取一条判断是否还有下一页，避免额外存在性查询
$cur_extra = thread_find_by_fids(array(1), 1, 2, 'lastpid', 20, 'next');
ck('列表多取一条可判定游标边界', count($cur_extra) === 2 && array_key_first($cur_extra) === $t1);

// 置顶映射缓存：预取后命中请求级缓存池，变更后失效
$top_l = thread_top_find(0);
$GLOBALS['g_cache_prefetch'] = array();
cache_prefetch(array('thread_top_map'));
$db->sqls = array();
$top_l2 = thread_top_find(0);
ck('thread_top_find 预取后命中内存池不查库', $db->sqls === array() && $top_l2 === $top_l);
$GLOBALS['g_cache_prefetch'] = array();
thread_top_change($t3, 1);
$top_f1 = thread_top_find(1);
thread_top_change($t3, 0);
$top_f0 = thread_top_find(1);
ck('thread_top_change 失效对应版块置顶缓存', isset($top_f1[$t3]) && !isset($top_f0[$t3]));
// 深页区间：非整除总数下反向偏移需与正向分页一致
$pb_mid = xn_page_bounds(100010, 2502, 20);
$pb_last = xn_page_bounds(100010, 5001, 20);
$pb_first = xn_page_bounds(100010, 1, 20);
ck('xn_page_bounds 反向偏移按行数计算并处理末页余数', $pb_mid === array('offset'=>49970, 'limit'=>20, 'reverse'=>TRUE)
	&& $pb_last === array('offset'=>0, 'limit'=>10, 'reverse'=>TRUE)
	&& $pb_first === array('offset'=>0, 'limit'=>20, 'reverse'=>FALSE)
	&& xn_page_bounds(100, 6, 20) === NULL && xn_page_bounds(100, 1, 0) !== NULL);

// 事务收尾封装回归
$snap = runtime_snapshot();
$threads_before = runtime_get('threads');
db_begin();
runtime_set('threads+', 1);
$rb = model_tx_rollback($snap, TRUE);
ck('model_tx_rollback 回滚事务并恢复请求级统计', $rb === FALSE && runtime_get('threads') === $threads_before && $db->tx_depth === 0);
db_begin();
db_update('thread', array('tid'=>$t1), array('views'=>7));
$cm = model_tx_commit();
$row_v = db_find_one('thread', array('tid'=>$t1));
ck('model_tx_commit 成功提交事务', $cm === TRUE && (int)$row_v['views'] === 7 && $db->tx_depth === 0);
$srow = sess_row('probe-sid', 7, 3, 2);
ck('sess_row 统一构造会话行', $srow['sid'] === 'probe-sid' && $srow['uid'] === 7 && $srow['fid'] === 3
	&& $srow['version'] === 2 && $srow['data'] === '' && $srow['last_date'] === $time);
foreach(array('keep-7' => 7, 'drop-7' => 7, 'keep-8' => 8) as $_sid => $_uid) {
	db_insert('session', array('sid'=>$_sid, 'uid'=>$_uid, 'fid'=>0, 'url'=>'', 'last_date'=>$time, 'data'=>'', 'ip'=>0, 'useragent'=>'', 'version'=>0));
}
$sid = 'keep-7';
$n_sess = sess_delete_by_uid(7);
ck('改密后删除该用户其他会话且保留当前与其它用户会话', $n_sess === 1
	&& db_count('session', array('uid'=>7)) === 1 && db_count('session', array('uid'=>8)) === 1
	&& db_count('session', array('sid'=>'keep-7')) === 1 && db_count('session', array('sid'=>'drop-7')) === 0);
$idx_rows = db_find('thread', array('fid'=>1), array('lastpid'=>-1), 1, 5, 'tid', array(), NULL, 'bbs_thread_lastpid');
$u_before = db_find_one('user', array('uid'=>1));
$u_fetched = user__update(1, array('posts+'=>1), TRUE);
$u_after = db_find_one('user', array('uid'=>1));
ck('user__update 传 TRUE 经 RETURNING 取回更新后计数', is_array($u_fetched)
	&& isset($u_fetched['gid'], $u_fetched['posts'], $u_fetched['threads'])
	&& intval($u_fetched['posts']) === intval($u_before['posts']) + 1
	&& intval($u_fetched['posts']) === intval($u_after['posts']));
ck('user_update_group 复用传入的计数快照', user_update_group(1, $u_fetched) === FALSE);
ck('db_find 支持显式索引并返回结果', is_array($idx_rows) && count($idx_rows) === 5);
// 深偏移延迟关联：offset>=1000 时先走覆盖索引取主键再回表，结果与直接查询一致
db_begin();
for($di = 0; $di < 1050; $di++) {
	db_insert('thread', array('fid'=>999999, 'subject'=>'deep-'.$di, 'uid'=>1, 'create_date'=>$time, 'last_date'=>$time, 'firstpid'=>0, 'lastpid'=>$di));
}
db_commit();
$deep_all = db_find('thread', array('fid'=>999999), array('tid'=>-1), 1, 2000, 'tid');
$deep_expect = array_slice($deep_all, 1000, 20, TRUE);
$deep_page = db_find('thread', array('fid'=>999999), array('tid'=>-1), 51, 20, 'tid');
$deep_raw = db_find('thread', array('fid'=>999999), array('lastpid'=>-1), 51, 20, 'tid');
$deep_raw_all = db_find('thread', array('fid'=>999999), array('lastpid'=>-1), 1, 2000, 'tid');
$deep_idx = db_find('thread', array('fid'=>999999), array('tid'=>-1), 51, 20, 'tid', array(), NULL, 'bbs_thread_fid_tid');
ck('db_find 深偏移延迟关联返回正确分页', array_keys($deep_page) === array_keys($deep_expect) && count($deep_page) === 20
	&& array_keys($deep_raw) === array_keys(array_slice($deep_raw_all, 1000, 20, TRUE))
	&& array_keys($deep_idx) === array_keys($deep_expect));
db_delete('thread', array('fid'=>999999));
db_delete('mythread', array('uid'=>1, 'tid'=>$t1));
ck('mythread_create 跳过已存在查询', mythread_create(1, $t1, FALSE) !== FALSE && db_count('mythread', array('uid'=>1, 'tid'=>$t1)) === 1);
ck('url 默认模式快速路径与普通生成结果一致', url('thread-1') === '?thread-1.htm'
	&& url('thread-1', array('page'=>2)) === '?thread-1.htm&page=2'
	&& url('a/b') === 'a/?b.htm');
// 游标上一页多取一条：prev 方向首项为更新方向多余项，裁剪后必须落在紧邻页
$curfid = 777;
$GLOBALS['forumlist'][$curfid] = array('fid'=>$curfid, 'name'=>'Cursor', 'threads'=>100);
for($ci = 1; $ci <= 9; $ci++) {
	db_insert('thread', array('fid'=>$curfid, 'uid'=>1, 'subject'=>'c'.$ci, 'create_date'=>$ci, 'last_date'=>$ci, 'firstpid'=>0, 'lastpid'=>$ci * 10));
}
$nxt_all = thread_find_by_fids(array($curfid), 1, 4, 'lastpid');
$nxt_page = thread_cursor_trim($nxt_all, 3, 'next');
$prev_all = thread_find_by_fids(array($curfid), 1, 4, 'lastpid', 30, 'prev');
$prev_page = thread_cursor_trim($prev_all, 3, 'prev');
ck('游标上一页多取一条裁剪后落在紧邻页', count($nxt_all) === 4 && array_keys($nxt_page) === array_slice(array_keys($nxt_all), 0, 3)
	&& count($prev_all) === 4 && array_values(array_map(function($t) { return $t['subject']; }, $prev_page)) === array('c6', 'c5', 'c4'));
// 持续写入后的资源不变量：打开过单行查询游标后，WAL 仍必须被回收且主库确实增长
$db->exec('CREATE TABLE bbs_walprobe (id INTEGER PRIMARY KEY AUTOINCREMENT, v TEXT)');
db_find_one('group', array('gid' => 1));
for($wi = 0; $wi < 1200; $wi++) db_insert('walprobe', array('v'=>'x'.$wi));
clearstatcache(TRUE);
$walsz = is_file($dbfile.'-wal') ? filesize($dbfile.'-wal') : 0;
$dbsz = filesize($dbfile);
$wst = $db->query('PRAGMA wal_checkpoint(PASSIVE)');
$wrow = $wst === FALSE ? NULL : $wst->fetch(PDO::FETCH_ASSOC);
$wst !== FALSE AND $wst->closeCursor();
clearstatcache(TRUE);
$walsz2 = is_file($dbfile.'-wal') ? filesize($dbfile.'-wal') : 0;
ck('持续写入后 WAL 被检查点回收', $walsz <= 8 * 1024 * 1024 && $walsz2 <= 8 * 1024 * 1024 && $dbsz >= 65536
	&& is_array($wrow) && (int)$wrow['checkpointed'] === (int)$wrow['log'] && (int)$wrow['busy'] === 0);
$db->close();
rmdir_recusive($tmp, 0);
test_finish();
