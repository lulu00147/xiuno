<?php

/*
 * 数据库分页模糊测试：主题列表与回帖列表的游标/页码契约。
 *
 * - 用真实 SQLite 库执行分页模型，校验不重不漏、页边界、反向深页与往返一致。
 * - 固定种子，缺陷写入与 fuzz_test 相同的缺陷记录文件。
 */

if(PHP_SAPI !== 'cli') exit('CLI only.');
include __DIR__.'/bootstrap.php';
include __DIR__.'/fuzz_lib.php';

$opts = array('seed'=>20261230, 'iters'=>40, 'log'=>APP_PATH.'log/fuzz_findings.log');
foreach(array_slice($argv, 1) as $arg) {
	if(!preg_match('/^--(seed|iters|log)=(.+)$/', $arg, $m)) continue;
	$opts[$m[1]] = ($m[1] === 'log') ? $m[2] : intval($m[2]);
}
fz_init($opts['seed'], $opts['log']);
$iters = max(1, $opts['iters']);

$tmp = sys_get_temp_dir().DIRECTORY_SEPARATOR.'xiuno_fuzzdb_'.getmypid().'_'.bin2hex(random_bytes(4)).DIRECTORY_SEPARATOR;
is_dir($tmp) || mkdir($tmp, 0777, TRUE);
is_dir($tmp.'tmp') || mkdir($tmp.'tmp', 0777, TRUE);
is_dir($tmp.'upload') || mkdir($tmp.'upload', 0777, TRUE);
$dbfile = $tmp.'fuzzdb.sqlite';

$conf = array(
	'db' => array('type'=>'pdo_sqlite', 'pdo_sqlite'=>array('master'=>array('host'=>$dbfile, 'tablepre'=>'bbs_'))),
	'cache' => array('enable'=>TRUE, 'type'=>'db', 'db'=>array('cachepre'=>'bbs_')),
	'tmp_path'=>$tmp.'tmp/', 'log_path'=>$tmp, 'timezone'=>'Asia/Shanghai',
	'postlist_pagesize'=>20, 'pagesize'=>20, 'order_default'=>'lastpid',
	'upload_url'=>'upload/', 'upload_path'=>$tmp.'upload/',
	'view_url'=>'view/', 'auth_key'=>'fuzz-db-auth-key-0123456789abcdef',
	'online_hold_time'=>3600, 'attach_dir_save_rule'=>'Ymd',
);
$_SERVER['conf'] = $conf;
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
$_SERVER['REQUEST_METHOD'] = 'GET';
$_SERVER['REQUEST_URI'] = '/';
$_SERVER['time'] = time();
include $root.'/xiunophp/xiunophp.php';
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
error_reporting(E_ALL);
ini_set('display_errors', '1');
ini_set('error_log', $tmp.'php_errors.log');

ob_start();
install_sql_file($root.'/install/install_sqlite.sql');
ob_end_clean();
if(!db_instance()) { fz_bug('setup', 'SQLite 未连接，分页用例未执行', 0); fz_finish(); }

// ----------------------------------------------------------> 造数：2103 个主题（含末页不满一页）、57 楼主题

const FZDB_THREADS = 2103;
const FZDB_POSTS = 57;
const FZDB_FID = 1;

// 批量插入主题：tid 1..N，lastpid 唯一（10000+i），按 lastpid 倒序即 tid 倒序
function fzdb_seed_threads(int $n): void {
	$chunk = 100;
	for($start = 1; $start <= $n; $start += $chunk) {
		$end = min($n, $start + $chunk - 1);
		$rows = array();
		for($i = $start; $i <= $end; $i++) {
			$rows[] = '('.$i.', '.FZDB_FID.', 1, \'S'.$i.'\', 1000, 2000, '.$i.', '.(10000 + $i).', 0)';
		}
		$sql = 'INSERT INTO bbs_thread (tid, fid, uid, subject, create_date, last_date, firstpid, lastpid, posts) VALUES '.implode(',', $rows);
		$GLOBALS['db']->exec($sql);
	}
}
fzdb_seed_threads(FZDB_THREADS);
$GLOBALS['db']->exec('INSERT INTO bbs_user (uid, gid, email, username, password) VALUES (1, 1, \'a@b.c\', \'admin\', \'x\')');
$GLOBALS['db']->exec('INSERT INTO bbs_user (uid, gid, email, username, password) VALUES (2, 2, \'b@b.c\', \'mod\', \'x\')');
for($i = 1; $i <= FZDB_POSTS; $i++) {
	$GLOBALS['db']->exec('INSERT INTO bbs_post (pid, tid, uid, isfirst, create_date, message, doctype) VALUES ('.$i.', 1, 1, '.($i === 1 ? 1 : 0).', 1000, \'m'.$i.'\', 0)');
}
$GLOBALS['db']->exec('UPDATE bbs_thread SET firstpid=1, lastpid=10001, posts='.FZDB_POSTS.' WHERE tid=1');
$GLOBALS['runtime'] = array('threads'=>FZDB_THREADS, 'posts'=>FZDB_POSTS, 'todayposts'=>0, 'todaythreads'=>0);
$GLOBALS['forumlist'] = array(FZDB_FID=>array('fid'=>FZDB_FID, 'name'=>'f', 'threads'=>FZDB_THREADS));

