<?php

/*
	数据表模拟队列，顺序可能是乱的，不是严格意义上的队列
*/

// 提取整个队列
function queue_find($queueid, $page = 1, $pagesize = 100) {
	$arrlist = db_find('queue', array('queueid'=>$queueid), array(), $page, $pagesize);
	$ids = array();
	if($arrlist) {
		$ids = arrlist_values($arrlist, 'v');
	}
	return $ids;
}

// 添加到队列
function queue_push($queueid, $v, $expiry = 0) {
	global $time;
	$r = db_insert('queue', array('queueid'=>$queueid, 'v'=>$v, 'expiry'=>$expiry ? $time + $expiry : 0));
	return $r;
}

// 弹出某个值：单条 DELETE ... RETURNING 原子取出并删除
// 先查后删在多进程并发下会把同一 v 返回多次（管理员多个批量操作并发时重复处理）
function queue_pop($queueid) {
	$db = db_instance();
	if(!$db) return FALSE;
	$table = db_ident($db->tablepre.'queue');
	$row = $db->sql_find_one("DELETE FROM $table WHERE rowid = (SELECT rowid FROM $table WHERE ".db_ident('queueid')."=? ORDER BY rowid LIMIT 1) RETURNING ".db_ident('v'), array($queueid));
	if($row === FALSE) { db_errno_errstr($row, $db); return FALSE; }
	return $row ? $row['v'] : FALSE;
}

// 删除某个值
function queue_delete($queueid, $v) {
	$r = db_delete('queue', array('queueid'=>$queueid, 'v'=>$v));
	return $r;
}

// 销毁某个队列
function queue_destroy($queueid) {
	$r = db_delete('queue', array('queueid'=>$queueid));
	return $r;
}

function queue_count($queueid) {
	$n = db_count('queue', array('queueid'=>$queueid));
	return $n;
}

function queue_gc() {
	global $time;
	$r = db_delete('queue', array('expiry'=>array('>'=>0, '<'=>$time)));
	return $r;
}

?>