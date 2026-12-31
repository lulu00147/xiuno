<?php

// hook model_thread_start.php

// ------------> 最原生的 CURD，无关联其他数据。

function thread__create($arr) {
	// hook model_thread__create_start.php
	$r = db_insert('thread', $arr);
	// hook model_thread__create_end.php
	return $r;
}

function thread__update($tid, $arr) {
	global $g_thread_cache;
	// hook model_thread__update_start.php
	$r = db_update('thread', array('tid'=>$tid), $arr);
	// 原始行缓存可原地合并本次更新（保留回帖/发主题后同请求内 post_format 直接命中）；已格式化行含派生字段，仍失效重建
	if($r !== FALSE && isset($g_thread_cache[$tid]) && is_array($g_thread_cache[$tid]) && !isset($g_thread_cache[$tid]['create_date_fmt'])) {
		db_update_apply($g_thread_cache[$tid], $arr);
	} else {
		unset($g_thread_cache[$tid]);
	}
	// hook model_thread__update_end.php
	return $r;
}

function thread__read($tid) {
	// hook model_thread__read_start.php
	$thread = db_find_one('thread', array('tid'=>$tid));
	// hook model_thread__read_end.php
	return $thread;
}

function thread__delete($tid) {
	global $g_thread_cache;
	// hook model_thread__delete_start.php
	$r = db_delete('thread', array('tid'=>$tid));
	unset($g_thread_cache[$tid]);
	// hook model_thread__delete_end.php
	return $r;
}

function thread__find($cond = array(), $orderby = array(), $page = 1, $pagesize = 20, $index = '', $offset = NULL) {
	// hook model_thread__find_start.php
	$threadlist = db_find('thread', $cond, $orderby, $page, $pagesize, 'tid', array(), NULL, $index, $offset);
	// hook model_thread__find_end.php
	return $threadlist;
}

function thread_create($arr, &$pid) {
	$fid = $arr['fid'];
	$uid = $arr['uid'];
	$subject = $arr['subject'];
	$message = $arr['message'];
	$time = $arr['time'];
	$longip = $arr['longip'];
	$doctype = $arr['doctype'];
	
	# 论坛帖子数据，一页显示，不分页。
	$post = array(
		'tid'=>0,
		'isfirst'=>1,
		'uid'=>$uid,
		'create_date'=>$time,
		'userip'=>$longip,
		'message'=>$message,
		'doctype'=>$doctype,
	);
	
	// hook model_thread_create_start.php
	
	if(db_begin() === FALSE) return FALSE;
	$snapshot = runtime_snapshot();
	$pid = post__create($post);
	if(!$pid) return model_tx_rollback($snapshot);
	
	// 创建主题
	$thread = array (
		'fid'=>$fid,
		'subject'=>$subject,
		'uid'=>$uid,
		'create_date'=>$time,
		'last_date'=>$time,
		'firstpid'=>$pid,
		'lastpid'=>$pid,
		'userip'=>$longip,
	);
	
	// hook model_thread__create_before.php
	
	$tid = thread__create($thread);
	if(!$tid) return model_tx_rollback($snapshot);
	// 板块总数+1, 用户发帖+1
	$ok = TRUE;
	
	// 更新统计数据
	$user = NULL;
	if($uid) {
		$user = user__update($uid, array('threads+'=>1), TRUE);
		$user === FALSE AND $ok = FALSE;
	}
	if($ok && $uid) user_update_group($uid, $user);
	if($ok && forum__update($fid, array('threads+'=>1, 'todaythreads+'=>1)) === FALSE) $ok = FALSE;
	
	// 关联
	if($ok && post__update($pid, array('tid'=>$tid)) === FALSE) $ok = FALSE;

	// 记录到“我的主题”列表：仅创建主题时写入，新 tid 必定不存在，跳过查重
	if($ok && $uid && mythread_create($uid, $tid, FALSE) === FALSE) $ok = FALSE;
	
	// 关联附件
	if($ok && attach_assoc_post($pid) === FALSE) $ok = FALSE;
	
	if(!$ok) return model_tx_rollback($snapshot, TRUE);
	
	// 全站发帖数
	runtime_set('threads+', 1);
	runtime_set('todaythreads+', 1);
	
	if(model_tx_commit($snapshot, TRUE) === FALSE) return FALSE;
	
	// 更新板块信息。
	forum_list_cache_delete();
	runtime_save();
	
	// hook model_thread_create_end.php
	
	return $tid;
}