// 有序全量列表：用于断言分页是它的连续切片
function fzdb_thread_order(string $order = 'lastpid'): array {
	$rows = $GLOBALS['db']->sql_find('SELECT tid, lastpid FROM bbs_thread WHERE fid='.FZDB_FID.' ORDER BY '.$order.' DESC');
	$out = array();
	foreach($rows as $r) $out[] = (int)$r['tid'];
	return $out;
}
function fzdb_post_order(int $tid): array {
	$rows = $GLOBALS['db']->sql_find('SELECT pid FROM bbs_post WHERE tid='.$tid.' ORDER BY pid ASC');
	$out = array();
	foreach($rows as $r) $out[] = (int)$r['pid'];
	return $out;
}

// ----------------------------------------------------------> 主题列表：游标前进/后退

// 按路由算法取一页：多取一条判定边界，裁剪后计算相邻页锚点
function fzdb_thread_page(int $pagesize, string $order, int $cursor, string $dir): array {
	$GLOBALS['fz_checked']++;
	$list = thread_find_by_fid(FZDB_FID, 1, $pagesize + 1, $order, FALSE, $cursor > 0 ? $cursor : NULL, $dir);
	$has_more = count($list) > $pagesize;
	$has_more AND $list = thread_cursor_trim($list, $pagesize, $dir);
	list($prev_cursor, $next_cursor) = thread_cursor_page($list, $order, $cursor, $dir, $has_more);
	return array($list, $prev_cursor, $next_cursor, $has_more);
}

function fzdb_check_thread_page(array $page, array $list, int $pagesize, string $order, int $cursor, string $dir, array $full): ?string {
	list($prev, $next, $has_more) = array($page[1], $page[2], $page[3]);
	$tids = array_keys($list);
	if(count($tids) > $pagesize) return '页大小超过 pagesize';
	if($has_more && count($tids) !== $pagesize) return 'has_more 为真但页未满';
	// 页内必须按 $order 严格递减
	for($i = 1; $i < count($tids); $i++) {
		if((int)$list[$tids[$i]]['lastpid'] >= (int)$list[$tids[$i - 1]]['lastpid']) return '页内排序不递减';
	}
	// 除首页外，本页必须紧接来源页之后
	if($cursor > 0 && $dir === 'next' && $tids) {
		$pos = array_search((int)$tids[0], $full, TRUE);
		if($pos === FALSE) return '出现不在全量列表的主题';
		if($pos === 0) return '越界主题';
	}
	// prev 锚点必须指向来源页；next 锚点为 0 时说明已到边界
	if($cursor > 0 && $dir === 'next' && $prev === 0 && $tids) return '来源页存在但缺上一页锚点';
	if($cursor > 0 && $dir === 'prev' && $next === 0) return '来源页存在但缺下一页锚点';
	return NULL;
}

