<?php

!defined('DEBUG') AND exit('Access Denied.');

$action = param(1);

is_numeric($action) AND $action = '';

// hook user_start.php

if(empty($action)) {

	// hook user_index_start.php

	$_uid = param(1, 0);
	empty($_uid) AND $_uid = $uid;
	$_user = user_read_cache($_uid);

	empty($_user['uid']) AND message(-1, lang('user_not_exists'));
	$_uid = intval($_user['uid']);

	$header['title'] = $_user['username'];
	$header['mobile_title'] = $_user['username'];

	// hook user_index_end.php

	include plugin_include(APP_PATH.'view/htm/user.htm');

} elseif($action == 'thread') {

	// hook user_thread_start.php

	$_uid = param(2, 0);
	empty($_uid) AND $_uid = $uid;
	$_user = user_read_cache($_uid);

	empty($_user['uid']) AND message(-1, lang('user_not_exists'));
	$_uid = intval($_user['uid']);
	$header['title'] = $_user['username'];
	$header['mobile_title'] = $_user['username'];

	$page = max(1, intval(param(3, 1)));
	$pagesize = 20;
	$totalnum = $_user['threads'];
	$pagination = pagination(url("user-thread-$_uid-{page}"), $totalnum, $page, $pagesize);
	$threadlist = mythread_find_by_uid($_uid, $page, $pagesize);
	thread_list_access_filter($threadlist, $gid);

	// hook user_thread_end.php

	include plugin_include(APP_PATH.'view/htm/user_thread.htm');

} elseif($action == 'login') {

	// hook user_login_get_post.php

	if($method == 'GET') {

		// hook user_login_get_start.php

		$referer = (param('synlogin') && !empty($_SESSION['return_url'])) ? url('user-synlogin') : http_referer();
		$header['title'] = lang('user_login');

		// hook user_login_get_end.php

		include plugin_include(APP_PATH.'view/htm/user_login.htm');

	} elseif($method == 'POST') {

		// hook user_login_post_start.php

		$email = param('email', '');			// 邮箱或者手机号 / email or mobile
		$password = param('password', '');
		empty($email) AND message('email', lang('email_is_empty'));
		if(is_email($email, $err)) {
			$_user = user_read_by_email($email);
			empty($_user) AND message('email', lang('email_not_exists'));
		} else {
			$_user = user_read_by_username($email);
			empty($_user) AND message('email', lang('username_not_exists'));
		}

		!is_password($password, $err) AND message('password', $err);
		$check = user_password_verify($password, $_user);
		// hook user_login_post_password_check_after.php
		!$check AND message('password', lang('password_incorrect'));

		// 更新登录时间和次数
		// update login times
		user_update($_user['uid'], array('login_ip'=>$longip, 'login_date' =>$time , 'logins+'=>1));

		// 全局变量 $uid 会在结束后，在函数 register_shutdown_function() 中存入 session (文件: model/session.func.php)
		// global variable $uid will save to session in register_shutdown_function() (file: model/session.func.php)
		$uid = $_user['uid'];
		$user = $_user;
		$gid = intval($user['gid']);
		$group = $grouplist[$gid] ?? $grouplist[0];

		sess_regenerate();
		$_SESSION['uid'] = $uid;

		user_token_set($_user['uid']);

		// hook user_login_post_end.php

		// 设置 token，下次自动登陆。

		message(0, lang('user_login_successfully'));

	} else {
		message(-1, lang('method_error'));
	}

} elseif($action == 'create') {

	// hook user_create_get_post.php

	empty($conf['user_create_on']) AND message(-1, lang('user_create_not_on'));

	if($method == 'GET') {

		// hook user_create_get_start.php

		$header['title'] = lang('create_user');

		// hook user_create_get_end.php

		include plugin_include(APP_PATH.'view/htm/user_create.htm');

	} elseif($method == 'POST') {

		// hook user_create_post_start.php

		$email = param('email', '');
		$username = param('username', '');
		$password = param('password', '');
		empty($email) AND message('email', lang('please_input_email'));
		empty($username) AND message('username', lang('please_input_username'));
		empty($password) AND message('password', lang('please_input_password'));

		!is_email($email, $err) AND message('email', $err);
		$_user = user_read_by_email($email);
		$_user AND message('email', lang('email_is_in_use'));

		!is_username($username, $err) AND message('username', $err);
		$_user = user_read_by_username($username);
		$_user AND message('username', lang('username_is_in_use'));

		!is_password($password, $err) AND message('password', $err);

		$pwd = user_password_hash($password);
		$gid = 101;
		$_user = array (
			'username' => $username,
			'email' => $email,
			'password' => $pwd,
			'gid' => $gid,
			'create_ip' => $longip,
			'create_date' => $time,
			'logins' => 1,
			'login_date' => $time,
			'login_ip' => $longip,
		);
		$uid = user_create($_user);
		$uid === FALSE AND message('email', lang('user_create_failed'));
		$user = user_read($uid);
		$gid = intval($user['gid']);
		$group = $grouplist[$gid] ?? $grouplist[0];

		// 更新 session
		sess_regenerate();
		$_SESSION['uid'] = $uid;
		$token = user_token_set($uid);

		$extra = array('token'=>$token);

		// hook user_create_post_end.php

		message(0, lang('user_create_sucessfully'), $extra);

	} else {
		message(-1, lang('method_error'));
	}

} elseif($action == 'logout') {

	// hook user_logout_start.php

	$method != 'POST' AND message(-1, lang('method_error'));
	$uid = 0;
	$user = array();
	$gid = 0;
	$group = $grouplist[0] ?? array();
	$_SESSION['uid'] = 0;
	sess_regenerate();
	user_token_clear();

	// hook user_logout_end.php

	message(0, jump(lang('logout_successfully'), http_referer(), 1));

// 简单的同步登陆实现：| sync login implement simply
/*
	将用户信息通过 token 传递给其他系统 | send user information to other system by token
	两边系统将 auth_key 设置为一致，用 xn_encrypt() xn_decrypt() 加密解密。all subsystem set auth_key to correct by xn_encrypt() xn_decrypt()
*/
} elseif($action == 'synlogin') {

	// 检查过来的 token | check token
	$token = param('token', '');
	$return_url = param('return_url', '');

	if($token === '' && $uid && !empty($_SESSION['return_url'])) {
		// 未登录用户完成登录后继续同步登录：补发令牌并跳回来源系统
		$return_url = (string)_SESSION('return_url');
		unset($_SESSION['return_url']);
		!user_return_url_check($return_url) AND message(-1, lang('unauthorized_access'));
		http_location(user_synlogin_url($user, $return_url));
	}

	$s = xn_decrypt($token);
	$s === '' AND message(-1, lang('unauthorized_access'));
	$arr = explode("\t", $s);
	count($arr) != 2 AND message(-1, lang('unauthorized_access'));
	list($_time, $_useragent) = $arr;
	$_time = intval($_time);
	($_time <= 0 || $time - $_time > 86400 || $_time > $time + 300) AND message(-1, lang('unauthorized_access'));
	!hash_equals((string)$useragent, (string)$_useragent) AND message(-1, lang('authorized_get_failed'));
	!user_return_url_check($return_url) AND message(-1, lang('unauthorized_access'));

	$_SESSION['return_url'] = $return_url;
	if(!$uid) {
		http_location(url('user-login', array('synlogin'=>1)));
	} else {
		$return_url = _SESSION('return_url');

		empty($return_url) AND message(-1, lang('request_synlogin_again'));
		unset($_SESSION['return_url']);

		// 将 token 附加到 URL，跳转回去 | add token into URL, jump back
		http_location(user_synlogin_url($user, $return_url));
	}

} else {
	message(-1, lang('method_error'));
}

// hook user_end.php


?>
