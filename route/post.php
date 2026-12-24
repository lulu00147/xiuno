<?php

!defined('DEBUG') AND exit('Access Denied.');

$action = param(1);

user_login_check();

// hook post_start.php

if($action == 'create') {
	
	$tid = intval(param(2, 0));
		
	$thread = thread_read($tid);
	empty($thread) AND message(-1, lang('thread_not_exists'));
	
	$fid = $thread['fid'];
	
	$forum = forum_read($fid);
	empty($forum) AND message(-1, lang('forum_not_exists'));
	
	forum_access_user($fid, $gid, 'allowpost') OR message(-1, lang('user_group_insufficient_privilege'));
	
	!thread_can_reply($thread, $gid) AND message(-1, lang('thread_has_already_closed'));
	
	// hook post_get_post.php
	
	if($method == 'GET') {
		
		// hook post_get_start.php
		
		$quotepid = intval(param(4, 0));
		if($quotepid) {
			$quotepost = post__read($quotepid);
			(!$quotepost || $quotepost['tid'] != $tid) AND $quotepid = 0;
		}
		$header['title'] = lang('post_create');
		$header['mobile_title'] = lang('post_create');
		$header['mobile_link'] = url("thread-$tid");

		include plugin_include(APP_PATH.'view/htm/post.htm');
		
	} elseif($method == 'POST') {
		
		// hook post_post_start.php
		
		$message = param('message', '');
		empty($message) AND message('message', lang('please_input_message'));
		
		$doctype = intval(param('doctype', 0));
		($doctype < 0 || $doctype > 10) AND message(-1, lang('doc_type_not_supported'));
		xn_strlen($message) > 2028000 AND message('message', lang('message_too_long'));
		
		$quotepid = intval(param('quotepid', 0));
		$quotepost = post__read($quotepid);
		(!$quotepost || $quotepost['tid'] != $tid) AND $quotepid = 0;
		
		$post = array(
			'tid'=>$tid,
			'uid'=>$uid,
			'create_date'=>$time,
			'userip'=>$longip,
			'isfirst'=>0,
			'doctype'=>$doctype,
			'quotepid'=>$quotepid,
			'message'=>$message,
		);
		$pid = post_create($post, $fid, $gid);
		empty($pid) AND message(-1, lang('create_post_failed'));
		
		$post = post_read($pid);
		$post['floor'] = $thread['posts'] + 2;
		$postlist = array($post);
		
		$allowpost = forum_access_user($fid, $gid, 'allowpost');
		$allowupdate = forum_access_mod($fid, $gid, 'allowupdate');
		$allowdelete = forum_access_mod($fid, $gid, 'allowdelete');
		
		// hook post_post_end.php
		
		// 直接返回帖子的 html
		$return_html = param('return_html', 0);
		if($return_html) {
			$filelist = array();
			ob_start();
			include plugin_include(APP_PATH.'view/htm/post_list.inc.htm');
			$s = ob_get_clean();
						
			message(0, $s);
		} else {
			message(0, lang('create_post_sucessfully'));
		}
	
	} else {
		message(-1, lang('method_error'));
	}
	
} elseif($action == 'update') {

	$pid = intval(param(2, 0));
	$post = post_read($pid);
	empty($post) AND message(-1, lang('post_not_exists'));
	
	$tid = $post['tid'];
	$thread = thread_read($tid);
	empty($thread) AND message(-1, lang('thread_not_exists'));
	
	$fid = $thread['fid'];
	$forum = forum_read($fid);
	empty($forum) AND message(-1, lang('forum_not_exists'));
	
	$isfirst = $post['isfirst'];
	!forum_access_user($fid, $gid, 'allowpost') AND message(-1, lang('user_group_insufficient_privilege'));
	$allowupdate = forum_access_mod($fid, $gid, 'allowupdate');
	!$allowupdate AND !$post['allowupdate'] AND message(-1, lang('have_no_privilege_to_update'));
	!$allowupdate AND $thread['closed'] AND message(-1, lang('thread_has_already_closed'));
	
	// hook post_update_get_post.php
	
	if($method == 'GET') {
		
		// hook post_update_get_start.php
		
		$header['title'] = lang('post_update');
		$header['mobile_title'] = lang('post_update');
		$forumlist_allowthread = forum_list_access_filter($forumlist, $gid, 'allowthread');
		// 编辑首帖时保留当前版块选项，避免版块不可发新主题时被误移动到其它版块
		if($isfirst && !isset($forumlist_allowthread[$fid])) {
			$forumlist_allowthread = array($fid => $forum) + $forumlist_allowthread;
		}
		
		// 如果为数据库减肥，则 message 可能会被设置为空。
		// if lost weight for the database, set the message field empty.
		$post['message'] = $post['message'] !== '' ? $post['message'] : $post['message_fmt'];
		
		$attachlist = $imagelist = $filelist = array();
		if($post['files']) {
			$attachinfo = attach_find_by_pid($pid);
			if($attachinfo !== FALSE) list($attachlist, $imagelist, $filelist) = $attachinfo;
		}
		
		// hook post_update_get_end.php
		
		include plugin_include(APP_PATH.'view/htm/post.htm');
		
	} elseif($method == 'POST') {
		
		$subject = param('subject', '');
		$message = param('message', '');
		$doctype = intval(param('doctype', 0));
		($doctype < 0 || $doctype > 10) AND message(-1, lang('doc_type_not_supported'));
		
		// hook post_update_post_start.php
		
		empty($message) AND message('message', lang('please_input_message'));
		xn_strlen($message) > 2028000 AND message('message', lang('message_too_long'));
		
		$arr = array();
		if($isfirst) {
			$newfid = intval(param('fid', 0));
			$newfid OR $newfid = $fid;
			$forum = forum_read($newfid);
			empty($forum) AND message('fid', lang('forum_not_exists'));
			
			if($fid != $newfid) {
				!forum_access_user($newfid, $gid, 'allowthread') AND message(-1, lang('user_group_insufficient_privilege'));
				!($uid > 0 && $post['uid'] == $uid) AND !forum_access_mod($newfid, $gid, 'allowupdate') AND message(-1, lang('user_group_insufficient_privilege'));
				$arr['fid'] = $newfid;
			}
			if($subject != $thread['subject']) {
				empty($subject) AND message('subject', lang('please_input_subject'));
				xn_strlen($subject) > 128 AND message('subject', lang('subject_max_length', array('max'=>128)));
				$arr['subject'] = $subject;
			}
		}
		if(db_begin() === FALSE) message(-1, lang('update_post_failed'));
		if($arr && thread_update($tid, $arr) === FALSE) {
			db_rollback();
			attach_cache_clear();
			message(-1, lang('update_thread_failed'));
		}
		$r = post_update($pid, array('doctype'=>$doctype, 'message'=>$message));
		if($r === FALSE) {
			db_rollback();
			attach_cache_clear();
			message(-1, lang('update_post_failed'));
		}
		if(db_commit() === FALSE) {
			db_rollback();
			attach_cache_clear();
			message(-1, lang('update_post_failed'));
		}
		
		// hook post_update_post_end.php
		
		message(0, lang('update_successfully'));
	} else {
		message(-1, lang('method_error'));
	}
	
} elseif($action == 'delete') {

	$pid = intval(param(2, 0));
	
	// hook post_delete_start.php
	
	if($method != 'POST') message(-1, lang('method_error'));
	
	$post = post_read($pid);
	empty($post) AND message(-1, lang('post_not_exists'));
	
	$tid = $post['tid'];
	$thread = thread_read($tid);
	empty($thread) AND message(-1, lang('thread_not_exists'));
	
	$fid = $thread['fid'];
	$forum = forum_read($fid);
	empty($forum) AND message(-1, lang('forum_not_exists'));
	
	$isfirst = $post['isfirst'];
	!forum_access_user($fid, $gid, 'allowpost') AND message(-1, lang('user_group_insufficient_privilege'));
	$allowdelete = forum_access_mod($fid, $gid, 'allowdelete');
	!$allowdelete AND !$post['allowdelete'] AND message(-1, lang('insufficient_delete_privilege'));
	!$allowdelete AND $thread['closed'] AND message(-1, lang('thread_has_already_closed'));
	
	// hook post_delete_middle.php

	$r = $isfirst ? thread_delete($tid) : post_delete($pid);
	$r === FALSE AND message(-1, lang('delete_failed'));
	
	// hook post_delete_end.php
	
	message(0, lang('delete_successfully'));

}

// hook post_end.php

?>