// 不要在大循环里调用此函数！比较耗费资源。
function thread_update($tid, $arr) {
	global $time;
	$thread = thread__read($tid);
	if(empty($thread)) return FALSE;
	
	// hook model_thread_update_start.php
	
	$move = isset($arr['fid']) && $arr['fid'] != $thread['fid'];
	if($move && empty(forum__read($arr['fid']))) return FALSE;
	if($move && db_begin() === FALSE) return FALSE;
	
	// 更改 fid, 移动主题，相关资源也需要更新
	if($move) {
		$newfid = $arr['fid'];
		if(forum__update($newfid, array('threads+'=>1)) === FALSE ||
			forum__update($thread['fid'], array('threads-'=>1)) === FALSE) return model_tx_rollback();
		// 移动当天主题时同步当天统计
		$today = strtotime('today', $time);
		if($thread['create_date'] >= $today) {
			if(forum__update($newfid, array('todaythreads+'=>1)) === FALSE) return model_tx_rollback();
			$forum = forum__read($thread['fid']);
			if(!empty($forum) && !empty($forum['todaythreads'])
				&& forum__update($thread['fid'], array('todaythreads-'=>1)) === FALSE) return model_tx_rollback();
		}
		// 今日回帖属于主题当前所在版块：按实际存量从旧版块转移到新版块
		$todayposts = db_count('post', array('tid'=>$tid, 'isfirst'=>0, 'create_date'=>array('>='=>$today)));
		if($todayposts > 0) {
			if(forum__update($newfid, array('todayposts+'=>$todayposts)) === FALSE) return model_tx_rollback();
			$forum = forum__read($thread['fid']);
			if(!empty($forum) && !empty($forum['todayposts'])) {
				$decr = min($todayposts, (int)$forum['todayposts']);
				if(forum__update($thread['fid'], array('todayposts-'=>$decr)) === FALSE) return model_tx_rollback();
			}
		}
		if(thread_top_update_by_tid($tid, $newfid) === FALSE) return model_tx_rollback();
	}
	
	$r = $arr ? thread__update($tid, $arr) : TRUE;
	if($r === FALSE) {
		$move AND model_tx_rollback();
		return FALSE;
	}
	
	if($move) {
		if(model_tx_commit() === FALSE) return FALSE;
		forum_list_cache_delete();
		thread_top_cache_delete();
	}
	
	// hook model_thread_update_end.php
	return $r;
}

// 浏览量递增
function thread_inc_views($tid, $n = 1) {
	// hook model_thread_inc_views_start.php
	global $conf, $db;
	if(empty($conf['update_views_on'])) return TRUE;
	$table = db_ident($db->tablepre.'thread');
	$tid = intval($tid);
	$n = intval($n);
	$r = db_exec_params("UPDATE $table SET views=views+? WHERE tid=?", array($n, $tid));
	// hook model_thread_inc_views_end.php
	return $r;
}

function thread_read($tid) {
	// hook model_thread_read_start.php
	$thread = thread__read($tid);
	$thread AND user_read_cache_multi(array($thread['uid'], $thread['lastuid']));
	thread_format($thread);
	// hook model_thread_read_end.php
	return $thread;
}

// 从缓存中读取，避免重复从数据库取数据，主要用来前端显示，可能有延迟。重要业务逻辑不要调用此函数，数据可能不准确，因为并没有清理缓存，针对 request 生命周期有效。
$g_thread_cache = array();
function thread_read_cache($tid) {
	// hook model_thread_read_cache_start.php
	global $g_thread_cache;
	if(isset($g_thread_cache[$tid])) return $g_thread_cache[$tid];
	$g_thread_cache[$tid] = thread_read($tid);
	// hook model_thread_read_cache_end.php
	return $g_thread_cache[$tid];
}

