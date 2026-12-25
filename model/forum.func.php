<?php

// hook model_forum_start.php

// ------------> 最原生的 CURD，无关联其他数据。

function forum__create($arr) {
	// hook model_forum__create_start.php
	$r = db_insert('forum', $arr);
	// hook model_forum__create_end.php
	return $r;
}

function forum__update($fid, $arr) {
	// hook model_forum__update_start.php
	$r = db_update('forum', array('fid'=>$fid), $arr);
	// hook model_forum__update_end.php
	return $r;
}

function forum__read($fid) {
	// hook model_forum__read_start.php
	$forum = db_find_one('forum', array('fid'=>$fid));
	// hook model_forum__read_end.php
	return $forum;
}

function forum__delete($fid) {
	// hook model_forum__delete_start.php
	$r = db_delete('forum', array('fid'=>$fid));
	// hook model_forum__delete_end.php
	return $r;
}

function forum__find($cond = array(), $orderby = array(), $page = 1, $pagesize = 1000) {
	// hook model_forum__find_start.php
	$forumlist = db_find('forum', $cond, $orderby, $page, $pagesize, 'fid');
	// hook model_forum__find_end.php
	return $forumlist;
}

// ------------> 关联 CURD，主要是强相关的数据，比如缓存。

function forum_create($arr) {
	// hook model_forum_create_start.php
	$r = forum__create($arr);
	forum_list_cache_delete();
	// hook model_forum_create_end.php
	return $r;
}

function forum_update($fid, $arr) {
	// hook model_forum_update_start.php
	$r = forum__update($fid, $arr);
	forum_list_cache_delete();
	// hook model_forum_update_end.php
	return $r;
}

function forum_read($fid) {
	// hook model_forum_read_start.php
	global $conf, $forumlist;
	if(!empty($conf['cache']['enable'])) {
		// 缓存开启时正常请求已在 index.inc.php 初始化 $forumlist；孤立/CLI 调用按需加载
		!is_array($forumlist) AND forum_list_cache();
		$forum = empty($forumlist[$fid]) ? array() : $forumlist[$fid];
		// hook model_forum_read_end.php
		return $forum;
	}
	$forum = forum__read($fid);
	forum_format($forum);
	// hook model_forum_read_end.php
	return $forum;
}

// 关联数据删除
function forum_delete($fid) {
	global $conf;
	// hook model_forum_delete_start.php
	if(db_begin() === FALSE) return FALSE;
	$snapshot = runtime_snapshot();
	$ok = TRUE;
	$cond = array('fid'=>$fid);
	while(TRUE) {
		$threadlist = db_find('thread', $cond, array(), 1, 500, '', array('tid'));
		if($threadlist === FALSE) {
			$ok = FALSE;
			break;
		}
		if(empty($threadlist)) break;
		foreach($threadlist as $thread) {
			if(thread_delete($thread['tid']) === FALSE) {
				$ok = FALSE;
				break 2;
			}
		}
	}
	$r = FALSE;
	if($ok) {
		$r = forum__delete($fid);
		if($r !== FALSE) {
			$access_r = forum_access_delete_by_fid($fid);
			if($access_r === FALSE) $ok = FALSE;
		} else {
			$ok = FALSE;
		}
	}
	if(!$ok) return model_tx_rollback($snapshot, TRUE);
	if(model_tx_commit($snapshot, TRUE) === FALSE) return FALSE;
	if(!empty($conf['upload_path'])) {
		$iconfile = $conf['upload_path'].'forum/'.intval($fid).'.png';
		is_file($iconfile) AND xn_unlink($iconfile);
	}
	forum_list_cache_delete();
	runtime_save();
	// hook model_forum_delete_end.php
	return $r;
}

function forum_find($cond = array(), $orderby = array('rank'=>-1), $page = 1, $pagesize = 1000) {
	// hook model_forum_find_start.php
	$forumlist = forum__find($cond, $orderby, $page, $pagesize);
	if($forumlist) foreach ($forumlist as &$forum) forum_format($forum);
	unset($forum);
	// hook model_forum_find_end.php
	return $forumlist;
}

// ------------> 其他方法

function forum_format(&$forum) {
	global $conf;
	if(empty($forum)) return;
	// hook model_forum_format_start.php
	$forum['icon_url'] = $forum['icon'] ? $conf['upload_url'].'forum/'.$forum['fid'].'.png?'.$forum['icon'] : ($conf['view_url'] ?? 'view/').'img/forum.png';
	$forum['accesslist'] = $forum['accesson'] ? forum_access_find_by_fid($forum['fid']) : array();
	$forum['modlist'] = array();
	if($forum['moduids']) {
		$modlist = user_find_by_uids($forum['moduids']);
		foreach($modlist as &$mod) $mod = user_safe_info($mod);
		unset($mod);
		$forum['modlist'] = $modlist;
	}
	// hook model_forum_format_end.php
}

function forum_maxid() {
	// hook model_forum_maxid_start.php
	$n = db_maxid('forum', 'fid');
	// hook model_forum_maxid_end.php
	return $n;
}

function forum_list_cache() {
	global $forumlist;
	$forumlist = cache_get('forumlist');
	// hook model_forum_list_cache_start.php
	if($forumlist === NULL || $forumlist === FALSE) {
		$forumlist = forum_find();
		cache_set('forumlist', $forumlist, 60);
	}
	// hook model_forum_list_cache_end.php
	return $forumlist;
}

function forum_list_cache_delete() {
	// hook model_forum_list_cache_delete_start.php
	cache_delete('forumlist');
	// hook model_forum_list_cache_delete_end.php
}

// 删除当天内容时递减全站今日统计，返回是否需要同步递减版块今日统计
function forum_today_dec($create_date, $key) {
	global $time;
	if($create_date < strtotime('today', $time)) return FALSE;
	runtime_get($key) > 0 AND runtime_set($key.'-', 1);
	return TRUE;
}

// 对 $forumlist 权限过滤，查看权限没有，则隐藏
function forum_list_access_filter($forumlist, $gid, $allow = 'allowread') {
	global $grouplist;
	if(empty($forumlist)) return array();
	if($gid == 1) return $forumlist;
	$group = $grouplist[$gid] ?? array();
	$forumlist_filter = $forumlist;
	// hook model_forum_list_access_filter_start.php
	foreach($forumlist_filter as $fid=>$forum) {
		if(forum_access_check($forum, $group, $gid, $allow)) {
			unset($forumlist_filter[$fid]['accesslist']);
		} else {
			unset($forumlist_filter[$fid]);
		}
	}
	// hook model_forum_list_access_filter_end.php
	return $forumlist_filter;
}
