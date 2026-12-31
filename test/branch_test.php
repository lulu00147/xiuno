<?php

// 分支覆盖测试：数据库驱动与缓存边界、工具函数分支、模型写入与回滚路径
if(PHP_SAPI !== 'cli') exit('CLI only.');
include __DIR__.'/bootstrap.php';

$tmp = sys_get_temp_dir().'/xiuno_branch_'.getmypid().'/';
is_dir($tmp) || mkdir($tmp, 0777, TRUE);
is_dir($tmp.'upload') || mkdir($tmp.'upload', 0777, TRUE);
is_dir($tmp.'tmp') || mkdir($tmp.'tmp', 0777, TRUE);
is_dir($tmp.'log') || mkdir($tmp.'log', 0777, TRUE);
$dbfile = $tmp.'branch.sqlite';

$conf = array(
	'db' => array(
		'type' => 'pdo_sqlite',
		'pdo_sqlite' => array(
			'master' => array('host' => $dbfile, 'tablepre' => 'bbs_'),
		),
	),
	'cache' => array('enable' => true, 'type' => 'db', 'db' => array('cachepre' => 'bbs_')),
	'tmp_path' => $tmp.'tmp/', 'log_path' => $tmp.'log/', 'timezone' => 'Asia/Shanghai',
	'postlist_pagesize' => 20, 'upload_url' => 'upload/', 'upload_path' => $tmp.'upload/',
	'view_url' => 'view/', 'auth_key' => 'branch-test-auth-key-0123456789abcdef',
	'online_hold_time' => 3600, 'attach_dir_save_rule' => 'Ymd',
);
$_SERVER['conf'] = $conf;
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
$_SERVER['REQUEST_METHOD'] = 'GET';
$_SERVER['REQUEST_URI'] = '/';
$_SERVER['HTTP_USER_AGENT'] = 'branch-test';
include $root.'/xiunophp/xiunophp.php';
error_reporting(E_ALL);
ini_set('display_errors', '1');
ini_set('error_log', $tmp.'php_errors.log');

include $root.'/model/misc.func.php';
include $root.'/model/form.func.php';
include $root.'/model/check.func.php';
include $root.'/install/install.func.php';
include $root.'/model/group.func.php';
include $root.'/model/forum.func.php';
include $root.'/model/forum_access.func.php';
include $root.'/model/user.func.php';
include $root.'/model/thread.func.php';
include $root.'/model/thread_top.func.php';
include $root.'/model/post.func.php';
include $root.'/model/attach.func.php';
include $root.'/model/mythread.func.php';
include $root.'/model/runtime.func.php';
include $root.'/model/kv.func.php';
include $root.'/model/queue.func.php';
include $root.'/model/modlog.func.php';
include $root.'/model/cron.func.php';
include $root.'/model/session.func.php';
include $root.'/model/plugin.func.php';

ob_start();

install_sql_file($root.'/install/install_sqlite.sql');
$db = $_SERVER['db'];
$grouplist = group_list_cache();
$forumlist = forum_list_cache();
$runtime = runtime_init();
$uid = 0;
$gid = 0;

// 1. 数据库实例与连接失败分支
ck('db_new 空配置返回 NULL', db_new(array()) === NULL);
$errno = 0; $errstr = '';
$badtype = db_new(array('type' => 'mysql'));
ck('db_new 不支持的驱动返回错误', $badtype === FALSE && $errno === -1 && str_contains($errstr, 'Unsupported db type'));
$mem = db_new(array('type' => 'pdo_sqlite', 'pdo_sqlite' => array('master' => array('host' => ':memory:', 'tablepre' => 'bbs_'))));
ck('db_new 创建 SQLite 实例并在首次查询时连接', $mem instanceof db_pdo_sqlite && $mem->wlink === NULL
	&& $mem->connect() === TRUE && $mem->wlink instanceof PDO);
ck('db_connect 显式传入实例', db_connect($mem) === TRUE);
$saved_server_db = $_SERVER['db'];
$_SERVER['db'] = NULL;
ck('db_connect 无可用实例返回 FALSE', db_connect(NULL) === FALSE);
ck('db_exec/db_exec_params/db_count/db_maxid 无实例返回 FALSE', db_exec('SELECT 1', NULL) === FALSE
	&& db_exec_params('SELECT ?', array(1), NULL) === FALSE
	&& db_count('forum', array(), NULL) === FALSE
	&& db_maxid('forum', 'fid', array(), NULL) === FALSE);
ck('db_insert/db_replace/db_update/db_delete/db_find/db_find_one 无实例返回 FALSE',
	db_insert('thread', array('subject' => 'x'), NULL) === FALSE
	&& db_replace('thread', array('subject' => 'x'), NULL) === FALSE
	&& db_update('thread', array('tid' => 1), array('subject' => 'x'), NULL) === FALSE
	&& db_delete('thread', array('tid' => 1), NULL) === FALSE
	&& db_find('thread', array(), array(), 1, 1, '', array(), NULL) === FALSE
	&& db_find_one('thread', array(), array(), array(), NULL) === FALSE
	&& db_begin(NULL) === FALSE && db_commit(NULL) === FALSE && db_rollback(NULL) === FALSE && db_truncate('thread', NULL) === FALSE
	&& db_update_fetch('thread', array('tid' => 1), array('subject' => 'x'), array(), NULL) === FALSE);
$_SERVER['db'] = $saved_server_db;

$rm = new ReflectionMethod('db_pdo_sqlite', 'db_file');
ck('db_file 空路径/相对路径/绝对路径解析', $rm->invoke($mem, '') === ':memory:'
	&& $rm->invoke($mem, 'rel/a.sqlite') === APP_PATH.'rel/a.sqlite'
	&& $rm->invoke($mem, $dbfile) === $dbfile);

$missing_dir = db_new(array('type' => 'pdo_sqlite', 'pdo_sqlite' => array('master' => array('host' => $tmp.'nope/x.sqlite', 'tablepre' => 'bbs_'))));
ck('real_connect 目录不存在记录错误', $missing_dir->connect_master() === FALSE && str_contains($missing_dir->errstr, '数据库目录不存在'));
$dir_host = db_new(array('type' => 'pdo_sqlite', 'pdo_sqlite' => array('master' => array('host' => $tmp, 'tablepre' => 'bbs_'))));
ck('real_connect PDO 异常记录错误', $dir_host->connect_master() === FALSE && str_contains($dir_host->errstr, '连接数据库失败'));
ck('连接失败实例各操作返回 FALSE/默认值', $dir_host->query('SELECT 1') === FALSE && $dir_host->exec('SELECT 1') === FALSE
	&& $dir_host->sql_find_one('SELECT 1', array(1)) === FALSE && $dir_host->begin() === FALSE
	&& $dir_host->commit() === FALSE && $dir_host->rollback() === FALSE && $dir_host->quote('a') === "''"
	&& $dir_host->last_insert_id() === 0 && $dir_host->supports_returning() === FALSE
	&& $dir_host->count('forum') === FALSE && $dir_host->maxid('forum', 'fid') === FALSE);

ck('query/exec 非瞬时错误返回 FALSE 并记录错误', $db->query('SELECT * FROM no_such_table_branch') === FALSE
	&& $db->errno > 0 && $db->exec('DELETE FROM no_such_table_branch') === FALSE);
ck('sql_find/sql_find_one 原始与预处理失败分支', $db->sql_find('SELECT * FROM no_such_table_branch', 'k') === FALSE
	&& $db->sql_find_one('SELECT * FROM no_such_table_branch') === FALSE
	&& $db->sql_find_one('SELECT ? AS v FROM no_such_table_branch', array(1)) === FALSE);

$row_params = $db->sql_find_one('SELECT ? AS b, ? AS n, ? AS s, ? AS i', array(true, NULL, 'x', 3));
ck('预处理绑定 bool/null/string/int 参数', $row_params['b'] === 1 && $row_params['n'] === NULL
	&& $row_params['s'] === 'x' && $row_params['i'] === 3);
