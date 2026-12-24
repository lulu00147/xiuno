<?php

!defined('DEBUG') AND exit('Access Denied.');

$action = param(1);

// hook admin_thread_start.php

$pagesize = 100;

if(empty($action) || $action == 'list') {

	$header['title'] = lang('thread_admin');
	$header['mobile_title'] = lang('thread_admin');
		
	// hook admin_thread_list_start.php
	
	// ajax 扫描全表
	$threads = $runtime['threads'];
	$page = 1; // 从第一页开始
	$totalpage = max(1, ceil($threads / $pagesize));
	
	$queueid = _SESSION('thread_find_queueid');
	$queueid AND queue_destroy($queueid);
	$queueid = $time * 1000 + random_int(0, 999); // 避免同一秒内多个管理员队列冲突
	$_SESSION['thread_find_queueid'] = $queueid;

	$forumlist_simple = array();
	foreach($forumlist as $k=>$v) {
		$forumlist_simple[$k] = array(
			'name'=>$v['name'],
			'threads'=>$v['threads'],
		);
	}
	
	
	// hook admin_thread_list_end.php
	
	include plugin_include(ADMIN_PATH."view/htm/thread_list.htm");
	
} elseif($action == 'scan') {
	
	$method != 'POST' AND message(-1, lang('method_error'));
	
	$queueid = _SESSION('thread_find_queueid');
	empty($queueid) AND message(-1, lang('thread_queue_not_exists'));
	
	$_uid = param('uid');
	if($_uid !== '' && !is_numeric($_uid)) {
		$_user = user_read_by_username($_uid);
		$_uid = $_user ?  $_user['uid'] : -1;
	}
	$fid = intval(param('fid', 0));
	
	$cond = array();
	$cond['fid'] = $fid;
	$cond['create_date_start'] = intval(strtotime((string)param('create_date_start')));
	$create_date_end = param('create_date_end');
	$cond['create_date_end'] = $create_date_end ? intval(strtotime($create_date_end)) : 0;
	// 日期控件只提交到天，结束日期按当天 23:59:59 处理
	if($cond['create_date_end'] && strpos($create_date_end, ':') === FALSE) {
		$cond['create_date_end'] += 86399;
	}
	$cond['uid'] = $_uid;
	$userip = param('userip');
	$cond['userip'] = $userip === '' ? 0 : (ip_valid($userip) ? intval(sprintf('%u', ip2long($userip))) : -1);
	$cond['keyword'] = param('keyword');
	$cond['page'] = max(1, intval(param('page', 1)));
	
	$page = $cond['page'];
	$threads = $fid ? ($forumlist[$fid]['threads'] ?? 0) : $runtime['threads'];
	$totalpage = max(1, ceil($threads / $pagesize));
	// 重新扫描第一页时清空旧队列，避免同一主题重复入队
	$page == 1 AND queue_destroy($queueid);
	
	// hook admin_thread_scan_start.php
	$threadlist = thread_find_by_fid($fid, $page, $pagesize, 'lastpid', FALSE);
	
	$tids = array();
	$seen = array();
	// 查找到的数据存到 cache，并且返回
	foreach($threadlist as $thread) {
		if(isset($seen[$thread['tid']])) continue;
		if($cond['fid'] && $thread['fid'] != $cond['fid']) continue; 
		if($cond['create_date_start'] && $thread['create_date'] < $cond['create_date_start']) continue; 
		if($cond['create_date_end'] && $thread['create_date'] > $cond['create_date_end']) continue; 
		if($_uid !== '' && $thread['uid'] != $cond['uid']) continue; 
		if($cond['userip'] && $thread['userip'] != $cond['userip']) continue; 
		if($cond['keyword'] !== '' && stripos($thread['subject'], $cond['keyword']) === FALSE) continue; 
		
		// hook admin_thread_scan_for.php
		
		$seen[$thread['tid']] = TRUE;
		$tids[] = $thread['tid'];
		queue_push($queueid, $thread['tid'], 86400);
	}
	
	// hook admin_thread_scan_end.php
	message(0, $tids);
	
// 操作
} elseif($action == 'operation') {
		
	$method != 'POST' AND message(-1, lang('method_error'));
	
	$queueid = _SESSION('thread_find_queueid');
	empty($queueid) AND message(-1, lang('thread_queue_not_exists'));
	
	$op = param(2);
	!in_array($op, array('delete', 'close', 'open'), TRUE) AND message(-1, lang('unauthorized_access'));
	$tids = array();
	$failed = FALSE;
	// hook admin_thread_operation_start.php
	for($i = 0; $i < $pagesize; $i++) {
		$tid = queue_pop($queueid);
		if(!$tid) break;
		if($op == 'delete') {
			if(thread_delete($tid) === FALSE) {
				$failed = TRUE;
				continue;
			}
		} elseif($op == 'close') {
			if(thread_update($tid, array('closed'=>1)) === FALSE) {
				$failed = TRUE;
				continue;
			}
		} elseif($op == 'open') {
			if(thread_update($tid, array('closed'=>0)) === FALSE) {
				$failed = TRUE;
				continue;
			}
		}
		// hook admin_thread_operation_for.php
		$tids[] = $tid;
	}
	// hook admin_thread_operation_end.php
	$failed AND message(-1, lang($op == 'delete' ? 'delete_failed' : 'update_failed'));
	message(0, $tids);
	
// 操作
} elseif($action == 'found') {	

	$queueid = _SESSION('thread_find_queueid');
	empty($queueid) AND message(-1, lang('thread_queue_not_exists'));
	
	$header['title'] = lang('thread_admin');
	$header['mobile_title'] = lang('thread_admin');
	$page = max(1, intval(param(2, 1)));
	$total = queue_count($queueid);
	$pagination = pagination(url('thread-found-{page}'), $total, $page, $pagesize);
	// hook admin_thread_found_start.php
	$tids = queue_find($queueid, $page, $pagesize);
	$threadlist = thread_find_by_tids($tids);
	
	// hook admin_thread_found_end.php
	include plugin_include(ADMIN_PATH."view/htm/thread_found.htm");
} else {
	message(-1, lang('method_error'));
}

// hook admin_thread_end.php

?>