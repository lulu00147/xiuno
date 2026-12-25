<?php

!defined('DEBUG') AND exit('Access Denied.');

// hook forum_start.php
$fid = intval(param(1, 0));
$page = max(1, intval(param(2, 1)));
$orderby = param('orderby');
$extra = array(); // 给插件预留

$active = 'default';
!in_array($orderby, array('tid', 'lastpid')) AND $orderby = 'lastpid';
$extra['orderby'] = $orderby;
// 相邻页游标：页码仍可用于直接跳转，◀ ▶ 携带锚点走键集查询
$cursor = intval(param('cursor', 0));
$dir = param('dir', 'next') === 'prev' ? 'prev' : 'next';

$forum = forum_read($fid);
empty($forum) AND message(-1, lang('forum_not_exists'));
forum_access_user($fid, $gid, 'allowread') OR message(-1, lang('insufficient_visit_forum_privilege'));
$pagesize = $conf['pagesize'];

// hook forum_top_list_before.php

// 从默认的地方读取主题列表
$thread_list_from_default = 1;

// hook forum_thread_list_before.php

if($thread_list_from_default) {
	$threadlist = thread_find_by_fid($fid, $page, $pagesize, $orderby, TRUE, $cursor > 0 ? $cursor : NULL, $dir);
	thread_list_access_filter($threadlist, $gid);
	$prev_url = $next_url = '';
	if($page > 1) {
		$prev_cursor = thread_list_cursor($threadlist, $orderby, FALSE);
		$prev_cursor AND $prev_url = url("forum-$fid-".($page - 1), $extra + array('cursor'=>$prev_cursor, 'dir'=>'prev'));
	}
	$next_cursor = thread_list_cursor($threadlist, $orderby, TRUE);
	$next_cursor AND $next_url = url("forum-$fid-".($page + 1), $extra + array('cursor'=>$next_cursor, 'dir'=>'next'));
	$pagination = pagination(url("forum-$fid-{page}", $extra), $forum['threads'], $page, $pagesize, $prev_url, $next_url);
}

$header['title'] = $forum['seo_title'] ? $forum['seo_title'] : $forum['name'].'-'.$conf['sitename'];
$header['mobile_title'] = $forum['name'];
$header['mobile_link'] = url("forum-$fid");
$header['keywords'] = '';
$header['description'] = $forum['brief'];

$_SESSION['fid'] = $fid;

// hook forum_end.php

include plugin_include(APP_PATH.'view/htm/forum.htm');

?>