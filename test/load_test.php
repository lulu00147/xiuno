<?php

// 加载期告警检测：按真实入口加载框架与全部模型，捕获任何弃用或警告信息
if(PHP_SAPI !== 'cli') exit('CLI only.');
include __DIR__.'/bootstrap.php';

$conf = array(
	'db' => array('type' => 'pdo_sqlite', 'pdo_sqlite' => array('master' => array('host'=>':memory:', 'tablepre'=>'bbs_'))),
	'cache' => array('enable' => false, 'type' => 'db', 'db' => array('cachepre'=>'bbs_')),
	'tmp_path' => sys_get_temp_dir().'/', 'log_path' => sys_get_temp_dir().'/',
	'timezone' => 'Asia/Shanghai',
);

// 第一阶段：加载框架层（error_handle 会直接输出弃用告警）
ob_start();
include $root.'/xiunophp/xiunophp.php';
$frameworkOutput = ob_get_clean();
ck('框架层无告警', $frameworkOutput === '');
if($frameworkOutput !== '') echo "  $frameworkOutput\n";

// 第二阶段：用严格错误收集器加载全部模型
$issues = array();
set_error_handler(function($no, $str, $file, $line) use (&$issues, $root) {
	$issues[] = array($no, $str, str_replace($root, '', $file), $line);
	return true;
});
error_reporting(E_ALL);
$loaded = 0;
foreach(glob($root.'/model/*.php') as $f) {
	if(basename($f) === 'plugin_compile.func.php') continue; // 由 plugin.func.php require_once 引入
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
