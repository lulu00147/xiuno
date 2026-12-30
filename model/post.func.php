<?php

// hook model_post_start.php

$g_post_cache = array(); // 请求级缓存，见 post_read_cache()
$g_post_raw_cache = array(); // 请求级原始帖缓存，引用块渲染用，见 post_raw_prefetch()

// ------------> 最原生的 CURD，无关联其他数据。

// 只用传 message，展示 HTML 在读取时生成
function post__create($arr) {
	// hook model_post__create_start.php
	
	post_message_prepare($arr);
	
	// hook model_post__create_insert_before.php
	
	$r = db_insert('post', $arr);
	// hook model_post__create_end.php
	return $r;
}

function post__update($pid, $arr) {
	global $g_post_cache, $g_post_raw_cache;
	// hook model_post__update_start.php
	$r = db_update('post', array('pid'=>$pid), $arr);
	unset($g_post_cache[$pid], $g_post_raw_cache[$pid]);
	// hook model_post__update_end.php
	return $r;
}

function post__read($pid) {
	// hook model_post__read_start.php
	$post = db_find_one('post', array('pid'=>$pid));
	// hook model_post__read_end.php
	return $post;
}

function post__delete($pid) {
	global $g_post_cache, $g_post_raw_cache;
	// hook model_post__delete_start.php
	$r = db_delete('post', array('pid'=>$pid));
	unset($g_post_cache[$pid], $g_post_raw_cache[$pid]);
	// hook model_post__delete_end.php
	return $r;
}

function post__find($cond = array(), $orderby = array(), $page = 1, $pagesize = 20, $offset = NULL) {
	// hook model_post__find_start.php
	$postlist = db_find('post', $cond, $orderby, $page, $pagesize, 'pid', array(), NULL, '', $offset);
	// hook model_post__find_end.php
	return $postlist;
}

// ------------> 关联 CURD，主要是强相关的数据，比如缓存。弱相关的大量数据需要另外处理。

// 路由共用：按 tid 读取主题与版块并校验发帖权限（路由只用原始主题字段，读取走请求级缓存免格式化）
function post_route_thread($tid, $gid) {
	$thread = thread_read_cache_raw($tid);
	empty($thread) AND message(-1, lang('thread_not_exists'));
	$fid = $thread['fid'];
	$forum = forum_read($fid);
	empty($forum) AND message(-1, lang('forum_not_exists'));
	forum_access_user($fid, $gid, 'allowpost') OR message(-1, lang('user_group_insufficient_privilege'));
	return array($thread, $forum);
}

// 正文最大长度，写入截断与提交校验共用同一上限
function post_message_maxlen() {
	return 2028000;
}

// 帖子正文与格式校验：空内容、doctype 范围、最大长度
function post_message_check($message, $doctype) {
	((string)$message === '') AND message('message', lang('please_input_message'));
	($doctype < 0 || $doctype > 1) AND message(-1, lang('doc_type_not_supported'));
	xn_strlen((string)$message) > post_message_maxlen() AND message('message', lang('message_too_long'));
}

// 回帖
function post_create($arr, $fid) {
	global $time;
	
	// hook model_post_create_start.php
	
	if(db_begin() === FALSE) return FALSE;
	$snapshot = runtime_snapshot();
	$pid = post__create($arr);
	if(!$pid) return model_tx_rollback($snapshot);
	
	$tid = $arr['tid'];
	$uid = $arr['uid'];
	$ok = TRUE;
	$user = NULL;

	// 回帖
	if($tid > 0) {
		
		// todo: 如果是老帖，不更新 lastpid
		if(thread__update($tid, array('posts+'=>1, 'lastpid'=>$pid, 'lastuid'=>$uid, 'last_date'=>$time)) === FALSE) $ok = FALSE;
		if($ok && $uid) {
			$user = user__update($uid, array('posts+'=>1), TRUE);
			$user === FALSE AND $ok = FALSE;
		}
	
		if($ok) {
			runtime_set('posts+', 1);
			runtime_set('todayposts+', 1);
			if(forum__update($fid, array('todayposts+'=>1)) === FALSE) $ok = FALSE;
		}
	}
	
	// 关联附件
	if($ok && attach_assoc_post($pid) === FALSE) $ok = FALSE;
	
	// 更新用户的用户组
	if($ok && $uid) user_update_group($uid, $user);
	
	if(!$ok) return model_tx_rollback($snapshot, TRUE);
	if(model_tx_commit($snapshot, TRUE) === FALSE) return FALSE;
	
	// 更新板块信息。
	forum_list_cache_delete();
	runtime_save();
	
	// hook model_post_create_end.php
	
	return $pid;
}

