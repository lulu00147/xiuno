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

$tmp = sys_get_temp_dir().DIRECTORY_SEPARATOR.'xiuno_fuzzmodel_'.getmypid().'_'.bin2hex(random_bytes(4)).DIRECTORY_SEPARATOR;
is_dir($tmp) || mkdir($tmp, 0777, TRUE);
is_dir($tmp.'tmp') || mkdir($tmp.'tmp', 0777, TRUE);
is_dir($tmp.'upload') || mkdir($tmp.'upload', 0777, TRUE);
is_dir($tmp.'upload/tmp') || mkdir($tmp.'upload/tmp', 0777, TRUE);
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
// 生产引导会预置组/版块缓存，模型函数依赖这些全局（user_update_group、权限判定）
$GLOBALS['grouplist'] = group_find();
$GLOBALS['forumlist'] = forum_find();
$GLOBALS['fzm_seq'] = 0;

// 固定覆盖：版块权限矩阵（accesson 开关、组级禁止、版块覆盖、版主名单与列表过滤一致）
$pgids = array(0, 1, 2, 4, 5, 6, 7, 101);
$pacc = array('allowread', 'allowpost', 'allowattach', 'allowdown', 'allowthread');
for($pi = 0; $pi < min(20, $iters); $pi++) {
	$fid = fz_pick(array(1, 2));
	$on = mt_rand(0, 1);
	forum_update($fid, array('accesson'=>$on));
	foreach($pgids as $g) {
		$row = array();
		foreach($pacc as $a) $row[$a] = mt_rand(0, 1);
		$on AND forum_access_replace($fid, $g, $row);
	}
	$gid = fz_pick($pgids);
	$access = fz_pick($pacc);
	$GLOBALS['forumlist'] = forum_find();
	$GLOBALS['grouplist'] = group_find();
	$forum = $GLOBALS['forumlist'][$fid] ?? array();
	$group = $GLOBALS['grouplist'][$gid] ?? array();
	$expect = $gid == 1 ? TRUE : (empty($forum['accesson']) ? !empty($group[$access])
		: ((!isset($group[$access]) || $group[$access]) && !empty($forum['accesslist'][$gid][$access])));
	$got = forum_access_user($fid, $gid, $access);
	$GLOBALS['fz_checked']++;
	$got !== $expect AND fz_bug('权限矩阵', '单版块权限不符 fid='.$fid.' gid='.$gid.' access='.$access, $fid);
	$expectedFids = array();
	foreach($GLOBALS['forumlist'] as $f=>$fo) {
		$okone = $gid == 1 ? TRUE : (empty($fo['accesson']) ? !empty($group[$access])
			: ((!isset($group[$access]) || $group[$access]) && !empty($fo['accesslist'][$gid][$access])));
		$okone AND $expectedFids[] = $f;
	}
	$filtered = forum_list_access_filter($GLOBALS['forumlist'], $gid, $access);
	$GLOBALS['fz_checked']++;
	array_keys($filtered) !== $expectedFids AND fz_bug('权限矩阵', '列表过滤与单版块判定不一致 gid='.$gid.' access='.$access, $fid);
	$uid = fz_pick(array(0, 1, 2, 11));
	$moduids = fz_pick(array('', '1', '2', '1,2', '11', ' 1 , 2 ', '2,11'));
	$GLOBALS['uid'] = $uid;
	$GLOBALS['forumlist'][$fid]['moduids'] = $moduids;
	$modaccess = fz_pick(array('allowtop', 'allowmove', 'allowupdate', 'allowdelete'));
	$expectm = in_array($gid, array(1, 2), TRUE) ? TRUE
		: (in_array($gid, array(3, 4, 5), TRUE) ? (!empty($group[$modaccess]) && xn_in_list($uid, $moduids)) : FALSE);
	$gotm = forum_access_mod($fid, $gid, $modaccess);
	$GLOBALS['fz_checked']++;
	$gotm !== $expectm AND fz_bug('权限矩阵', '版主权限不符 fid='.$fid.' gid='.$gid.' uid='.$uid.' moduids='.$moduids, $fid);
	$GLOBALS['fz_checked']++;
	forum_access_user(9999, $gid, $access) !== FALSE AND fz_bug('权限矩阵', '未知版块返回可读', $fid);
}
$GLOBALS['uid'] = 1;

