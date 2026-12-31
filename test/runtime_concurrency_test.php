<?php
// runtime 并发：4 个进程同时回帖，计数缓存必须与数据库一致（整段 JSON 覆盖写会丢增量）
if(PHP_SAPI !== 'cli') exit('CLI only.');
include __DIR__.'/bootstrap.php';
$root = dirname(__DIR__);
$tmp = sys_get_temp_dir().DIRECTORY_SEPARATOR.'xiuno_runtime_cas_'.getmypid().'_'.bin2hex(random_bytes(4)).DIRECTORY_SEPARATOR;
is_dir($tmp) || mkdir($tmp, 0777, TRUE);
$dbfile = $tmp.'runtime.sqlite';
$conf = array(
	'db'=>array('type'=>'pdo_sqlite','pdo_sqlite'=>array('master'=>array('host'=>$dbfile,'tablepre'=>'bbs_'))),
	'cache'=>array('enable'=>TRUE,'type'=>'db','db'=>array('cachepre'=>'bbs_')),
	'tmp_path'=>$tmp, 'log_path'=>$tmp, 'timezone'=>'Asia/Shanghai', 'order_default'=>'lastpid', 'auth_key'=>'k0123456789abcdef',
);
$_SERVER['conf']=$conf; $_SERVER['REMOTE_ADDR']='127.0.0.1'; $_SERVER['REQUEST_METHOD']='GET'; $_SERVER['REQUEST_URI']='/'; $_SERVER['time']=time();
include $root.'/xiunophp/xiunophp.php';
foreach(array('misc','form','check','group','forum','forum_access','user','thread','thread_top','post','attach','mythread','runtime','kv','queue','modlog','cron','session','plugin') as $m) include $root.'/model/'.$m.'.func.php';
include $root.'/install/install.func.php';
ob_start(); install_sql_file($root.'/install/install_sqlite.sql'); ob_end_clean();
$db = $GLOBALS['db'];
$db->exec('INSERT INTO bbs_user (uid, gid, email, username, password) VALUES (1, 1, \'a@b.c\', \'u1\', \'x\')');
$GLOBALS['runtime'] = runtime_init();
$GLOBALS['grouplist'] = group_find(); $GLOBALS['forumlist'] = forum_find();
$time = $GLOBALS['time'];
$pid = 0;
$tid = thread_create(array('fid'=>1, 'uid'=>1, 'subject'=>'RT', 'message'=>'m', 'time'=>$time, 'longip'=>0, 'doctype'=>0), $pid);

$extdir = dirname(PHP_BINARY).DIRECTORY_SEPARATOR.'ext';
$phpcmd = array(PHP_BINARY, '-n', '-d', 'extension_dir='.$extdir);
foreach(array('pdo_sqlite', 'mbstring') as $ext) {
	$file = PHP_OS_FAMILY === 'Windows' ? 'php_'.$ext.'.dll' : $ext.'.so';
	is_file($extdir.DIRECTORY_SEPARATOR.$file) AND $phpcmd = array_merge($phpcmd, array('-d', 'extension='.$file));
}
$phpcmd = array_merge($phpcmd, array('-d', 'sys_temp_dir='.$tmp, '-d', 'error_reporting=-1', '-d', 'display_errors=1'));
$n = 20;
$procs = array();
for($w = 0; $w < 4; $w++) {
	$cmd = array_merge($phpcmd, array(__DIR__.'/runtime_concurrency_worker.php', $root, $dbfile, (string)$tid, (string)$n));
	$p = proc_open($cmd, array(0=>array('pipe','r'), 1=>array('pipe','w'), 2=>array('pipe','w')), $pipes);
	$procs[] = array($p, $pipes);
}
$codes = array();
foreach($procs as $item) {
	list($p, $pipes) = $item;
	fclose($pipes[0]);
	$out = stream_get_contents($pipes[1]); fclose($pipes[1]);
	stream_get_contents($pipes[2]); fclose($pipes[2]);
	$codes[] = proc_close($p);
}
$rt = cache_get('runtime');
$db_posts = post_count(array('isfirst'=>0));
$db_threads = thread_count();
$db_today = post_count(array('isfirst'=>0, 'create_date'=>array('>='=>strtotime('today', $time))));
$forum = db_find_one('forum', array('fid'=>1));
$thread = db_find_one('thread', array('tid'=>$tid));
ck('runtime 并发进程全部正常退出', count(array_filter($codes, function($c) { return $c === 0; })) === 4);
ck('runtime 计数与数据库一致', is_array($rt) && (int)$rt['posts'] === $db_posts && (int)$rt['todayposts'] === $db_today
	&& (int)$rt['threads'] === $db_threads && (int)$rt['users'] === user_count());
