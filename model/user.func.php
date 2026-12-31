<?php


// 只能在当前 request 生命周期缓存，要跨进程，可以再加一层缓存： memcached/redis/
$g_static_users = array(); // 变量缓存

// hook model_user_start.php

// 密码统一在服务端用官方 password_hash() 处理，客户端只提交明文（依赖 HTTPS 传输）。
function user_password_hash(string $password): string {
	return password_hash($password, PASSWORD_DEFAULT);
}

function user_password_verify(string $password, array $user): bool {
	$hash = (string)array_value($user, 'password', '');
	if($hash === '' || password_get_info($hash)['algoName'] === 'unknown') return FALSE;
	return password_verify($password, $hash);
}

// 令牌绑定的密码指纹，修改密码后旧令牌自动失效
function user_password_fingerprint(array $user): string {
	return hash_hmac('sha256', (string)array_value($user, 'password', ''), xn_key());
}

// ------------> 最原生的 CURD，无关联其他数据。

function user__create($arr) {
	// hook model_user__create_start.php
	$r = db_insert('user', $arr);
	// hook model_user__create_end.php
	return $r;
}

// $fetch=TRUE 时用 RETURNING 取回更新后的 gid/posts/threads，供分组判定复用，省一次 SELECT
function user__update($uid, $update, $fetch = FALSE) {
	global $g_static_users;
	// hook model_user__update_start.php
	$r = $fetch
		? db_update_fetch('user', array('uid'=>$uid), $update, array('gid', 'posts', 'threads'))
		: db_update('user', array('uid'=>$uid), $update);
	// 已缓存用户原地合并更新并重算派生字段，回帖后同请求渲染作者信息无需再查一次
	if($r !== FALSE && isset($g_static_users[$uid]) && is_array($g_static_users[$uid]) && intval($g_static_users[$uid]['uid'] ?? 0) === intval($uid)) {
		db_update_apply($g_static_users[$uid], $update);
		user_format($g_static_users[$uid]);
	} else {
		unset($g_static_users[$uid]);
	}
	// hook model_user__update_end.php
	return $r;
}

function user__read($uid) {
	// hook model_user__read_start.php
	$user = db_find_one('user', array('uid'=>$uid));
	// hook model_user__read_end.php
	return $user;
}

function user__delete($uid) {
	global $g_static_users;
	// hook model_user__delete_start.php
	$r = db_delete('user', array('uid'=>$uid));
	unset($g_static_users[$uid]);
	// hook model_user__delete_end.php
	return $r;
}

// ------------> 关联 CURD，主要是强相关的数据，比如缓存。弱相关的大量数据需要另外处理。

function user_create($arr) {
	// hook model_user_create_start.php
	$r = user__create($arr);
	
	if($r !== FALSE) {
		// 全站统计
		runtime_set('users+', 1);
		runtime_set('todayusers+', 1);
	}
	
	// hook model_user_create_end.php
	return $r;
}

function user_update($uid, $arr) {
	// hook model_user_update_start.php
	global $conf;
	$r = user__update($uid, $arr);
	($conf['cache']['type'] ?? '') !== 'db' AND cache_delete("user-$uid");
	
	// hook model_user_update_end.php
	return $r;
}

function user_read($uid) {
	global $g_static_users;
	if(empty($uid)) return array();
	$uid = intval($uid);
	// hook model_user_read_start.php
	$user = user__read($uid);
	user_format($user);
	$g_static_users[$uid] = $user;
	// hook model_user_read_end.php
	return $user;
}


// 从缓存中读取，避免重复从数据库取数据，主要用来前端显示，可能有延迟。重要业务逻辑不要调用此函数，数据可能不准确，因为并没有清理缓存，针对 request 生命周期有效。
function user_read_cache($uid) {
	global $conf, $g_static_users;
	if(isset($g_static_users[$uid])) return $g_static_users[$uid];
	
	// hook model_user_read_cache_start.php
	
	// 游客
	if($uid == 0) return user_guest();
	
	if(($conf['cache']['type'] ?? '') !== 'db') {
		$r = cache_get("user-$uid");
		if($r === NULL || $r === FALSE) {
			$r = user_read($uid);
			cache_set("user-$uid", $r);
		}
	} else {
		$r = user_read($uid);
	}
	
	$g_static_users[$uid] = $r ? $r : user_guest();
	
	// hook model_user_read_cache_end.php
	return $g_static_users[$uid];
}