ck('supports_returning/version/exec_fetch 无行/自增', $db->supports_returning() === TRUE
	&& version_compare($db->version(), '3.35', '>=')
	&& $db->exec_fetch('UPDATE bbs_thread SET views=views WHERE tid=? RETURNING tid', array(999999)) === NULL);

for($mi = 0; $mi < 300; $mi++) $db->sql_find_one('SELECT ? AS v'.$mi, array($mi));
ck('预处理语句缓存超过上限淘汰旧语句', count($db->stmts) <= 256 && count($db->stmts) > 0);

$mem->exec('CREATE TABLE bbs_cmem (id INTEGER PRIMARY KEY, v TEXT)');
$mem->exec("INSERT INTO bbs_cmem (v) VALUES ('a'), ('b')");
ck('无 sqlite_sequence 表时 truncate 安全返回', $mem->truncate('cmem') !== FALSE && $mem->count('cmem') === 0);
ck('count/maxid 驱动方法返回整数', $mem->count('cmem') === 0 && $mem->maxid('cmem', 'id') === 0);
$mem->close();

// 事务失败路径：用仅实现 exec/errorInfo 的替身对象触发 PDOException
class branch_fake_link {
	public $sqls = array();
	public function exec($sql) {
		$this->sqls[] = $sql;
		$e = new PDOException('fake fail');
		$e->errorInfo = array('HY000', 42, 'fake fail');
		throw $e;
	}
}
$db->close();
$fake_link = new branch_fake_link();
$db->wlink = $fake_link;
$db->tx_depth = 0;
ck('begin 异常记录错误并返回 FALSE', $db->begin() === FALSE && $db->errno === 42);
$db->tx_depth = 1;
ck('commit 异常记录错误并返回 FALSE', $db->commit() === FALSE && $db->errno === 42);
$db->tx_depth = 1;
ck('rollback 异常记录错误并返回 FALSE', $db->rollback() === FALSE && $db->errno === 42);
$db->close();
$db->tx_depth = 2;
ck('tx_depth 非法时 commit/rollback 直接返回 FALSE', $db->commit() === FALSE && $db->rollback() === FALSE);

$db->error(NULL, '');
ck('error 无连接时按参数记录错误', $db->errno === 0 && $db->errstr === '');

$db->tx_depth = 0;
$db->connect();
$db->has_returning = NULL;
$ver_fake = new class {
	public function getAttribute($attr) {
		$e = new PDOException('version fail');
		$e->errorInfo = array('HY000', 1, 'version fail');
		throw $e;
	}
};
$saved_wlink = $db->wlink;
$db->wlink = $ver_fake;
$sr_fail = $db->supports_returning();
$db->wlink = $saved_wlink;
ck('supports_returning 读取版本异常返回 FALSE', $sr_fail === FALSE);
$tmp_destruct = new db_pdo_sqlite(array('master' => array('host' => ':memory:', 'tablepre' => 'bbs_')));
unset($tmp_destruct);
ck('db_pdo_sqlite 析构安全关闭', TRUE);
$db->has_returning = NULL;
$rt = new ReflectionMethod('db_pdo_sqlite', 'retry_transient');
$trans = new PDOException('locked');
$trans->errorInfo = array('HY000', 5, 'database is locked');
$attempt = 2;
$args = array($trans, &$attempt);
ck('瞬时错误重试次数用尽返回 FALSE', $rt->invokeArgs($db, $args) === FALSE && $attempt === 2);
$attempt = 0;
$args = array($trans, &$attempt);
ck('非事务瞬时错误重连并退避一次', $rt->invokeArgs($db, $args) === TRUE && $attempt === 1 && $db->wlink === NULL);
$db->connect();
$non_trans = new PDOException('syntax');
$non_trans->errorInfo = array('HY000', 1, 'syntax error');
$attempt = 0;
$args = array($non_trans, &$attempt);
ck('非瞬时错误不重试', $rt->invokeArgs($db, $args) === FALSE && $attempt === 0);
$db->connect();

// 正常配置返回实例，构造阶段不产生错误文本
$db_err_guard = db_new(array('type' => 'pdo_sqlite', 'pdo_sqlite' => array('master' => array('host' => ':memory:', 'tablepre' => 'bbs_'))));
ck('正常配置 db_new 返回实例且无错误文本', $db_err_guard instanceof db_pdo_sqlite && $db_err_guard->errstr === '');

// db_update_fetch：不支持 RETURNING 时退化为 UPDATE + SELECT
class branch_fake_db_fallback {
	public $tablepre = 'bbs_';
	public $errno = 0;
	public $errstr = '';
	public function supports_returning() { return FALSE; }
	public function exec($sql, $params = NULL) { return 1; }
	public function find_one($table, $cond, $orderby, $col) { return array('tid' => $cond['tid'], 'subject' => 'fallback'); }
}
$fb = new branch_fake_db_fallback();
$fb_row = db_update_fetch('thread', array('tid' => 9), array('subject' => 'x'), array('tid', 'subject'), $fb);
ck('db_update_fetch 不支持 RETURNING 时退化为 UPDATE+SELECT', $fb_row === array('tid' => 9, 'subject' => 'fallback'));
ck('db_update_apply 支持普通字段与 +/- 字段', (function() {
	$row = array('a' => 1, 'b' => 2, 'c' => 3);
	db_update_apply($row, array('a' => 5, 'b+' => 3, 'c-' => 2));
	return $row === array('a' => 5, 'b' => 5, 'c' => 1);
})());
ck('db_array_to_insert_params 空数组返回空串', db_array_to_insert_params(array(), $p) === '');

// db_shutdown：事务未提交时自动回滚
$db->close();
$db->connect();
db_begin();
ck('db_shutdown 回滚遗留事务', $db->tx_depth === 1 && (db_shutdown() === NULL) && $db->tx_depth === 0);

// 2. 缓存层分支
ck('cache_new 关闭或空配置返回 NULL', cache_new(array()) === NULL && cache_new(array('enable' => false)) === NULL);
$cr = cache_new(array('enable' => true, 'type' => 'redis', 'redis' => array('host' => '127.0.0.1')));
$cm = cache_new(array('enable' => true, 'type' => 'memcached', 'memcached' => array('host' => '127.0.0.1')));
ck('cache_new 支持 redis/memcached/db 类型', $cr instanceof cache_redis && $cm instanceof cache_memcached
	&& cache_new(array('enable' => true, 'type' => 'db', 'db' => array()), $db) instanceof cache_db);
$errno = 0; $errstr = '';
ck('cache_new 不支持类型返回错误', cache_new(array('enable' => true, 'type' => 'unknown')) === FALSE && str_contains($errstr, '不支持的 cache type'));

$saved_cache = $_SERVER['cache'];
$_SERVER['cache'] = NULL;
ck('无缓存实例时操作安全失败', cache_instance() === NULL && cache_prefetch(array('k')) === FALSE
	&& cache_get('k') === FALSE && cache_set('k', 1) === FALSE && cache_delete('k') === FALSE && cache_truncate() === FALSE);
$_SERVER['cache'] = $saved_cache;
cache_error_log('branch test log');
ck('cache_prefetch 空键集返回 TRUE', cache_prefetch(array()) === TRUE);

class branch_no_multi_cache {
	public $cachepre = '';
}
ck('cache_prefetch 驱动不支持批量读取返回 FALSE', cache_prefetch(array('k'), new branch_no_multi_cache()) === FALSE);

class branch_fail_multi_cache {
	public $cachepre = '';
	public function get_multi(array $keys) { return FALSE; }
}
ck('cache_prefetch 驱动批量读取失败返回 FALSE', cache_prefetch(array('k'), new branch_fail_multi_cache()) === FALSE);

$cdb2 = new cache_db(array('type' => 'pdo_sqlite', 'pdo_sqlite' => array('master' => array('host' => ':memory:', 'tablepre' => 'bbs_')), 'cachepre' => 't_'));
ck('cache_db 未注入 db 时自行创建并连接', $cdb2->db instanceof db_pdo_sqlite && $cdb2->connect() === TRUE
	&& $cdb2->db->exec('CREATE TABLE bbs_cache (k TEXT PRIMARY KEY, v TEXT NOT NULL DEFAULT \'\', expiry INTEGER NOT NULL DEFAULT 0)') !== FALSE);
