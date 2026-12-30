<?php

!defined('DEBUG') AND exit('Access Denied.');

// hook admin_index_menu_after.php

// 仅允许管理员访问后台；越权访问直接跳转登录页，不给出友好提示
if($gid != 1) {
	cookie_clear('bbs_sid');
	http_location(url('../user-login'));
}

// 校验管理员令牌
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