// 读取主题原始行并放入请求级缓存（不查作者）；路由把作者并入回帖的用户批量预取后，再调用 thread_format_cache()
function thread_read_cache_raw($tid) {
	// hook model_thread_read_cache_start.php
	global $g_thread_cache;
	if(isset($g_thread_cache[$tid])) return $g_thread_cache[$tid];
	$thread = thread__read($tid);
	// hook model_thread_read_cache_end.php
	$thread AND $g_thread_cache[$tid] = $thread;
	return $thread;
}

// 格式化主题并回写请求级缓存，保证后续 thread_read_cache() 拿到完整字段
function thread_format_cache(&$thread) {
	global $g_thread_cache;
	!empty($thread) AND user_read_cache_multi(array($thread['uid'], $thread['lastuid']));
	thread_format($thread);
	!empty($thread['tid']) AND $g_thread_cache[$thread['tid']] = $thread;
}

// 删除主题
function thread_delete($tid) {
	$thread = thread__read($tid);
	if(empty($thread)) return TRUE;
	$fid = $thread['fid'];
	$uid = $thread['uid'];
	
	// hook model_thread_delete_start.php
	
	if(db_begin() === FALSE) return FALSE;
	$snapshot = runtime_snapshot();
	$ok = TRUE;
	
	// 删除所有回帖，同时更新 posts 统计数
	if(post_delete_by_tid($tid) === FALSE) $ok = FALSE;
	
	// 删除我的主题
	if($ok && $uid && mythread_delete($uid, $tid) === FALSE) $ok = FALSE;
	
	// 删除置顶记录
	if($ok && thread_top_delete($tid) === FALSE) $ok = FALSE;
	
	$r = FALSE;
	if($ok) {
		$r = thread__delete($tid);
		if($r === FALSE) $ok = FALSE;
	}
	
	// 更新统计
	if($ok) {
		$update = array('threads-'=>1);
		// 删除当天主题时同步当天统计
		if(forum_today_dec($thread['create_date'], 'todaythreads')) {
			$forum = forum__read($fid);
			if(!empty($forum) && !empty($forum['todaythreads'])) {
				$update['todaythreads-'] = 1;
			}
		}
		if(forum__update($fid, $update) === FALSE) $ok = FALSE;
		if($ok && $uid && user__update($uid, array('threads-'=>1)) === FALSE) $ok = FALSE;
		
		// 全站统计
		if($ok) runtime_set('threads-', 1);
	}
	
	if(!$ok) return model_tx_rollback($snapshot, TRUE);
	if(model_tx_commit($snapshot, TRUE) === FALSE) return FALSE;
	
	// 清除相关缓存
	forum_list_cache_delete();
	!empty($thread['top']) AND thread_top_cache_delete();
	runtime_save();
	
	// hook model_thread_delete_end.php
	
	return $r;
}

function thread_find($cond = array(), $orderby = array(), $page = 1, $pagesize = 20, $index = '', $offset = NULL) {
	// hook model_thread_find_start.php
	$threadlist = thread__find($cond, $orderby, $page, $pagesize, $index, $offset);
	!is_array($threadlist) AND $threadlist = array();
	thread_format_list($threadlist);
	// hook model_thread_find_end.php
	return $threadlist;
}

// 批量预取用户并格式化主题列表，避免逐条 user_read_cache 造成 N+1 查询
function thread_format_list(&$threadlist) {
	if(empty($threadlist)) return;
	$uids = array();
	foreach($threadlist as $thread) {
		$uids[] = $thread['uid'];
		$uids[] = $thread['lastuid'];
	}
	user_read_cache_multi($uids, TRUE);
	foreach($threadlist as &$thread) thread_format($thread);
	unset($thread);
}