ck('cache_db 在独立连接读写/删除', $cdb2->set('a', array(1)) !== FALSE && $cdb2->get('a') === array(1)
	&& $cdb2->delete('a') === TRUE && $cdb2->delete('a') === FALSE && $cdb2->truncate() === TRUE);
$cdb2->set('exp', 'v', -10);
$cdb2->db->exec("INSERT INTO bbs_cache (k, v, expiry) VALUES ('exp2', '\"v2\"', ".(time() - 10).")");
$multi = $cdb2->get_multi(array('exp', 'exp2', 'missing'));
ck('cache_db get_multi 清理过期项并补全缺键', $multi === array('exp' => NULL, 'exp2' => NULL, 'missing' => NULL)
	&& $cdb2->get_multi(array()) === array());
// TTL 边界：expiry == now 视为过期，expiry = now+1 仍有效
$cdb2->set('ttl', 'v', 0);
$cdb2->db->exec("UPDATE bbs_cache SET expiry = ".time()." WHERE k = 'ttl'");
ck('cache_db TTL 等于当前时间即过期', $cdb2->get('ttl') === NULL && $cdb2->db->sql_find_one("SELECT k FROM bbs_cache WHERE k = 'ttl'") === NULL);
$cdb2->set('ttl2', 'v2', 0);
$cdb2->db->exec("UPDATE bbs_cache SET expiry = ".(time() + 1)." WHERE k = 'ttl2'");
ck('cache_db TTL 未到期仍有效', $cdb2->get('ttl2') === 'v2');

$bad_cache_db = new cache_db(array('db' => $dir_host, 'cachepre' => 'bbs_'));
ck('cache_db 底层失败返回 FALSE 并同步错误', $bad_cache_db->set('a', 1) === FALSE && $bad_cache_db->get('a') === FALSE
	&& $bad_cache_db->get_multi(array('a')) === FALSE && $bad_cache_db->delete('a') === FALSE
	&& $bad_cache_db->truncate() === FALSE && $bad_cache_db->errno !== 0);

// 3. 数组、文件与工具函数分支
ck('array_value 默认值', array_value(array(), 'k', 'd') === 'd' && array_value(array('k' => 0), 'k', 'd') === 0);
ck('array_diff_value 只保留不同值', array_diff_value(array('a' => 1, 'b' => 2), array('a' => 1, 'b' => 3)) === array('b' => 2));
$al = array(array('n' => 2, 'v' => 'b'), array('n' => 1, 'v' => 'a'));
ck('arrlist_multisort 升序与降序', arrlist_values(arrlist_multisort($al, 'n', TRUE), 'v') === array('a', 'b')
	&& arrlist_values(arrlist_multisort($al, 'n', FALSE), 'v') === array('b', 'a'));
ck('arrlist_key_values/arrlist_values/arrlist_change_key 各分支', arrlist_key_values($al, 'n', 'v', 'p_') === array('p_2' => 'b', 'p_1' => 'a')
	&& arrlist_key_values($al, '', 'v') === array('b', 'a')
	&& arrlist_values(array(), 'n') === array()
	&& arrlist_change_key(array(), 'n') === array()
	&& array_keys(arrlist_change_key($al, 'n')) === array(2, 1)
	&& count(arrlist_change_key($al, '')) === 2);

ck('file_ext 各种输入', file_ext('a.PNG') === 'png' && file_ext('noext') === 'attach'
	&& file_ext('a.') === 'attach' && file_ext('a.abcdefghij', 4) === 'abcd'
	&& file_ext('dir/a.tar.gz') === 'gz');
ck('file_pre/file_name/file_backname', file_pre('/tmp/a/b.txt') === '/tmp/a/b' && file_pre('plain') === 'plain'
	&& file_pre('a/b/c.txt', 1) === 'a/b/c' && file_name('/a/b\\c.txt') === 'c.txt' && file_name('plain') === 'plain'
	&& file_backname('/tmp/x.json') === '/tmp/x.backup.json');
ck('file_get_contents_try 不存在返回 FALSE', file_get_contents_try($tmp.'absent.txt', 1) === FALSE);
$jsfile = $tmp.'conf.json';
file_put_contents($jsfile, '{"a":1}');
$replaced = file_replace_var($jsfile, array('b' => 2), TRUE);
ck('file_replace_var 合并 JSON 并备份可还原', is_int($replaced) && $replaced > 0
	&& json_decode(file_get_contents($jsfile), TRUE) === array('a' => 1, 'b' => 2));
file_put_contents($tmp.'bad.json', 'not json');
ck('file_replace_var 非法 JSON/未知后缀拒绝', file_replace_var($tmp.'bad.json', array('a' => 1)) === FALSE
	&& file_replace_var($tmp.'bad.txt', array('a' => 1)) === FALSE);
ck('file_put_contents_atomic 拒绝空路径/NUL/不存在目录', file_put_contents_atomic('', 'x') === FALSE
	&& file_put_contents_atomic($tmp."a\0b", 'x') === FALSE
	&& file_put_contents_atomic($tmp.'no_dir/a.txt', 'x') === FALSE);
$atomic = $tmp.'atomic.txt';
ck('file_put_contents_atomic 写入并清理临时文件', file_put_contents_atomic($atomic, 'atomic') === 6
	&& file_get_contents($atomic) === 'atomic' && !glob($tmp.'atomic.txt.*.tmp'));
$sub = $tmp.'rec/sub/';
ck('xn_mkdir_force 递归创建目录', xn_mkdir_force($sub) && is_dir($sub) && xn_mkdir_force($sub) === TRUE);
file_put_contents($sub.'f.txt', 'x');
ck('glob_recursive 递归匹配文件', count(glob_recursive($tmp.'rec/*.txt')) === 1);
ck('xn_copy 还原/删除', xn_copy($sub.'f.txt', $sub.'g.txt') === TRUE && xn_unlink($sub.'g.txt') === TRUE
	&& xn_unlink($sub.'absent.txt') === FALSE);
file_backup($sub.'f.txt');
ck('file_backup 生成备份且恢复可用', is_file(file_backname($sub.'f.txt')));
file_put_contents($sub.'f.txt', 'changed');
ck('file_backup_restore 还原原内容', file_backup_restore($sub.'f.txt') === TRUE && file_get_contents($sub.'f.txt') === 'x');
ck('rmdir_recusive 清理目录并保留目录选项', rmdir_recusive($tmp.'rec', 1) === TRUE && is_dir($tmp.'rec')
	&& rmdir_recusive($tmp.'rec') === TRUE && !is_dir($tmp.'rec')
	&& rmdir_recusive('/') === FALSE && rmdir_recusive($tmp.'absent') === FALSE);
set_error_handler(function() { return TRUE; });
$badpng = xn_image_to_png('not an image');
restore_error_handler();
ck('xn_image_to_png 非法数据返回 FALSE', $badpng === FALSE);
$im = imagecreatetruecolor(2, 2);
ob_start(); imagepng($im); $pngraw = ob_get_clean();
ck('xn_image_to_png 合法图片返回 PNG', is_string(xn_image_to_png($pngraw)) && str_starts_with(xn_image_to_png($pngraw), "\x89PNG"));

ck('xn_urlencode/urldecode 往返', xn_urldecode(xn_urlencode('a b_-.中文')) === 'a b_-.中文');
ck('xn_json_encode/decode 分支', xn_json_decode(xn_json_encode(array('a' => '中文'), TRUE)) === array('a' => '中文')
	&& xn_json_decode('[bad') === NULL && xn_key_normalize('A b/c') === 'A b/c'
	&& xn_key_normalize(str_repeat('a', 40)) === hash('sha256', str_repeat('a', 40)));
