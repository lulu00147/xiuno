<?php
// 多进程会话 CAS 并发：4 个进程对同一会话持续写入，校验不丢失、版本一致、字段不撕裂
if(PHP_SAPI !== 'cli') exit('CLI only.');
include __DIR__.'/bootstrap.php';
$root = dirname(__DIR__);
$tmp = sys_get_temp_dir().DIRECTORY_SEPARATOR.'xiuno_cas_'.getmypid().'_'.bin2hex(random_bytes(4)).DIRECTORY_SEPARATOR;
is_dir($tmp) || mkdir($tmp, 0777, TRUE);
$dbfile = $tmp.'cas.sqlite';
$conf = array(
	'db'=>array('type'=>'pdo_sqlite','pdo_sqlite'=>array('master'=>array('host'=>$dbfile,'tablepre'=>'bbs_'))),
	'cache'=>array('enable'=>FALSE),
	'tmp_path'=>$tmp, 'log_path'=>$tmp, 'timezone'=>'Asia/Shanghai', 'auth_key'=>'k0123456789abcdef',
);
$_SERVER['conf']=$conf; $_SERVER['REMOTE_ADDR']='127.0.0.1'; $_SERVER['REQUEST_METHOD']='GET'; $_SERVER['REQUEST_URI']='/';
include $root.'/xiunophp/xiunophp.php';
include $root.'/install/install.func.php';
ob_start(); install_sql_file($root.'/install/install_sqlite.sql'); ob_end_clean();
$db = $GLOBALS['db'];
$sid = 'cas_stress';
$time = time();
$db->exec("INSERT INTO bbs_session (sid, uid, fid, url, last_date, data, ip, useragent, version) VALUES ('$sid', 0, 0, '/', $time, '', 0, '', 0)");
$db->close();

$extdir = dirname(PHP_BINARY).DIRECTORY_SEPARATOR.'ext';
$phpcmd = array(PHP_BINARY, '-n', '-d', 'extension_dir='.$extdir);
foreach(array('pdo_sqlite', 'mbstring') as $ext) {
	$file = PHP_OS_FAMILY === 'Windows' ? 'php_'.$ext.'.dll' : $ext.'.so';
	is_file($extdir.DIRECTORY_SEPARATOR.$file) AND $phpcmd = array_merge($phpcmd, array('-d', 'extension='.$file));
}
$phpcmd = array_merge($phpcmd, array('-d', 'sys_temp_dir='.$tmp, '-d', 'error_reporting=-1', '-d', 'display_errors=1'));

$iters = 30;
$procs = array();
for($wid = 0; $wid < 4; $wid++) {
	$cmd = array_merge($phpcmd, array(__DIR__.'/session_cas_worker.php', $root, $dbfile, $sid, (string)$wid, (string)$iters));
	$p = proc_open($cmd, array(0=>array('pipe','r'), 1=>array('pipe','w'), 2=>array('pipe','w')), $pipes);
	$procs[] = array($p, $pipes);
}
$results = array(); $errors = array(); $codes = array();
foreach($procs as $item) {
	list($p, $pipes) = $item;
	fclose($pipes[0]);
	$out = stream_get_contents($pipes[1]); fclose($pipes[1]);
	$errors[] = stream_get_contents($pipes[2]); fclose($pipes[2]);
	$codes[] = proc_close($p);
	$results[] = json_decode(trim($out), TRUE);
}
$pdo = new PDO('sqlite:'.$dbfile, '', '', array(PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC));
$row = $pdo->query('SELECT data, useragent, version FROM bbs_session WHERE sid='.$pdo->quote($sid))->fetch();
$pdo = NULL;

$exitok = count(array_filter($codes, function($c) { return $c === 0; })) === 4;
$jsonok = count(array_filter($results, 'is_array')) === 4;
$succ = 0; $fail = 0; $lasts = array();
foreach($results as $r) {
	if(!is_array($r)) continue;
	$succ += (int)$r['succ']; $fail += (int)$r['fail'];
	$r['last'] !== '' AND $lasts[] = $r['last'];
}
$expected = 4 * $iters;
$final = is_array($row) ? $row : array('data'=>'', 'useragent'=>'', 'version'=>-1);
$pairok = preg_match('#^w(\d+)_\d+$#', (string)$final['data'], $m) && str_contains((string)$final['useragent'], 'u'.$m[1]);
ck('并发进程全部正常退出', $exitok && $jsonok);
ck('并发会话写入不丢失', $succ === $expected && $fail <= 1);
ck('会话版本号与成功写入次数一致', (int)$final['version'] === $succ);
ck('数据与用户标记不撕裂', $pairok && in_array((string)$final['data'], $lasts, TRUE));

$pdo = new PDO('sqlite:'.$dbfile, '', '', array(PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION));
$pdo->exec('PRAGMA wal_checkpoint(TRUNCATE)');
$pdo = NULL;
rmdir_recusive($tmp, 0);
test_finish();