$full = fzdb_thread_order('lastpid');
if(count($full) !== FZDB_THREADS) fz_bug('setup', '主题造数失败 count='.count($full), FZDB_THREADS);
$pagesizes = array(1, 2, 3, 5, 7, 10, 20, 50, 1999, 2103, 3000);
foreach($pagesizes as $ps) {
	$cursor = 0;
	$dir = 'next';
	$walked = array();
	$tids_all = array();
	$guard = 0;
	while(TRUE) {
		$guard++;
		if($guard > 3000) { fz_bug('thread_cursor 前进', '翻页未收敛 pagesize='.$ps, $ps); break; }
		$page = fzdb_thread_page($ps, 'lastpid', $cursor, $dir);
		$list = $page[0];
		$why = fzdb_check_thread_page($page, $list, $ps, 'lastpid', $cursor, $dir, $full);
		if($why !== NULL) { fz_bug('thread_cursor 前进', $why.' pagesize='.$ps.' cursor='.$cursor, $ps); break; }
		$tids = array_keys($list);
		foreach($tids as $tid) {
			if(isset($tids_all[$tid])) { fz_bug('thread_cursor 前进', '主题重复出现 tid='.$tid.' pagesize='.$ps, $ps); }
			$tids_all[$tid] = TRUE;
		}
		$walked[] = array('tids'=>$tids, 'prev'=>$page[1], 'next'=>$page[2], 'cursor'=>$cursor, 'dir'=>$dir);
		if($page[2] === 0) break;
		$cursor = $page[2];
		$dir = 'next';
	}
	$got = array_keys($tids_all);
	if(count($got) !== count($full)) {
		fz_bug('thread_cursor 前进', '滑动窗口漏页 pagesize='.$ps.' 覆盖='.count($got).'/'.count($full), $ps);
	}
	// 前进页面必须恰好是全量列表的连续切片
	$offset = 0;
	foreach($walked as $w) {
		$expect = array_slice($full, $offset, min($ps, count($full) - $offset));
		if($w['tids'] !== $expect) { fz_bug('thread_cursor 前进', '切片不连续 pagesize='.$ps.' offset='.$offset, $ps); break; }
		$offset += count($w['tids']);
	}
	// 后退：从每个页面的 prev 锚点回到上一页，内容必须与前进记录一致
	for($i = 1; $i < count($walked); $i++) {
		$prev_cursor = $walked[$i]['prev'];
		if($prev_cursor === 0) { fz_bug('thread_cursor 后退', '缺少上一页锚点 pagesize='.$ps.' 页='.$i, $ps); continue; }
		$page = fzdb_thread_page($ps, 'lastpid', $prev_cursor, 'prev');
		$back = array_keys($page[0]);
		if($back !== $walked[$i - 1]['tids']) { fz_bug('thread_cursor 后退', '上一页内容不符 pagesize='.$ps.' 页='.$i, $ps); }
	}
}

// tid 排序同样成立
$full_tid = fzdb_thread_order('tid');
foreach(array(1, 5, 20) as $ps) {
	$cursor = 0;
	$walked = array();
	$guard = 0;
	while(TRUE) {
		$guard++;
		if($guard > 3000) { fz_bug('thread_cursor tid 排序', '翻页未收敛 pagesize='.$ps, $ps); break; }
		$page = fzdb_thread_page($ps, 'tid', $cursor, 'next');
		$tids = array_keys($page[0]);
		$walked[] = $tids;
		if($page[2] === 0) break;
		$cursor = $page[2];
	}
	$joined = array_merge(...$walked);
	if($joined !== $full_tid) { fz_bug('thread_cursor tid 排序', 'tid 排序切片不符 pagesize='.$ps, $ps); }
}

// 任意游标入口：next 页之后的 prev 应回到包含该游标的页
for($i = 0; $i < $iters; $i++) {
	$rnd = mt_rand(0, count($full) - 1);
	$tid = $full[$rnd];
	$row = db_find_one('thread', array('tid'=>$tid), array(), array('lastpid'));
	$anchor = (int)$row['lastpid'];
	$page = fzdb_thread_page(20, 'lastpid', $anchor, 'next');
	if(!$page[0]) continue;
	if($page[1] === 0) { fz_bug('thread_cursor 任意入口', '缺少上一页锚点 anchor='.$anchor, $anchor); continue; }
	$back = fzdb_thread_page(20, 'lastpid', $page[1], 'prev');
	$back_tids = array_keys($back[0]);
	if(!$back_tids) { fz_bug('thread_cursor 任意入口', '上一页为空 anchor='.$anchor, $anchor); continue; }
	$last = end($back_tids);
	if((int)$last !== $tid) fz_bug('thread_cursor 任意入口', '上一页未回到游标所在主题 anchor='.$anchor.' lasttid='.$last, $anchor);
}

// ----------------------------------------------------------> 主题列表：数字页码（含反向深页）

$full = fzdb_thread_order('lastpid');
foreach(array(1, 20, 37) as $ps) {
	$totalpage = (int)ceil(count($full) / $ps);
	$pages = array(1, 2, 3, 50, 100, 101, 102, $totalpage - 2, $totalpage - 1, $totalpage, $totalpage + 1);
	for($i = 0; $i < $iters; $i++) $pages[] = mt_rand(1, $totalpage + 2);
	foreach($pages as $page) {
		if($page < 1) continue;
		$list = thread_find_by_fid(FZDB_FID, $page, $ps, 'lastpid', FALSE);
		$got = array_keys($list);
		if($page > $totalpage) {
			if($got) fz_bug('thread_page 数字页码', '越界页返回数据 page='.$page.' pagesize='.$ps, $page);
			continue;
		}
		$expect = array_slice($full, ($page - 1) * $ps, $ps);
		if($got !== $expect) fz_bug('thread_page 数字页码', '页内容不符 page='.$page.' pagesize='.$ps, $page);
	}
}

