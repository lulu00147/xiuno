<?php

// hook admin_func_start.php

// 有部分用户
define('XN_ADMIN_BIND_IP', array_value($conf, 'admin_bind_ip'));

function admin_token_key() {
	global $longip, $useragent;
	return hash_hmac('sha256', (XN_ADMIN_BIND_IP ? $longip : '').$useragent, xn_key());
}

function admin_token_check() {
	global $longip, $time;
	$key = admin_token_key();
	
	// hook admin_token_check_start.php
	
	$admin_token = param('bbs_admin_token', '');
	if(empty($admin_token)) {
		$_REQUEST[0] = 'index';
		$_REQUEST[1] = 'login';
	} else {
		$s = xn_decrypt($admin_token, $key);
		if($s === '') {
			cookie_clear('bbs_admin_token');
			message(-1, lang('admin_token_expiry'));
		}
		$arr = explode("\t", $s);
		if(count($arr) != 2) {
			cookie_clear('bbs_admin_token');
			message(-1, lang('admin_token_expiry'));
		}
		list($_ip, $_time) = $arr;
		$_time = intval($_time);
		
		// 后台超过 3600 自动退出。
		if((XN_ADMIN_BIND_IP && $_ip != $longip) || $time - $_time > 3600) {
			cookie_clear('bbs_admin_token');
			message(-1, lang('admin_token_expiry'));
		}
		
		// 超过半小时，重新发新令牌，防止过期
		if($time - $_time > 1800) {
			admin_token_set();
		}
	}
	// hook admin_token_check_end.php
}

function admin_token_set() {
	global $longip, $time;
	$key = admin_token_key();
	
	// hook admin_token_set_start.php
	
	$s = "$longip	$time";
	$admin_token = xn_encrypt($s, $key);
	cookie_set('bbs_admin_token', $admin_token, $time + 3600);
	
	// hook admin_token_set_end.php
}

function admin_token_clean() {
	cookie_clear('bbs_admin_token');
	
	// hook admin_token_clean_start.php
}

// 后台模板引用资源时补全上一级目录；绝对地址/协议相对地址保持不变
function admin_asset_url($url) {
	$url = (string)$url;
	return (str_starts_with($url, '/') || str_contains($url, '://')) ? $url : '../'.$url;
}

// bootstrap style
function admin_tab_active($arr, $active) {
	// hook admin_tab_active_start.php
	$s = '';
	foreach ($arr as $k=>$v) {
		$s .= '<a role="button" class="btn btn-secondary'.($active == $k ? ' active' : '').'" href="'.form_esc($v['url']).'">'.form_esc($v['text']).'</a>';
	}
	// hook admin_tab_active_end.php
	return $s;
}

// hook admin_func_end.php

?>