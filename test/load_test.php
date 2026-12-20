<?php

// 加载期弃用检测：真实入口初始化框架 + 加载全部 model，捕获任何 E_DEPRECATED/WARNING
if(PHP_SAPI !== 'cli') exit('CLI only.');
include __DIR__.'/bootstrap.php';

$conf = array(
	'db' => array('type' => 'pdo_sqlite', 'pdo_sqlite' => array('master' => array('host'=>':memory:', 'tablepre'=>'bbs_'), 'slaves'=>array())),
	'cache' => array('enable' => false, 'type' => 'db', 'db' => array('cachepre'=>'bbs_')),
	'tmp_path' => sys_get_temp_dir().'/', 'log_path' => sys_get_temp_dir().'/',
	'timezone' => 'Asia/Shanghai',
);

// 阶段1：真实加载框架层（xiunophp.php 内 error_handle 会把 deprecation 直接输出）
ob_start();
include $root.'/xiunophp/xiunophp.php';
$frameworkOutput = ob_get_clean();
ck('框架层无告警', $frameworkOutput === '');
if($frameworkOutput !== '') echo "  $frameworkOutput\n";

// 阶段2：严格收集器加载全部 model
$issues = array();
set_error_handler(function($no, $str, $file, $line) use (&$issues, $root) {
	$issues[] = array($no, $str, str_replace($root, '', $file), $line);
	return true;
});
error_reporting(E_ALL);
$loaded = 0;
foreach(glob($root.'/model/*.php') as $f) {
	if(basename($f) === 'plugin_compile.func.php') continue; // 由 plugin.func.php require_once
	include $f;
	$loaded++;
}
restore_error_handler();

ck('全部 model 加载无告警', empty($issues));
$labels = array(E_DEPRECATED=>'DEPRECATED', E_USER_DEPRECATED=>'USER_DEPRECATED', E_WARNING=>'WARNING', E_NOTICE=>'NOTICE');
foreach($issues as $i) {
	$label = $labels[$i[0]] ?? ('ERR'.$i[0]);
	echo "  [$label] {$i[2]}:{$i[3]}  {$i[1]}\n";
}
echo "  (加载 model $loaded 个)\n";

test_finish();
