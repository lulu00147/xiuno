<?php

/*
 * 模型写路径一致性模糊测试：随机的发主题、回帖、编辑、移动、删除之后，
 * 校验 forum/thread/user/runtime 的计数、lastpid 与 last_date 仍与数据库真实行一致。
 * 固定种子，缺陷写入与 fuzz_test 相同的缺陷记录文件。
 */

if(PHP_SAPI !== 'cli') exit('CLI only.');
include __DIR__.'/bootstrap.php';
include __DIR__.'/fuzz_lib.php';

$opts = array('seed'=>20261230, 'iters'=>20, 'log'=>APP_PATH.'log/fuzz_findings.log');
foreach(array_slice($argv, 1) as $arg) {
	if(!preg_match('/^--(seed|iters|log)=(.+)$/', $arg, $m)) continue;
	$opts[$m[1]] = ($m[1] === 'log') ? $m[2] : intval($m[2]);
}
fz_init($opts['seed'], $opts['log']);
$iters = max(1, $opts['iters']);

$tmp = sys_get_temp_dir().DIRECTORY_SEPARATOR.'xiuno_fuzzmodel_'.getmypid().DIRECTORY_SEPARATOR;
is_dir($tmp) || mkdir($tmp, 0777, TRUE);
is_dir($tmp.'tmp') || mkdir($tmp.'tmp', 0777, TRUE);
is_dir($tmp.'upload') || mkdir($tmp.'upload', 0777, TRUE);
$dbfile = $tmp.'model.sqlite';

