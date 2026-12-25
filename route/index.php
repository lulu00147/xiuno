<?php

/*
* Copyright (C) 2015 xiuno.com
*/

!defined('DEBUG') AND exit('Access Denied.');

// hook index_start.php

$page = max(1, intval(param(1, 1)));
$order = $conf['order_default'];
$order != 'tid' AND $order = 'lastpid';
$pagesize = $conf['pagesize'];
$active = 'default';
// 相邻页游标：页码仍可用于直接跳转，◀ ▶ 携带锚点走键集查询
$cursor = intval(param('cursor', 0));
$dir = param('dir', 'next') === 'prev' ? 'prev' : 'next';

// 从默认的地方读取主题列表
$thread_list_from_default = 1;

// hook index_thread_list_before.php
if($thread_list_from_default) {
	$fids = arrlist_values($forumlist_show, 'fid');
	$threads = arrlist_sum($forumlist_show, 'threads');
	
	// hook thread_find_by_fids_before.php
	$threadlist = thread_find_by_fids($fids, $page, $pagesize, $order, $cursor > 0 ? $cursor : NULL, $dir);
}

// 查找置顶帖
if($order == $conf['order_default'] && $page == 1) {
	$toplist3 = thread_top_find(0);
	$threadlist = $toplist3 + $threadlist;
}

// 过滤没有权限访问的主题 / filter no permission thread
thread_list_access_filter($threadlist, $gid);

if($thread_list_from_default) {
	$prev_url = $next_url = '';
	if($page > 1) {
		$prev_cursor = thread_list_cursor($threadlist, $order, FALSE);
		$prev_cursor AND $prev_url = url("$route-".($page - 1), array('cursor'=>$prev_cursor, 'dir'=>'prev'));
	}
	$next_cursor = thread_list_cursor($threadlist, $order, TRUE);
	$next_cursor AND $next_url = url("$route-".($page + 1), array('cursor'=>$next_cursor, 'dir'=>'next'));
	$pagination = pagination(url("$route-{page}"), $threads, $page, $pagesize, $prev_url, $next_url);
}

// SEO
$header['title'] = $conf['sitename']; 				// site title
$header['keywords'] = ''; 					// site keyword
$header['description'] = $conf['sitebrief']; 			// site description
$_SESSION['fid'] = 0;

// hook index_end.php

include plugin_include(APP_PATH.'view/htm/index.htm');

?>