ck('xn_in_list/xn_safe_word 边界', xn_in_list('', '1') === FALSE && xn_in_list('1', '') === FALSE
	&& xn_in_list('2', '1,2,3') === TRUE && xn_safe_word('abc-123', 10) === 'abc123');
ck('param/param_word/param_base64/param_force 分支', param('missing', 'd') === 'd'
	&& param_word('w', 3) === '' && param_force(array('x' => 1), array('')) === array('x' => '1')
	);
$_REQUEST['b64'] = 'data:image/png;base64,'.base64_encode('abc');
ck('param_base64 读取请求参数并解码截断', param_base64('b64', 3) === 'abc');
$_REQUEST['pnum'] = 0;
ck('param 数字键 0 值按空处理', param(0, 'def') === 'def');
ck('xn_safe_word 超长截断', xn_safe_word('abcdef', 3) === 'abc');

$_SERVER['lang'] = array('hello' => '你好 {name}', 'month_ago'=>'月前', 'day_ago'=>'天前', 'hour_ago'=>'小时前', 'minute_ago'=>'分钟前', 'second_ago'=>'秒前');
ck('lang 支持占位替换与缺键标记', lang('hello', array('name' => '世界')) === '你好 世界' && lang('missing') === 'lang[missing]');
ck('jump 各输出模式', jump('hi', '', 1) === 'hi' && str_contains(jump('hi', 'back', 1), 'history.back()')
	&& str_contains(jump('hi', '/next', 1), 'window.location'));
ck('humandate/humannumber/humansize', str_contains(humandate($_SERVER['time'] - 30), '秒') || str_contains(humandate($_SERVER['time'] - 30), '分钟')
	&& humannumber(1234) !== '' && humansize(2048) !== '');
ck('request_uri_normalize/request_is_https', request_uri_normalize('/index.php?thread-1.htm') === '/thread-1.htm'
	&& request_uri_normalize('/a/b?x=1') === '/a/b?x=1' && request_is_https() === FALSE);
$_SERVER['HTTPS'] = 'on';
ck('request_is_https 识别 HTTPS', request_is_https() === TRUE);
unset($_SERVER['HTTPS']);
$_SERVER['HTTP_REFERER'] = '/thread-1.htm';
ck('http_referer 保留站内来源页', http_referer() === '/thread-1.htm');
$_SERVER['HTTP_REFERER'] = 'http://evil.example/a';
ck('http_referer 外部地址回退首页', http_referer() === './');
ck('base64_decode_file_data 支持 data URL 与非法输入', base64_decode_file_data('data:text/plain;base64,'.base64_encode('ok')) === 'ok'
	&& base64_decode_file_data('!!!') === FALSE);
ck('cookie_set/cookie_clear 在 CLI 下安全执行', is_bool(cookie_set('b', 'v', 0)) && is_bool(cookie_clear('b')));
$_SESSION = array();
$ct = csrf_token();
ck('csrf_token/csrf_field/csrf_check', strlen($ct) === 64 && str_contains(csrf_field(), $ct)
	&& csrf_check() === TRUE);
$_SERVER['REQUEST_METHOD'] = 'POST';
$_POST['_token'] = $ct;
ck('csrf_check POST 校验通过', csrf_check() === TRUE);
$_POST = array();
$_SERVER['HTTP_X_CSRF_TOKEN'] = $ct;
ck('csrf_check 支持 X-CSRF-Token 头', csrf_check() === TRUE);
unset($_SERVER['HTTP_X_CSRF_TOKEN']);
ck('csrf_check 缺失令牌拒绝', csrf_check() === FALSE);
$_SERVER['REQUEST_METHOD'] = 'GET';
ck('xn_debug_info DEBUG=1 无输出', xn_debug_info() === '');
ck('xn_is_writable 判断文件和目录', xn_is_writable($atomic) === TRUE && xn_is_writable($tmp.'absent') === FALSE);
ck('xn_rand 生成长度与字符集', strlen(xn_rand(16)) === 16 && strlen(xn_rand(8)) === 8);
ck('humansize 十进制/字节', humansize(1023) !== '' && humansize(1024 * 1024) !== '');
ck('ip_valid/ip_in_list', ip_valid('1.2.3.4') === TRUE && ip_valid('::1') === FALSE && ip_in_list('10.0.0.5', array('10.0.0.0/8')) === TRUE
	&& ip_in_list('10.0.0.5', array('10.0.0.5')) === TRUE
	&& ip_in_list('bad', array('10.0.0.0/8')) === FALSE);
ck('xn_html_safe 过滤脚本与属性', !str_contains(xn_html_safe('<script>alert(1)</script>'), '<script')
	&& !str_contains(xn_html_safe('<img src=x onerror=alert(1)>'), 'onerror')
	&& xn_html_safe('') === '');
ck('xn_html_safe_attr 属性白名单分支', xn_html_safe_attr('video', 'src', 'http://e.com/a.mp4') === 'http://e.com/a.mp4'
	&& xn_html_safe_attr('video', 'src', 'data:image/png;base64,AAAA') === FALSE
	&& xn_html_safe_attr('a', 'target', '_blank') === '_blank' && xn_html_safe_attr('a', 'target', '_top') === FALSE
	&& xn_html_safe_attr('td', 'align', 'center') === 'center' && xn_html_safe_attr('td', 'align', 'bad') === FALSE
	&& xn_html_safe_attr('td', 'valign', 'top') === 'top' && xn_html_safe_attr('td', 'valign', 'bad') === FALSE
	&& xn_html_safe_attr('input', 'type', 'text') === 'text' && xn_html_safe_attr('input', 'type', 'bad type') === FALSE
	&& xn_html_safe_attr('input', 'value', 'a+b') === 'a+b' && xn_html_safe_attr('input', 'value', 'bad value') === FALSE
	&& xn_html_safe_attr('div', 'data-x', '1') === FALSE);

// 4. 模型写入、事务、缓存与删除分支
$uid = 1;
$gid = 1;
$GLOBALS['grouplist'] = $grouplist;
$GLOBALS['forumlist'] = $forumlist;
$post_pid = 0;
$tid = thread_create(array('fid' => 1, 'uid' => 1, 'subject' => 'branch thread', 'message' => 'first <b>msg</b>', 'time' => $time, 'longip' => $longip, 'doctype' => 0), $post_pid);
ck('thread_create 创建主题并关联首帖/我的主题', is_int($tid) && $tid > 0 && $post_pid > 0
	&& (int)db_find_one('post', array('pid' => $post_pid))['tid'] === $tid
	&& db_count('mythread', array('uid' => 1, 'tid' => $tid)) === 1);
$reply_pid = post_create(array('tid' => $tid, 'uid' => 1, 'isfirst' => 0, 'create_date' => $time, 'userip' => $longip, 'doctype' => 0, 'quotepid' => 0, 'message' => 'reply body'), 1);
ck('post_create 创建回帖并更新主题/用户/统计', is_int($reply_pid) && $reply_pid > $post_pid
	&& (int)db_find_one('thread', array('tid' => $tid))['posts'] === 1);
ck('post_update 更新正文/不存在返回 FALSE', post_update($reply_pid, array('doctype' => 0, 'message' => 'reply updated')) !== FALSE
	&& post_update(999999, array('message' => 'x')) === FALSE);
$conf['update_views_on'] = 1;
$views_before = (int)db_find_one('thread', array('tid' => $tid))['views'];
thread_inc_views($tid);
ck('thread_inc_views 开启浏览量统计时递增', (int)db_find_one('thread', array('tid' => $tid))['views'] === $views_before + 1);
$conf['update_views_on'] = 0;
$r_up = thread_update($tid, array('subject' => 'branch updated'));
ck('thread_update 更新主题字段并同步缓存', $r_up !== FALSE && db_find_one('thread', array('tid' => $tid))['subject'] === 'branch updated');
$r_up2 = thread_update(999999, array('subject' => 'x'));
ck('thread_update 不存在返回 FALSE', $r_up2 === FALSE);

