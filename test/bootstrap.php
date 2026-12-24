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

// 测试公共工具：递归复制目录与提取 CSRF Token
function test_copy_tree(string $src, string $dst): void {
	if(!is_dir($dst)) mkdir($dst, 0777, TRUE);
	foreach(scandir($src) as $item) {
		if($item === '.' || $item === '..') continue;
		$s = $src.'/'.$item;
		$d = $dst.'/'.$item;
		if(is_dir($s)) test_copy_tree($s, $d);
		else copy($s, $d);
	}
}
function test_csrf_token(string $html, string $name = 'token'): string {
	if($name === 'token' && preg_match('/name="_token" value="([a-f0-9]{64})"/', $html, $m)) return $m[1];
	if(preg_match('/var csrf_token = "([a-f0-9]{64})"/', $html, $m)) return $m[1];
	return '';
}
