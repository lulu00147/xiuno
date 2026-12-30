<?php

!defined('DEBUG') AND exit('Access Denied.');

// hook forum_start.php
$fid = intval(param(1, 0));
$orderby = param('orderby');
$extra = array(); // 给插件预留

$active = 'default';
!in_array($orderby, array('tid', 'lastpid')) AND $orderby = 'lastpid';
$extra['orderby'] = $orderby;
// 纯游标分页：$cursor 为当前页边界锚点，$dir 指定向更早(<)或更新(>)方向翻一页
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
	// 置顶合并交由路由在锚点计算之后处理，保证页边界来自有序列
	$threadlist = thread_find_by_fid($fid, 1, $pagesize + 1, $orderby, FALSE, $cursor > 0 ? $cursor : NULL, $dir);
	// 多取一条用于判断查询方向是否还有更早一页，省去额外存在性 SELECT
	$has_more = count($threadlist) > $pagesize;
	$has_more AND $threadlist = thread_cursor_trim($threadlist, $pagesize, $dir);
	thread_list_access_filter($threadlist, $gid);
	list($prev_cursor, $next_cursor) = thread_cursor_page($threadlist, $orderby, $cursor, $dir, $has_more);
	$prev_url = $prev_cursor ? url("forum-$fid", $extra + array('cursor'=>$prev_cursor, 'dir'=>'prev')) : '';
	$next_url = $next_cursor ? url("forum-$fid", $extra + array('cursor'=>$next_cursor, 'dir'=>'next')) : '';
	$pagination = pagination_cursor($prev_url, $next_url);
}
if($thread_list_from_default && $cursor <= 0 && $orderby == $conf['order_default']) {
	$toplist3 = thread_top_find(0);
	$toplist1 = $fid ? thread_top_find($fid) : array();
	$toplist = $toplist3 + $toplist1;
	thread_list_access_filter($toplist, $gid);
	$threadlist = $toplist + $threadlist;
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