// $order: tid/lastpid
// 按照: 发帖时间/最后回复时间 倒序，不包含置顶帖
function thread__find_by_fid($fid, $page = 1, $pagesize = 20, $order = 'lastpid') {
	global $forumlist, $runtime;
	$forum = $fid ? ($forumlist[$fid] ?? array()) : array();
	$threads = empty($forum) ? $runtime['threads'] : $forum['threads'];
	
	// hook model__thread_find_by_fid_start.php
	
	$cond = array();
	$fid AND $cond['fid'] = $fid;
	
	$totalpage = (int)ceil($threads / $pagesize);
	$limitpage = 50000; // 如果需要防止 CC 攻击，可以调整为 5000
	if($page > 100) {
		if($page > $totalpage) return array();
		$halfpage = ceil($totalpage / 2);
		if($halfpage > $limitpage && $page < ($totalpage - $limitpage)) {
			$page = $limitpage;
		}
	}
	$qs = xn_page_bounds($threads, $page, $pagesize);
	if($qs === NULL) return array();
	$threadlist = thread_find($cond, array($order=>$qs['reverse'] ? 1 : -1), 1, $qs['limit'], '', $qs['offset']);
	$qs['reverse'] AND $threadlist = array_reverse($threadlist, TRUE);
	
	// hook model__thread_find_by_fid_end.php
	
	return $threadlist;
}

// $order: tid/lastpid
// 按照: 发帖时间/最后回复时间 倒序，包含置顶帖；$cursor 为相邻页锚点（游标分页）
function thread_find_by_fid($fid, $page = 1, $pagesize = 20, $order = 'lastpid', $withtop = TRUE, $cursor = NULL, $dir = 'next') {
	global $conf;

	// hook model_thread_find_by_fid_start.php

	if($cursor !== NULL && $cursor !== '') {
		// 纯游标页：按排序字段键集定位，避免 OFFSET 线性扫描
		$threadlist = thread_find_cursor(array('fid'=>intval($fid)), $order, $cursor, $pagesize, $dir);
		// hook model_thread_find_by_fid_end.php
		return $threadlist;
	}

	$threadlist = thread__find_by_fid($fid, $page, $pagesize, $order);

	// hook model_thread_find_by_fid_middle.php
	
	// 查找置顶帖
	if($withtop && $order == $conf['order_default'] && $page == 1) {
		$toplist3 = thread_top_find(0);
		$toplist1 = $fid ? thread_top_find($fid) : array();
		$threadlist = $toplist3 + $toplist1 + $threadlist;
	}
	
	// hook model_thread_find_by_fid_end.php
	return $threadlist;
}

// 从多个版块获取列表数据；$cursor 为相邻页锚点（游标分页）
function thread_find_by_fids($fids, $page = 1, $pagesize = 20, $order = 'lastpid', $cursor = NULL, $dir = 'next') {
	
	// hook model_thread_find_by_fids_start.php
	
	global $forumlist;
	$fids = array_map('intval', (array)$fids);
	$page = max(1, intval($page));
	$pagesize = max(1, intval($pagesize));
	$allfids = $forumlist ? array_map('intval', array_keys($forumlist)) : array();
	// 可见版块覆盖全部版块时去掉 fid 条件，直接走 lastpid/tid 索引，避免 IN 触发临时排序使深翻页退化
	$showall = $fids && $allfids && !array_diff($allfids, $fids) && !array_diff($fids, $allfids);
	$cond = $showall ? array() : array('fid'=>$fids);
	if($cursor !== NULL && $cursor !== '') {
		// 纯游标页：按排序字段键集定位，避免 OFFSET 线性扫描
		// 仅 lastpid 排序的部分版块才需要 lastpid 索引提示；tid 排序交给优化器走主键或 (fid,tid)
		$index = (!$showall && count($fids) > 1 && $order === 'lastpid') ? thread_lastpid_index() : '';
		$threadlist = thread_find_cursor($cond, $order, $cursor, $pagesize, $dir, $index);
		// hook model_thread_find_by_fids_end.php
		return $threadlist;
	}
	$threads = 0;
	foreach((array)$forumlist as $_fid=>$_forum) {
		($showall OR in_array(intval($_fid), $fids, TRUE)) AND $threads += intval($_forum['threads'] ?? 0);
	}
	$qs = xn_page_bounds($threads, $page, $pagesize);
	if($qs === NULL) return array();
	$index = $showall ? '' : thread_find_fids_index($fids, $order, $qs['offset'], $qs['limit']);
	$threadlist = thread_find($cond, array($order => $qs['reverse'] ? 1 : -1), 1, $qs['limit'], $index, $qs['offset']);
	$qs['reverse'] AND $threadlist = array_reverse($threadlist, TRUE);
	
	// hook model_thread_find_by_fids_end.php
	
	return $threadlist;
}