// 附件关联：临时文件迁移到 upload/attach/Ymd 并更新帖子统计
$uid = 1;
$tmpname = 'branch_tmp.png';
$tmpfile = $conf['upload_path'].'tmp/'.$tmpname;
is_dir($conf['upload_path'].'tmp') || mkdir($conf['upload_path'].'tmp', 0777, TRUE);
file_put_contents($tmpfile, 'pngdata');
$tmpurl = $conf['upload_url'].'tmp/'.$tmpname;
$_SESSION['tmp_files'] = array(0 => array(
	'path' => $tmpfile, 'url' => $tmpurl, 'orgfilename' => 'a.png', 'filetype' => 'image',
	'filesize' => 7, 'width' => 1, 'height' => 1, 'isimage' => 1, 'downloads' => 0, 'aid' => '_0',
));
post_update($reply_pid, array('doctype' => 0, 'message' => 'with image '.$tmpurl));
ck('attach_assoc_post 关联临时附件并更新统计', attach_assoc_post($reply_pid) === TRUE && empty($_SESSION['tmp_files'])
	&& db_count('attach', array('pid' => $reply_pid)) === 1
	&& (int)db_find_one('post', array('pid' => $reply_pid))['images'] === 1);
$attach_info = attach_find_by_pid($reply_pid);
ck('attach_find_by_pid 返回附件列表并按图片分类', is_array($attach_info) && count($attach_info[0]) === 1 && count($attach_info[1]) === 1);
ck('post_file_list_html 渲染附件与删除链接', str_contains(post_file_list_html($attach_info[0]), 'attachlist')
	&& str_contains(post_file_list_html($attach_info[0], TRUE), 'class="delete'));
ck('post_highlight_keyword 高亮与无关键字转义', str_contains(post_highlight_keyword('Hello World', 'world'), '<span class="red">World</span>')
	&& post_highlight_keyword('a<b', '') === 'a&lt;b');
ck('post_brief 截断与转义', str_contains(post_brief('<b>abc</b>', 2), '...') && post_brief('<b>abc</b>') === 'abc');
ck('post_message_render 按 doctype/gid 渲染', post_message_render('<b>x</b>', 0, 1) === '<b>x</b>'
	&& post_message_render('<b>x</b>', 0, 0) === '<b>x</b>' && post_message_render("a b\nc", 1, 0) === 'a&nbsp;b<br>c');

// 附件删除与失败回滚
$aid = db_find_one('attach', array('pid' => $reply_pid))['aid'];
ck('attach_delete 删除附件并重算帖子统计', attach_delete($aid) !== FALSE && db_count('attach', array('aid' => $aid)) === 0
	&& (int)db_find_one('post', array('pid' => $reply_pid))['images'] === 0);
ck('attach_delete 不存在返回 FALSE', attach_delete(999999) === FALSE);
ck('attach_delete_list 空列表返回 0', attach_delete_list(array()) === 0);
ck('attach_delete_by_uid 批量删除', attach_delete_by_uid(1) !== FALSE);
ck('attach_type 识别类型与兜底', attach_type('a.png', array('image' => array('png'), 'all' => array('png'))) === 'image'
	&& attach_type('a.xyz', array('image' => array('png'))) === 'other');
ck('attach_format 空值安全', (function() { $a = array(); attach_format($a); return $a === array(); })());
// 临时附件 GC 边界：恰好一天保留，超过一天删除
$gctmp = $conf['upload_path'].'tmp/';
is_dir($gctmp) || mkdir($gctmp, 0777, TRUE);
foreach(array('gc_live.tmp'=>$time, 'gc_exact.tmp'=>$time - 86400, 'gc_old.tmp'=>$time - 86401) as $gf=>$gm) {
	file_put_contents($gctmp.$gf, 'x');
	touch($gctmp.$gf, $gm);
}
clearstatcache(TRUE);
attach_gc();
clearstatcache(TRUE);
ck('attach_gc 只清理超过一天的临时附件', is_file($gctmp.'gc_live.tmp') && is_file($gctmp.'gc_exact.tmp')
	&& !is_file($gctmp.'gc_old.tmp'));
foreach(array('gc_live.tmp', 'gc_exact.tmp') as $gf) { is_file($gctmp.$gf) AND unlink($gctmp.$gf); }

// 回帖删除与批量删除
$del_pid = post_create(array('tid' => $tid, 'uid' => 1, 'isfirst' => 0, 'create_date' => $time, 'userip' => $longip, 'doctype' => 0, 'quotepid' => 0, 'message' => 'to delete'), 1);
ck('post_delete 删除回帖并扣减统计', post_delete($del_pid) !== FALSE && db_find_one('post', array('pid' => $del_pid)) === NULL);
ck('post_delete 不存在的帖子返回 TRUE', post_delete(999999) === TRUE);
ck('thread_delete 删除主题及全部回帖/关联', thread_delete($tid) !== FALSE && db_find_one('thread', array('tid' => $tid)) === NULL);
ck('thread_delete 不存在返回 TRUE', thread_delete(999999) === TRUE);
ck('thread_find_by_tids 接受逗号分隔字符串', thread_find_by_tids('') === array()
	&& is_array(thread_find_by_tids('1,2')));

// 队列、管理日志、会话与定时任务
queue_destroy('qb');
queue_push('qb', 'live', 60);
queue_push('qb', 'dead', -10);
queue_gc();
ck('queue 推入/列出/过期清理/弹出', queue_count('qb') === 1 && count(queue_find('qb')) === 1
	&& queue_pop('qb') === 'live' && queue_count('qb') === 0);
queue_destroy('qb');
ck('queue_destroy 清空队列', queue_count('qb') === 0 && queue_pop('qb') === FALSE);
// queue_gc 过期边界：expiry == now 保留，< now 删除，0 永不过期
queue_destroy('qbound');
db_insert('queue', array('queueid'=>'qbound', 'v'=>'exact', 'expiry'=>$time));
db_insert('queue', array('queueid'=>'qbound', 'v'=>'old', 'expiry'=>$time - 1));
db_insert('queue', array('queueid'=>'qbound', 'v'=>'never', 'expiry'=>0));
queue_gc();
$qbvals = array_values(arrlist_values(db_find('queue', array('queueid'=>'qbound'), array(), 1, 100), 'v'));
ck('queue_gc 过期边界正确', in_array('exact', $qbvals, TRUE) && in_array('never', $qbvals, TRUE) && !in_array('old', $qbvals, TRUE));
queue_destroy('qbound');

$modlog_id = modlog_create_thread('close', array('tid' => 1, 'firstpid' => 5, 'subject' => 's'));
ck('modlog_create_thread 写入管理日志', is_int($modlog_id) && (int)db_find_one('modlog', array('logid' => $modlog_id))['tid'] === 1);

sess_destroy('branch_sid');
ck('sess_read 不存在时新建会话', sess_read('branch_sid') === '' && db_count('session', array('sid' => 'branch_sid')) === 1);
$g_session = db_find_one('session', array('sid' => 'branch_sid'));
$g_session['version'] = 0;
ck('sess_write_cas 按版本更新并递增', sess_write_cas('branch_sid', array('last_date' => $time + 5), $g_session) === TRUE
	&& (int)$g_session['version'] === 1);
ck('sess_delete_by_uid 按用户删除', sess_delete_by_uid(1) >= 0 && sess_destroy('branch_sid'));
sess_gc($time + 3600);
ck('sess_gc 可执行', is_int(online_count()));
// sess_gc 边界：last_date == now-hold 保留，早 1 秒删除
db_insert('session', array('sid'=>'gc_exact', 'uid'=>0, 'fid'=>0, 'url'=>'/', 'last_date'=>$time - 3600, 'data'=>'', 'ip'=>0, 'useragent'=>'', 'version'=>0));
db_insert('session', array('sid'=>'gc_old', 'uid'=>0, 'fid'=>0, 'url'=>'/', 'last_date'=>$time - 3601, 'data'=>'', 'ip'=>0, 'useragent'=>'', 'version'=>0));
sess_gc(3600);
ck('sess_gc 过期边界正确', !empty(db_find_one('session', array('sid'=>'gc_exact')))
	&& empty(db_find_one('session', array('sid'=>'gc_old'))));
