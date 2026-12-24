<?php

!defined('DEBUG') AND exit('Access Denied.');

include plugin_include(APP_PATH.'model/modlog.func.php');

$action = param(1);

user_login_check();

// hook mod_start.php

if($action == 'top') {
	
	if($method == 'GET') {
		
		include plugin_include(APP_PATH.'view/htm/mod_top.htm');
		
	} elseif($method == 'POST') {
		
		$top = param('top', '');
		!in_array($top, array('0', '1', '3'), TRUE) AND message(-1, lang('unauthorized_access'));
		$top = intval($top);
		$top == 3 && ($gid != 1 && $gid != 2) AND message(-1, lang('unauthorized_access'));
		
		$tidarr = param('tidarr', array());
		empty($tidarr) AND message(-1, lang('please_choose_thread'));
		$threadlist = thread_find_by_tids($tidarr);
		empty($threadlist) AND message(-1, lang('thread_not_exists'));
			
		// hook mod_top_start.php
		
		$failed = FALSE;
		foreach($threadlist as $tid=>$thread) {
			$fid = $thread['fid'];
			if(!forum_access_mod($fid, $gid, 'allowtop')) {
				$failed = TRUE;
				continue;
			}
			if(thread_top_change($tid, $top) === FALSE) {
				$failed = TRUE;
				continue;
			}
			// hook mod_top_log_create_before.php
			modlog_create_thread('top', $thread);
		}
		
		// hook mod_top_end.php
		
		$failed AND message(-1, lang('update_failed'));
		message(0, lang('set_completely'));
	} else {
		message(-1, lang('method_error'));
	}

} elseif($action == 'close') {
		
	if($method == 'GET') {
		
		include plugin_include(APP_PATH.'view/htm/mod_close.htm');
		
	} elseif($method == 'POST') {
		
		$close = param('close', '');
		!in_array($close, array('0', '1'), TRUE) AND message(-1, lang('unauthorized_access'));
		$close = intval($close);
		
		$tidarr = param('tidarr', array());
		empty($tidarr) AND message(-1, lang('please_choose_thread'));
		$threadlist = thread_find_by_tids($tidarr);
		empty($threadlist) AND message(-1, lang('thread_not_exists'));
			
		// hook mod_close_start.php
		
		$failed = FALSE;
		foreach($threadlist as $tid=>$thread) {
			$fid = $thread['fid'];
			// 关闭权限统一由 forum_access_close() 定义（当前沿用 allowtop）
			if(!forum_access_close($fid, $gid)) {
				$failed = TRUE;
				continue;
			}
			if(thread_update($tid, array('closed'=>$close)) === FALSE) {
				$failed = TRUE;
				continue;
			}
			// hook mod_close_log_create_before.php
			modlog_create_thread('close', $thread);
		}
		
		// hook mod_close_end.php
		
		$failed AND message(-1, lang('update_failed'));
		message(0, lang('set_completely'));
	} else {
		message(-1, lang('method_error'));
	}
	
} elseif($action == 'delete') {
	
	if($method == 'GET') {
		
		include plugin_include(APP_PATH.'view/htm/mod_delete.htm');
		
	} elseif($method == 'POST') {
		
		$tidarr = param('tidarr', array());
		empty($tidarr) AND message(-1, lang('please_choose_thread'));
		
		$threadlist = thread_find_by_tids($tidarr);
		empty($threadlist) AND message(-1, lang('thread_not_exists'));
		
		// hook mod_delete_start.php
		
		$failed = FALSE;
		foreach($threadlist as $tid=>$thread) {
			$fid = $thread['fid'];
			if(!forum_access_mod($fid, $gid, 'allowdelete')) {
				$failed = TRUE;
				continue;
			}
			if(thread_delete($tid) === FALSE) {
				$failed = TRUE;
				continue;
			}
			// hook mod_delete_log_create_before.php
			modlog_create_thread('delete', $thread);
		}
		
		// hook mod_delete_end.php
		
		$failed AND message(-1, lang('delete_failed'));
		message(0, lang('delete_completely'));
	} else {
		message(-1, lang('method_error'));
	}
	
	
} elseif($action == 'move') {

	if($method == 'GET') {
		
		include plugin_include(APP_PATH.'view/htm/mod_move.htm');
		
	} elseif($method == 'POST') {
		
		$tidarr = param('tidarr', array());
		empty($tidarr) AND message(-1, lang('please_choose_thread'));
		$threadlist = thread_find_by_tids($tidarr);
		empty($threadlist) AND message(-1, lang('thread_not_exists'));
			
		$newfid = intval(param('newfid', 0));
		!forum_read($newfid) AND message(-1, lang('forum_not_exists'));
		
		// hook mod_move_start.php
		
		$failed = FALSE;
		foreach($threadlist as $tid=>$thread) {
			$fid = $thread['fid'];
			if(!forum_access_mod($fid, $gid, 'allowmove')) {
				$failed = TRUE;
				continue;
			}
			if($fid == $newfid) continue;
			if(thread_update($tid, array('fid'=>$newfid)) === FALSE) {
				$failed = TRUE;
				continue;
			}
			// hook mod_move_log_create_before.php
			modlog_create_thread('move', $thread);
		}
		
		// 清理下缓存
		forum_list_cache_delete();
		
		// hook mod_move_end.php
		
		$failed AND message(-1, lang('update_failed'));
		message(0, lang('move_completely'));
		
	} else {
		message(-1, lang('method_error'));
	}
	
} elseif($action == 'deleteuser') {
	
	$_uid = intval(param(2, 0));
	
	$method != 'POST' AND message(-1, lang('method_error'));
	
	empty($group['allowdeleteuser']) AND message(-1, lang('insufficient_delete_user_privilege'));
	
	$u = user_read($_uid);
	empty($u) AND message(-1, lang('user_not_exists_or_deleted'));
	
	$u['gid'] < 6 AND message(-1, lang('cant_delete_admin_group'));
	
	// hook mod_delete_user_start.php
	
	$r = user_delete($_uid);
	$r === FALSE AND message(-1, lang('delete_failed'));

	// hook mod_delete_user_end.php
	
	message(0, lang('delete_successfully'));
} else {
	message(-1, lang('method_error'));
}

// hook mod_end.php

?>