// 部分版块可见时，若顺序扫描 lastpid 索引的预计行数少于 IN 全量排序量，返回显式索引名，避免临时 B 树排序
function thread_find_fids_index($fids, $order, $offset, $pagesize) {
	global $forumlist;
	if($order !== 'lastpid' || count($fids) < 2) return '';
	$total = $visible = 0;
	foreach((array)$forumlist as $_fid=>$_forum) {
		$n = intval($_forum['threads'] ?? 0);
		$total += $n;
		in_array(intval($_fid), $fids, TRUE) AND $visible += $n;
	}
	if($total <= 0 || $visible <= 0) return '';
	$offset = max(0, intval($offset));
	// 顺序扫描成本约 (offset+limit)/p 行；默认 IN+排序需扫描并回表排序 visible 行（按 4 倍放大估算）
	if(($offset + $pagesize) * $total >= $visible * $visible * 4) return '';
	return thread_lastpid_index();
}

// 返回可用的 thread.lastpid 索引名（旧库缺失时返回空串）
function thread_lastpid_index() {
	global $db;
	static $has_index = NULL;
	if(!$db) return '';
	$index = $db->tablepre.'thread_lastpid';
	if($has_index === NULL) {
		$r = $db->sql_find_one('SELECT name FROM sqlite_master WHERE type=? AND name=?', array('index', $index));
		$has_index = !empty($r);
	}
	return $has_index ? $index : '';
}

// 游标（keyset）定位相邻页：按 tid/lastpid 比较取下一页或上一页，避免大 OFFSET 扫描
function thread_find_cursor($cond, $order, $cursor, $pagesize, $dir = 'next', $index = '') {
	$order = $order === 'tid' ? 'tid' : 'lastpid';
	$cursor = intval($cursor);
	$pagesize = max(1, intval($pagesize));
	if($cursor <= 0) return array();
	$prev = $dir === 'prev';
	$cond[$order] = array($prev ? '>' : '<' => $cursor);
	$threadlist = thread_find($cond, array($order => $prev ? 1 : -1), 1, $pagesize, $index);
	$prev AND $threadlist = array_reverse($threadlist, TRUE);
	return $threadlist;
}

// 游标查询多取一条后裁剪为当前页：next 方向多余项在页尾，prev 方向多余项在页首（更新方向），丢弃页首保留紧邻页
function thread_cursor_trim($threadlist, $pagesize, $dir) {
	if(count($threadlist) <= $pagesize) return $threadlist;
	return $dir === 'prev' ? array_slice($threadlist, 1, $pagesize, TRUE) : array_slice($threadlist, 0, $pagesize, TRUE);
}

// 列表相邻页锚点：$last=TRUE 取页尾主题的排序值（下一页），否则取页首（上一页）；空列表返回 NULL 由调用方退回普通页码链接
function thread_list_cursor($threadlist, $field, $last = TRUE) {
	$field = $field === 'tid' ? 'tid' : 'lastpid';
	if(!$threadlist) return NULL;
	$thread = $last ? end($threadlist) : reset($threadlist);
	$value = intval($thread[$field] ?? 0);
	return $value > 0 ? $value : NULL;
}

// 列表游标翻页锚点：返回 array($prev_cursor, $next_cursor)，0 表示该方向无页
// $has_more 由路由多取一条判定；置顶合并前调用，保证锚点来自有序列
function thread_cursor_page($threadlist, $order, $cursor, $dir, $has_more) {
	$prev_cursor = $next_cursor = 0;
	if($cursor > 0) {
		$prev = thread_list_cursor($threadlist, $order, FALSE);
		// dir=next 时上一页(来源页)必然存在；dir=prev 时多取的一条说明还有更早的上一页
		$prev && ($dir === 'next' || $has_more) AND $prev_cursor = $prev;
	}
	$next = thread_list_cursor($threadlist, $order, TRUE);
	// dir=prev 时下一页(来源页)必然存在；其余情况由多取的一条判定
	$next && (($cursor > 0 && $dir === 'prev') || $has_more) AND $next_cursor = $next;
	return array($prev_cursor, $next_cursor);
}

