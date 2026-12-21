<?php

!defined('DEBUG') AND exit('Access Denied.');

// hook admin_index_menu_after.php

// 只允许管理员访问后台
// Only allow administrators to access admin panel

// 对于越权访问，可以默认为黑客企图，不用友好提示。
// For unauthorized access, can default to the hacking attempt, without a friendly reminder.
if($gid != 1) {
	cookie_clear('bbs_sid');
	http_location(url('../user-login'));
}

// 管理员令牌检查 / check admin token
admin_token_check();

$route = param_word(0);
$route === '' AND $route = 'index';

switch ($route) {
	// hook admin_index_route_case_start.php
	case 'index':		include plugin_include(ADMIN_PATH.'route/index.php'); 	break;
	case 'setting': 	include plugin_include(ADMIN_PATH.'route/setting.php'); 	break;
	case 'forum': 		include plugin_include(ADMIN_PATH.'route/forum.php'); 	break;
	case 'group': 		include plugin_include(ADMIN_PATH.'route/group.php'); 	break;
	case 'other':		include plugin_include(ADMIN_PATH.'route/other.php'); 	break;
	case 'user':		include plugin_include(ADMIN_PATH.'route/user.php'); 		break;
	case 'thread':		include plugin_include(ADMIN_PATH.'route/thread.php'); 		break;
	case 'plugin':		include plugin_include(ADMIN_PATH.'route/plugin.php'); 	break;
	// hook admin_index_route_case_end.php
	default: 
		// hook admin_index_route_case_default.php
		include plugin_include(ADMIN_PATH.'route/index.php'); 	break;
}

?>
