<?php

/*
* Copyright (C) 2015 xiuno.com
*/

!defined('DEBUG') AND exit('Access Denied.');

// hook index_start.php

$order = $conf['order_default'];
$order != 'tid' AND $order = 'lastpid';
$pagesize = $conf['pagesize'];
$active = 'default';
// 纯游标分页：$cursor 为当前页边界锚点，$dir 指定向更早(<)或更新(>)方向翻一页
$cursor = intval(param('cursor', 0));
$dir = param('dir', 'next') === 'prev' ? 'prev' : 'next';

// 从默认的地方读取主题列表
$thread_list_from_default = 1;

// hook index_thread_list_before.php
if($thread_list_from_default) {
	$fids = arrlist_values($forumlist_show, 'fid');
	$threads = arrlist_sum($forumlist_show, 'threads');
	
	// hook thread_find_by_fids_before.php
	$threadlist = thread_find_by_fids($fids, 1, $pagesize, $order, $cursor > 0 ? $cursor : NULL, $dir);
}

// 过滤没有权限访问的主题 / filter no permission thread
thread_list_access_filter($threadlist, $gid);

if($thread_list_from_default) {
	// 锚点取自有序列（置顶合并前），避免置顶帖打乱页边界
	$prev_url = $next_url = '';
	if($cursor > 0) {
		$prev_cursor = thread_list_cursor($threadlist, $order, FALSE);
		// 刚由下一页(older)翻回来时上一页必然存在，无需探测；其余情况查一次索引存在性
		$prev_cursor && ($dir === 'next' || thread_fids_cursor_more($fids, $order, $prev_cursor, 'prev'))
			AND $prev_url = url("$route", array('cursor'=>$prev_cursor, 'dir'=>'prev'));
	}
	$next_cursor = thread_list_cursor($threadlist, $order, TRUE);
	// 由上一页(newer)翻过来时下一页必然存在；其余情况按游标探测（不依赖可能滞后的缓存总数）
	$next_cursor && ($cursor > 0 && $dir === 'prev' || thread_fids_cursor_more($fids, $order, $next_cursor, 'next'))
		AND $next_url = url("$route", array('cursor'=>$next_cursor, 'dir'=>'next'));
	$pagination = pagination_cursor($prev_url, $next_url);
}

// 查找置顶帖：仅无游标的初始页注入
if($cursor <= 0 && $order == $conf['order_default']) {
	$toplist3 = thread_top_find(0);
	thread_list_access_filter($toplist3, $gid);
	$threadlist = $toplist3 + $threadlist;
}

// SEO
$header['title'] = $conf['sitename']; 				// site title
$header['keywords'] = ''; 					// site keyword
$header['description'] = $conf['sitebrief']; 			// site description
$_SESSION['fid'] = 0;

// hook index_end.php

include plugin_include(APP_PATH.'view/htm/index.htm');

?>