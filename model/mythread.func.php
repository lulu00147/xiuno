<?php

// ------------> 关联的 CURD，无关联其他数据。

// hook model_mythread_start.php

// $check 为 FALSE 时跳过已存在查询（新主题 tid 必不存在，省一次 SELECT）
function mythread_create($uid, $tid, $check = TRUE) {
	// hook model_mythread_create_start.php
	if($uid == 0) return TRUE; // 匿名发帖
	if($check && mythread_read($uid, $tid)) return TRUE;
	$r = db_insert('mythread', array('uid'=>$uid, 'tid'=>$tid));
	// hook model_mythread_create_end.php
	return $r;
}

function mythread_read($uid, $tid) {
	// hook model_mythread_read_start.php
	$mythread = db_find_one('mythread', array('uid'=>$uid, 'tid'=>$tid));
	// hook model_mythread_read_end.php
	return $mythread;
}

function mythread_delete($uid, $tid) {
	// hook model_mythread_delete_start.php
	$r = db_delete('mythread', array('uid'=>$uid, 'tid'=>$tid));
	// hook model_mythread_delete_end.php
	return $r;
}

function mythread_find($cond = array(), $orderby = array(), $page = 1, $pagesize = 20) {
	// hook model_mythread_find_start.php
	$mythreadlist = db_find('mythread', $cond, $orderby, $page, $pagesize);
	// hook model_mythread_find_end.php
	return $mythreadlist;
}

function mythread_find_by_uid($uid, $page = 1, $pagesize = 20) {
	// hook model_mythread_find_by_uid_start.php
	$mythreadlist = mythread_find(array('uid'=>$uid), array('tid'=>-1), $page, $pagesize);
	if(empty($mythreadlist)) return array();
	// 一次批量取回主题并预取用户，避免逐条 thread_read + user_read_cache
	$threadlist = thread_find_by_tids(arrlist_values($mythreadlist, 'tid'));
	// hook model_mythread_find_by_uid_end.php
	return $threadlist;
}

// hook model_mythread_end.php

?>