// 编辑回帖
function post_update($pid, $arr) {

	$post = post__read($pid);
	if(empty($post)) return FALSE;
	// hook model_post_update_start.php

	// 未显式传入引用 pid 时沿用原值，读取展示时仍生成引用块
	!isset($arr['quotepid']) AND $arr['quotepid'] = intval($post['quotepid'] ?? 0);
	post_message_prepare($arr);
	
	// hook model_post_create_post__create_before.php
	
	if(db_begin() === FALSE) return FALSE;
	$r = post__update($pid, $arr);
	if($r === FALSE || attach_assoc_post($pid) === FALSE) return model_tx_rollback(NULL, TRUE);
	if(model_tx_commit(NULL, TRUE) === FALSE) return FALSE;
	
	// hook model_post_update_end.php
	return $r;
}

function post_read($pid) {
	// hook model_post_read_start.php
	$post = post__read($pid);
	post_format($post);
	// hook model_post_read_end.php
	return $post;
}

// 从缓存中读取，避免重复从数据库取数据，主要用来前端显示，可能有延迟。重要业务逻辑不要调用此函数，数据可能不准确，因为并没有清理缓存，针对 request 生命周期有效。
function post_read_cache($pid) {
	// hook model_post_read_cache_start.php
	global $g_post_cache;
	if(isset($g_post_cache[$pid])) return $g_post_cache[$pid];
	$g_post_cache[$pid] = post_read($pid);
	// hook model_post_read_cache_end.php
	return $g_post_cache[$pid];
}

// 批量预取原始帖供引用块渲染，避免列表逐条查询；不存在的 pid 记 NULL 防止重复回查
function post_raw_prefetch($pids) {
	global $g_post_raw_cache;
	$need = array();
	foreach($pids as $pid) {
		$pid = intval($pid);
		if($pid > 0 && !array_key_exists($pid, $g_post_raw_cache)) $need[$pid] = $pid;
	}
	foreach(array_chunk($need, 500) as $chunk) {
		$list = db_find('post', array('pid'=>$chunk), array(), 1, count($chunk), 'pid');
		foreach($chunk as $pid) $g_post_raw_cache[$pid] = is_array($list) ? ($list[$pid] ?? NULL) : NULL;
	}
}

// 引用渲染读取原始帖：优先命中请求级缓存
function post_raw_read($pid) {
	global $g_post_raw_cache;
	$pid = intval($pid);
	if(!array_key_exists($pid, $g_post_raw_cache)) $g_post_raw_cache[$pid] = post__read($pid);
	return $g_post_raw_cache[$pid];
}

// $tid 用来清理缓存
function post_delete($pid) {
	$post = post_read_cache($pid);
	if(empty($post)) return TRUE; // 已经不存在了。
	
	$tid = $post['tid'];
	$uid = $post['uid'];
	$thread = thread_read_cache($tid);
	$fid = $thread['fid'] ?? 0;
	
	// hook model_post_delete_start.php
	
	if(db_begin() === FALSE) return FALSE;
	$snapshot = runtime_snapshot();
	$ok = TRUE;
	if(!$post['isfirst']) {
		if(thread__update($tid, array('posts-'=>1)) === FALSE) $ok = FALSE;
		if($ok && $uid && user__update($uid, array('posts-'=>1)) === FALSE) $ok = FALSE;
		if($ok) {
			runtime_set('posts-', 1);
			// 删除当天回帖时同步当天统计
			if(forum_today_dec($post['create_date'], 'todayposts')) {
				$forum = forum__read($fid);
				if(!empty($forum) && !empty($forum['todayposts'])) {
					if(forum__update($fid, array('todayposts-'=>1)) === FALSE) $ok = FALSE;
				}
			}
		}
	}
	
	if($ok && ($post['images'] || $post['files']) && attach_delete_by_pid($pid) === FALSE) $ok = FALSE;
	
	$r = FALSE;
	if($ok) {
		$r = post__delete($pid);
		if($r === FALSE) $ok = FALSE;
	}

	// 更新最后的 lastpid
	if($ok && $r && !$post['isfirst'] && !empty($thread['lastpid']) && $pid == $thread['lastpid']) {
		if(thread_update_last($tid) === FALSE) $ok = FALSE;
	}
	
	if(!$ok) return model_tx_rollback($snapshot, TRUE);
	if(model_tx_commit($snapshot, TRUE) === FALSE) return FALSE;
	forum_list_cache_delete();
	runtime_save();
	
	// hook model_post_delete_end.php
	return $r;
}

// 分批删除，避免一次性拉取全部数据导致超时
function post_delete_batch($cond, $orderby = array()) {
	$n = 0;
	while(TRUE) {
		$postlist = post__find($cond, $orderby, 1, 500);
		if($postlist === FALSE) return FALSE;
		if(empty($postlist)) break;
		foreach($postlist as $pid=>$post) {
			if(post_delete($pid) === FALSE) return FALSE;
			$n++;
		}
	}
	return $n;
}

