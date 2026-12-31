<?php

/*
 * 一键运行全部测试：php test/run.php
 *
 * - 使用运行本脚本的 PHP 二进制及其同目录 ext/，无需手工配置 ini。
 * - 各测试在独立子进程中运行（DEBUG 常量不同，必须隔离）。
 * - 以退出码汇总：全部通过返回 0，任一失败返回 1。
 * - 压力测试与写基准较慢，不纳入默认套件，需单独运行 test/stress_test.php、test/bench_sqlite.php。
 */

if(PHP_SAPI !== 'cli') exit('CLI only.');

$php = PHP_BINARY;
$ext = dirname($php).DIRECTORY_SEPARATOR.'ext';

// 临时目录：系统临时目录不可写时回退到项目 tmp。部分受限沙箱/低完整性环境里
// 系统临时目录不可写而工作区可写，测试若直接用 sys_get_temp_dir() 会全部误报失败。
function run_tmp_dir(): string {
	$candidates = array(sys_get_temp_dir(), dirname(__DIR__).DIRECTORY_SEPARATOR.'tmp');
	foreach($candidates as $dir) {
		$dir = rtrim($dir, '/\\').DIRECTORY_SEPARATOR;
		is_dir($dir) || mkdir($dir, 0777, TRUE);
		$probe = $dir.'xiuno_tmp_probe_'.bin2hex(random_bytes(4));
		set_error_handler(function() { return TRUE; });
		$ok = touch($probe) && is_file($probe);
		restore_error_handler();
		if($ok) {
			unlink($probe);
			return $dir;
		}
	}
	return rtrim(sys_get_temp_dir(), '/\\').DIRECTORY_SEPARATOR;
}

// -n 忽略系统 ini，仅加载项目所需扩展并开启最高错误级别（按平台拼接扩展文件名）
$is_win = PHP_OS_FAMILY === 'Windows';
$exts = array('pdo_sqlite', 'curl', 'openssl', 'mbstring', 'gd', 'fileinfo', 'sodium');
$opts = array('-n', '-d', 'extension_dir='.$ext);
foreach($exts as $name) {
	$file = $is_win ? 'php_'.$name.'.dll' : $name.'.so';
	if(is_file($ext.DIRECTORY_SEPARATOR.$file)) {
		$opts[] = '-d';
		$opts[] = 'extension='.$file;
	}
}
$opts = array_merge($opts, array(
	'-d', 'error_reporting=-1',
	'-d', 'display_errors=1',
	'-d', 'log_errors=0',
	'-d', 'date.timezone=Asia/Shanghai',
	'-d', 'sys_temp_dir='.run_tmp_dir(),
));

$tests = array(
	'smoke_test.php'     => '冒烟测试',
	'load_test.php'      => '加载期弃用检测',
	'regression_test.php'=> '行为回归测试',
	'rebuild_test.php'   => '生产模式合并测试',
	'compat_test.php'    => '官方写法收敛测试',
	'sqlite_test.php'    => 'SQLite 集成测试',
	'branch_test.php'    => '分支覆盖测试',
 	'function_coverage_test.php' => '函数级覆盖测试',
	'security_test.php'  => '安全与边界测试',
	'fuzz_test.php'      => '模糊测试',
	'fuzz_db_test.php'   => '分页模糊测试',
	'fuzz_model_test.php'=> '模型写路径模糊测试',
	'session_concurrency_test.php' => '会话并发测试',
	'runtime_concurrency_test.php' => 'runtime 并发测试',
 	'queue_concurrency_test.php' => '队列并发测试',
	'http_e2e_test.php'  => '安装与发帖 HTTP 集成测试',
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