// 批量预取用户到请求级缓存，避免列表逐条 user_read_cache 造成 N+1 查询
// $lite=TRUE 时仅查询/格式化列表展示字段（uid,gid,username,avatar,threads,posts）；跨请求共享缓存仍存完整对象
function user_read_cache_multi($uids, $lite = FALSE) {
	global $conf, $g_static_users;
	$need = array();
	foreach($uids as $uid) {
		$uid = intval($uid);
		if($uid <= 0 || isset($g_static_users[$uid])) continue;
		$need[$uid] = $uid;
	}
	if(empty($need)) return;
	$use_cache = ($conf['cache']['type'] ?? '') !== 'db';
	if($use_cache) {
		// 非 db 缓存驱动（redis/memcached）一次多键读取替代逐用户 get，避免 N 次网络往返
		$keys = array();
		foreach($need as $uid) $keys[] = "user-$uid";
		foreach(array_chunk($keys, 500) as $chunk) cache_prefetch($chunk);
	}
	$dblist = array();
	foreach($need as $uid) {
		if($use_cache) {
			$r = cache_get("user-$uid");
			if($r !== NULL && $r !== FALSE) {
				$g_static_users[$uid] = $r ? $r : user_guest();
				continue;
			}
		}
		$dblist[] = $uid;
	}
	$lite = $lite && !$use_cache;
	$cols = $lite ? array('uid', 'gid', 'username', 'avatar', 'threads', 'posts') : array();
	foreach(array_chunk($dblist, 500) as $chunk) {
		$list = db_find('user', array('uid'=>$chunk), array(), 1, count($chunk), 'uid', $cols);
		if($list) {
			foreach($list as $uid=>$user) {
				user_format($user, $lite);
				$g_static_users[$uid] = $user;
				$use_cache AND cache_set("user-$uid", $user);
			}
		}
	}
	foreach($dblist as $uid) {
		!isset($g_static_users[$uid]) AND $g_static_users[$uid] = user_guest();
	}
}

function user_delete($uid) {
 	global $conf, $time;
	// hook model_user_delete_start.php
	
	$user = user_read($uid);
	if(empty($user)) return NULL;
	if(db_begin() === FALSE) return FALSE;
	$snapshot = runtime_snapshot();
	$ok = TRUE;
	
	// 分批清理主题帖，防止删除失败导致死循环
	while($ok) {
		$mythreadlist = mythread_find(array('uid'=>$uid), array(), 1, 500);
		if($mythreadlist === FALSE) {
			$ok = FALSE;
			break;
		}
		if(empty($mythreadlist)) break;
		foreach($mythreadlist as $row) {
			if(thread_delete($row['tid']) === FALSE || mythread_delete($uid, $row['tid']) === FALSE) {
				$ok = FALSE;
				break 2;
			}
		}
		if(count($mythreadlist) < 500) break;
	}
	
	// 清理回帖
	if($ok && post_delete_by_uid($uid) === FALSE) $ok = FALSE;
	
	// 清理附件
	if($ok && attach_delete_by_uid($uid) === FALSE) $ok = FALSE;
	
	$r = FALSE;
	if($ok) {
		$r = user__delete($uid);
		if($r === FALSE) $ok = FALSE;
	}
	if(!$ok) return model_tx_rollback($snapshot, TRUE);
	
	// 全站统计
	runtime_set('users-', 1);
 	// 今日注册统计：删除今天创建的用户要同步递减，否则首页今日注册长期虚高
 	$today = strtotime('today', $time);
 	(int)$user['create_date'] >= $today AND runtime_set('todayusers-', 1);
	if(model_tx_commit($snapshot, TRUE) === FALSE) return FALSE;
	
	// 删除头像
	$user['avatar_path'] AND xn_unlink($user['avatar_path']);
	($conf['cache']['type'] ?? '') !== 'db' AND cache_delete("user-$uid");
	runtime_save();
	
	// hook model_user_delete_end.php
	return $r;
}

function user_find($cond = array(), $orderby = array(), $page = 1, $pagesize = 20) {
	global $g_static_users;
	// hook model_user_find_start.php
	$userlist = db_find('user', $cond, $orderby, $page, $pagesize);
	if($userlist) foreach ($userlist as &$user) {
		user_format($user);
		$g_static_users[$user['uid']] = $user;
	}
	unset($user);
	// hook model_user_find_end.php
	return $userlist;
}

// ------------> 其他方法

function user_read_by_email($email) {
	// hook model_user_read_by_email_start.php
	$user = user_read_by_field('email', $email);
	// hook model_user_read_by_email_end.php
	return $user;
}

function user_read_by_username($username) {
	// hook model_user_read_by_username_start.php
	$user = user_read_by_field('username', $username);
	// hook model_user_read_by_username_end.php
	return $user;
}

