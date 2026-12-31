<?php
// runtime 并发测试写入进程：读取共享 runtime，回帖后原子合并计数
if(PHP_SAPI !== 'cli') exit('CLI only.');
$root = rtrim($argv[1], '/\\.').DIRECTORY_SEPARATOR;
$dbfile = (string)$argv[2];
$tid = (int)$argv[3];
$n = (int)$argv[4];
$mode = (string)($argv[5] ?? 'post');
include $root.'test/bootstrap.php';
$root = rtrim($root, '/\\.').DIRECTORY_SEPARATOR;
$conf = array(
	'db'=>array('type'=>'pdo_sqlite','pdo_sqlite'=>array('master'=>array('host'=>$dbfile,'tablepre'=>'bbs_'))),
	'cache'=>array('enable'=>TRUE,'type'=>'db','db'=>array('cachepre'=>'bbs_')),
	'tmp_path'=>dirname($dbfile).DIRECTORY_SEPARATOR, 'log_path'=>dirname($dbfile).DIRECTORY_SEPARATOR,
	'timezone'=>'Asia/Shanghai', 'order_default'=>'lastpid', 'auth_key'=>'k0123456789abcdef',
);
$_SERVER['conf']=$conf; $_SERVER['REMOTE_ADDR']='127.0.0.1'; $_SERVER['REQUEST_METHOD']='GET'; $_SERVER['REQUEST_URI']='/'; $_SERVER['time']=time();
include $root.'xiunophp/xiunophp.php';
foreach(array('misc','form','check','group','forum','forum_access','user','thread','thread_top','post','attach','mythread','runtime','kv','queue','modlog','cron','session','plugin') as $m) include $root.'model/'.$m.'.func.php';
$GLOBALS['runtime'] = runtime_init();
$GLOBALS['grouplist'] = group_find(); $GLOBALS['forumlist'] = forum_find();
$time = $GLOBALS['time'];
if($mode === 'thread') {
	for($i = 0; $i < $n; $i++) {
		$pid_t = 0;
		thread_create(array('fid'=>1, 'uid'=>1, 'subject'=>'CT-'.getmypid().'-'.$i, 'message'=>'ct'.$i, 'time'=>$time, 'longip'=>0, 'doctype'=>0), $pid_t);
	}
} elseif($mode === 'user') {
	for($i = 0; $i < $n; $i++) {
		user_create(array('gid'=>101, 'email'=>'u'.getmypid().'_'.$i.'@example.com', 'username'=>'wu'.getmypid().'_'.$i, 'password'=>'x', 'create_date'=>$time));
	}
} elseif($mode === 'dup') {
	$r = user_create(array('gid'=>101, 'email'=>'dup@example.com', 'username'=>'dupuser', 'password'=>'x', 'create_date'=>$time));
	echo json_encode(array('ok'=>is_int($r) && $r > 0)), PHP_EOL;
	exit;
} else {
	for($i = 0; $i < $n; $i++) {
		post_create(array('tid'=>$tid, 'uid'=>1, 'isfirst'=>0, 'create_date'=>$time, 'userip'=>0, 'message'=>'c'.$i, 'doctype'=>0), 1);
	}
}
runtime_save();
echo json_encode(array('posts'=>runtime_get('posts'), 'todayposts'=>runtime_get('todayposts'))), PHP_EOL;