function post_delete_by_tid($tid) {
	// hook model_post_delete_by_tid_start.php
	$r = post_delete_batch(array('tid'=>$tid), array('pid'=>1));
	// hook model_post_delete_by_tid_end.php
	return $r;
}

function post_delete_by_uid($uid) {
	// hook model_post_delete_by_uid_start.php
	$r = post_delete_batch(array('uid'=>$uid));
	// hook model_post_delete_by_uid_end.php
	return $r;
}

// 纯游标回帖分页：$cursor 为边界 pid，$dir=next 取更新回帖、prev 取更早回帖；多取一条判定方向边界后裁剪
// 返回 array($postlist, $has_more)，列表始终按 pid 升序排列并按 $page 计算楼层号
// $extra_uids 用于把主题作者等一并纳入用户批量预取，避免额外查询
function post_find_page($tid, $pagesize, $cursor = 0, $dir = 'next', $page = 1, $extra_uids = array()) {
	// hook model_post_find_page_start.php
	$tid = intval($tid);
	$pagesize = max(1, intval($pagesize));
	$cursor = intval($cursor);
	$page = max(1, intval($page));
	$cond = array('tid'=>$tid);
	if($cursor > 0 && $dir === 'prev') {
		$cond['pid'] = array('<'=>$cursor);
		$postlist = post__find($cond, array('pid'=>-1), 1, $pagesize + 1);
		if(!$postlist) return array(array(), FALSE);
		$has_more = count($postlist) > $pagesize;
		$has_more AND $postlist = array_slice($postlist, 0, $pagesize, TRUE);
		$postlist = array_reverse($postlist, TRUE);
	} else {
		$cursor > 0 AND $cond['pid'] = array('>'=>$cursor);
		$postlist = post__find($cond, array('pid'=>1), 1, $pagesize + 1);
		if(!$postlist) return array(array(), FALSE);
		$has_more = count($postlist) > $pagesize;
		$has_more AND $postlist = array_slice($postlist, 0, $pagesize, TRUE);
	}
	post_format_page($postlist, $page, $pagesize, $extra_uids);
	// hook model_post_find_page_end.php
	return array($postlist, $has_more);
}

// 为帖子列表分配楼层号、批量预取用户与附件并格式化；$extra_uids 一并预取，供调用方随后复用
function post_format_page(&$postlist, $page, $pagesize, $extra_uids = array()) {
	if(empty($postlist)) return;
	$uids = $extra_uids;
	$filepids = array();
	$quotepids = array();
	foreach($postlist as $post) {
		$uids[] = $post['uid'];
		$post['files'] > 0 AND $filepids[] = $post['pid'];
		!empty($post['quotepid']) AND $quotepids[] = $post['quotepid'];
	}
	if($quotepids) {
		// 被引用帖与其作者一并批量预取，避免逐楼引用各查一次
		post_raw_prefetch($quotepids);
		foreach($quotepids as $qpid) {
			$quotepost = post_raw_read($qpid);
			$quotepost AND $uids[] = $quotepost['uid'];
		}
	}
	user_read_cache_multi($uids, TRUE);
	// 带附件的楼层一次性批量预取，避免 post_format 内逐楼查附件
	$filepids AND attach_prefetch_by_pids($filepids);
	$floor = (max(1, intval($page)) - 1) * max(1, intval($pagesize)) + 1;
	foreach($postlist as &$post) {
		$post['floor'] = $floor++;
		post_format($post);
	}
	unset($post);
}

// ------------> 其他方法

function post_count($cond = array()) {
	// hook model_post_count_start.php
	$n = db_count('post', $cond);
	// hook model_post_count_end.php
	return $n;
}

// 返回已做 HTML 转义并带高亮标签的标题，调用方按安全 HTML 输出
function post_highlight_keyword($str, $k) {
	// hook model_post_highlight_keyword_start.php
	$str = (string)$str;
	$k = (string)$k;
	$flags = ENT_QUOTES | ENT_SUBSTITUTE;
	if($k === '') return htmlspecialchars($str, $flags, 'UTF-8');
	$len = strlen($k);
	$r = '';
	$offset = 0;
	while(($pos = stripos($str, $k, $offset)) !== FALSE) {
		$r .= htmlspecialchars(substr($str, $offset, $pos - $offset), $flags, 'UTF-8');
		$r .= '<span class="red">'.htmlspecialchars(substr($str, $pos, $len), $flags, 'UTF-8').'</span>';
		$offset = $pos + $len;
	}
	$r .= htmlspecialchars(substr($str, $offset), $flags, 'UTF-8');
	// hook model_post_highlight_keyword_end.php
	return $r;
}

