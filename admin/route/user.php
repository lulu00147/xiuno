<?php

!defined('DEBUG') AND exit('Access Denied.');

$action = param(1);

// hook admin_user_start.php

if(empty($action) || $action == 'list') {

	$header['title'] = lang('user_admin');
	$header['mobile_title'] = lang('user_admin');
		
	$pagesize = 20;
	$srchtype = param_word(2);
	$keyword  = trim(xn_urldecode(param(3)));
	$page     = max(1, intval(param(4, 1)));

	// hook admin_user_list_start.php
	
	$cond = array();
	$allowtype = array('uid', 'username', 'email', 'gid', 'create_ip');
	
	// hook admin_user_list_allow_type_after.php
	
	if($keyword !== '') {
		!in_array($srchtype, $allowtype) AND $srchtype = 'uid';
		$cond[$srchtype] = $srchtype == 'create_ip' ? (ip_valid($keyword) ? intval(sprintf('%u', ip2long($keyword))) : -1) : $keyword; 
	}

	// hook admin_user_list_cond_after.php
	$n = user_count($cond);
	$userlist = user_find($cond, array('uid'=>-1), $page, $pagesize);
	$pagination = pagination(url("user-list-$srchtype-".xn_urlencode($keyword).'-{page}'), $n, $page, $pagesize);

	// hook admin_user_list_end.php
	
	include plugin_include(ADMIN_PATH."view/htm/user_list.htm");

} elseif($action == 'create') {

	// hook admin_user_create_get_post.php
	
	if($method == 'GET') {

		// hook admin_user_create_get_start.php
		
		$header['title'] = lang('admin_user_create');
		$header['mobile_title'] = lang('admin_user_create');
		
		$input['email'] = form_text('email', '');
		$input['username'] = form_text('username','');
		$input['password'] = form_password('password', '');
		$grouparr = arrlist_key_values($grouplist, 'gid', 'name');
		$input['_gid'] = form_select('_gid', $grouparr, 0);
		
		// hook admin_user_create_get_end.php
		
		include plugin_include(ADMIN_PATH."view/htm/user_create.htm");

	} elseif($method == 'POST') {	

 		// 用户字段必须是标量：数组形式会被参数层转成 0/空串，导致用户被建到或改到 0 组
 		foreach(array('email', 'username', 'password', '_gid') as $pk) {
 			isset($_REQUEST[$pk]) && !is_scalar($_REQUEST[$pk]) AND message(-1, lang('data_malformation'));
 		}
 
		$email = param('email', '');
		$username = param('username', '');
		$password = param('password', '');
		$_gid = intval(param('_gid', 0));
		isset($grouplist[$_gid]) OR message('_gid', lang('group_not_exists'));
		
		// hook admin_user_create_post_start.php
		
		empty($email) AND message('email', lang('please_input_email'));
		empty($username) AND message('username', lang('please_input_username'));
		empty($password) AND message('password', lang('please_input_password'));
		!is_password($password, $err) AND message('password', $err);
		!is_email($email, $err) AND message('email', $err);
		!is_username($username, $err) AND message('username', $err);

		$_user = user_read_by_email($email);
		$_user AND message('email', lang('email_is_in_use'));

		$_user = user_read_by_username($username);
		$_user AND message('username', lang('user_already_exists'));

		$r = user_create(array(
			'username'=>$username,
			'password'=>user_password_hash($password),
			'gid'=>$_gid,
			'email'=>$email,
			'create_ip'=>$longip,
			'create_date'=>$time
		));
		$r === FALSE AND message(-1, lang('create_failed'));
		
		// hook admin_user_create_post_end.php
		
		message(0, lang('create_successfully'));

	} else {
		message(-1, lang('method_error'));
	}

} elseif($action == 'update') {

	$_uid = intval(param(2, 0));
	
	// hook admin_user_update_get_post.php
	
	if($method == 'GET') {

		// hook admin_user_update_get_start.php
		
		$header['title'] = lang('user_edit');
		$header['mobile_title'] = lang('user_edit');
		
		$_user = user_read($_uid);
		empty($_user) AND message(-1, lang('user_not_exists'));
		
		$input['email'] = form_text('email', $_user['email']);
		$input['username'] = form_text('username', $_user['username']);
		$input['password'] = form_password('password', '');
		$grouparr = arrlist_key_values($grouplist, 'gid', 'name');
		$input['_gid'] = form_select('_gid', $grouparr, $_user['gid']);

		// hook admin_user_update_get_end.php
		
		include plugin_include(ADMIN_PATH."view/htm/user_update.htm");

	} elseif($method == 'POST') {	

 		// 用户字段必须是标量：数组形式会被参数层转成 0/空串，导致用户被改到 0 组
 		foreach(array('email', 'username', 'password', '_gid') as $pk) {
 			isset($_REQUEST[$pk]) && !is_scalar($_REQUEST[$pk]) AND message(-1, lang('data_malformation'));
 		}
 
		$email = param('email', '');
		$username = param('username', '');
		$password = param('password', '');
		$_gid = intval(param('_gid', 0));
		isset($grouplist[$_gid]) OR message('_gid', lang('group_not_exists'));
		($_uid == 1 && $_gid != 1) AND message('_gid', lang('user_admin_cant_be_deleted'));
		
		// hook admin_user_update_post_start.php
		
		$old = user_read($_uid);
		empty($old) AND message(-1, lang('uid_not_exists'));
		
		empty($username) AND message('username', lang('please_input_username'));
		!is_username($username, $err) AND message('username', $err);
		empty($email) AND message('email', lang('please_input_email'));
		!is_email($email, $err) AND message('email', $err);
		if($email AND $old['email'] != $email) {
			$_user = user_read_by_email($email);
			$_user AND $_user['uid'] != $_uid AND message('email', lang('email_already_exists'));
		}
		if($username AND $old['username'] != $username) {
			$_user = user_read_by_username($username);
			$_user AND $_user['uid'] != $_uid AND message('username', lang('user_already_exists'));
		}
		
		$arr = array();
		$arr['email'] = $email;
		$arr['username'] = $username;
		$arr['gid'] = $_gid;
		
		if($password) {
			!is_password($password, $err) AND message('password', $err);
			$arr['password'] = user_password_hash($password);
		}
		
		// hook admin_user_update_post_exec_before.php
		
		// 仅仅更新发生变化的部分 / only update changed field
		$update = array_diff_value($arr, $old);
		empty($update) AND message(-1, lang('data_not_changed'));

		$r = user_update($_uid, $update);
		$r === FALSE AND message(-1, lang('update_failed'));
		isset($update['password']) AND sess_delete_by_uid($_uid);
		
		// hook admin_user_update_post_end.php
		
		message(0, lang('update_successfully'));
	} else {
		message(-1, lang('method_error'));
	}

} elseif($action == 'delete') {

	if($method != 'POST') message(-1, lang('method_error'));

	$_uid = intval(param('uid', 0));
	
	// hook admin_user_delete_start.php
	
	$_user = user_read($_uid);
	empty($_user) AND message(-1, lang('user_not_exists'));
	($_user['gid'] == 1) AND message(-1, lang('admin_cant_be_deleted'));

	$r = user_delete($_uid);
	$r === FALSE AND message(-1, lang('delete_failed'));
	// 删除用户后清理其全部会话，避免已删用户仍计入在线数并留下陈旧会话行
	sess_delete_by_uid($_uid);
	
	// hook admin_user_delete_end.php
	
	message(0, lang('delete_successfully'));
	
} else {
	message(-1, lang('method_error'));
}

// hook admin_user_end.php

?>
