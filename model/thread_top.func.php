<?php

// hook model_thread_top_start.php

// 请求级置顶映射快照，避免同请求多次读取缓存；置顶变更时由 thread_top_cache_delete() 清空
$g_thread_top_map = NULL;

// 置顶主题：top=0 为取消置顶，需删除 thread_top 记录，避免残留 top=0 的无效行
function thread_top_change($tid, $top = 0) {
	// hook model_thread_top_change_start.php
	$thread = thread__read($tid);
	if(empty($thread)) return FALSE;
	$top = intval($top);
	if(db_begin() === FALSE) return FALSE;
	if($top == 0) {
		$r = thread_top_delete($tid);
	} else {
		$r = db_replace('thread_top', array('fid'=>$thread['fid'], 'tid'=>$thread['tid'], 'top'=>$top));
	}
	if($r === FALSE) return model_tx_rollback();
	if($top != $thread['top'] && thread__update($tid, array('top'=>$top)) === FALSE) return model_tx_rollback();
	if(model_tx_commit() === FALSE) return FALSE;
	thread_top_cache_delete();
	// hook model_thread_top_change_end.php
	return $r;
}

function thread_top_delete($tid) {
	// hook model_thread_top_delete_start.php
	$r = db_delete('thread_top', array('tid'=>$tid));
	$r !== FALSE AND thread_top_cache_delete();
	// hook model_thread_top_delete_end.php
	return $r;
}

// 清理全部置顶映射缓存（任何置顶变更一次性失效）
function thread_top_cache_delete() {
	global $g_thread_top_map;
	$g_thread_top_map = NULL;
	return cache_delete('thread_top_map');
}

// 全部置顶映射：key 0 为全站置顶(top=3)，其余 key 为版块 fid(top=1)；一次查询构建后缓存 60 秒
function thread_top_map() {
	global $g_thread_top_map;
	if(is_array($g_thread_top_map)) return $g_thread_top_map;
	$map = cache_get('thread_top_map');
	if($map !== NULL && $map !== FALSE) return $g_thread_top_map = (is_array($map) ? $map : array());
	$rows = db_find('thread_top', array('top'=>array(1, 3)), array('tid'=>-1), 1, 5000, 'tid');
	$grouped = $tids = array();
	foreach((array)$rows as $row) {
		$fid = intval($row['top']) === 3 ? 0 : intval($row['fid']);
		if(isset($grouped[$fid]) && count($grouped[$fid]) >= 100) continue;
		$grouped[$fid][] = intval($row['tid']);
		$tids[] = intval($row['tid']);
	}
	$threadlist = $tids ? thread_find_by_tids(array_values(array_unique($tids))) : array();
	$map = array();
	foreach($grouped as $fid=>$group_tids) {
		$list = array();
		foreach($group_tids as $tid) isset($threadlist[$tid]) AND $list[$tid] = $threadlist[$tid];
		$map[$fid] = $list;
	}
	cache_set('thread_top_map', $map, 60);
	$g_thread_top_map = $map;
	return $map;
}

function thread_top_find($fid = 0) {
	// hook model_thread_top_find_start.php
	$map = thread_top_map();
	// hook model_thread_top_find_end.php
	return $map[intval($fid)] ?? array();
}

function thread_top_update_by_tid($tid, $newfid) {
	// hook model_thread_top_update_by_tid_start.php
	$r = db_update('thread_top', array('tid'=>$tid), array('fid'=>$newfid));
	$r !== FALSE AND thread_top_cache_delete();
	// hook model_thread_top_update_by_tid_end.php
	return $r;
}
