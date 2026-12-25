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
	$threadlist = thread_find_by_fids($fids, 1, $pagesize + 1, $order, $cursor > 0 ? $cursor : NULL, $dir);
	// 多取一条用于判断查询方向是否还有更早一页，省去额外存在性 SELECT
	$has_more = count($threadlist) > $pagesize;
	$has_more AND $threadlist = array_slice($threadlist, 0, $pagesize, TRUE);
}

// 过滤没有权限访问的主题 / filter no permission thread
thread_list_access_filter($threadlist, $gid);

if($thread_list_from_default) {
	// 锚点取自有序列（置顶合并前），避免置顶帖打乱页边界
	$prev_url = $next_url = '';
	if($cursor > 0) {
		$prev_cursor = thread_list_cursor($threadlist, $order, FALSE);
		// dir=next 时上一页(来源页)必然存在；dir=prev 时多取的一条说明还有更早的上一页
		$prev_cursor && ($dir === 'next' || $has_more)
			AND $prev_url = url("$route", array('cursor'=>$prev_cursor, 'dir'=>'prev'));
	}
	$next_cursor = thread_list_cursor($threadlist, $order, TRUE);
	// dir=prev 时下一页(来源页)必然存在；其余情况由多取的一条判定
	$next_cursor && (($cursor > 0 && $dir === 'prev') || $has_more)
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