<?php

!defined('DEBUG') AND exit('Access Denied.');

$action = param(1);

// hook thread_start.php

// 发表主题帖 | create new thread
if($action == 'create') {
	
	// hook thread_create_get_post.php
		
	user_login_check();

	if($method == 'GET') {
		
		// hook thread_create_get_start.php
		
		$forumlist_allowthread = forum_list_access_filter($forumlist, $gid, 'allowthread');
		if(empty($forumlist_allowthread)) {
			message(-1, lang('user_group_insufficient_privilege'));
		}
		$fid = intval(param(2, 0));
		if(!isset($forumlist_allowthread[$fid])) {
			$fid = intval(key($forumlist_allowthread));
		}
		$forum = $forumlist_allowthread[$fid];
		
		$header['title'] = lang('create_thread');
		$header['mobile_title'] = $forum['name'];
		$header['mobile_link'] = url("forum-$fid");
		
		// hook thread_create_get_end.php
		
		include plugin_include(APP_PATH.'view/htm/post.htm');
		
	} elseif($method == 'POST') {
		
		// hook thread_create_thread_start.php
		
		$fid = intval(param('fid', 0));
		$forum = forum_read($fid);
		empty($forum) AND message('fid', lang('forum_not_exists'));
		
		$r = forum_access_user($fid, $gid, 'allowthread');
		!$r AND message(-1, lang('user_group_insufficient_privilege'));
		
		$subject = param('subject');
		((string)$subject === '') AND message('subject', lang('please_input_subject'));
		xn_strlen($subject) > 128 AND message('subject', lang('subject_length_over_limit', array('maxlength'=>128)));
		
		$message = param('message', '');
		$doctype = intval(param('doctype', 0));
		post_message_check($message, $doctype);
		
		$thread = array (
			'fid'=>$fid,
			'uid'=>$uid,
			'sid'=>$sid,
			'subject'=>$subject,
			'message'=>$message,
			'time'=>$time,
			'longip'=>$longip,
			'doctype'=>$doctype,
		);
		
		// hook thread_create_thread_before.php
		
		$tid = thread_create($thread, $pid);
		$tid === FALSE AND message(-1, lang('create_thread_failed'));
		
		// hook thread_create_thread_end.php
		message(0, lang('create_thread_sucessfully'));
	} else {
		message(-1, lang('method_error'));
	}
	
// 帖子详情 | post detail
} else {
	
	// thread-{tid}.htm：纯游标分页（cursor=边界 pid, dir=next/prev），page 仅用于楼层号与展示
	$tid = intval(param(1, 0));
	$cursor = intval(param('cursor', 0));
	$dir = param('dir', 'next') === 'prev' ? 'prev' : 'next';
	$page = max(1, intval(param('page', 1)));
	$cursor <= 0 AND $page = 1;
	$keyword = param('keyword', '');
	$keyword === '' AND $keyword = xn_urldecode(param(3));
	$pagesize = $conf['postlist_pagesize'];
	
	// hook thread_info_start.php
	
	// 先读原始主题行，把作者与最后回复者并入回帖列表的用户批量预取，少一次 SELECT
	$thread = thread_read_cache_raw($tid);
	empty($thread) AND message(-1, lang('thread_not_exists'));
	
	$fid = $thread['fid'];
	$forum = forum_read($fid);
	empty($forum) AND message(-1, lang('forum_not_exists'));
	
	forum_access_user($fid, $gid, 'allowread') OR message(-1, lang('user_group_insufficient_privilege'));
	
	list($postlist, $has_more) = post_find_page($tid, $pagesize, $cursor, $dir, $page, array($thread['uid'], $thread['lastuid']));
	empty($postlist) AND message(-1, lang('post_not_exists'));
	
	if($page == 1) {
		empty($postlist[$thread['firstpid']]) AND message(-1, lang('data_malformation'));
		$first = $postlist[$thread['firstpid']];
		unset($postlist[$thread['firstpid']]);
		
		// 浏览计数默认关闭（conf.update_views_on=0），开启后每次浏览一次写入，大站可改用独立计数
		thread_inc_views($tid);
	} else {
		// 非首页不展示首帖正文，仅需首帖作者权限位，避免为权限单独读取并格式化首帖
		$isowner = $uid > 0 && $uid == $thread['uid'];
		$first = array('allowupdate'=>$isowner, 'allowdelete'=>$isowner);
	}
	
	thread_format_cache($thread);
	$thread['subject_highlight'] = '';
	$query_extra = array();
	if($keyword !== '') {
		$thread['subject_highlight'] = post_highlight_keyword($thread['subject'], $keyword);
		$query_extra['keyword'] = $keyword;
	}
	$allowpost = $uid > 0 && forum_access_user($fid, $gid, 'allowpost') && thread_can_reply($thread, $gid) ? 1 : 0;
	$allowupdate = forum_access_mod($fid, $gid, 'allowupdate') ? 1 : 0;
	$allowdelete = forum_access_mod($fid, $gid, 'allowdelete') ? 1 : 0;
	
	// 相邻页游标：dir=next 走向更新回帖（楼层更大），dir=prev 走向更早回帖
	$prev_url = $next_url = '';
	$first_pid = intval(array_key_first($postlist));
	$last_pid = intval(array_key_last($postlist));
	if($cursor > 0 && ($dir === 'next' || $has_more) && $first_pid > 0) {
		$prev_url = url("thread-$tid", array('cursor'=>$first_pid, 'dir'=>'prev', 'page'=>max(1, $page - 1)) + $query_extra);
	}
	if((($cursor > 0 && $dir === 'prev') || $has_more) && $last_pid > 0) {
		$next_url = url("thread-$tid", array('cursor'=>$last_pid, 'dir'=>'next', 'page'=>$page + 1) + $query_extra);
	}
	$pagination = pagination_cursor($prev_url, $next_url);
	
	$header['title'] = $thread['subject'].'-'.$forum['name'].'-'.$conf['sitename'];
	$header['mobile_title'] = $forum['name'];
	$header['mobile_link'] = url("forum-$fid");
	$header['keywords'] = ''; 
	$header['description'] = $thread['subject'];
	$_SESSION['fid'] = $fid;
	
	
	
	// hook thread_info_end.php
	
	include plugin_include(APP_PATH.'view/htm/thread.htm');
}

// hook thread_end.php

?>