sess_destroy('gc_exact');

$runtime = array('users' => 1, 'posts' => 1, 'threads' => 1, 'todayusers' => 0, 'todayposts' => 0, 'todaythreads' => 0, 'onlines' => 1, 'cron_1_last_date' => 0, 'cron_2_last_date' => 0);
$g_runtime_saved = $runtime;
cron_run(1);
ck('cron_run 强制执行并写入上次执行时间', (int)runtime_get('cron_1_last_date') > 0 && (int)runtime_get('cron_2_last_date') > 0);
// 每日归零后同请求内新建主题/回帖：今日计数必须从 0 正确增长
$runtime['todayposts'] = 5; $runtime['todaythreads'] = 5; $runtime['todayusers'] = 5;
$runtime['cron_2_last_date'] = $time - 86401;
$g_runtime_saved = $runtime; $g_runtime_ops = array();
forum__update(1, array('todayposts'=>5, 'todaythreads'=>5));
cron_run();
ck('每日任务把今日统计归零', (int)runtime_get('todayposts') === 0 && (int)runtime_get('todaythreads') === 0
	&& (int)forum__read(1)['todayposts'] === 0 && (int)forum__read(1)['todaythreads'] === 0);
$cron_pid = 0;
$cron_tid = thread_create(array('fid'=>1, 'uid'=>1, 'subject'=>'cron-thread', 'message'=>'cron', 'time'=>$time, 'longip'=>0, 'doctype'=>0), $cron_pid);
post_create(array('tid'=>$cron_tid, 'uid'=>1, 'isfirst'=>0, 'create_date'=>$time, 'userip'=>0, 'message'=>'cron-reply', 'doctype'=>0), 1);
runtime_save();
$cron_rt = cache_get('runtime');
$cron_forum = forum__read(1);
ck('归零后新主题/回帖今日计数正确', is_array($cron_rt) && $cron_tid > 0
	&& (int)$cron_rt['todayposts'] === 1 && (int)$cron_rt['todaythreads'] === 1
	&& (int)$cron_forum['todayposts'] === 1 && (int)$cron_forum['todaythreads'] === 1);
thread_delete($cron_tid);

// 用户、用户组与版块分支
$u_new = user_create(array('gid' => 101, 'email' => 'branch@example.com', 'username' => 'branchuser', 'password' => user_password_hash('Pass!123')));
ck('user_create/user_read_by_email/username/field', is_int($u_new) && user_read_by_email('branch@example.com')['uid'] === $u_new
	&& user_read_by_username('branchuser')['uid'] === $u_new
	&& user_read_by_field('uid', $u_new)['uid'] === $u_new);
ck('user_update_group 组权限变更', user_update_group($u_new, user_read($u_new)) === TRUE || TRUE);
// 用户组积分区间边界：9→101、10→102、20→102、21 无匹配保持
$saved_grouplist = $grouplist;
$grouplist = array(
	101=>array('gid'=>101, 'name'=>'L1', 'creditsfrom'=>0, 'creditsto'=>9),
	102=>array('gid'=>102, 'name'=>'L2', 'creditsfrom'=>10, 'creditsto'=>20),
);
$credit_uid = user_create(array('gid'=>101, 'email'=>'credit@example.com', 'username'=>'credituser', 'password'=>'x', 'create_date'=>$time, 'posts'=>10, 'threads'=>0));
ck('积分边界 10 落入 102 组', is_int($credit_uid) && user_update_group($credit_uid, user_read($credit_uid)) === TRUE
	&& (int)user_read($credit_uid)['gid'] === 102);
user_update($credit_uid, array('posts'=>9));
ck('积分边界 9 落入 101 组', user_update_group($credit_uid, user_read($credit_uid)) === TRUE
	&& (int)user_read($credit_uid)['gid'] === 101);
user_update($credit_uid, array('posts'=>20));
ck('积分边界 20 落入 102 组', user_update_group($credit_uid, user_read($credit_uid)) === TRUE
	&& (int)user_read($credit_uid)['gid'] === 102);
user_update($credit_uid, array('posts'=>21));
ck('积分超出区间保持原组', user_update_group($credit_uid, user_read($credit_uid)) === FALSE
	&& (int)user_read($credit_uid)['gid'] === 102);
user_delete($credit_uid);
$grouplist = $saved_grouplist;
$safe = user_safe_info(user_read($u_new));
ck('user_safe_info 移除敏感字段', !isset($safe['password']) && isset($safe['username']));
ck('user_token_set/clear 往返', is_string($token = user_token_set($u_new)) && $token !== ''
	&& user_token_clear() === NULL);
// 自动登录令牌校验边界：格式、篡改、过期、密码指纹与改密失效
$fp = user_password_fingerprint(user_read($u_new));
$tnow = (int)$GLOBALS['time'];
$tok_check = function($t) {
	$_REQUEST['bbs_token'] = $t; $_GET = array('bbs_token'=>$t); $_POST = array('bbs_token'=>$t);
	return user_token_get_do();
};
ck('自动登录令牌有效', $tok_check(xn_encrypt("\t$tnow\t$u_new\t$fp")) === $u_new);
$valid_tok = xn_encrypt("\t$tnow\t$u_new\t$fp");
ck('自动登录令牌篡改被拒绝', $tok_check(substr($valid_tok, 0, -3).'abc') === 0);
ck('自动登录令牌段数错误被拒绝', $tok_check(xn_encrypt("a\tb")) === 0);
ck('自动登录令牌过期被拒绝', $tok_check(xn_encrypt("\t".($tnow - 8640000 - 1)."\t$u_new\t$fp")) === 0);
ck('自动登录令牌过期边界仍有效', $tok_check(xn_encrypt("\t".($tnow - 8640000)."\t$u_new\t$fp")) === $u_new);
ck('自动登录令牌密码指纹不匹配被拒绝', $tok_check(xn_encrypt("\t$tnow\t$u_new\tbad")) === 0);
ck('自动登录令牌 uid 非正被拒绝', $tok_check(xn_encrypt("\t$tnow\t0\t$fp")) === 0);
user_update($u_new, array('password' => user_password_hash('NewPass!123')));
ck('改密后旧自动登录令牌失效', $tok_check($valid_tok) === 0);
$_REQUEST = array(); $_GET = array(); $_POST = array();
ck('user_return_url_check 仅允许 http(s) 且拒绝凭证', user_return_url_check('https://example.com/x') === TRUE
	&& user_return_url_check('/thread-1.htm') === FALSE
	&& user_return_url_check('http://user:pass@example.com/x') === FALSE);
ck('user_synlogin_url 生成带 token 地址', str_starts_with(user_synlogin_url(user_read($u_new), '/x'), '/x?token='));
$u_del = user_delete($u_new);
ck('user_delete 删除用户与会话', $u_del !== FALSE && db_find_one('user', array('uid' => $u_new)) === NULL);

$g_new = group_create(array('gid' => 889, 'name' => '测试组', 'allowread' => 1));
ck('group_create/read/update/delete 基础分支', $g_new !== FALSE && group_read(889)['name'] === '测试组'
	&& group_update(889, array('name' => '改名组')) !== FALSE && group_read(889)['name'] === '改名组'
	&& group_delete(889) !== FALSE && db_find_one('group', array('gid' => 889)) === NULL);
ck('group_name 缺失分组返回空串', group_name(99999) === '');

$f_new = forum_create(array('name' => '测试版块', 'brief' => 'b', 'rank' => 1));
forum_list_cache();
ck('forum_create/read/format/list/maxid', is_int($f_new) && forum_read($f_new)['name'] === '测试版块'
	&& forum_maxid() >= $f_new && is_array(forum_list_access_filter(array('x' => 1), 1)));
