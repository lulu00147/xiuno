<?php

// hook model_modlog_start.php

function modlog_create($arr) {
	// hook model_modlog_create_start.php
	$r = db_insert('modlog', $arr);
	// hook model_modlog_create_end.php
	return $r;
}

// 记录主题管理日志（置顶/关闭/删除/移动）
function modlog_create_thread($action, $thread) {
	global $uid, $time;
	return modlog_create(array(
		'uid'=>$uid,
		'tid'=>$thread['tid'],
		'pid'=>$thread['firstpid'],
		'subject'=>$thread['subject'],
		'comment'=>'',
		'create_date'=>$time,
		'action'=>$action,
	));
}

// hook model_modlog_end.php

?>
