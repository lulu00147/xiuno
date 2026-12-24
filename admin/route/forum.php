<?php

!defined('DEBUG') AND exit('Access Denied.');

$action = param(1);

// 不允许删除的版块 / system keeped forum
$system_forum = array(1);

// hook admin_forum_start.php

if(empty($action) || $action == 'list') {
	
	// hook admin_forum_list_get_post.php
	
	if($method == 'GET') {
		
		// hook admin_forum_list_get_start.php
		
		$header['title']        = lang('forum_admin');
		$header['mobile_title'] = lang('forum_admin');
	
		$maxfid = forum_maxid();
		
		// hook admin_forum_list_get_end.php
		
		include plugin_include(ADMIN_PATH."view/htm/forum_list.htm");
	
	} elseif($method == 'POST') {
		
		$fidarr = param('fid', array(0));
		$namearr = param('name', array(''));
		$rankarr = param('rank', array(0));
		$iconarr = param('icon', array(''));
		
		// hook admin_forum_list_post_start.php
		
		// 仅接受正整数版块 ID，避免缺失或畸形提交被当作全量删除
		$validfids = array();
		foreach($fidarr as $k=>$v) {
			if(is_int($k) && $k > 0) $validfids[$k] = $v;
		}
		empty($validfids) AND message(-1, lang('data_malformation'));
		$fidarr = $validfids;
		
		foreach($fidarr as $k=>$v) {
			$arr = array(
				'fid'=>$k,
				'name'=>array_value($namearr, $k, ''),
				'rank'=>intval(array_value($rankarr, $k, 0))
			);
			
			if(!isset($forumlist[$k])) {
				// hook admin_forum_list_add_before.php
				forum_create($arr) === FALSE AND message(-1, lang('create_failed'));
			} else {
				// hook admin_forum_list_update_before.php
				forum_update($k, $arr) === FALSE AND message(-1, lang('update_failed'));
			}
			// icon
			if(!empty($iconarr[$k]) && extension_loaded('gd')) {
				$data = base64_decode_file_data(array_value($iconarr, $k));
				$info = $data === FALSE ? FALSE : getimagesizefromstring($data);
				if($info !== FALSE && $info[0] >= 1 && $info[1] >= 1 && $info[0] <= 2000 && $info[1] <= 2000) {
					$img = imagecreatefromstring($data);
					if($img !== FALSE) {
						ob_start();
						imagepng($img);
						$png = ob_get_clean();
						unset($img);
						$iconfile = $conf['upload_path'].'forum/'.intval($k).'.png';
						$icondir = $conf['upload_path'].'forum/';
						!is_dir($icondir) AND xn_mkdir($icondir, 0777, TRUE);
						!is_dir($icondir) AND message(-1, lang('directory_create_failed'));
						if($png === '') message(-1, lang('write_to_file_failed'));
						file_put_contents_atomic($iconfile, $png) === FALSE AND message(-1, lang('write_to_file_failed'));
						forum_update($k, array('icon'=>$time)) === FALSE AND message(-1, lang('update_failed'));
					}
				}
			}
			
			// hook admin_forum_list_post_loop_end.php
		}
		
		// 删除 / delete
		$deletearr = array_diff_key($forumlist, $fidarr);
		foreach($deletearr as $k=>$v) {
			if(in_array($k, $system_forum, TRUE)) continue;
			// hook admin_forum_list_delete_before.php
			forum_delete($k) === FALSE AND message(-1, lang('delete_failed'));
			// hook admin_forum_list_delete_end.php
		}
		
		forum_list_cache_delete();
		
		// hook admin_forum_list_post_end.php
		
		
		
		message(0, lang('save_successfully'));
	} else {
		message(-1, lang('method_error'));
	}

} elseif($action == 'update') {
	
	$_fid = intval(param(2, 0));
	$_forum = forum_read($_fid);
	empty($_forum) AND message(-1, lang('forum_not_exists'));
	
	// hook admin_forum_update_get_post.php
	
	if($method == 'GET') {
		
		$header['title']        = lang('forum_edit');
		$header['mobile_title'] = lang('forum_edit');
	
		// hook admin_forum_update_get_start.php
		
		$accesslist = forum_access_find_by_fid($_fid);
		$accessrows = array();
		foreach($grouplist as $gid=>$g) {
			$row = $accesslist[$gid] ?? array('gid'=>$gid, 'allowread'=>0, 'allowthread'=>0, 'allowpost'=>0, 'allowattach'=>0, 'allowdown'=>0);
			$row['name'] = $g['name'];
			$accessrows[$gid] = $row;
		}
		$accesslist = $accessrows;
		
		$input = array();
		$input['name'] = form_text('name', $_forum['name']);
		$input['rank'] = form_text('rank', $_forum['rank']);
		$input['brief'] = form_textarea('brief', $_forum['brief'], '100%', 80);
		$input['announcement'] = form_textarea('announcement', $_forum['announcement'], '100%', 80);
		$input['accesson'] = form_checkbox('accesson', $_forum['accesson']);
		$input['modnames'] = form_text('modnames', user_ids_to_names($_forum['moduids']));
		
		// hook admin_forum_update_get_end.php
		
		
		include plugin_include(ADMIN_PATH."view/htm/forum_update.htm");
	
	} elseif($method == 'POST') {	
		
		$name = param('name', '');
		$rank = intval(param('rank', 0));
		$brief = param('brief', '');
		$announcement = param('announcement', '');
		$modnames = param('modnames', '');
		$accesson = param('accesson', 0) ? 1 : 0;
		$moduids = user_names_to_ids($modnames);
		
		// hook admin_forum_update_post_start.php
		
		$arr = array (
			'name' => $name,
			'rank' => $rank,
			'brief' => $brief,
			'announcement' => $announcement,
			'moduids' => $moduids,
			'accesson' => $accesson,
		);

		// hook admin_forum_update_post_before.php
		
		db_begin() === FALSE AND message(-1, lang('update_failed'));
		$ok = forum_update($_fid, $arr) !== FALSE;
		if($ok) {
			if($accesson) {
				$allowread = param('allowread', array(0));
				$allowthread = param('allowthread', array(0));
				$allowpost = param('allowpost', array(0));
				$allowattach = param('allowattach', array(0));
				$allowdown = param('allowdown', array(0));
				foreach($grouplist as $_gid=>$v) {
					$access = array (
						'allowread'=>array_value($allowread, $_gid, 0) ? 1 : 0,
						'allowthread'=>array_value($allowthread, $_gid, 0) ? 1 : 0,
						'allowpost'=>array_value($allowpost, $_gid, 0) ? 1 : 0,
						'allowattach'=>array_value($allowattach, $_gid, 0) ? 1 : 0,
						'allowdown'=>array_value($allowdown, $_gid, 0) ? 1 : 0,
					);
					if(forum_access_replace($_fid, $_gid, $access) === FALSE) {
						$ok = FALSE;
						break;
					}
				}
			} else {
				$ok = forum_access_delete_by_fid($_fid) !== FALSE;
			}
		}
		if(!$ok || db_commit() === FALSE) {
			db_rollback();
			message(-1, lang('update_failed'));
		}
		
		// hook admin_forum_update_post_end.php
		
		forum_list_cache_delete();
		
		message(0, lang('edit_sucessfully'));	
	} else {
		message(-1, lang('method_error'));
	}


} elseif($action == 'delete') {
	
	$method != 'POST' AND message(-1, lang('method_error'));
	
	$_fid = intval(param(2, 0));
	$_forum = forum_read($_fid);
	empty($_forum) AND message(-1, lang('forum_not_exists'));
	
	in_array($_fid, $system_forum) AND message(-1, lang('forum_cant_delete_system_reserved'));
	
	// hook admin_forum_delete_start.php

	$n = thread_count(array('fid'=>$_fid));
	$n AND message(-1, lang('forum_delete_thread_before_delete_forum'));

	forum_delete($_fid) === FALSE AND message(-1, lang('delete_failed'));
	
	forum_list_cache_delete();
	
	// hook admin_forum_delete_end.php
	
	message(0, lang('forum_delete_successfully'));
	
} else {
	message(-1, lang('method_error'));
}

// hook admin_forum_end.php

?>