// ----------------------------------------------------------> 多版块列表与置顶合并

// 额外造两个版块的主题：lastpid 与原版块交错，覆盖 IN 条件、索引提示与全选去条件三条路径
$GLOBALS['forumlist'][2] = array('fid'=>2, 'name'=>'f2', 'threads'=>100);
$GLOBALS['forumlist'][3] = array('fid'=>3, 'name'=>'f3', 'threads'=>50);
foreach(array(2=>100, 3=>50) as $fid=>$n) {
	for($i = 1; $i <= $n; $i++) {
		$tid = 500000 + $fid * 1000 + $i;
		$lastpid = 30000 + $fid * 1000 + $i * 2;
		$GLOBALS['db']->exec('INSERT INTO bbs_thread (tid, fid, uid, subject, create_date, last_date, firstpid, lastpid, posts) VALUES ('
			.$tid.', '.$fid.', 1, \'X'.$i.'\', 1000, 2000, '.$tid.', '.$lastpid.', 0)');
	}
}

function fzdb_fids_order(array $fids): array {
	global $db;
	$in = implode(',', array_map('intval', $fids));
	$rows = $db->sql_find('SELECT tid FROM bbs_thread WHERE fid IN ('.$in.') ORDER BY lastpid DESC');
	$out = array();
	foreach($rows as $r) $out[] = (int)$r['tid'];
	return $out;
}

function fzdb_fids_page(array $fids, int $page, int $pagesize, string $order = 'lastpid'): array {
	$GLOBALS['fz_checked']++;
	return thread_find_by_fids($fids, $page, $pagesize, $order, NULL, 'next');
}

foreach(array(array(1), array(2), array(1, 2), array(1, 2, 3)) as $fids) {
	$full = fzdb_fids_order($fids);
	foreach(array(1, 7, 20, 100) as $ps) {
		$totalpage = (int)ceil(count($full) / $ps);
		$pages = array(1, 2, $totalpage - 1, $totalpage, $totalpage + 1);
		for($i = 0; $i < $iters; $i++) $pages[] = mt_rand(1, $totalpage + 2);
		foreach($pages as $page) {
			if($page < 1) continue;
			$list = fzdb_fids_page($fids, $page, $ps);
			$got = array_keys($list);
			if($page > $totalpage) {
				if($got) fz_bug('fids_page 数字页码', '越界页返回数据 fids='.implode(',', $fids).' page='.$page, $page);
				continue;
			}
			$expect = array_slice($full, ($page - 1) * $ps, $ps);
			if($got !== $expect) {
				fz_bug('fids_page 数字页码', '页内容不符 fids='.implode(',', $fids).' page='.$page.' pagesize='.$ps, $page);
				break;
			}
		}
	}

	// 游标翻页同样必须覆盖全量顺序且不重不漏
	foreach(array(1, 7, 20) as $ps) {
		$cursor = 0;
		$joined = array();
		$guard = 0;
		while(TRUE) {
			$guard++;
			if($guard > 4000) { fz_bug('fids_cursor 前进', '翻页未收敛 fids='.implode(',', $fids), $ps); break; }
			$GLOBALS['fz_checked']++;
			$list = thread_find_by_fids($fids, 1, $ps + 1, 'lastpid', $cursor > 0 ? $cursor : NULL, 'next');
			$more = count($list) > $ps;
			$more AND $list = thread_cursor_trim($list, $ps, 'next');
			list($prev, $next) = thread_cursor_page($list, 'lastpid', $cursor, 'next', $more);
			foreach(array_keys($list) as $tid) $joined[] = (int)$tid;
			if($cursor > 0 && $prev === 0) { fz_bug('fids_cursor 前进', '缺少上一页锚点 fids='.implode(',', $fids), $cursor); break; }
			if($next === 0) break;
			$cursor = $next;
		}
		if($joined !== $full) fz_bug('fids_cursor 前进', '游标覆盖与全量顺序不符 fids='.implode(',', $fids).' pagesize='.$ps, $ps);
	}
}