function thread_format(&$thread) {
	
	if(empty($thread)) return;
	
	// hook model_thread_format_start.php
	
	$thread['create_date_fmt'] = humandate($thread['create_date']);
	$thread['last_date_fmt'] = humandate($thread['last_date']);
	
	// 作者与最后回复者由调用方（thread_read/thread_format_cache/thread_format_list）批量预取
	$user = user_read_cache($thread['uid']);
	$thread['username'] = $user['username'];
	$thread['user_avatar_url'] = $user['avatar_url'];
	$thread['user'] = $user;
	
	if($thread['last_date'] == $thread['create_date']) {
		$thread['last_date_fmt'] = '';
		$thread['lastuid'] = 0;
		$thread['lastusername'] = '';
	} else {
		$lastuser = $thread['lastuid'] ? user_read_cache($thread['lastuid']) : array();
		$thread['lastusername'] = $thread['lastuid'] ? $lastuser['username'] : lang('guest');
	}
	
	$thread['top_class'] = $thread['top'] ? 'top_'.$thread['top'] : '';
	
	// hook model_thread_format_end.php
}

function thread_count($cond = array()) {
	// hook model_thread_count_start.php
	$n = db_count('thread', $cond);
	// hook model_thread_count_end.php
	return $n;
}

// 对 $threadlist 权限过滤
function thread_list_access_filter(&$threadlist, $gid) {
	if(empty($threadlist)) return;
	
	// hook model_thread_list_access_filter_start.php
	
	foreach($threadlist as $tid=>$thread) {
		if(!forum_access_user($thread['fid'], $gid, 'allowread')) {
			unset($threadlist[$tid]);
		}
	}
	// hook model_thread_list_access_filter_end.php
}

// 返回以 tid 为键的数组，保持与 thread__find() 一致，便于置顶帖合并去重
function thread_find_by_tids($tids, $order = array()) {
	// hook model_thread_find_by_tids_start.php
	$tids = is_array($tids) ? $tids : explode(',', (string)$tids);
	$tids = array_values(array_unique(array_filter(array_map('intval', $tids))));
	if(empty($tids)) return array();

	// 分批查询，避免超过单批上限时静默截断
	$found = array();
	foreach(array_chunk($tids, 500) as $chunk) {
		$list = db_find('thread', array('tid'=>$chunk), array(), 1, 500, 'tid');
		if($list) foreach($list as $tid=>$thread) $found[$tid] = $thread;
	}
	if($found) thread_format_list($found);
	$result = array();
	foreach($tids as $tid) {
		if(isset($found[$tid])) $result[$tid] = $found[$tid];
	}
	if($order) {
		$k = key($order);
		$asc = current($order) == 1;
		uasort($result, function($a, $b) use ($k, $asc) {
			return $asc ? ($a[$k] <=> $b[$k]) : ($b[$k] <=> $a[$k]);
		});
	}
	// hook model_thread_find_by_tids_end.php
	return $result;
}

// 查找 lastpid
function thread_find_lastpid($tid) {
	$arr = db_find_one("post", array('tid'=>$tid), array('pid'=>-1), array('pid'));
	$lastpid = empty($arr) ? 0 : $arr['pid'];
	return $lastpid;
}

// 更新最后的 uid pid
function thread_update_last($tid) {
	$lastpid = thread_find_lastpid($tid);
	if(empty($lastpid)) return;
	
	$lastpost = post__read($lastpid);
	if(empty($lastpost)) return;
	
	$r = thread__update($tid, array('lastpid'=>$lastpid, 'lastuid'=>$lastpost['uid'], 'last_date'=>$lastpost['create_date']));

	return $r;
}

// 游客与普通会员（gid 0 或大于 5）不能回复已关闭的主题
function thread_can_reply($thread, $gid) {
	return empty($thread['closed']) || ($gid > 0 && $gid <= 5);
}

// hook model_thread_end.php

?>
