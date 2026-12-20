<?php

/*
 * 测试公共初始化。需要 DEBUG=0 的测试须在引入本文件前自行 define('DEBUG', 0)。
 */
error_reporting(E_ALL);
ini_set('display_errors', '1');

!defined('APP_PATH') AND define('APP_PATH', dirname(__DIR__).'/');
!defined('XIUNOPHP_PATH') AND define('XIUNOPHP_PATH', APP_PATH.'xiunophp/');
$root = dirname(__DIR__);

$GLOBALS['test_failed'] = 0;
function ck(string $name, bool $ok): void {
	echo ($ok ? 'ok   ' : 'FAIL ').$name."\n";
	$ok OR $GLOBALS['test_failed']++;
}
function test_finish(): void {
	$failed = $GLOBALS['test_failed'];
	echo $failed ? "\n$failed 项失败\n" : "\n全部通过\n";
	exit($failed ? 1 : 0);
}