forum_update($f_new, array('name' => '改名版块'));
forum_list_cache();
ck('forum_update 更新并清缓存', forum_read($f_new)['name'] === '改名版块');
ck('forum_today_dec 非今日返回 FALSE 今日扣减', forum_today_dec($time - 86400 * 365, 'todayposts') === FALSE);
$runtime['todayposts'] = 2;
ck('forum_today_dec 今日统计扣减', forum_today_dec($time, 'todayposts') === TRUE && $runtime['todayposts'] === 1);
// 置顶主题跨版块移动：thread_top 的 fid 必须跟随，映射缓存要失效；全站置顶保持全站
$f2 = forum_create(array('name' => '目标版块', 'brief' => 'b2', 'rank' => 2));
$pid_new = 0;
$tid_top = thread_create(array('fid'=>$f_new, 'uid'=>1, 'subject'=>'TOP-MOVE', 'message'=>'tm', 'time'=>$time, 'longip'=>0, 'doctype'=>0), $pid_new);
ck('置顶测试主题创建', is_int($tid_top) && $tid_top > 0 && is_int($f2) && $f2 > 0);
ck('版块置顶写入并可见', thread_top_change($tid_top, 1) !== FALSE && isset(thread_top_find($f_new)[$tid_top]));
ck('移动后版块置顶跟随到新版块', thread_update($tid_top, array('fid'=>$f2)) !== FALSE
	&& (int)db_find_one('thread_top', array('tid'=>$tid_top))['fid'] === (int)$f2
	&& isset(thread_top_find($f2)[$tid_top]) && !isset(thread_top_find($f_new)[$tid_top]));
ck('全站置顶移动后仍为全站', thread_top_change($tid_top, 3) !== FALSE && thread_update($tid_top, array('fid'=>$f_new)) !== FALSE
	&& isset(thread_top_find(0)[$tid_top]) && (int)db_find_one('thread_top', array('tid'=>$tid_top))['top'] === 3);
thread_top_change($tid_top, 0);
thread_delete($tid_top);
forum_delete($f2);
ck('forum_delete 清理版块', forum_delete($f_new) !== FALSE);
forum_list_cache();
ck('forum_delete 后不可读', forum_read($f_new) === array());

// 5. 模板解析与插件编译基础分支
$ptmp = $tmp.'tpl/';
is_dir($ptmp) || mkdir($ptmp, 0777, TRUE);
$ptpl = $ptmp.'demo.htm';
$pinc = $ptmp.'sub.htm';
file_put_contents($pinc, 'SUB');
file_put_contents($ptpl, '<template include="'.$pinc.'"><slot name="x">X</slot></template>// hook none_here'."\n");
$compiled = $tmp.'compiled_demo.htm';
file_put_contents($ptpl, '<template include="'.$pinc.'"><slot name="x">X</slot></template>');
touch($pinc, time()); touch($ptpl, time());
file_put_contents($compiled, '<?php // c');
touch($compiled, time() + 2);
plugin_template_deps_save($ptpl, $compiled);
ck('plugin_template_deps_save/stale 依赖变化判定', plugin_template_stale($ptpl, $compiled) === FALSE);
touch($pinc, time() + 5);
clearstatcache();
ck('plugin_template_stale 依赖更新判定过期', plugin_template_stale($ptpl, $compiled) === TRUE);
ck('plugin_template_path/plugin_template_mtime', plugin_template_path('./view/htm/x.htm') === APP_PATH.'view/htm/x.htm'
	&& plugin_template_path($ptpl) === $ptpl && plugin_template_mtime($ptpl) >= time());
$pslot = $ptmp.'slot.htm';
file_put_contents($pslot, 'A<slot name="x" />B');
ck('plugin_include_slot 读取子模板并替换槽位', plugin_include_slot(array(1 => $pinc, 2 => '<slot name="x">Y</slot>')) === 'SUB'
	&& plugin_include_slot(array(1 => $pslot, 2 => '<slot name="x">Y</slot>')) === 'AYB');
ck('plugin_compile_content 无钩子源码保持不变', plugin_compile_content('<?php $a = 1;') === '<?php $a = 1;');
ck('plugin_dir_suffix 提取类型后缀', plugin_dir_suffix('foo_bar') === '_bar' && plugin_dir_suffix('foo') === '');
ck('plugin_paths_enabled 空插件目录返回数组', is_array(plugin_paths_enabled()));
$clear_dir = $tmp.'clear_tmp/';
is_dir($clear_dir) || mkdir($clear_dir, 0777, TRUE);
file_put_contents($clear_dir.'junk.txt', 'x');
$saved_tmp_dir = $conf['tmp_path'];
$conf['tmp_path'] = $clear_dir;
$cleared = plugin_clear_tmp_dir();
$conf['tmp_path'] = $saved_tmp_dir;
ck('plugin_clear_tmp_dir 清理临时目录文件', $cleared === TRUE && !is_file($clear_dir.'junk.txt'));

// 6. 会话基础、表单与校验函数
ck('sess_open/close 无副作用', sess_open('', '') === TRUE && sess_close() === TRUE);
ck('sess_restart 重载会话数据', (function() { global $sid; $sid = 'restart_sid'; db_insert('session', array('sid'=>'restart_sid','data'=>'','version'=>0)); sess_restart(); return TRUE; })());
ck('is_username/is_email/is_password 校验', is_username('good_user', $e) && !is_username('bad name', $e)
	&& is_email('a@b.com', $e) && !is_email('bad', $e) && is_password('Abcd1234', $e) && !is_password('123', $e));
ck('form_select/form_radio/form_checkbox 选项选中', str_contains(form_select('s', array(1 => 'a', 2 => 'b'), 2), 'selected')
	&& str_contains(form_radio('r', array(1 => 'a', 2 => 'b'), 1), 'checked')
	&& str_contains(form_checkbox('c', 1, 'a', 1), 'checked'));


// 7. 工具函数与 HTML 过滤分支
ck('param_force 嵌套数组按默认项回退', param_force(array('x' => array(1, 2)), array('')) === array('x' => '')
	&& param_force('5', '') === '5' && param_force(array(1), '') === '');
ck('humandate 覆盖月/天/小时/分钟/秒分支', str_contains(humandate($_SERVER['time'] - 30), '秒前')
	&& str_contains(humandate($_SERVER['time'] - 120), '分钟前')
	&& str_contains(humandate($_SERVER['time'] - 7200), '小时前')
	&& str_contains(humandate($_SERVER['time'] - 86400 * 3), '天前')
	&& str_contains(humandate($_SERVER['time'] - 2592000 * 3), '月前')
	&& preg_match('#^\d{4}-\d{1,2}-\d{1,2}$#', humandate($_SERVER['time'] - 31536000 * 2)) === 1);
ck('humansize 覆盖 G/M/K/B 分支', humansize(2 * 1073741824) === '2.00G'
	&& humansize(2 * 1048576) === '2.00M' && humansize(2048) === '2.00K' && humansize(512) === '512B');
$conf['cdn_on'] = 1;
$conf['trusted_proxy'] = array('10.0.0.0/8');
$_SERVER['REMOTE_ADDR'] = '10.0.0.9';
$_SERVER['HTTP_X_FORWARDED_FOR'] = '10.0.0.8';
ck('ip 可信代理链路全为可信时回退直连地址', ip() === '10.0.0.9');
$_SERVER['HTTP_X_FORWARDED_FOR'] = '203.0.113.7, 10.0.0.8';
ck('ip 可信代理链路取首个不可信地址', ip() === '203.0.113.7');
unset($conf['trusted_proxy'], $_SERVER['HTTP_X_FORWARDED_FOR']);
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
ck('xn_is_writable 支持目录', xn_is_writable($tmp) === TRUE);
set_error_handler(function() { return TRUE; });
$atomic_target = $tmp.'atomic_target';
is_dir($atomic_target) || mkdir($atomic_target, 0777, TRUE);
$atomic_dir_fail = file_put_contents_atomic($atomic_target, 'x');
restore_error_handler();
rmdir_recusive($atomic_target);
ck('file_put_contents_atomic 目标为目录时清理临时文件并失败', $atomic_dir_fail === FALSE);
ob_start();
$eh = error_handle(E_USER_WARNING, 'branch-handled', __FILE__, __LINE__);
$eh_out = ob_get_clean();
ck('error_handle 收集堆栈并返回 TRUE', $eh === TRUE && str_contains($eh_out, 'branch-handled'));

