<?php

// 生产模式(DEBUG=0) model.min.php：生成、关键函数加载、源码更新自动重建
if(PHP_SAPI !== 'cli') exit('CLI only.');
define('DEBUG', 0); // 须在 bootstrap 之前定义
include __DIR__.'/bootstrap.php';

// DEBUG=0 时框架会关闭错误显示，用 shutdown 钩子兜底捕获致命错误
register_shutdown_function(function() {
	$e = error_get_last();
	if($e && in_array($e['type'], array(E_ERROR, E_PARSE, E_COMPILE_ERROR, E_CORE_ERROR))) {
		echo "FAIL 致命错误: {$e['message']} @ {$e['file']}:{$e['line']}\n";
	}
});

$tmp = sys_get_temp_dir().'/xiuno_rb_'.getmypid().'/';
is_dir($tmp) || mkdir($tmp, 0777, TRUE);
$conf = array('db'=>array(), 'cache'=>array('enable'=>false), 'tmp_path'=>$tmp, 'log_path'=>$tmp, 'timezone'=>'Asia/Shanghai');
include $root.'/xiunophp/xiunophp.php';
include $root.'/model/plugin.func.php'; // 与 index.php 一致，先定义 plugin_include()

$min = $tmp.'model.min.php';

// 1. 首次生成
include $root.'/model.inc.php';
ck('合并文件生成', is_file($min) && filesize($min) > 1000);
ck('关键函数加载', function_exists('user_password_hash') && function_exists('thread_find_by_tids') && function_exists('attach_find_by_pid'));

// 2. 源码更新触发重建：把合并文件时间回退，用子进程重新加载（避免本进程函数重复声明）
clearstatcache(TRUE, $min);
touch($min, time()-86400*365);
clearstatcache(TRUE, $min);
// 清除节流标记，确保子进程按源文件 mtime 判定重建
is_file($min.'.check') AND unlink($min.'.check');

$code = 'define("DEBUG",0);define("APP_PATH",'.var_export($root.'/', TRUE).');'
	.'$conf=array("db"=>array(),"cache"=>array("enable"=>false),"tmp_path"=>'.var_export($tmp, TRUE).',"log_path"=>'.var_export($tmp, TRUE).',"timezone"=>"Asia/Shanghai");'
	.'include '.var_export($root.'/xiunophp/xiunophp.php', TRUE).';'
	.'include '.var_export($root.'/model/plugin.func.php', TRUE).';'
	.'include '.var_export($root.'/model.inc.php', TRUE).';'
	.'echo (is_file('.var_export($min, TRUE).') && filesize('.var_export($min, TRUE).')>1000) ? "ok" : "no";';

$extdir = dirname(PHP_BINARY).DIRECTORY_SEPARATOR.'ext';
$extfile = PHP_OS_FAMILY === 'Windows' ? 'php_pdo_sqlite.dll' : 'pdo_sqlite.so';
$cmd = array(
	PHP_BINARY,
	'-d', 'extension_dir='.$extdir,
	'-d', 'extension='.$extfile,
	'-r', $code,
);
$desc = array(0=>array('pipe','r'), 1=>array('pipe','w'), 2=>array('pipe','w'));
$proc = proc_open($cmd, $desc, $pipes);
$out = '';
if(is_resource($proc)) {
	fclose($pipes[0]);
	$out = stream_get_contents($pipes[1]); fclose($pipes[1]);
	stream_get_contents($pipes[2]); fclose($pipes[2]);
	proc_close($proc);
}
ck('源码更新触发重建', trim($out) === 'ok');

test_finish();