// 固定场景：用户组生命周期与版块授权行（创建填充、删除迁移用户并清理授权）
forum_update(1, array('accesson'=>1));
forum_update(2, array('accesson'=>0));
$GLOBALS['db']->exec("DELETE FROM bbs_forum_access WHERE gid=200");
$g200 = group_create(array('gid'=>200, 'name'=>'G200', 'creditsfrom'=>0, 'creditsto'=>0,
	'allowread'=>1, 'allowthread'=>1, 'allowpost'=>1, 'allowattach'=>0, 'allowdown'=>1));
$GLOBALS['fz_checked'] += 3;
$g200 === FALSE AND fz_bug('group 生命周期', '创建用户组失败', 200);
$grow = db_find_one('group', array('gid'=>200));
empty($grow) AND fz_bug('group 生命周期', '用户组行未创建', 200);
$arows = $GLOBALS['db']->sql_find('SELECT fid, allowread FROM bbs_forum_access WHERE gid=200');
count($arows) !== 1 AND fz_bug('group 生命周期', 'accesson 版块授权行数量不符', 200);
(int)($arows[0]['fid'] ?? 0) !== 1 AND fz_bug('group 生命周期', '授权行未只填充 accesson 版块', 200);
(int)($arows[0]['allowread'] ?? -1) !== 0 AND fz_bug('group 生命周期', '新组授权行默认应为拒绝', 200);
user_create(array('gid'=>200, 'email'=>'g200@b.c', 'username'=>'g200u', 'password'=>'x'));
$guser = (int)$GLOBALS['db']->sql_find_one('SELECT uid FROM bbs_user WHERE username=?', array('g200u'))['uid'];
$GLOBALS['fz_checked']++;
group_delete(200) === FALSE AND fz_bug('group 生命周期', '删除用户组失败', 200);
db_find_one('group', array('gid'=>200)) AND fz_bug('group 生命周期', '用户组行未删除', 200);
(int)$GLOBALS['db']->sql_find_one('SELECT COUNT(*) c FROM bbs_forum_access WHERE gid=?', array(200))['c'] !== 0
	AND fz_bug('group 生命周期', '授权行未随组删除', 200);
(int)(db_find_one('user', array('uid'=>$guser))['gid'] ?? -1) !== 101 AND fz_bug('group 生命周期', '组内用户未迁移到默认组', 200);
$GLOBALS['fz_checked']++;
forum_update(1, array('accesson'=>0));
forum_update(2, array('accesson'=>0));

// 固定场景：今日回帖必须随主题移动从旧版块转移到新版块（曾漏改 todayposts）
$mpid = 0;
$mtid = thread_create(array('fid'=>1, 'uid'=>1, 'subject'=>'move', 'message'=>'m', 'time'=>$time, 'longip'=>0, 'doctype'=>0), $mpid);
$mtid === FALSE AND $mtid = 0;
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