// 公用的附件模板，采用函数，效率比 include 高。
function post_file_list_html($filelist, $include_delete = FALSE) {
	if(empty($filelist)) return '';
	
	// hook model_post_file_list_html_start.php
	
	$s = '<fieldset class="fieldset">'."\r\n";
	$s .= '<legend>'.form_esc(lang('uploaded_attach')).'：</legend>'."\r\n";
	$s .= '<ul class="attachlist">'."\r\n";
	foreach($filelist as $attach) {
		$aid = (string)($attach['aid'] ?? '');
		$href = str_starts_with($aid, '_') ? (string)($attach['url'] ?? '') : url("attach-download-$aid");
		$s .= '<li data-aid="'.form_esc($aid).'">'."\r\n";
		$s .= '		<a href="'.form_esc($href).'" target="_blank">'."\r\n";
		$s .= '			<i class="icon filetype '.form_esc($attach['filetype']).'"></i>'."\r\n";
		$s .= '			'.form_esc($attach['orgfilename'])."\r\n";
		$s .= '		</a>'."\r\n";
		// hook model_post_file_list_html_delete_before.php
		$include_delete AND $s .= '		<a href="javascript:void(0)" class="delete ml-3"><i class="icon-remove"></i> '.lang('delete').'</a>'."\r\n";
		// hook model_post_file_list_html_delete_after.php
		$s .= '</li>'."\r\n";
	};
	$s .= '</ul>'."\r\n";
	$s .= '</fieldset>'."\r\n";
	
	// hook model_post_file_list_html_end.php
	
	return $s;
}

function post_format(&$post) {
	global $uid, $gid;
	if(empty($post)) return;
	$post['create_date_fmt'] = humandate($post['create_date']);
	
	$user = user_read_cache($post['uid']);
	
	// hook model_post_format_start.php
	
	// 正文按内容类型渲染为展示 HTML，引用块拼在正文前
	$post['message_fmt'] = post_message_render($post['message'], $post['doctype'] ?? 0, $gid);
	if(!empty($post['quotepid'])) $post['message_fmt'] = post_quote($post['quotepid']).$post['message_fmt'];
	
	$post['username'] = $user['username'] ?? '';
	$post['user_avatar_url'] = $user['avatar_url'] ?? '';
	$post['user'] = $user ? $user : user_guest();
	!isset($post['floor']) AND  $post['floor'] = '';
	
	$thread = thread_read_cache($post['tid']);
	$fid = $thread['fid'] ?? 0;
	
	// 权限判断：游客（uid=0）不可凭 uid 相等获得作者权限；仅版主/管理组（gid 1-5）需查版主权限
	$isowner = $uid > 0 && $uid == $post['uid'];
	$canmod = $gid >= 1 && $gid <= 5;
	$post['allowupdate'] = $isowner || ($canmod && forum_access_mod($fid, $gid, 'allowupdate'));
	$post['allowdelete'] = $isowner || ($canmod && forum_access_mod($fid, $gid, 'allowdelete'));
	
	if($post['files'] > 0) {
		$attachinfo = attach_find_by_pid($post['pid']);
		$post['filelist'] = $attachinfo === FALSE ? array() : $attachinfo[2];
	} else {
		$post['filelist'] = array();
	}

	$post['classname'] = 'post';
	
	// hook model_post_format_end.php

}

// 写入前处理正文：超长截取，只存原文
function post_message_prepare(&$arr) {
	$arr['message'] = xn_substr($arr['message'], 0, post_message_maxlen());
}

// 读取时按内容类型渲染：0 为 HTML（管理员原样，其余过滤），1 为纯文本
function post_message_render($message, $doctype, $gid) {
	$message = (string)$message;
	if(intval($doctype) === 0) return $gid == 1 ? $message : xn_html_safe($message);
	return xn_txt_to_html($message);
}

// 获取内容的纯文本简介
function post_brief($s, $len = 100) {
	// hook post_brief_start.php
	$s = strip_tags($s);
	$s = htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
	$more = xn_strlen($s) > $len ? ' ... ' : '';
	$s = xn_substr($s, 0, $len).$more;
	// hook post_brief_end.php
	return $s;
}

// 对内容进行引用
function post_quote($quotepid) {
	$quotepost = post_raw_read($quotepid);
	if(empty($quotepost)) return '';
	$uid = $quotepost['uid'];
	$s = $quotepost['message'];
	
	// hook post_quote_start.php
	
	$s = post_brief($s, 100);
	$userhref = url("user-$uid");
	$user = user_read_cache($uid);
	$r = '<blockquote class="blockquote">
		<a href="'.$userhref.'" class="text-small text-muted user">
			<img class="avatar-1" src="'.form_esc($user['avatar_url']).'">
			'.form_esc($user['username']).'
		</a>
		'.$s.'
		</blockquote>';
	// hook post_quote_end.php
	return $r;
}


// hook model_post_end.php

?>