function user_read_by_field($field, $value) {
	global $g_static_users;
	$user = db_find_one('user', array($field=>$value));
	if($user) {
		user_format($user);
		$g_static_users[$user['uid']] = $user;
	}
	return $user;
}

function user_count($cond = array()) {
	// hook model_user_count_start.php
	$n = db_count('user', $cond);
	// hook model_user_count_end.php
	return $n;
}

function user_format(&$user, $lite = FALSE) {
	global $conf;
	if(empty($user)) return;

	// hook model_user_format_start.php
	
	if(!$lite) {
		$user['create_ip_fmt']   = long2ip(intval($user['create_ip']));
		$user['create_date_fmt'] = empty($user['create_date']) ? '0000-00-00' : date('Y-m-d', $user['create_date']);
		$user['login_ip_fmt']    = long2ip(intval($user['login_ip']));
		$user['login_date_fmt'] = empty($user['login_date']) ? '0000-00-00' : date('Y-m-d', $user['login_date']);
	}
	
	$user['groupname'] = group_name($user['gid']);
	
	// hook model_user_format_avatar_url_before.php
	$user['avatar_url'] = ($conf['view_url'] ?? 'view/').'img/avatar.png';
	$user['avatar_path'] = '';
	// 仅已上传头像的用户才需拼接分桶目录
	if(!empty($user['avatar'])) {
		$dir = substr(sprintf("%09d", $user['uid']), 0, 3);
		$user['avatar_url'] = $conf['upload_url']."avatar/$dir/$user[uid].png?".$user['avatar'];
		$user['avatar_path'] = $conf['upload_path']."avatar/$dir/$user[uid].png";
	}

	// hook model_user_format_end.php
}


function user_guest() {
	static $guest = NULL;
	// hook model_user_guest_start.php
	
	if($guest) return $guest; // 返回引用，节省内存。
	$conf = _SERVER('conf');
	$view_url = is_array($conf) && isset($conf['view_url']) ? $conf['view_url'] : 'view/';
	$guest = array (
		'uid' => 0,
		'gid' => 0,
		'groupname' => lang('guest_group'),
		'username' => lang('guest'),
		'avatar_url' => $view_url.'img/avatar.png',
		'create_ip_fmt' => '',
		'create_date_fmt' => '',
		'login_date_fmt' => '',
		'email' => '',
		
		'threads' => 0,
		'posts' => 0,
	);
	
	// hook model_user_guest_end.php
	return $guest; // 防止内存拷贝
}

// 根据积分来调整用户组；$user 可传入已更新的 gid/posts/threads 以免重复查库（FALSE 自行读取，NULL 视为无此用户）
function user_update_group($uid, $user = FALSE) {
	global $grouplist;
	if($user === FALSE) $user = user__read($uid);
	if(empty($user) || $user['gid'] < 100) return FALSE;
	
	// hook model_user_update_group_start.php
	
	$n = $user['posts'] + $user['threads']; // 根据发帖数
	foreach($grouplist as $group) {
		if($group['gid'] < 100) continue;
		// hook model_user_update_group_policy_start.php
		if($n >= $group['creditsfrom'] && $n <= $group['creditsto']) {
			if($user['gid'] != $group['gid']) {
				return user_update($uid, array('gid'=>$group['gid'])) !== FALSE;
			}
		}
	}
	
	// hook model_user_update_group_end.php
	return FALSE;
}

// 按 UID 批量读取用户（参数为逗号分隔字符串）
function user_find_by_uids($uids) {
	// hook model_user_find_by_uids_start.php
	$list = array();
	foreach(explode(',', trim((string)$uids)) as $_uid) {
		$_uid = intval($_uid);
		$_uid > 0 AND $list[] = $_uid;
	}
	if(!$list) return array();
	user_read_cache_multi($list);
	$r = array();
	foreach($list as $_uid) {
		$user = user_read_cache($_uid);
		if(empty($user) || empty($user['uid'])) continue;
		$r[$user['uid']] = $user;
	}
	// hook model_user_find_by_uids_end.php
	return $r;
}

// 获取用户安全信息
function user_safe_info($user) {
	// hook model_user_safe_info_start.php
	$private = array('password', 'email', 'password_sms', 'realname', 'qq', 'mobile',
		'create_ip', 'create_ip_fmt', 'create_date', 'create_date_fmt',
		'login_ip', 'login_date', 'login_ip_fmt', 'login_date_fmt', 'logins', 'avatar_path');
	foreach($private as $k) unset($user[$k]);
	// hook model_user_safe_info_end.php
	return $user;
}


// 用户
function user_token_get() {
	// hook model_user_token_get_start.php
	$_uid = user_token_get_do();
	// hook model_user_token_get_end.php
	return $_uid;
}

