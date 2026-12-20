<?php

/*
 * 一键运行全部测试： php test/run.php
 *
 * - 使用「运行本脚本的 PHP 二进制」及其同目录 ext/，无需手工配置 ini。
 * - 每个测试在独立子进程运行（各测试的 DEBUG 常量不同，必须隔离）。
 * - 以 exit code 汇总：全部通过返回 0，任一失败返回 1。
 */

if(PHP_SAPI !== 'cli') exit('CLI only.');

$php = PHP_BINARY;
$ext = dirname($php).DIRECTORY_SEPARATOR.'ext';

// -n 忽略系统 ini，仅加载项目所需扩展 + 最高错误级别
$opts = array(
	'-n',
	'-d', 'extension_dir='.$ext,
	'-d', 'extension=php_pdo_sqlite.dll',
	'-d', 'extension=php_curl.dll',
	'-d', 'extension=php_openssl.dll',
	'-d', 'extension=php_mbstring.dll',
	'-d', 'extension=php_gd.dll',
	'-d', 'extension=php_fileinfo.dll',
	'-d', 'extension=php_zip.dll',
	'-d', 'error_reporting=-1',
	'-d', 'display_errors=1',
	'-d', 'log_errors=0',
	'-d', 'date.timezone=Asia/Shanghai',
);

$tests = array(
	'smoke_test.php'     => '冒烟测试',
	'load_test.php'      => '加载期弃用检测',
	'regression_test.php'=> '行为回归测试',
	'rebuild_test.php'   => '生产模式合并测试',
	'compat_test.php'    => '官方写法收敛测试',
	'sqlite_test.php'    => 'SQLite 集成测试',
);

$failed = 0;
foreach($tests as $file => $name) {
	echo "\n========== $name ($file) ==========\n";
	$cmd = array_merge(array($php), $opts, array(__DIR__.DIRECTORY_SEPARATOR.$file));
	$desc = array(0=>array('pipe','r'), 1=>array('pipe','w'), 2=>array('pipe','w'));
	$proc = proc_open($cmd, $desc, $pipes);
	if(!is_resource($proc)) {
		echo "无法启动子进程\n";
		$failed++;
		continue;
	}
	fclose($pipes[0]);
	$out = stream_get_contents($pipes[1]); fclose($pipes[1]);
	$err = stream_get_contents($pipes[2]); fclose($pipes[2]);
	$code = proc_close($proc);
	echo $out;
	if($err !== '') echo $err;
	if($code !== 0) {
		$failed++;
		echo ">>> $name 失败 (exit=$code)\n";
	}
}

echo "\n========================================\n";
echo count($tests)." 个测试套件，失败 $failed 个\n";
exit($failed ? 1 : 0);
