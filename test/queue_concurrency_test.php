<?php
// 队列并发测试：8 个进程同时 queue_pop，同一个值只能被弹出一次
if(PHP_SAPI !== 'cli') exit('CLI only.');
include __DIR__.'/bootstrap.php';
$root = dirname(__DIR__);
$tmp = sys_get_temp_dir().DIRECTORY_SEPARATOR.'xiuno_queue_cas_'.getmypid().'_'.bin2hex(random_bytes(4)).DIRECTORY_SEPARATOR;
is_dir($tmp) || mkdir($tmp, 0777, TRUE);
$dbfile = $tmp.'queue.sqlite';
$conf = array(
	'db'=>array('type'=>'pdo_sqlite','pdo_sqlite'=>array('master'=>array('host'=>$dbfile,'tablepre'=>'bbs_'))),
	'cache'=>array('enable'=>FALSE),
	'tmp_path'=>$tmp, 'log_path'=>$tmp, 'timezone'=>'Asia/Shanghai', 'auth_key'=>'k0123456789abcdef',
);
$_SERVER['conf']=$conf; $_SERVER['REMOTE_ADDR']='127.0.0.1'; $_SERVER['REQUEST_METHOD']='GET'; $_SERVER['REQUEST_URI']='/'; $_SERVER['time']=time();
include $root.'/xiunophp/xiunophp.php';
foreach(array('misc','form','check','group','forum','forum_access','user','thread','thread_top','post','attach','mythread','runtime','kv','queue','modlog','cron','session','plugin') as $m) include $root.'/model/'.$m.'.func.php';
include $root.'/install/install.func.php';
ob_start(); install_sql_file($root.'/install/install_sqlite.sql'); ob_end_clean();
$n = 300;
for($i = 1; $i <= $n; $i++) queue_push('q', $i, 3600);
$extdir = dirname(PHP_BINARY).DIRECTORY_SEPARATOR.'ext';
$phpcmd = array(PHP_BINARY, '-n', '-d', 'extension_dir='.$extdir);
foreach(array('pdo_sqlite', 'mbstring') as $ext) {
	$file = PHP_OS_FAMILY === 'Windows' ? 'php_'.$ext.'.dll' : $ext.'.so';
	is_file($extdir.DIRECTORY_SEPARATOR.$file) AND $phpcmd = array_merge($phpcmd, array('-d', 'extension='.$file));
}
$phpcmd = array_merge($phpcmd, array('-d', 'sys_temp_dir='.$tmp, '-d', 'error_reporting=-1', '-d', 'display_errors=1'));
$procs = array();
for($w = 0; $w < 8; $w++) {
	$p = proc_open(array_merge($phpcmd, array(__DIR__.'/queue_concurrency_worker.php', $root, $dbfile)), array(0=>array('pipe','r'), 1=>array('pipe','w'), 2=>array('pipe','w')), $pipes);
	$procs[] = array($p, $pipes);
}
$out = array(); $codes = array();
foreach($procs as $item) {
	list($p, $pipes) = $item;
	fclose($pipes[0]);
	$out[] = trim(stream_get_contents($pipes[1])); fclose($pipes[1]);
	stream_get_contents($pipes[2]); fclose($pipes[2]);
	$codes[] = proc_close($p);
}
$seen = array(); $dups = 0; $total = 0;
foreach($out as $s) {
	$arr = json_decode($s, TRUE);
	if(!is_array($arr)) continue;
	foreach($arr as $v) {
		$total++;
		isset($seen[$v]) AND $dups++;
		$seen[$v] = TRUE;
	}
}
ck('队列并发进程全部正常退出', count(array_filter($codes, function($c) { return $c === 0; })) === 8);
ck('队列并发弹出不重复', $total === $n && count($seen) === $n && $dups === 0);
ck('队列最终为空', queue_count('q') === 0);
$GLOBALS['db']->close();
$pdo = new PDO('sqlite:'.$dbfile, '', '', array(PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION));
$pdo->exec('PRAGMA wal_checkpoint(TRUNCATE)');
$pdo = NULL;
for($i = 0; $i < 10; $i++) { clearstatcache(TRUE); if(rmdir_recusive($tmp, 0) || !is_dir($tmp)) break; usleep(200000); }
test_finish();