<?php

!defined('DEBUG') AND exit('Access Denied.');

$action = param(1, 'cache');

// hook admin_other_start.php

if($action == 'cache') {
	
	// hook admin_other_cache_get_post.php
	
	if($method == 'GET') {
		
		// hook admin_other_cache_get_end.php
		
		$header['title'] = lang('admin_clear_cache');
		$header['mobile_title'] = lang('admin_clear_cache');
		$input = array();
		$input['clear_tmp'] = form_checkbox('clear_tmp', 1);
		$input['clear_cache'] = form_checkbox('clear_cache', 1);
		include plugin_include(ADMIN_PATH.'view/htm/other_cache.htm');
		
	} elseif($method == 'POST') {
		
		$clear_tmp = param('clear_tmp');
		$clear_cache = param('clear_cache');
		
		if($clear_cache && !empty($conf['cache']['enable'])) {
			cache_truncate() === FALSE AND message(-1, lang('update_failed'));
		}
		if($clear_tmp) {
			$r = plugin_clear_tmp_dir();
			$r === FALSE AND message(-1, lang('delete_failed'));
		}
	
		// hook admin_other_cache_post_end.php
		
		message(0, lang('admin_clear_successfully'));
	} else {
		message(-1, lang('method_error'));
	}
} else {
	message(-1, lang('method_error'));
}

// hook admin_other_end.php

?>