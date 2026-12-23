<?php

// hook model_runtime_start.php

// 上次落库的 runtime 快照：仅当数据变化时才写入，避免每个 GET 请求都 REPLACE 一次缓存表
$g_runtime_saved = NULL;

function runtime_init() {
	// hook model_runtime_init_start.php
	global $runtime, $g_runtime_saved;
	$runtime = cache_get('runtime'); // 实时运行的数据，初始化！
	if($runtime === NULL || !isset($runtime['users'])) {
		$runtime = array();
		$runtime['users'] = user_count();
		$runtime['posts'] = post_count();
		$runtime['threads'] = thread_count();
		$runtime['posts'] -= $runtime['threads']; // 减去首帖
		$runtime['todayusers'] = 0;
		$runtime['todayposts'] = 0;
		$runtime['todaythreads'] = 0;
		$runtime['onlines'] = max(1, online_count());
		$runtime['cron_1_last_date'] = 0;
		$runtime['cron_2_last_date'] = 0;
		
		cache_set('runtime', $runtime);
		
	}
	$g_runtime_saved = $runtime;
	// hook model_runtime_init_end.php
	return $runtime;
}

function runtime_get($k) {
	// hook model_runtime_get_start.php
	global $runtime;
	// hook model_runtime_get_end.php
	return array_value($runtime, $k, NULL);
}

function runtime_set($k, $v) {
	// hook model_runtime_set_start.php
	global $runtime;
	$op = substr($k, -1);
	if($op == '+' || $op == '-') {
		$k = substr($k, 0, -1);
		!isset($runtime[$k]) AND $runtime[$k] = 0;
		$v = $op == '+' ? ($runtime[$k] + $v) : ($runtime[$k] - $v);
	}
	
	$runtime[$k] = $v;
	return TRUE;
}

function runtime_save() {
	// hook model_runtime_save_start.php
	global $runtime, $g_runtime_saved, $db;
	if(!is_array($runtime) || $runtime === $g_runtime_saved) return;
	if(is_object($db) && !empty($db->tx_depth)) return;
	
	$r = cache_set('runtime', $runtime);
	$r !== FALSE AND $g_runtime_saved = $runtime;
	
	// hook model_runtime_save_end.php
}

// 保存 runtime 内存与已落库快照，供事务回滚时恢复
function runtime_snapshot() {
	global $runtime, $g_runtime_saved;
	return array($runtime, $g_runtime_saved);
}

function runtime_restore($snapshot) {
	global $runtime, $g_runtime_saved;
	$runtime = $snapshot[0];
	$g_runtime_saved = $snapshot[1];
}

register_shutdown_function('runtime_save');

// hook model_runtime_end.php

?>