<?php

// hook model_runtime_start.php

// 上次落库的 runtime 快照：仅当数据变化时才写入，避免每个 GET 请求都 REPLACE 一次缓存表
$g_runtime_saved = NULL;
// 自上次落库以来的操作：增量键记 delta，绝对赋值键记 set（供并发原子合并区分）
$g_runtime_ops = array();

function runtime_init() {
	// hook model_runtime_init_start.php
	global $runtime, $g_runtime_saved, $time;
	$runtime = cache_get('runtime'); // 实时运行的数据，初始化！
	if($runtime === NULL || !isset($runtime['users'])) {
		$runtime = array();
		$runtime['users'] = user_count();
		$runtime['posts'] = post_count();
		$runtime['threads'] = thread_count();
		$runtime['posts'] -= $runtime['threads']; // 减去首帖
		// 缓存缺失/被清理时按数据库重建今日统计，避免清缓存把今日发帖/注册显示清零
		$todaystart = strtotime('today', $time ?: time());
		$runtime['todayusers'] = user_count(array('create_date'=>array('>='=>$todaystart)));
		$runtime['todayposts'] = post_count(array('isfirst'=>0, 'create_date'=>array('>='=>$todaystart)));
		$runtime['todaythreads'] = thread_count(array('create_date'=>array('>='=>$todaystart)));
		$runtime['onlines'] = max(1, online_count());
		// 缓存被清理后不能把 cron 时间戳当 0：每日任务会误判跨天，立刻把今日统计与版块今日计数清零
		$runtime['cron_1_last_date'] = $time ?: time();
		$runtime['cron_2_last_date'] = $todaystart;
		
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
	global $runtime, $g_runtime_ops;
	$op = substr($k, -1);
	if($op == '+' || $op == '-') {
		$k = substr($k, 0, -1);
		$d = $op == '+' ? (int)$v : -(int)$v;
		!isset($runtime[$k]) AND $runtime[$k] = 0;
		$runtime[$k] += $d;
		$g_runtime_ops[$k]['delta'] = ($g_runtime_ops[$k]['delta'] ?? 0) + $d;
		$g_runtime_ops[$k]['set'] = $g_runtime_ops[$k]['set'] ?? NULL;
	} else {
		$runtime[$k] = $v;
		$g_runtime_ops[$k] = array('set'=>$v, 'delta'=>0);
	}
	return TRUE;
}

function runtime_save() {
	// hook model_runtime_save_start.php
	global $runtime, $g_runtime_saved, $g_runtime_ops, $db;
	if(!is_array($runtime) || ($runtime === $g_runtime_saved && !$g_runtime_ops)) return;
	if(is_object($db) && !empty($db->tx_depth)) return;

	// 计数缓存必须原子合并：整段 JSON 覆盖写在多进程并发下会丢失其他进程的增量
	// 记账区分「纯增量」与「绝对赋值」（如每日归零），前者合并 delta，后者写绝对值
	$ok = FALSE;
	$c = cache_instance();
	$counters = array('users', 'posts', 'threads', 'todayusers', 'todayposts', 'todaythreads');
	$mergeable = $c && method_exists($c, 'merge_json') && is_array($g_runtime_saved) && !array_diff_key($g_runtime_saved, $runtime);
	if($mergeable) {
		$deltas = $sets = array();
		$fallback = FALSE;
		foreach($g_runtime_ops as $k=>$o) {
			if(!isset($runtime[$k])) { $fallback = TRUE; continue; }
			$cur = $runtime[$k];
			if(($o['set'] ?? NULL) !== NULL) {
				if($cur === ($g_runtime_saved[$k] ?? NULL)) continue;
				if(is_scalar($cur) && preg_match('#^\w+$#', $k)) {
					$sets[$k] = $cur;
				} else {
					$fallback = TRUE;
				}
			} elseif(!empty($o['delta']) && in_array($k, $counters, TRUE)) {
				$deltas[$k] = $o['delta'];
			} elseif(!empty($o['delta'])) {
				is_scalar($cur) && preg_match('#^\w+$#', $k) ? $sets[$k] = $cur : $fallback = TRUE;
			}
		}
		// 未经 runtime_set 的直接赋值（如 $runtime['onlines']=...）按绝对值写入
		foreach($runtime as $k=>$v) {
			if(isset($g_runtime_ops[$k])) continue;
			if($v === ($g_runtime_saved[$k] ?? NULL)) continue;
			is_scalar($v) && preg_match('#^\w+$#', $k) ? $sets[$k] = $v : $fallback = TRUE;
		}
		if($fallback) {
			$ok = cache_set('runtime', $runtime);
		} elseif($deltas || $sets) {
			$r = $c->merge_json(cache_key('runtime', $c), $deltas, $sets, $runtime);
			// NULL 表示库不支持 JSON1，退回整段写入
			$ok = $r === NULL ? cache_set('runtime', $runtime) : $r;
		} else {
			$ok = TRUE;
		}
	} else {
		$ok = cache_set('runtime', $runtime);
	}
	if($ok !== FALSE) {
		$g_runtime_saved = $runtime;
		$g_runtime_ops = array();
	}
	
	// hook model_runtime_save_end.php
}

// 保存 runtime 内存与已落库快照，供事务回滚时恢复
function runtime_snapshot() {
	global $runtime, $g_runtime_saved, $g_runtime_ops;
	return array($runtime, $g_runtime_saved, $g_runtime_ops);
}

function runtime_restore($snapshot) {
	global $runtime, $g_runtime_saved, $g_runtime_ops;
	$runtime = $snapshot[0];
	$g_runtime_saved = $snapshot[1];
	$g_runtime_ops = $snapshot[2] ?? array();
}

register_shutdown_function('runtime_save');

// hook model_runtime_end.php

?>