ck('runtime 与版块/主题计数一致', (int)$forum['todayposts'] === $db_today && (int)$thread['posts'] === $db_posts);
$last = db_find_one('post', array('tid'=>$tid), array('pid'=>-1));
ck('并发回帖后 lastpid/lastuid/last_date 与最新回帖一致', is_array($last)
	&& (int)$thread['lastpid'] === (int)$last['pid']
	&& (int)$thread['lastuid'] === (int)$last['uid']
	&& (int)$thread['last_date'] === (int)$last['create_date']);
// 第二轮：4 进程各创建 5 个主题，校验 runtime/版块/用户/今日主题计数
$procs = array();
for($w = 0; $w < 4; $w++) {
	$cmd = array_merge($phpcmd, array(__DIR__.'/runtime_concurrency_worker.php', $root, $dbfile, '0', '5', 'thread'));
	$p = proc_open($cmd, array(0=>array('pipe','r'), 1=>array('pipe','w'), 2=>array('pipe','w')), $pipes);
	$procs[] = array($p, $pipes);
}
$tcodes = array();
foreach($procs as $item) {
	list($p, $pipes) = $item;
	fclose($pipes[0]);
	stream_get_contents($pipes[1]); fclose($pipes[1]);
	stream_get_contents($pipes[2]); fclose($pipes[2]);
	$tcodes[] = proc_close($p);
}
$rt2 = cache_get('runtime');
$db_threads2 = thread_count();
$db_today_threads2 = thread_count(array('create_date'=>array('>='=>strtotime('today', $time))));
$forum2 = db_find_one('forum', array('fid'=>1));
$urow2 = db_find_one('user', array('uid'=>1));
ck('并发建主题进程全部正常退出', count(array_filter($tcodes, function($c) { return $c === 0; })) === 4);
ck('并发建主题计数一致', is_array($rt2) && (int)$rt2['threads'] === $db_threads2
	&& (int)$rt2['todaythreads'] === $db_today_threads2
	&& (int)$forum2['threads'] === $db_threads2 && (int)$forum2['todaythreads'] === $db_today_threads2
	&& (int)$urow2['threads'] === $db_threads2);
// 第三轮：4 进程各注册 5 个用户，校验 runtime/用户表计数
$procs = array();
for($w = 0; $w < 4; $w++) {
	$cmd = array_merge($phpcmd, array(__DIR__.'/runtime_concurrency_worker.php', $root, $dbfile, '0', '5', 'user'));
	$p = proc_open($cmd, array(0=>array('pipe','r'), 1=>array('pipe','w'), 2=>array('pipe','w')), $pipes);
	$procs[] = array($p, $pipes);
}
$ucodes = array();
foreach($procs as $item) {
	list($p, $pipes) = $item;
	fclose($pipes[0]);
	stream_get_contents($pipes[1]); fclose($pipes[1]);
	stream_get_contents($pipes[2]); fclose($pipes[2]);
	$ucodes[] = proc_close($p);
}
$rt3 = cache_get('runtime');
$db_users3 = user_count();
$db_todayusers3 = user_count(array('create_date'=>array('>='=>strtotime('today', $time))));
ck('并发注册进程全部正常退出', count(array_filter($ucodes, function($c) { return $c === 0; })) === 4);
ck('并发注册计数一致', is_array($rt3) && (int)$rt3['users'] === $db_users3 && (int)$rt3['todayusers'] === $db_todayusers3);
// 第四轮：4 进程同时注册同名用户，唯一索引只允许一个成功，失败请求不得增加计数
$users_before = user_count();
$todayusers_before = user_count(array('create_date'=>array('>='=>strtotime('today', $time))));
$procs = array();
for($w = 0; $w < 4; $w++) {
	$cmd = array_merge($phpcmd, array(__DIR__.'/runtime_concurrency_worker.php', $root, $dbfile, '0', '1', 'dup'));
	$p = proc_open($cmd, array(0=>array('pipe','r'), 1=>array('pipe','w'), 2=>array('pipe','w')), $pipes);
	$procs[] = array($p, $pipes);
}
$dok = 0;
foreach($procs as $item) {
	list($p, $pipes) = $item;
	fclose($pipes[0]);
	$out = trim(stream_get_contents($pipes[1])); fclose($pipes[1]);
	stream_get_contents($pipes[2]); fclose($pipes[2]);
	$j = json_decode($out, TRUE);
	is_array($j) && !empty($j['ok']) AND $dok++;
	proc_close($p);
}
$dupcount = user_count(array('username'=>'dupuser'));
$rt4 = cache_get('runtime');
ck('并发同名注册仅成功一次', $dok === 1 && $dupcount === 1);
ck('失败注册不增加 runtime 计数', is_array($rt4) && (int)$rt4['users'] === $users_before + 1
	&& (int)$rt4['todayusers'] === $todayusers_before + 1 && (int)$rt4['users'] === user_count());

$db->close();
$pdo = new PDO('sqlite:'.$dbfile, '', '', array(PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION));
$pdo->exec('PRAGMA wal_checkpoint(TRUNCATE)');
$pdo = NULL;
rmdir_recusive($tmp, 0);
test_finish();