// 用户
function user_token_get_do() {
	global $time;
	$token = param('bbs_token', '');
	
	// hook model_user_token_get_do_start.php
	
	if(empty($token)) return 0;
	$s = xn_decrypt($token);
	if($s === '') return 0;
	$arr = explode("\t", $s);
	if(count($arr) != 4) return 0;
	list(, $_time, $_uid, $_pwd) = $arr;
	$_uid = intval($_uid);
	$_time = intval($_time);
	if($_uid <= 0 || $time - $_time > 8640000) return 0;
	// 每次校验密码指纹，修改密码后旧令牌立即失效
	$user = user_read($_uid);
	if(empty($user)) return 0;
	if(!hash_equals(user_password_fingerprint($user), $_pwd)) return 0;
	
	// hook model_user_token_get_do_end.php
	
	return $_uid;
}

// 设置 token，防止 sid 过期后被删除
function user_token_set($uid) {
	global $time;
	if(empty($uid)) return '';
	$token = user_token_gen($uid);
	if($token === '') return '';
	cookie_set('bbs_token', $token, $time + 8640000);
	
	// hook model_user_token_set_end.php
	
	return $token;
}

function user_token_clear() {
	cookie_clear('bbs_token');
	
	// hook model_user_token_clear_end.php
}

function user_token_gen($uid) {
	global $ip, $time;
	
	// hook model_user_token_gen_start.php
	
	$user = user_read($uid);
	if(empty($user)) return '';
	$pwd = user_password_fingerprint($user);
	$token = xn_encrypt("$ip	$time	$uid	$pwd");
	
	// hook model_user_token_gen_end.php
	
	return $token;
}


// 同步登录返回地址：仅允许 http(s)，拒绝含凭证或空白/控制字符的地址
function user_return_url_check($url) {
	$url = (string)$url;
	$p = parse_url($url);
	if($p === FALSE || empty($p['scheme']) || empty($p['host']) || !in_array(strtolower($p['scheme']), array('http', 'https'), TRUE)) return FALSE;
	if(isset($p['user']) || isset($p['pass']) || preg_match('/[\x00-\x20\\\\]/', $url)) return FALSE;
	return TRUE;
}

// 同步登录回跳地址：附加当前用户信息加密令牌
function user_synlogin_url($user, $return_url) {
	$arr = array(
		'uid'=>$user['uid'],
		'gid'=>$user['gid'],
		'username'=>$user['username'],
		'avatar_url'=>$user['avatar_url'],
		'email'=>$user['email'],
		'mobile'=>$user['mobile'] ?? '',
	);
	$s = xn_encrypt(xn_json_encode($arr));
	$frag = '';
	$pos = strpos($return_url, '#');
	if($pos !== FALSE) {
		$frag = substr($return_url, $pos);
		$return_url = substr($return_url, 0, $pos);
	}
	$return_url = rtrim($return_url, '?&');
	$sep = strpos($return_url, '?') === FALSE ? '?' : '&';
	return $return_url.$sep.'token='.$s.$frag;
}

// 前台登录验证
function user_login_check() {
	global $user, $ajax;
	
	// hook model_user_login_check_start.php
	
	if(empty($user)) {
		$ajax AND message(-1, lang('please_login'));
		http_location(url('user-login'));
	}
	
	// hook model_user_login_check_end.php
}



// 逗号分隔的用户名与 UID 互转（版块版主名单等），批量查询避免逐项 SQL
function user_names_to_ids($names, $sep = ',') {
	$names = (string)$names;
	$wanted = array();
	foreach(explode($sep, $names) as $name) {
		$name = trim($name);
		$name !== '' AND $wanted[$name] = $name;
	}
	if(!$wanted) return '';
	$map = array();
	foreach(array_chunk($wanted, 500) as $chunk) {
		$list = db_find('user', array('username'=>$chunk), array(), 1, count($chunk));
		if($list) foreach($list as $user) $map[$user['username']] = intval($user['uid']);
	}
	$r = array();
	foreach(explode($sep, $names) as $name) {
		$name = trim($name);
		isset($map[$name]) AND $r[] = $map[$name];
	}
	return implode($sep, $r);
}

function user_ids_to_names($ids, $sep = ',') {
	$ids = (string)$ids;
	if($ids === '') return '';
	$parts = explode($sep, $ids);
	$list = user_find_by_uids(implode(',', array_map('intval', $parts)));
	$r = array();
	foreach($parts as $id) {
		$id = intval($id);
		isset($list[$id]) AND $r[] = $list[$id]['username'];
	}
	return implode($sep, $r);
}

// hook model_user_end.php

?>
