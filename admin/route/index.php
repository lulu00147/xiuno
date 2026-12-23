<?php

!defined('DEBUG') AND exit('Access Denied.');

$action = param(1);

// hook admin_index_start.php

if($action == 'login') {

	// hook admin_index_login_get_post.php
	
	if($method == 'GET') {

		// hook admin_index_login_get_start.php
		
		$header['title'] = lang('admin_login');
		
		include plugin_include(ADMIN_PATH."view/htm/index_login.htm");

	} elseif($method == 'POST') {

		// hook admin_index_login_post_start.php
		
		$password = param('password', '');

		if(!user_password_verify($password, $user)) {
			xn_log('password error. uid:'.$user['uid'], 'admin_login_error');
			message('password', lang('password_incorrect'));
		}

		admin_token_set();

		xn_log('login successed. uid:'.$user['uid'], 'admin_login');

		// hook admin_index_login_post_end.php
		
		message(0, jump(lang('login_successfully'), '.'));

	} else {
		message(-1, lang('method_error'));
	}

} elseif($action == 'logout') {

	// hook admin_index_logout_start.php
	
	$method != 'POST' AND message(-1, lang('method_error'));
	admin_token_clean();
	
	message(0, jump(lang('logout_successfully'), './'));

} elseif($action == 'phpinfo') {
	
	unset($_SERVER['conf']);
	unset($_SERVER['db']);
	unset($_SERVER['cache']);
	phpinfo();
	exit;
	
} else {

	// hook admin_index_empty_start.php
	
	$header['title'] = lang('admin_page');
	
	$info = array();
	$info['allow_url_fopen'] = ini_get('allow_url_fopen') ? lang('yes') : lang('no');
	$info['upload_max_filesize'] = ini_get('upload_max_filesize');
	$info['post_max_size'] = ini_get('post_max_size');
	$info['memory_limit'] = ini_get('memory_limit');
	$info['max_execution_time'] = ini_get('max_execution_time');
	$info['dbversion'] = $db->version();
	$info['SERVER_SOFTWARE'] = _SERVER('SERVER_SOFTWARE');
	$free = disk_free_space(APP_PATH);
	$stat = array(
		'threads' => intval($runtime['threads'] ?? 0),
		'posts' => intval($runtime['posts'] ?? 0),
		'users' => intval($runtime['users'] ?? 0),
		'attachs' => intval(attach_count()),
		'disk_free_space' => humansize($free === FALSE ? 0 : $free),
	);
	
	// hook admin_index_empty_end.php
	
	include plugin_include(ADMIN_PATH.'view/htm/index.htm');

}

// hook admin_index_end.php

?>