// 固定故障注入：事务中途失败必须同时回滚数据库与磁盘，不能出现「行在文件没了」或孤儿文件
// 曾漏：附件文件在嵌套提交时就删除，外层回滚后附件行恢复但文件已消失
$fzm_trig = 'fzm_boom_'.getmypid();
$_SESSION['tmp_files'] = array();
$fzm_fpid = 0;
$fzm_ftid = thread_create(array('fid'=>1, 'uid'=>1, 'subject'=>'fault-del', 'message'=>'m '.fzm_make_tmpfiles(1), 'time'=>$time, 'longip'=>0, 'doctype'=>0), $fzm_fpid);
$GLOBALS['fz_checked']++;
if($fzm_ftid === FALSE) {
	fz_bug('fault 注入', '故障用例建帖失败', 0);
} else {
	$db->exec("CREATE TRIGGER $fzm_trig BEFORE DELETE ON bbs_post BEGIN SELECT RAISE(ABORT, 'boom'); END");
	$fzm_fr = post_delete($fzm_fpid);
	$db->exec('DROP TRIGGER '.$fzm_trig);
	$GLOBALS['fz_checked']++;
	if($fzm_fr !== FALSE) fz_bug('fault 注入', 'post_delete 在删除中断时仍返回成功', $fzm_fpid);
	$fzm_why = fzm_check();
	if($fzm_why !== NULL) fz_bug('fault 注入', '删除回滚后不一致: '.$fzm_why, $fzm_fpid);
	// 首帖的删除在业务上走 thread_delete；直接 post_delete 首帖会留下无首帖主题
	if(thread_delete((int)$fzm_ftid) === FALSE) fz_bug('fault 注入', '故障恢复后正常删除失败', $fzm_fpid);
	$fzm_why = fzm_check();
	if($fzm_why !== NULL) fz_bug('fault 注入', '正常删除后不一致: '.$fzm_why, $fzm_fpid);
}

// 主题创建在关联附件后的统计更新处中断：数据库回滚、已复制文件必须清理
$_SESSION['tmp_files'] = array();
$fzm_pid2 = 0;
$fzm_msg = 'm '.fzm_make_tmpfiles(2);
$db->exec("CREATE TRIGGER $fzm_trig BEFORE UPDATE ON bbs_thread BEGIN SELECT RAISE(ABORT, 'boom'); END");
$fzm_fr2 = thread_create(array('fid'=>1, 'uid'=>1, 'subject'=>'fault-new', 'message'=>$fzm_msg, 'time'=>$time, 'longip'=>0, 'doctype'=>0), $fzm_pid2);
$db->exec('DROP TRIGGER '.$fzm_trig);
$GLOBALS['fz_checked'] += 2;
if($fzm_fr2 !== FALSE) fz_bug('fault 注入', 'thread_create 在统计更新中断时仍返回成功', 0);
$fzm_why = fzm_check();
if($fzm_why !== NULL) fz_bug('fault 注入', '创建回滚后不一致: '.$fzm_why, $fzm_pid2);

// ----------------------------------------------------------> 不变量校验

function fzm_runtime_expected(): array {
	global $db, $time;
	$today = strtotime('today', $time);
	$r = array();
	$r['users'] = (int)$db->sql_find_one('SELECT COUNT(*) c FROM bbs_user', array())['c'];
	$r['threads'] = (int)$db->sql_find_one('SELECT COUNT(*) c FROM bbs_thread', array())['c'];
	$r['posts'] = (int)$db->sql_find_one('SELECT COUNT(*) c FROM bbs_post WHERE isfirst=0', array())['c'];
	$r['todaythreads'] = (int)$db->sql_find_one('SELECT COUNT(*) c FROM bbs_thread WHERE create_date>=?', array($today))['c'];
	$r['todayposts'] = (int)$db->sql_find_one('SELECT COUNT(*) c FROM bbs_post WHERE isfirst=0 AND create_date>=?', array($today))['c'];
	return $r;
}

