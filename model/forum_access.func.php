<?php

// hook model_forum_access_start.php

function forum_access__create($arr) {
	// hook model_forum_access__create_start.php
	$r = db_insert('forum_access', $arr);
	// hook model_forum_access__create_end.php
	return $r;
}

function forum_access__update($fid, $gid, $arr) {
	// hook model_forum_access__update_start.php
	$r = db_update('forum_access', array('fid'=>$fid, 'gid'=>$gid), $arr);
	// hook model_forum_access__update_end.php
	return $r;
}

function forum_access__read($fid, $gid) {
	// hook model_forum_access__read_start.php
	$access = db_find_one('forum_access', array('fid'=>$fid, 'gid'=>$gid));
	// hook model_forum_access__read_end.php
	return $access;
}

function forum_access__delete($fid, $gid) {
	// hook model_forum_access__delete_start.php
	$r = db_delete('forum_access', array('fid'=>$fid, 'gid'=>$gid));
	// hook model_forum_access__delete_end.php
	return $r;
}

function forum_access_create($arr) {
	// hook model_forum_access_create_start.php
	$r = forum_access__create($arr);
	// hook model_forum_access_create_end.php
	return $r;
}

// 不存在，则创建一条
function forum_access_replace($fid, $gid, $arr) {
	// hook model_forum_access_replace_start.php
	$access = forum_access__read($fid, $gid);
	if(empty($access)) {
		$arr['fid'] = $fid;
		$arr['gid'] = $gid;
		$r = forum_access__create($arr);
	} else {
		$r = forum_access__update($fid, $gid, $arr);
	}
	// hook model_forum_access_replace_end.php
	return $r;
}

// 根据 gid 补充 forum_access
function forum_access_padding($gid, $fill = FALSE) {
	// hook model_forum_access_padding_start.php
	$forumlist = forum_list_cache();
	$ok = TRUE;
	foreach($forumlist as $fid=>$forum) {
		if(!$forum['accesson']) continue;
		if($fill) {
			if(empty(forum_access__read($fid, $gid)) && forum_access_create(array('fid'=>$fid, 'gid'=>$gid)) === FALSE) $ok = FALSE;
		} else {
			if(forum_access_delete($fid, $gid) === FALSE) $ok = FALSE;
		}
	}
	// hook model_forum_access_padding_end.php
	return $ok;
}

function forum_access_delete($fid, $gid) {
	// hook model_forum_access_delete_start.php
	$r = forum_access__delete($fid, $gid);
	// hook model_forum_access_delete_end.php
	return $r;
}

function forum_access_delete_by_fid($fid) {
	// hook model_forum_access_delete_by_fid_start.php
	$r = db_delete('forum_access', array('fid'=>$fid));
	// hook model_forum_access_delete_by_fid_end.php
	return $r;
}

function forum_access_find_by_fid($fid) {
	// hook model_forum_access_find_by_fid_start.php
	$accesslist = db_find('forum_access', array('fid'=>$fid), array('gid'=>1), 1, 1000, 'gid');
	// hook model_forum_access_find_by_fid_end.php
	return $accesslist;
}

// 单版块权限判定（纯函数，不依赖全局状态）：开启 accesson 时以版块授权表为准，且组级权限不得为禁止
function forum_access_check($forum, $group, $gid, $access) {
	if($gid == 1) return TRUE;
	if(empty($forum['accesson'])) return !empty($group[$access]);
	return (!isset($group[$access]) || $group[$access]) && !empty($forum['accesslist'][$gid][$access]);
}

// 普通用户权限判断: allowread, allowthread, allowpost, allowattach, allowdown
function forum_access_user($fid, $gid, $access) {
	// hook model_forum_access_user_start.php
	global $grouplist, $forumlist;
	if(empty($forumlist[$fid])) return FALSE;
	$r = forum_access_check($forumlist[$fid], $grouplist[$gid] ?? array(), $gid, $access);
	// hook model_forum_access_user_end.php
	return $r;
}

// 版主权限判断: allowtop, allowmove, allowupdate, allowdelete, allowbanuser, allowviewip, allowdeleteuser
function forum_access_mod($fid, $gid, $access) {
	// hook model_forum_access_mod_start.php
	global $uid, $grouplist, $forumlist;
	static $result = array();
	$k = "$fid-$gid-$uid-$access";
	if(isset($result[$k])) return $result[$k];
	if($gid == 1 || $gid == 2) {
		$r = TRUE;
	} elseif($gid == 3 || $gid == 4 || $gid == 5) {
		$group = $grouplist[$gid] ?? array();
		$forum = $forumlist[$fid] ?? array();
		$r = !empty($group[$access]) && xn_in_list($uid, $forum['moduids'] ?? '');
	} else {
		$r = FALSE;
	}
	$result[$k] = $r;
	// hook model_forum_access_mod_end.php
	return $r;
}

// 关闭主题没有独立的 allowclose 字段，统一沿用版主置顶权限
function forum_access_close($fid, $gid) {
	return forum_access_mod($fid, $gid, 'allowtop');
}