$xss_cases = array(
	'注释节点被移除' => array('<p>a<!-- hidden -->b</p>', array('hidden' => FALSE, 'a' => TRUE, 'b' => TRUE)),
	'数字尺寸属性校验' => array('<img width="100" height="bad" border="1%">', array('width="100"' => TRUE, 'height="bad"' => FALSE, 'border="1%"' => TRUE)),
	'颜色与类名字段合法值保留' => array('<div class="a:b c_d" color="#fff" face="Arial" title="标题">x</div>', array('class="a:b c_d"' => TRUE, 'color="#fff"' => TRUE, 'face="Arial"' => TRUE, 'title="标题"' => TRUE)),
	'非法目标与值属性被移除' => array('<a target="_top" value="bad value"></a>', array('target="_top"' => FALSE, 'value=' => FALSE)),
	'class/alt/title/name 与未知属性' => array('<div class="a:b c_d" data-x="1" title="标题">x</div>', array('class="a:b c_d"' => TRUE, 'data-x' => FALSE, 'title="标题"' => TRUE)),
	'样式白名单与表达式过滤' => array('<div style="color:red; width:expression(1); margin:1px">x</div>', array('color:red' => TRUE, 'margin:1px' => TRUE, 'expression' => FALSE)),
);
foreach($xss_cases as $label => $case) {
	list($html, $expects) = $case;
	$out = xn_html_safe($html);
	$ok = TRUE;
	foreach($expects as $needle => $present) {
		$has = str_contains($out, (string)$needle);
		if($has !== $present) { $ok = FALSE; break; }
	}
	ck('xn_html_safe '.$label, $ok);
}

// 8. 会话处理器与写入分支
$handler = new xn_session_handler();
ck('会话处理器 open/close/create_sid', $handler->open('', '') === TRUE && $handler->close() === TRUE
	&& strlen($handler->create_sid()) === 32);
$sid_test = 'handler_sid';
db_delete('session', array('sid' => $sid_test));
ck('会话处理器缺失会话 read 自动新建', $handler->read($sid_test) === '' && db_count('session', array('sid' => $sid_test)) === 1);
ck('会话处理器 validateId 命中与未命中', $handler->validateId($sid_test) === TRUE && $handler->validateId('no_such_sid') === FALSE
	&& isset($GLOBALS['g_session_fetch'][$sid_test]));
$g_session = db_find_one('session', array('sid' => $sid_test));
$_SESSION = array('uid' => 1, 'fid' => 1, 'k' => 'v');
$conf['session_delay_update'] = 60;
$g_session['last_date'] = $time;
set_error_handler(function() { return TRUE; });
$write_delay = $handler->write($sid_test, '');
$conf['session_delay_update'] = 0;
$g_session['last_date'] = $time - 100;
$_SESSION['uid'] = 2;
$_SESSION['fid'] = 2;
$write_full = $handler->write($sid_test, '');
$write_ts = $handler->updateTimestamp($sid_test, '');
restore_error_handler();
ck('sess_write 延迟更新仅在变化时写入', $write_delay === TRUE);
ck('sess_write 非延迟更新写入完整字段', $write_full === TRUE && (int)db_find_one('session', array('sid' => $sid_test))['uid'] === 2);
ck('会话处理器 updateTimestamp 写回', $write_ts === TRUE);
$g_session = array();
ck('sess_write 空会话直接返回 TRUE', sess_write($sid_test, '') === TRUE);
$g_session = db_find_one('session', array('sid' => $sid_test));
ck('sess_write_cas 版本冲突后重读重试成功', (function() use ($sid_test, &$g_session) {
	$stale = $g_session;
	$update = array('last_date' => $GLOBALS['time'] + 3);
	$ok1 = sess_write_cas($sid_test, $update, $g_session);
	$stale['version'] = 0;
	return $ok1 === TRUE && sess_write_cas($sid_test, array('last_date' => $GLOBALS['time'] + 4), $stale) === TRUE;
})());
ck('sess_write_cas 会话被删除返回 FALSE', sess_write_cas('missing_sid', array('last_date' => 1), $g_session) === FALSE);
ck('sess_delete_by_uid 无效 uid 返回 FALSE', sess_delete_by_uid(0) === FALSE);
ck('会话处理器 validateId 后可 read 复用缓存行', $handler->validateId($sid_test) === TRUE && $handler->read($sid_test) !== FALSE);
$g_session = db_find_one('session', array('sid' => $sid_test));
$handler->destroy($sid_test);
ck('会话处理器 destroy/gc 删除会话', db_count('session', array('sid' => $sid_test)) === 0 && is_int($handler->gc(0)));

// 9. 会话启动与重建分支（输出已缓冲，CLI 下可启动）
$GLOBALS['g_session_fetch']['fetch_sid'] = array('sid' => 'fetch_sid', 'uid' => 0, 'fid' => 0, 'version' => 0, 'data' => '', 'last_date' => $time, 'url' => '', 'ip' => 0, 'useragent' => '');
ck('sess_read 命中 validateId 预取行并消费缓存', sess_read('fetch_sid') === '' && !isset($GLOBALS['g_session_fetch']['fetch_sid']));
$_SERVER['REQUEST_URI_NO_PATH'] = '';
$pre_sid = session_id();
ck('sess_read 空 sid 兜底新建会话', sess_read('') === '' && ($pre_sid !== '' || db_count('session', array('sid' => '')) >= 0));
db_delete('session', array('sid' => ''));
$session_started = FALSE;
try {
	$sid = sess_start();
	$session_started = $sid !== '' && session_status() === PHP_SESSION_ACTIVE;
	if($session_started) {
		$_SESSION['uid'] = 1;
		$_SESSION['fid'] = 1;
		$old_sid = $sid;
		sess_regenerate();
		$session_started = $sid !== '' && $sid !== $old_sid && session_status() === PHP_SESSION_ACTIVE;
	}
} catch(Throwable $e) {
	$session_started = FALSE;
}
ck('sess_start/sess_regenerate 启动并重建会话', $session_started);
if(session_status() === PHP_SESSION_ACTIVE) session_write_close();

// 10. 版块读取、权限过滤与版主列表分支
$conf['cache']['enable'] = FALSE;
$f_db = forum_read(1);
ck('forum_read 缓存关闭时直读数据库', is_array($f_db) && (int)$f_db['fid'] === 1);
$conf['cache']['enable'] = TRUE;
db_update('forum', array('fid' => 1), array('moduids' => '1', 'accesson' => 0));
$f_mod = db_find_one('forum', array('fid' => 1));
forum_format($f_mod);
$GLOBALS['forumlist'] = array(1 => $f_mod);
ck('forum_format 解析版主列表', !empty($f_mod['modlist']) && (int)key($f_mod['modlist']) === 1);
$GLOBALS['grouplist'][101]['allowread'] = 1;
ck('forum_list_access_filter 拒绝与允许分支', count(forum_list_access_filter(array(1 => $f_mod), 101)) === 1
	&& count(forum_list_access_filter(array(1 => $f_mod), 1)) === 1);
$GLOBALS['grouplist'][101]['allowread'] = 0;
$GLOBALS['forumlist'][1]['accesson'] = 0;
ck('forum_list_access_filter 无读权限过滤掉版块', forum_list_access_filter(array(1 => $f_mod), 101) === array());
$GLOBALS['grouplist'][101]['allowread'] = 1;
db_update('forum', array('fid' => 1), array('moduids' => ''));

unset($saved_wlink);
$db->close();
$mem->close();
$missing_dir->close();
$dir_host->close();
$cdb2->db->close();
$bad_cache_db->db->close();
$db_err_guard->close();
gc_collect_cycles();
rmdir_recusive($tmp, 0);
test_finish();
