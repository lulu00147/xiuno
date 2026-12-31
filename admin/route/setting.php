<?php

!defined('DEBUG') AND exit('Access Denied.');

$action = param(1);

// hook admin_setting_start.php

if($action == 'base') {
	
	// hook admin_setting_base_get_post.php
	
	if($method == 'GET') {
		
		// hook admin_setting_base_get_start.php
		
		$input = array();
		$input['sitename'] = form_text('sitename', $conf['sitename']);
		$input['sitebrief'] = form_textarea('sitebrief', $conf['sitebrief'], '100%', 100);
		$input['runlevel'] = form_radio('runlevel', array(0=>lang('runlevel_0'), 1=>lang('runlevel_1'), 2=>lang('runlevel_2'), 3=>lang('runlevel_3'), 4=>lang('runlevel_4'), 5=>lang('runlevel_5')), $conf['runlevel']);
		$input['user_create_on'] = form_radio_yes_no('user_create_on', $conf['user_create_on']);
		$input['lang'] = form_select('lang', array('zh-cn'=>lang('lang_zh_cn'), 'en-us'=>lang('lang_en_us')), $conf['lang']);
		$input['url_rewrite_on'] = form_radio_yes_no('url_rewrite_on', $conf['url_rewrite_on']);
		$input['cdn_on'] = form_radio_yes_no('cdn_on', $conf['cdn_on']);
		$input['pagesize'] = form_text('pagesize', $conf['pagesize'], 100);
		$input['postlist_pagesize'] = form_text('postlist_pagesize', $conf['postlist_pagesize'], 100);
		
		$header['title'] = lang('admin_site_setting');
		$header['mobile_title'] =lang('admin_site_setting');
		
		// hook admin_setting_base_get_end.php
		
		include plugin_include(ADMIN_PATH.'view/htm/setting_base.htm');
		
	} elseif($method == 'POST') {
		
 		// 设置项必须是标量：数组形式会被参数层转成默认值（runlevel 变 0 导致停站、名称变空）
 		foreach(array('sitename', 'sitebrief', 'runlevel', 'user_create_on', 'url_rewrite_on', 'cdn_on', 'pagesize', 'postlist_pagesize', 'lang') as $pk) {
 			isset($_REQUEST[$pk]) && !is_scalar($_REQUEST[$pk]) AND message(-1, lang('data_malformation'));
 		}
 		
		$sitebrief = param('sitebrief', '');
		$sitename = param('sitename', '');
		$runlevel = intval(param('runlevel', 0));
		!in_array($runlevel, array(0, 1, 2, 3, 4, 5), TRUE) AND $runlevel = intval($conf['runlevel']);
		$user_create_on = param('user_create_on', 0) ? 1 : 0;
		$url_rewrite_on = intval(param('url_rewrite_on', 0));
		!in_array($url_rewrite_on, array(0, 1, 2, 3), TRUE) AND $url_rewrite_on = intval($conf['url_rewrite_on'] ?? 0);
		$cdn_on = param('cdn_on', 0) ? 1 : 0;
		$pagesize = max(1, intval(param('pagesize', 0)));
		$postlist_pagesize = max(1, intval(param('postlist_pagesize', 0)));
		
		$_lang = param('lang');
		!in_array($_lang, array('zh-cn', 'en-us')) AND $_lang = $conf['lang'];
		
		// hook admin_setting_base_post_start.php
		
		$replace = array();
		$replace['sitename'] = $sitename;
		$replace['sitebrief'] = $sitebrief;
		$replace['runlevel'] = $runlevel;
		$replace['user_create_on'] = $user_create_on;
		$replace['lang'] = $_lang;
		$replace['url_rewrite_on'] = $url_rewrite_on;
		$replace['cdn_on'] = $cdn_on;
		$replace['pagesize'] = $pagesize;
		$replace['postlist_pagesize'] = $postlist_pagesize;
			
		file_replace_var(APP_PATH.'conf/conf.php', $replace) === FALSE AND message(-1, lang('write_to_file_failed'));
	
		// hook admin_setting_base_post_end.php
		
		message(0, lang('modify_successfully'));
	} else {
		message(-1, lang('method_error'));
	}

} else {
	message(-1, lang('method_error'));
}

// hook admin_setting_end.php

?>
