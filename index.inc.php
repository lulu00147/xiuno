<?php

!defined('DEBUG') AND exit('Access Denied.');

// hook index_inc_start.php

// 语言 / Language
$_SERVER['lang'] = $lang = lang_load('bbs');

// CLI 工具共用同一入口引导，但不启动会话、不做 CSRF 校验
$sid = '';
if(!IN_CMD) {
	$sid = sess_start();
	// 写请求统一校验 CSRF Token
	csrf_check() OR message(-1, lang('csrf_token_invalid'));
}

// 启动期缓存批量预取：组/版块/运行时/全部置顶映射一次取出，后续 cache_get 直接命中请求级池
cache_prefetch(array('grouplist', 'forumlist', 'runtime', 'thread_top_map'));

// 用户组 / Group
$grouplist = group_list_cache();

// 支持 Token 接口（token 与 session 双重登陆机制，方便 REST 接口设计，也方便 $_SESSION 使用）
// Support Token interface (token and session dual match, to facilitate the design of the REST interface, but also to facilitate the use of $_SESSION)
$uid = intval(_SESSION('uid'));
if(empty($uid)) {
	$uid = user_token_get();
	$uid AND $_SESSION['uid'] = $uid;
}
$user = user_read($uid);
if(empty($user)) {
	$uid = 0;
	unset($_SESSION['uid']);
}

$gid = empty($user) ? 0 : intval($user['gid']);
$group = isset($grouplist[$gid]) ? $grouplist[$gid] : $grouplist[0];

// 版块 / Forum
$fid = 0;
$forumlist = forum_list_cache();
$forumlist_show = forum_list_access_filter($forumlist, $gid);	// 有权限查看的板块 / filter no permission forum
$forumarr = arrlist_key_values($forumlist_show, 'fid', 'name');

// 头部 header.inc.htm 
$header = array(
	'title'=>$conf['sitename'],
	'mobile_title'=>'',
	'mobile_link'=>'./',
	'keywords'=>'', // 搜索引擎自行分析 keywords, 自己指定没用 / Search engine automatic analysis of key words, so keep it empty.
	'description'=>strip_tags($conf['sitebrief']),
	'navs'=>array(),
);

// 运行时数据，存放于 cache_set() / runtime data
$runtime = runtime_init();

// 检测站点运行级别 / restricted access
check_runlevel();

$route = param_word(0);
$route === '' AND $route = 'index';

// hook index_inc_route_before.php

if(!defined('SKIP_ROUTE')) {
	
	// 按照使用的频次排序，增加命中率，提高效率
	// According to the frequency of the use of sorting, increase the hit rate, improve efficiency
	switch ($route) {
		// hook index_route_case_start.php
		case 'index': 	include plugin_include(APP_PATH.'route/index.php'); 	break;
		case 'thread':	include plugin_include(APP_PATH.'route/thread.php'); 	break;
		case 'forum': 	include plugin_include(APP_PATH.'route/forum.php'); 	break;
		case 'user': 	include plugin_include(APP_PATH.'route/user.php'); 	break;
		case 'my': 	include plugin_include(APP_PATH.'route/my.php'); 	break;
		case 'attach': 	include plugin_include(APP_PATH.'route/attach.php'); 	break;
		case 'post': 	include plugin_include(APP_PATH.'route/post.php'); 	break;
		case 'mod': 	include plugin_include(APP_PATH.'route/mod.php'); 	break;
		// hook index_route_case_end.php
		default: 
			// hook index_route_case_default.php
			include plugin_include(APP_PATH.'route/index.php'); 	break;
	}
}

// hook index_inc_end.php

?>