$conf = array(
	'db' => array('type'=>'pdo_sqlite', 'pdo_sqlite'=>array('master'=>array('host'=>$dbfile, 'tablepre'=>'bbs_'))),
	'cache' => array('enable'=>TRUE, 'type'=>'db', 'db'=>array('cachepre'=>'bbs_')),
	'tmp_path'=>$tmp.'tmp/', 'log_path'=>$tmp, 'timezone'=>'Asia/Shanghai',
	'postlist_pagesize'=>20, 'pagesize'=>20, 'order_default'=>'lastpid',
	'upload_url'=>'upload/', 'upload_path'=>$tmp.'upload/',
	'view_url'=>'view/', 'auth_key'=>'fuzz-model-key-0123456789abcdef',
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
if(!db_instance()) { fz_bug('setup', 'SQLite 未连接，模型用例未执行', 0); fz_finish(); }

$db = $GLOBALS['db'];
$db->exec('INSERT INTO bbs_forum (fid, name, brief) VALUES (2, \'F2\', \'b\')');
foreach(array(array(1, 1), array(2, 2), array(3, 1)) as $u) {
	$db->exec('INSERT INTO bbs_user (uid, gid, email, username, password, credits) VALUES ('.$u[0].', '.$u[1].', \'u'.$u[0].'@b.c\', \'u'.$u[0].'\', \'x\', 0)');
}
$GLOBALS['longip'] = 0;
$GLOBALS['uid'] = 1;
$GLOBALS['gid'] = 1;
$GLOBALS['runtime'] = runtime_init();

// 固定场景：今日回帖必须随主题移动从旧版块转移到新版块（曾漏改 todayposts）
$mtid = 0;
thread_create(array('fid'=>1, 'uid'=>1, 'subject'=>'move', 'message'=>'m', 'time'=>$time, 'longip'=>0, 'doctype'=>0), $mtid);
post_create(array('tid'=>$mtid, 'uid'=>2, 'isfirst'=>0, 'create_date'=>$time, 'userip'=>0, 'message'=>'r', 'doctype'=>0), 1);
thread_update($mtid, array('fid'=>2));
$mf1 = db_find_one('forum', array('fid'=>1));
$mf2 = db_find_one('forum', array('fid'=>2));
if((int)$mf1['todayposts'] !== 0 || (int)$mf2['todayposts'] !== 1) {
	fz_bug('model_ops 移动今日回帖', '移动后 todayposts 未转移：旧='.(int)$mf1['todayposts'].' 新='.(int)$mf2['todayposts'], $mtid);
}
if((int)$mf1['todaythreads'] !== 0 || (int)$mf2['todaythreads'] !== 1) {
	fz_bug('model_ops 移动今日主题', '移动后 todaythreads 未转移', $mtid);
}
$GLOBALS['fz_checked']++;

// ----------------------------------------------------------> 不变量校验

function fzm_runtime_expected(): array {
	global $db, $time;
	$today = strtotime('today', $time);
	$r = array();
	$r['threads'] = (int)$db->sql_find_one('SELECT COUNT(*) c FROM bbs_thread', array())['c'];
	$r['posts'] = (int)$db->sql_find_one('SELECT COUNT(*) c FROM bbs_post WHERE isfirst=0', array())['c'];
	$r['todaythreads'] = (int)$db->sql_find_one('SELECT COUNT(*) c FROM bbs_thread WHERE create_date>=?', array($today))['c'];
	$r['todayposts'] = (int)$db->sql_find_one('SELECT COUNT(*) c FROM bbs_post WHERE isfirst=0 AND create_date>=?', array($today))['c'];
	return $r;
}

function fzm_check(): ?string {
	global $db, $time;
	$today = strtotime('today', $time);

	// 版块：主题数与当天主题/回帖数
	foreach(array(1, 2) as $fid) {
		$forum = db_find_one('forum', array('fid'=>$fid));
		if(empty($forum)) continue;
		$n = (int)$db->sql_find_one('SELECT COUNT(*) c FROM bbs_thread WHERE fid=?', array($fid))['c'];
		if((int)$forum['threads'] !== $n) return '版块 '.$fid.' threads='.$forum['threads'].' 实际 '.$n;
		$tn = (int)$db->sql_find_one('SELECT COUNT(*) c FROM bbs_thread WHERE fid=? AND create_date>=?', array($fid, $today))['c'];
		if((int)$forum['todaythreads'] !== $tn) return '版块 '.$fid.' todaythreads='.$forum['todaythreads'].' 实际 '.$tn;
		$pn = (int)$db->sql_find_one('SELECT COUNT(*) c FROM bbs_post p JOIN bbs_thread t ON p.tid=t.tid WHERE t.fid=? AND p.isfirst=0 AND p.create_date>=?', array($fid, $today))['c'];
		if((int)$forum['todayposts'] !== $pn) return '版块 '.$fid.' todayposts='.$forum['todayposts'].' 实际 '.$pn;
	}

	// 用户：主题数与回帖数
	foreach(array(1, 2, 3) as $uid) {
		$user = db_find_one('user', array('uid'=>$uid));
		if(empty($user)) continue;
		$tn = (int)$db->sql_find_one('SELECT COUNT(*) c FROM bbs_thread WHERE uid=?', array($uid))['c'];
		$pn = (int)$db->sql_find_one('SELECT COUNT(*) c FROM bbs_post WHERE uid=? AND isfirst=0', array($uid))['c'];
		if((int)$user['threads'] !== $tn) return '用户 '.$uid.' threads='.$user['threads'].' 实际 '.$tn;
		if((int)$user['posts'] !== $pn) return '用户 '.$uid.' posts='.$user['posts'].' 实际 '.$pn;
	}

	// 主题：回帖数、lastpid 与 last_date
	$threads = $db->sql_find('SELECT tid, posts, firstpid, lastpid, last_date FROM bbs_thread');
	foreach($threads as $thread) {
		$tid = (int)$thread['tid'];
		$pn = (int)$db->sql_find_one('SELECT COUNT(*) c FROM bbs_post WHERE tid=? AND isfirst=0', array($tid))['c'];
		if((int)$thread['posts'] !== $pn) return '主题 '.$tid.' posts='.$thread['posts'].' 实际 '.$pn;
		$maxpid = (int)$db->sql_find_one('SELECT MAX(pid) m FROM bbs_post WHERE tid=?', array($tid))['m'];
		if($maxpid === 0) return '主题 '.$tid.' 没有帖子';
		if((int)$thread['lastpid'] !== $maxpid) return '主题 '.$tid.' lastpid='.$thread['lastpid'].' 实际 '.$maxpid;
		$lastpost = db_find_one('post', array('pid'=>$maxpid));
		if(empty($lastpost)) return '主题 '.$tid.' 末帖不存在';
		if((int)$thread['last_date'] !== (int)$lastpost['create_date']) return '主题 '.$tid.' last_date 与末帖不符';
		if(!db_find_one('post', array('pid'=>(int)$thread['firstpid']))) return '主题 '.$tid.' 首帖不存在';
	}

	// 全站运行时计数
	$expect = fzm_runtime_expected();
	foreach($expect as $k=>$v) {
		if((int)runtime_get($k) !== $v) return 'runtime '.$k.'='.runtime_get($k).' 实际 '.$v;
	}
	return NULL;
}

// ----------------------------------------------------------> 随机操作

function fzm_op(array &$log): bool {
	global $db, $time, $longip;
	$op = mt_rand(0, 99);
	if($op < 40) {
		$fid = mt_rand(1, 2);
		$uid = mt_rand(1, 3);
		$subject = 'S'.mt_rand(1, 99999);
		$pid = 0;
		$tid = thread_create(array('fid'=>$fid, 'uid'=>$uid, 'subject'=>$subject, 'message'=>'m', 'time'=>$time, 'longip'=>$longip, 'doctype'=>0), $pid);
		if($tid === FALSE) return FALSE;
		$log[] = 'thread '.$tid.' fid='.$fid.' uid='.$uid;
		return TRUE;
	}
	$tids = fzm_tids();
	if(!$tids) return TRUE;
	$tid = fz_pick($tids);
	$thread = db_find_one('thread', array('tid'=>$tid));
	if(empty($thread)) return TRUE;
	if($op < 75) {
		$uid = mt_rand(1, 3);
		$pid = post_create(array('tid'=>$tid, 'uid'=>$uid, 'isfirst'=>0, 'create_date'=>$time, 'userip'=>$longip, 'message'=>'r', 'doctype'=>0), $thread['fid']);
		if($pid === FALSE) return FALSE;
		$log[] = 'reply '.$pid.' tid='.$tid.' uid='.$uid;
		return TRUE;
	}
	if($op < 88) {
		$pids = fzm_reply_pids($tid);
		if(!$pids) return TRUE;
		$pid = fz_pick($pids);
		if(post_delete($pid) === FALSE) { $log[] = 'delpost FAILED '.$pid; return FALSE; }
		$log[] = 'delpost '.$pid.' tid='.$tid;
		return TRUE;
	}
	if($op < 94) {
		if(thread_delete($tid) === FALSE) { $log[] = 'delthread FAILED '.$tid; return FALSE; }
		$log[] = 'delthread '.$tid;
		return TRUE;
	}
	if($op < 97) {
		$newfid = $thread['fid'] == 1 ? 2 : 1;
		if(thread_update($tid, array('fid'=>$newfid)) === FALSE) { $log[] = 'move FAILED '.$tid; return FALSE; }
		$log[] = 'move '.$tid.' -> '.$newfid;
		return TRUE;
	}
	$pids = fzm_reply_pids($tid);
	if($pids) {
		$pid = fz_pick($pids);
		if(post_update($pid, array('message'=>'edited')) === FALSE) { $log[] = 'edit FAILED '.$pid; return FALSE; }
		$log[] = 'edit '.$pid;
	}
	return TRUE;
}

function fzm_tids(): array {
	global $db;
	$rows = $db->sql_find('SELECT tid FROM bbs_thread');
	$out = array();
	foreach($rows as $r) $out[] = (int)$r['tid'];
	return $out;
}
function fzm_reply_pids(int $tid): array {
	global $db;
	$rows = $db->sql_find('SELECT pid FROM bbs_post WHERE tid=? AND isfirst=0', array($tid));
	$out = array();
	foreach($rows as $r) $out[] = (int)$r['pid'];
	return $out;
}

// ----------------------------------------------------------> 主循环

for($it = 0; $it < $iters; $it++) {
	fz_seed($GLOBALS['fz_seed'], 'model_ops', $it);
	$log = array();
	$ops = mt_rand(20, 40);
	for($i = 0; $i < $ops; $i++) {
		$GLOBALS['fz_checked']++;
		$ok = fzm_op($log);
		if(!$ok) { fz_bug('model_ops 操作失败', '第 '.($i + 1).' 步失败', implode(' | ', $log)); break; }
		$why = fzm_check();
		if($why !== NULL) {
			fz_bug('model_ops 计数不一致', $why.'（seed 轮 '.$it.' 第 '.($i + 1).' 步）', implode(' | ', $log));
			break;
		}
	}
}

fz_finish();