function fzm_check(): ?string {
	global $db, $time, $conf;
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
	foreach($db->sql_find('SELECT uid FROM bbs_user') as $urow) {
		$uid = (int)$urow['uid'];
		$user = db_find_one('user', array('uid'=>$uid));
		if(empty($user)) continue;
		$tn = (int)$db->sql_find_one('SELECT COUNT(*) c FROM bbs_thread WHERE uid=?', array($uid))['c'];
		$pn = (int)$db->sql_find_one('SELECT COUNT(*) c FROM bbs_post WHERE uid=? AND isfirst=0', array($uid))['c'];
		if((int)$user['threads'] !== $tn) return '用户 '.$uid.' threads='.$user['threads'].' 实际 '.$tn;
		if((int)$user['posts'] !== $pn) return '用户 '.$uid.' posts='.$user['posts'].' 实际 '.$pn;
	}

	// 主题：回帖数、lastpid/last_date、附件计数、我参与与置顶映射
	$threads = $db->sql_find('SELECT tid, fid, top, uid, posts, firstpid, lastpid, last_date, images, files FROM bbs_thread');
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
		$first = db_find_one('post', array('pid'=>(int)$thread['firstpid']));
		if(empty($first)) return '主题 '.$tid.' 首帖不存在';
		if((int)$thread['images'] !== (int)$first['images']) return '主题 '.$tid.' images 与首帖不符';
		if((int)$thread['files'] !== (int)$first['files']) return '主题 '.$tid.' files 与首帖不符';
		$uid = (int)$thread['uid'];
		if($uid > 0 && !db_find_one('mythread', array('uid'=>$uid, 'tid'=>$tid))) return '主题 '.$tid.' 缺少我参与记录';
		$toprow = db_find_one('thread_top', array('tid'=>$tid));
		if((int)$thread['top'] > 0) {
			if(empty($toprow)) return '主题 '.$tid.' 置顶记录缺失';
			if((int)$toprow['top'] !== (int)$thread['top']) return '主题 '.$tid.' 置顶等级不符';
			if((int)$toprow['fid'] !== (int)$thread['fid']) return '主题 '.$tid.' 置顶记录未随移动更新';
		} elseif(!empty($toprow)) {
			return '主题 '.$tid.' 取消置顶后残留记录';
		}
	}

	// 附件：文件存在、归属帖存在，且帖子的 images/files 计数与附件行一致
	$attachrows = $db->sql_find('SELECT aid, pid, filename, isimage FROM bbs_attach');
	$nameMap = array();
	foreach($attachrows as $a) {
		if(isset($nameMap[$a['filename']])) return '附件文件名重复 '.$a['filename'].'（aid '.$nameMap[$a['filename']].'/'.$a['aid'].'）';
		$nameMap[$a['filename']] = $a['aid'];
	}
	foreach($attachrows as $a) {
		if(!db_find_one('post', array('pid'=>(int)$a['pid']))) return '附件 '.$a['aid'].' 指向不存在的帖子';
		if(!is_file($conf['upload_path'].'attach/'.$a['filename'])) return '附件 '.$a['aid'].' 文件缺失';
	}
	// 磁盘与附件行必须一一对应：多出文件即删除路径漏清理
	$ondisk = 0;
	if(is_dir($conf['upload_path'].'attach')) {
		$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($conf['upload_path'].'attach', FilesystemIterator::SKIP_DOTS));
		foreach($it as $f) $f->isFile() AND $ondisk++;
	}
	if($ondisk !== count($attachrows)) return '附件磁盘文件 '.$ondisk.' 个，附件行 '.count($attachrows).' 条';
	foreach($db->sql_find('SELECT pid, images, files FROM bbs_post') as $p) {
		$pid = (int)$p['pid'];
		$im = (int)$db->sql_find_one('SELECT COUNT(*) c FROM bbs_attach WHERE pid=? AND isimage=1', array($pid))['c'];
		$fi = (int)$db->sql_find_one('SELECT COUNT(*) c FROM bbs_attach WHERE pid=? AND isimage=0', array($pid))['c'];
		if((int)$p['images'] !== $im) return '帖子 '.$pid.' images='.$p['images'].' 实际 '.$im;
		if((int)$p['files'] !== $fi) return '帖子 '.$pid.' files='.$p['files'].' 实际 '.$fi;
	}

	// 我参与：主题删除后不得残留索引
	foreach($db->sql_find('SELECT uid, tid FROM bbs_mythread') as $mt) {
		if(!db_find_one('thread', array('tid'=>(int)$mt['tid']))) return '我参与记录残留 tid='.$mt['tid'];
	}

	// 全站运行时计数
	$expect = fzm_runtime_expected();
	foreach($expect as $k=>$v) {
		if((int)runtime_get($k) !== $v) return 'runtime '.$k.'='.runtime_get($k).' 实际 '.$v;
	}
	return NULL;
}

