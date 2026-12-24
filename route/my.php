<?php

!defined('DEBUG') AND exit('Access Denied.');

$action = param(1);

// hook my_start.php

$user = user_read($uid);
user_login_check();

$header['title'] = lang('my_home');
$header['mobile_title'] = $user['username'];
$header['mobile_link'] = url("my");

is_numeric($action) AND $action = '';


// hook my_action_before.php

if(empty($action)) {
	
	include plugin_include(APP_PATH.'view/htm/my.htm');
	
} elseif($action == 'password') {
	
	$header['title'] = lang('modify_password');
	if($method == 'GET') {
		
		// hook my_password_get_start.php
		
		include plugin_include(APP_PATH.'view/htm/my_password.htm');
		
	} elseif($method == 'POST') {
		
		// hook my_password_post_start.php
		
		$password_old = param('password_old', '');
		$password_new = param('password_new', '');
		$password_new_repeat = param('password_new_repeat', '');
		!hash_equals($password_new, $password_new_repeat) AND message(-1, lang('repeat_password_incorrect'));
		!is_password($password_new, $err) AND message('password_new', $err);
		!user_password_verify($password_old, $user) AND message('password_old', lang('old_password_incorrect'));
		$r = user_update($uid, array('password'=>user_password_hash($password_new)));
		$r === FALSE AND message(-1, lang('password_modify_failed'));
		user_token_set($uid);
		
		// hook my_password_post_end.php
		message(0, lang('password_modify_successfully'));
		
	} else {
		message(-1, lang('method_error'));
	}
	

} elseif($action == 'thread') {

	$header['title'] = lang('my_thread');
	// hook my_thread_start.php
	
	$page = max(1, intval(param(2, 1)));
	$pagesize = 20;
	$totalnum = $user['threads'];
	
	// hook my_profile_thread_list_before.php
	
	$pagination = pagination(url('my-thread-{page}'), $totalnum, $page, $pagesize);
	$threadlist = mythread_find_by_uid($uid, $page, $pagesize);
	thread_list_access_filter($threadlist, $gid);
	
	// hook my_thread_end.php
	
	include plugin_include(APP_PATH.'view/htm/my_thread.htm');

	
} elseif($action == 'avatar') {
	
	$header['title'] = lang('modify_avatar');
	if($method == 'GET') {
		
		// hook my_avatar_get_start.php
		
		include plugin_include(APP_PATH.'view/htm/my_avatar.htm');
	
	} elseif($method == 'POST') {
		
		// hook my_avatar_post_start.php
		
		$data = param('data', '');
		
		empty($data) AND message(-1, lang('data_is_empty'));
		$data = base64_decode_file_data($data);
		$data === FALSE AND message(-1, lang('data_is_empty'));
		$size = strlen($data);
		$size > 40000 AND message(-1, lang('filesize_too_large', array('maxsize'=>'40K', 'size'=>$size)));
		!extension_loaded('gd') AND message(-1, lang('gd_extension_required'));
		$info = getimagesizefromstring($data);
		($info === FALSE || $info[0] < 1 || $info[1] < 1 || $info[0] > 1000 || $info[1] > 1000) AND message(-1, lang('invalid_image_data'));
		$img = imagecreatefromstring($data);
		$img === FALSE AND message(-1, lang('invalid_image_data'));
		imagesavealpha($img, TRUE);
		ob_start();
		$ok = imagepng($img);
		$png = ob_get_clean();
		unset($img);
		(!$ok || $png === '') AND message(-1, lang('invalid_image_data'));
		
		$filename = "$uid.png";
		$dir = substr(sprintf("%09d", $uid), 0, 3).'/';
		$path = $conf['upload_path'].'avatar/'.$dir;
		$url = $conf['upload_url'].'avatar/'.$dir.$filename;
		!is_dir($path) AND !xn_mkdir($path, 0777, TRUE) AND !is_dir($path) AND message(-1, lang('directory_create_failed'));
		
		// hook my_avatar_post_save_before.php
		file_put_contents_atomic($path.$filename, $png) === FALSE AND message(-1, lang('write_to_file_failed'));
		
		user_update($uid, array('avatar'=>$time)) === FALSE AND message(-1, lang('update_failed'));
		
		// hook my_avatar_post_end.php
		
		message(0, array('url'=>$url));
		
	} else {
		message(-1, lang('method_error'));
	}
} else {
	message(-1, lang('method_error'));
}

// hook my_end.php

?>