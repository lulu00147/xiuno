<?php

!defined('DEBUG') AND exit('Access Denied.');

$action = param(1);

$system_group = array(0, 1, 2, 3, 4, 5, 6, 7, 101);

// hook admin_group_start.php

if(empty($action) || $action == 'list') {
	
	// hook admin_group_list_get_post.php
	
	if($method == 'GET') {
		
		// hook admin_group_list_get_start.php
		
		$header['title']        = lang('group_admin');
		$header['mobile_title'] = lang('group_admin');
		
		$maxgid = group_maxid();
		
		// hook admin_group_list_get_end.php
		
		include plugin_include(ADMIN_PATH."view/htm/group_list.htm");
	
	} elseif($method == 'POST') {
		
 		// 批量字段必须是数组：标量会被参数层转成空数组，导致组名与积分区间被静默清空
 		foreach(array('_gid', 'name', 'creditsfrom', 'creditsto') as $pk) {
 			isset($_REQUEST[$pk]) && !is_array($_REQUEST[$pk]) AND message(-1, lang('data_malformation'));
 		}
 		
		$gidarr = param('_gid', array());
		$namearr = param('name', array(''));
		$creditsfromarr = param('creditsfrom', array(0));
		$creditstoarr = param('creditsto', array(0));
		
		// hook admin_group_list_post_start.php
		
		// 仅接受非负整数用户组 ID，避免缺失或畸形提交被当作全量删除
		$validgids = array();
		foreach($gidarr as $k=>$v) {
			if(is_int($k) && $k >= 0) $validgids[$k] = $v;
		}
		empty($validgids) AND message(-1, lang('data_malformation'));
		$gidarr = $validgids;
		
		foreach ($gidarr as $k=>$v) {
			$arr = array(
				'gid'=>$k,
				'name'=>array_value($namearr, $k, ''),
				'creditsfrom'=>intval(array_value($creditsfromarr, $k, 0)),
				'creditsto'=>intval(array_value($creditstoarr, $k, 0)),
			);
			if(!isset($grouplist[$k])) {
				// 添加 / add
				group_create($arr) === FALSE AND message(-1, lang('create_failed'));
			} else {
				// 编辑 / edit
				group_update($k, $arr) === FALSE AND message(-1, lang('update_failed'));
			}
		}
		
		// 删除 / delete
		$deletearr = array_diff_key($grouplist, $gidarr);
		foreach($deletearr as $k=>$v) {
			if(in_array($k, $system_group, TRUE)) continue;
			group_delete($k) === FALSE AND message(-1, lang('delete_failed'));
		}
		
		group_list_cache_delete();
		
		// hook admin_group_list_post_end.php
		
		message(0, lang('save_successfully'));
	} else {
		message(-1, lang('method_error'));
	}

} elseif($action == 'update') {
	
	$modperms = array('allowtop', 'allowupdate', 'allowdelete', 'allowmove', 'allowbanuser', 'allowdeleteuser', 'allowviewip');
	$_gid = intval(param(2, 0));
	$_group = group_read($_gid);
	empty($_group) AND message(-1, lang('group_not_exists'));
	
	// hook admin_group_update_get_post.php
	
	if($method == 'GET') {
		
		// hook admin_group_update_get_start.php
		
		$header['title']        = lang('group_admin');
		$header['mobile_title'] = lang('group_admin');
		
		$input = array();
		$input['name'] = form_text('name', $_group['name']);
		$input['creditsfrom'] = form_text('creditsfrom', $_group['creditsfrom']);
		$input['creditsto'] = form_text('creditsto', $_group['creditsto']);
		$input['allowread'] = form_checkbox('allowread', $_group['allowread']);
		$input['allowthread'] = form_checkbox('allowthread', $_group['allowthread'] && $_gid != 0);
		$input['allowpost'] = form_checkbox('allowpost', $_group['allowpost'] && $_gid != 0);
		$input['allowattach'] = form_checkbox('allowattach', $_group['allowattach'] && $_gid != 0);
		$input['allowdown'] = form_checkbox('allowdown', $_group['allowdown']);
		foreach($modperms as $perm) $input[$perm] = form_checkbox($perm, $_group[$perm]);
		
		// hook admin_group_update_get_end.php
		
		include plugin_include(ADMIN_PATH."view/htm/group_update.htm");
	
	} elseif($method == 'POST') {	
		
 		// 用户组编辑字段必须是标量；数组形式会把组名清空、权限归零
 		foreach(array('name', 'creditsfrom', 'creditsto', 'allowread', 'allowthread', 'allowpost', 'allowattach', 'allowdown', 'allowtop', 'allowupdate', 'allowdelete', 'allowmove', 'allowbanuser', 'allowdeleteuser', 'allowviewip') as $pk) {
 			isset($_REQUEST[$pk]) && !is_scalar($_REQUEST[$pk]) AND message(-1, lang('data_malformation'));
 		}
 		
		$name = param('name', '');
		$creditsfrom = intval(param('creditsfrom', 0));
		$creditsto = intval(param('creditsto', 0));
		$allowread = param('allowread', 0) ? 1 : 0;
		$allowthread = param('allowthread', 0) ? 1 : 0;
		$allowpost = param('allowpost', 0) ? 1 : 0;
		$allowattach = param('allowattach', 0) ? 1 : 0;
		$allowdown = param('allowdown', 0) ? 1 : 0;
		if($_gid == 0) {
			$allowthread = $allowpost = $allowattach = 0;
		}
		
		// hook admin_group_update_post_start.php
		
		$arr = array (
			'name'       => $name,
			'creditsfrom' => $creditsfrom,
			'creditsto'   => $creditsto,
			'allowread'  => $allowread,
			'allowthread'  => $allowthread,
			'allowpost'  => $allowpost,
			'allowattach'  => $allowattach,
			'allowdown'  => $allowdown,
			
		);
		if($_gid >=1 && $_gid <= 5) {
			foreach($modperms as $perm) $arr[$perm] = param($perm, 0) ? 1 : 0;
		}
		group_update($_gid, $arr) === FALSE AND message(-1, lang('update_failed'));
		
		// hook admin_group_update_post_end.php
		
		message(0, lang('edit_sucessfully'));	
	} else {
		message(-1, lang('method_error'));
	}
	
} else {
	message(-1, lang('method_error'));
}

// hook admin_group_end.php

?>