// ----------------------------------------------------------> 随机操作

// 造一个真实临时附件并写入会话；返回首个附件 URL 供正文引用
function fzm_make_tmpfiles(int $n): string {
	global $tmp;
	$files = array();
	$first = '';
	for($i = 0; $i < $n; $i++) {
		$image = $i % 2 === 0;
		// 自增序号保证文件名唯一：随机会在内置 1e6 名字空间里撞名，导致多行指向同一文件
		$name = 'f'.(++$GLOBALS['fzm_seq']).($image ? '.png' : '.bin');
		$path = $tmp.'upload/tmp/'.$name;
		file_put_contents($path, str_repeat('x', 10));
		$files[$i] = array('url'=>'upload/tmp/'.$name, 'path'=>$path, 'orgfilename'=>$name,
			'filetype'=>$image ? 'image' : 'zip', 'filesize'=>10, 'width'=>1, 'height'=>1,
			'isimage'=>$image ? 1 : 0, 'downloads'=>0, 'aid'=>'_'.$i);
		$i === 0 AND $first = 'upload/tmp/'.$name;
	}
	$_SESSION['tmp_files'] = $files;
	return $first;
}

function fzm_op(array &$log): bool {
	global $db, $time, $longip;
	$op = mt_rand(0, 99);
	if($op < 40) {
		$fid = mt_rand(1, 2);
		$uid = mt_rand(1, 3);
		$subject = 'S'.mt_rand(1, 99999);
		$attach_n = mt_rand(0, 9) < 3 ? mt_rand(1, 2) : 0;
		$_SESSION['tmp_files'] = array();
		$message = 'm';
		$attach_n AND $message .= ' '.fzm_make_tmpfiles($attach_n);
		$pid = 0;
		$tid = thread_create(array('fid'=>$fid, 'uid'=>$uid, 'subject'=>$subject, 'message'=>$message, 'time'=>$time, 'longip'=>$longip, 'doctype'=>0), $pid);
		if($tid === FALSE) return FALSE;
		$log[] = 'thread '.$tid.' fid='.$fid.' uid='.$uid.' attach='.$attach_n;
		return TRUE;
	}
	$tids = fzm_tids();
	if(!$tids) return TRUE;
	$tid = fz_pick($tids);
	$thread = db_find_one('thread', array('tid'=>$tid));
	if(empty($thread)) return TRUE;
	if($op < 74) {
		$uid = mt_rand(1, 3);
		$attach_n = mt_rand(0, 9) < 3 ? mt_rand(1, 2) : 0;
		$_SESSION['tmp_files'] = array();
		$message = 'r';
		$attach_n AND $message .= ' '.fzm_make_tmpfiles($attach_n);
		$pid = post_create(array('tid'=>$tid, 'uid'=>$uid, 'isfirst'=>0, 'create_date'=>$time, 'userip'=>$longip, 'message'=>$message, 'doctype'=>0), $thread['fid']);
		if($pid === FALSE) return FALSE;
		$log[] = 'reply '.$pid.' tid='.$tid.' uid='.$uid.' attach='.$attach_n;
		return TRUE;
	}
	if($op < 85) {
		$pids = fzm_reply_pids($tid);
		if(!$pids) return TRUE;
		$pid = fz_pick($pids);
		if(post_delete($pid) === FALSE) { $log[] = 'delpost FAILED '.$pid; return FALSE; }
		$log[] = 'delpost '.$pid.' tid='.$tid;
		return TRUE;
	}
	if($op < 90) {
		if(thread_delete($tid) === FALSE) { $log[] = 'delthread FAILED '.$tid; return FALSE; }
		$log[] = 'delthread '.$tid;
		return TRUE;
	}
	if($op < 93) {
		$newfid = $thread['fid'] == 1 ? 2 : 1;
		if(thread_update($tid, array('fid'=>$newfid)) === FALSE) { $log[] = 'move FAILED '.$tid; return FALSE; }
		$log[] = 'move '.$tid.' -> '.$newfid;
		return TRUE;
	}
	if($op < 96) {
		$top = fz_pick(array(0, 1, 3));
		if(thread_top_change($tid, $top) === FALSE) { $log[] = 'top FAILED '.$tid; return FALSE; }
		$log[] = 'top '.$tid.' -> '.$top;
		return TRUE;
	}
	if($op < 98) {
		$aidrows = fzm_aids();
		if(!$aidrows) return TRUE;
		$aid = fz_pick($aidrows);
		if(attach_delete($aid) === FALSE) { $log[] = 'attachdel FAILED '.$aid; return FALSE; }
		$log[] = 'attachdel '.$aid;
		return TRUE;
	}
	$pids = fzm_reply_pids($tid);
	if($pids) {
		$pid = fz_pick($pids);
		$attach_n = mt_rand(0, 9) < 3 ? 1 : 0;
		$_SESSION['tmp_files'] = array();
		$message = 'edited';
		$attach_n AND $message .= ' '.fzm_make_tmpfiles($attach_n);
		if(post_update($pid, array('message'=>$message)) === FALSE) { $log[] = 'edit FAILED '.$pid; return FALSE; }
		$log[] = 'edit '.$pid.' attach='.$attach_n;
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
function fzm_aids(): array {
	global $db;
	$rows = $db->sql_find('SELECT aid FROM bbs_attach');
	$out = array();
	foreach($rows as $r) $out[] = (int)$r['aid'];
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

// 固定场景：删除用户必须级联清理其主题、回帖、附件，且不影响他人内容与计数
// 用户必须走 user_create 建立（会同步 runtime.users；直接 SQL 插入会让删除时的扣减失真）
user_create(array('gid'=>101, 'email'=>'u9@b.c', 'username'=>'u9', 'password'=>'x'));
$duid = (int)$GLOBALS['db']->sql_find_one('SELECT uid FROM bbs_user WHERE username=?', array('u9'))['uid'];
$_SESSION['tmp_files'] = array();
$dp1 = 0;
$dtid = thread_create(array('fid'=>1, 'uid'=>$duid, 'subject'=>'del-user', 'message'=>'m '.fzm_make_tmpfiles(1), 'time'=>$time, 'longip'=>0, 'doctype'=>0), $dp1);
post_create(array('tid'=>$dtid, 'uid'=>$duid, 'isfirst'=>0, 'create_date'=>$time, 'userip'=>0, 'message'=>'r9', 'doctype'=>0), 1);
post_create(array('tid'=>$dtid, 'uid'=>1, 'isfirst'=>0, 'create_date'=>$time, 'userip'=>0, 'message'=>'r1', 'doctype'=>0), 1);
$_SESSION['tmp_files'] = array();
$kp1 = 0;
$ktid = thread_create(array('fid'=>2, 'uid'=>1, 'subject'=>'keep', 'message'=>'k', 'time'=>$time, 'longip'=>0, 'doctype'=>0), $kp1);
post_create(array('tid'=>$ktid, 'uid'=>$duid, 'isfirst'=>0, 'create_date'=>$time, 'userip'=>0, 'message'=>'r9b', 'doctype'=>0), 2);
$dattach = (int)$GLOBALS['db']->sql_find_one('SELECT COUNT(*) c FROM bbs_attach WHERE uid=?', array($duid))['c'];
$GLOBALS['fz_checked']++;
if($dtid === FALSE || $ktid === FALSE || $dattach < 1) {
	fz_bug('user_delete 级联', '前置造数不足', $duid);
} else {
	user_delete($duid) === FALSE AND fz_bug('user_delete 级联', '删除用户返回失败', $duid);
	$GLOBALS['fz_checked']++;
	db_find_one('user', array('uid'=>$duid)) AND fz_bug('user_delete 级联', '用户行未删除', $duid);
	db_find_one('thread', array('tid'=>$dtid)) AND fz_bug('user_delete 级联', '用户主题未删除', $duid);
	if(!db_find_one('thread', array('tid'=>$ktid))) fz_bug('user_delete 级联', '他人主题被误删', $duid);
	$left = (int)$GLOBALS['db']->sql_find_one('SELECT COUNT(*) c FROM bbs_post WHERE uid=?', array($duid))['c'];
	$left !== 0 AND fz_bug('user_delete 级联', '用户回帖残留 '.$left, $duid);
	$left = (int)$GLOBALS['db']->sql_find_one('SELECT COUNT(*) c FROM bbs_attach WHERE uid=?', array($duid))['c'];
	$left !== 0 AND fz_bug('user_delete 级联', '用户附件残留 '.$left, $duid);
	$why = fzm_check();
	$why !== NULL AND fz_bug('user_delete 级联', '删除用户后不一致: '.$why, $duid);
}

// 固定场景：会话 CAS 冲突重试、字段合并、按用户失效与过期回收
$sess_sid = 'fzcas_'.substr(md5((string)getmypid()), 0, 8);
$GLOBALS['db']->exec("INSERT INTO bbs_session (sid, uid, fid, url, last_date, data, ip, useragent, version) VALUES ('".$sess_sid."', 0, 0, '/', $time, '', 0, 'ua', 0)");
$srow = db_find_one('session', array('sid'=>$sess_sid));
$startv = (int)$srow['version'];
$writers = array();
for($i = 0; $i < 3; $i++) $writers[] = $srow;
$okn = 0;
foreach($writers as $i=>$gsess) {
	$upd = array('data'=>'w'.$i);
	$i === 2 AND $upd = array('url'=>'/u2');
	sess_write_cas($sess_sid, $upd, $gsess) === TRUE AND $okn++;
}
$srow2 = db_find_one('session', array('sid'=>$sess_sid));
$GLOBALS['fz_checked'] += 3;
$okn !== 3 AND fz_bug('session CAS', '冲突重试未全部成功', $sess_sid);
(int)$srow2['version'] !== $startv + 3 AND fz_bug('session CAS', '版本号未按成功次数递增', $sess_sid);
($srow2['data'] !== 'w1' || $srow2['url'] !== '/u2') AND fz_bug('session CAS', '字段更新未正确合并', $sess_sid);

// 按用户批量失效：保留指定 sid，其余删除
foreach(array('a', 'b', 'c') as $tag) {
	$GLOBALS['db']->exec("INSERT INTO bbs_session (sid, uid, fid, url, last_date, data, ip, useragent, version) VALUES ('".$sess_sid."_".$tag."', 7, 0, '/', $time, '', 0, 'ua', 0)");
}
$GLOBALS['fz_checked']++;
sess_delete_by_uid(7, $sess_sid.'_b') === FALSE AND fz_bug('session 失效', '按用户删除返回失败', 7);
$leftrows = $GLOBALS['db']->sql_find('SELECT sid FROM bbs_session WHERE uid=7');
$leftids = array();
foreach($leftrows as $lr) $leftids[$lr['sid']] = TRUE;
($leftids !== array($sess_sid.'_b'=>TRUE)) AND fz_bug('session 失效', '未保留指定会话或未清理其余会话', 7);

// 过期回收：只删除 last_date 早于阈值的行
$GLOBALS['db']->exec("INSERT INTO bbs_session (sid, uid, fid, url, last_date, data, ip, useragent, version) VALUES ('".$sess_sid."_old', 8, 0, '/', ".($time - 7200).", '', 0, 'ua', 0)");
$GLOBALS['fz_checked']++;
sess_gc(3600);
(int)$GLOBALS['db']->sql_find_one('SELECT COUNT(*) c FROM bbs_session WHERE sid=?', array($sess_sid.'_old'))['c'] !== 0
	AND fz_bug('session 回收', '过期会话未被回收', 8);
(int)$GLOBALS['db']->sql_find_one('SELECT COUNT(*) c FROM bbs_session WHERE sid=?', array($sess_sid.'_b'))['c'] !== 1
	AND fz_bug('session 回收', '未过期会话被误删', 8);

// 固定场景：跨天汇总归零与定时任务幂等
$old_time = $time;
$time = $old_time + 86400 + 60;
$before = array('posts'=>runtime_get('posts'), 'threads'=>runtime_get('threads'));
runtime_set('cron_1_last_date', $old_time - 400);
runtime_set('cron_2_last_date', $old_time - 400);
$GLOBALS['fz_checked'] += 4;
cron_run(0);
runtime_save();
(int)runtime_get('cron_1_last_date') !== $time AND fz_bug('cron', '5 分钟任务未更新时间戳', 0);
(int)runtime_get('cron_2_last_date') !== strtotime('today', $time) AND fz_bug('cron', '每日任务未记录当天零点', 0);
foreach(array('todayposts', 'todaythreads', 'todayusers') as $k) {
	(int)runtime_get($k) !== 0 AND fz_bug('cron', 'runtime '.$k.' 未归零', 0);
}
foreach($GLOBALS['forumlist'] as $fid=>$forum) {
	$row = db_find_one('forum', array('fid'=>$fid));
	(int)($row['todayposts'] ?? 0) !== 0 AND fz_bug('cron', '版块 '.$fid.' 今日回帖未归零', 0);
	(int)($row['todaythreads'] ?? 0) !== 0 AND fz_bug('cron', '版块 '.$fid.' 今日主题未归零', 0);
}
(int)runtime_get('posts') !== (int)$before['posts'] AND fz_bug('cron', '归零误改全站回帖总数', 0);
(int)runtime_get('threads') !== (int)$before['threads'] AND fz_bug('cron', '归零误改全站主题总数', 0);
$c1 = (int)runtime_get('cron_1_last_date');
$c2 = (int)runtime_get('cron_2_last_date');
cron_run(0);
runtime_save();
$GLOBALS['fz_checked'] += 2;
(int)runtime_get('cron_1_last_date') !== $c1 AND fz_bug('cron', '同一周期内 5 分钟任务重复执行', 0);
(int)runtime_get('cron_2_last_date') !== $c2 AND fz_bug('cron', '同一周期内每日任务重复执行', 0);
$why = fzm_check();
$why !== NULL AND fz_bug('cron', '归零后计数不一致: '.$why, 0);

// 资源不变量：持续写路径后 WAL 必须被回收（曾因单行查询游标未关闭而只增不减）
clearstatcache(TRUE);
$wal1 = is_file($tmp.'model.sqlite-wal') ? filesize($tmp.'model.sqlite-wal') : 0;
$dbsz = is_file($tmp.'model.sqlite') ? filesize($tmp.'model.sqlite') : 0;
$wst = $GLOBALS['db']->query('PRAGMA wal_checkpoint(PASSIVE)');
$wrow = $wst === FALSE ? NULL : $wst->fetch(PDO::FETCH_ASSOC);
$wst !== FALSE AND $wst->closeCursor();
clearstatcache(TRUE);
$wal2 = is_file($tmp.'model.sqlite-wal') ? filesize($tmp.'model.sqlite-wal') : 0;
$GLOBALS['fz_checked']++;
if($wal1 > 8 * 1024 * 1024 || $wal2 > 8 * 1024 * 1024 || $dbsz < 65536
	|| !is_array($wrow) || (int)$wrow['checkpointed'] !== (int)$wrow['log'] || (int)$wrow['busy'] !== 0) {
	fz_bug('wal 资源不变量', '持续写入后 WAL 未回收或被阻塞：wal='.$wal1.'->'.$wal2.' db='.$dbsz.' cp='.json_encode($wrow), 0);
}
$GLOBALS['db']->close();
rmdir_recusive($tmp);

fz_finish();