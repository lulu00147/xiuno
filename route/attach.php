<?php

!defined('DEBUG') AND exit('Access Denied.');

$action = param(1);

// hook attach_start.php

if(empty($action) || $action == 'create') {
	
	user_login_check();
	
	$method != 'POST' AND message(-1, lang('method_error'));
	
	$width = intval(param('width', 0));
	$height = intval(param('height', 0));
	$is_image = intval(param('is_image', 0));
	$name = param('name');
	$data = param_base64('data');
	
	// hook attach_create_start.php
	
	empty($group['allowattach']) AND $gid != 1 AND message(-1, lang('user_group_insufficient_privilege'));
	
	empty($data) AND message(-1, lang('data_is_empty'));
	$size = strlen($data);
	$size > 20480000 AND message(-1, lang('filesize_too_large', array('maxsize'=>'20M', 'size'=>$size)));
	
	$ext = file_ext($name, 7);
	$filetypes = include APP_PATH.'conf/attach.conf.php';
	!in_array($ext, $filetypes['all']) AND $ext = '_'.$ext;
	
	$tmpname = $uid.'_'.xn_rand(15).'.'.$ext;
	$tmpfile = $conf['upload_path'].'tmp/'.$tmpname;
	$tmpurl = $conf['upload_url'].'tmp/'.$tmpname;
	
	$filetype = attach_type($name, $filetypes);
	
	// hook attach_create_save_before.php
	
	file_put_contents_atomic($tmpfile, $data) === FALSE AND message(-1, lang('write_to_file_failed'));
	
	// 保存到 session，发帖成功以后，关联到帖子。
	// save attach information to session, associate to post after create thread.

	// 抛弃之前的 $_SESSION 数据，重新启动 session，降低 session 并发写入的问题
	// Discard the previous $_SESSION data, restart the session, reduce the problem of concurrent session write
	sess_restart();
	
	empty($_SESSION['tmp_files']) AND $_SESSION['tmp_files'] = array();
	$n = count($_SESSION['tmp_files']);
	while(isset($_SESSION['tmp_files'][$n])) {
		$n++;
	}
	$filesize = filesize($tmpfile);
	$attach = array(
		'url'=>$tmpurl, 
		'path'=>$tmpfile, 
		'orgfilename'=>$name, 
		'filetype'=>$filetype, 
		'filesize'=>$filesize, 
		'width'=>$width, 
		'height'=>$height, 
		'isimage'=>$is_image, 
		'downloads'=>0, 
		'aid'=>'_'.$n
	);
	$_SESSION['tmp_files'][$n] = $attach;
	
	unset($attach['path']);
	
	// hook attach_create_end.php
	
	message(0, $attach);

} elseif($action == 'delete') {
	
	user_login_check();
	$method != 'POST' AND message(-1, lang('method_error'));

	$aid = param(2);
	
	// hook attach_delete_start.php
	
	// 临时的文件 id / temp attach id : _0 _1 _2 _3 ...
	if(substr($aid, 0, 1) == '_') {
		!preg_match('/^_\d+$/', $aid) AND message(-1, lang('item_not_exists', array('item'=>form_esc($aid))));
		$key = intval(substr($aid, 1));
		$tmp_files = _SESSION('tmp_files');
		!isset($tmp_files[$key]) AND message(-1, lang('item_not_exists', array('item'=>$key)));
		$attach = $tmp_files[$key];
		!is_file($attach['path']) AND message(-1, lang('file_not_exists'));
		xn_unlink($attach['path']);
		unset($_SESSION['tmp_files'][$key]);
	} else {
		$aid = intval($aid);
		$attach = attach_read($aid);
		empty($attach) AND message(-1, lang('attach_not_exists'));
		
		$thread = thread__read($attach['tid']);
		empty($thread) AND message(-1, lang('thread_not_exists'));
		$fid = $thread['fid'];
		
		$allowdelete = forum_access_mod($fid, $gid, 'allowdelete');
		!($uid > 0 && $attach['uid'] == $uid) AND !$allowdelete AND message(-1, lang('insufficient_privilege'));
		
		$r = attach_delete($aid);
		$r ===  FALSE AND message(-1, lang('delete_failed'));
	}
	
	// hook attach_delete_end.php
	
	message(0, lang('delete_successfully'));
	
} elseif($action == 'download') {
	
	// hook attach_download_start.php
	
	// 判断权限
	$aid = intval(param(2, 0));
	$attach = attach_read($aid);
	empty($attach) AND message(-1, lang('attach_not_exists'));
	$tid = $attach['tid'];
	$thread = thread__read($tid);
	empty($thread) AND message(-1, lang('thread_not_exists'));
	$fid = $thread['fid'];
	forum_access_user($fid, $gid, 'allowread') OR message(-1, lang('insufficient_visit_forum_privilege'));
	$allowdown = forum_access_user($fid, $gid, 'allowdown');
	empty($allowdown) AND message(-1, lang('insufficient_privilege_to_download'));	
	
	$attachpath = attach_path($attach['filename']);
	!is_file($attachpath) AND message(-1, lang('attach_not_exists'));
	
	// hook attach_output_before.php
	
	attach_update($aid, array('downloads+'=>1));
	
	$orgfilename = str_replace(array("\r", "\n", '"', '\\'), '', (string)$attach['orgfilename']);
	$ascii_name = preg_replace('/[^\x20-\x7E]/', '_', $orgfilename);
	$timefmt = date('D, d M Y H:i:s', $time).' GMT';
	header('Date: '.$timefmt);
	header('Last-Modified: '.$timefmt);
	header('Expires: '.$timefmt);
	header('Cache-control: max-age=86400');
	header('Content-Transfer-Encoding: binary');
	header('Pragma: public');
	header('Content-Disposition: attachment; filename="'.$ascii_name.'"; filename*=UTF-8\'\''.rawurlencode($orgfilename));
	header('Content-Type: application/octet-stream');
	
	// hook attach_download_readfile_before.php
	
	readfile($attachpath);
	exit;
} else {
	message(-1, lang('method_error'));
}

// hook attach_end.php

?>