// 置顶合并：第 1 页必须包含全部置顶，且其余条目与原列表一致
$GLOBALS['db']->exec('INSERT INTO bbs_thread_top (tid, fid, top) VALUES (2, 1, 3)');
$GLOBALS['db']->exec('UPDATE bbs_thread SET top=3 WHERE tid=2');
$GLOBALS['db']->exec('INSERT INTO bbs_thread_top (tid, fid, top) VALUES (3, 1, 1)');
$GLOBALS['db']->exec('UPDATE bbs_thread SET top=1 WHERE tid=3');
thread_top_cache_delete();
$plain = thread_find_by_fid(1, 1, 20, 'lastpid', FALSE);
$merged = thread_find_by_fid(1, 1, 20, 'lastpid', TRUE);
$plainKeys = array_keys($plain);
$mergedKeys = array_keys($merged);
$plainKeys = array_map('intval', $plainKeys);
$mergedKeys = array_map('intval', $mergedKeys);
if(!in_array(2, $mergedKeys, TRUE) || !in_array(3, $mergedKeys, TRUE)) {
	fz_bug('top 合并', '第 1 页缺少置顶主题', 0);
}
$expectKeys = array_merge(array(2), array(3));
foreach($plainKeys as $tid) {
	if(!in_array($tid, $expectKeys, TRUE)) $expectKeys[] = $tid;
}
if($mergedKeys !== $expectKeys) fz_bug('top 合并', '置顶合并顺序或去重不正确', 0);
$page2 = thread_find_by_fid(1, 2, 20, 'lastpid', TRUE);
if(array_keys($page2) !== array_keys(thread_find_by_fid(1, 2, 20, 'lastpid', FALSE))) {
	fz_bug('top 合并', '非首页仍合并置顶', 0);
}

// ----------------------------------------------------------> 回帖列表：游标前进/后退

$fullpost = fzdb_post_order(1);
foreach(array(1, 2, 3, 5, 10, 20, 57, 100) as $ps) {
	// 前进：从首屏开始，按 next 锚点翻到末页
	$cursor = 0;
	$dir = 'next';
	$offset = 0;
	$walked = array();
	while(TRUE) {
		$page = max(1, (int)($offset / $ps) + 1);
		list($postlist, $has_more) = post_find_page(1, $ps, $cursor, $dir, $page, array(1));
		$GLOBALS['fz_checked']++;
		if($postlist === FALSE) { fz_bug('post_cursor 前进', '查询失败 pagesize='.$ps, $ps); break; }
		$pids = array_keys($postlist);
		$expect = array_slice($fullpost, $offset, $ps);
		if($pids !== $expect) { fz_bug('post_cursor 前进', '页内容不符 pagesize='.$ps.' offset='.$offset, $ps); break; }
		// 楼层号必须与全局序号一致
		$floors = array();
		foreach($postlist as $pid=>$post) $floors[$pid] = (int)$post['floor'];
		foreach($expect as $k=>$pid) {
			if(($floors[$pid] ?? -1) !== $offset + $k + 1) { fz_bug('post_cursor 楼层号', '楼层号不符 pagesize='.$ps.' pid='.$pid, $ps); break 2; }
		}
		$walked[] = array('pids'=>$pids, 'cursor'=>$cursor, 'page'=>$page, 'has_more'=>$has_more);
		$offset += count($pids);
		if(!$has_more || !$pids) break;
		$cursor = (int)end($pids);
		$dir = 'next';
	}
	if($offset !== count($fullpost)) fz_bug('post_cursor 前进', '回帖覆盖不全 pagesize='.$ps.' 覆盖='.$offset.'/'.count($fullpost), $ps);
	// 后退：每页的 prev 应回到上一页，内容一致且按 pid 升序
	for($i = 1; $i < count($walked); $i++) {
		$first = $walked[$i]['pids'][0];
		$page = max(1, $walked[$i]['page'] - 1);
		list($prevlist) = post_find_page(1, $ps, (int)$first, 'prev', $page, array(1));
		$got = array_keys($prevlist);
		if($got !== $walked[$i - 1]['pids']) { fz_bug('post_cursor 后退', '上一页内容不符 pagesize='.$ps.' 页='.$i, $ps); }
	}
}

// 回帖游标边界：小于最小 pid 的 prev 应为空
list($empty_prev, $empty_has_more) = post_find_page(1, 20, (int)$fullpost[0], 'prev', 1, array(1));
if($empty_prev) fz_bug('post_cursor 边界', '首帖之前的 prev 非空', $fullpost[0]);
if($empty_has_more) fz_bug('post_cursor 边界', '首帖之前的 prev 报告还有更早页', $fullpost[0]);

// ----------------------------------------------------------> 汇总

$GLOBALS['db']->close();
rmdir_recusive($tmp);

fz_finish();
