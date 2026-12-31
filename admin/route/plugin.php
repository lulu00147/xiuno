<?php

!defined('DEBUG') AND exit('Access Denied.');

$action = param(1, 'local');

// 插件状态变更必须走 POST，避免 GET 链接被跨站触发
if(in_array($action, array('install', 'unstall', 'enable', 'disable'), TRUE) && $method != 'POST') {
	message(-1, lang('method_error'));
}

// 初始化插件变量
plugin_init();

if($action === 'read') {

	$dir = param_word(2);
	plugin_check_exists($dir);
	$plugin = plugin_read_by_dir($dir);
	$header['title'] = lang('plugin_detail').'-'.$plugin['name'];
	$header['mobile_title'] = $plugin['name'];
	include plugin_include(ADMIN_PATH.'view/htm/plugin_read.htm');

} elseif($action === 'install') {

	$dir = param_word(2);
	$name = plugin_action_check($dir, 'install');
	!empty($plugins[$dir]['installed']) AND message(-1, lang('plugin_already_installed'));
	plugin_lock_start();
	if(plugin_install($dir) === FALSE) {
		plugin_lock_end();
		message(-1, lang('write_to_file_failed'));
	}
	// 脚本必须在全局作用域 include：插件可访问 $conf/$plugins/$user 等全局变量
	$file = plugin_script_file($dir, 'install');
	if($file !== FALSE) {
		include plugin_include($file);
	}
	plugin_lock_end();
	
	// 卸载同类插件，防止安装类似插件
	$suffix = plugin_dir_suffix($dir);
	if($suffix !== '') {
		foreach($plugins as $_dir=>$_plugin) {
			if($_dir !== $dir && plugin_dir_suffix($_dir) === $suffix) {
				// 不能自动卸载新插件的依赖：否则安装完成后依赖立即缺失，插件无法工作
				if(!empty($plugins[$dir]['dependencies'][$_dir])) continue;
				plugin_unstall($_dir) === FALSE AND message(-1, lang('write_to_file_failed'));
				// 自动卸载与手动卸载保持一致：执行旧插件的卸载脚本，清理其数据/文件
				$ufile = plugin_script_file($_dir, 'unstall');
				if($ufile !== FALSE) {
					include plugin_include($ufile);
				}
			}
		}
	}
	message(0, jump(lang('plugin_install_sucessfully', array('name'=>$name)), http_referer(), 3));

} elseif($action === 'unstall') {

	$dir = param_word(2);
	$name = plugin_action_check($dir, 'unstall');
	empty($plugins[$dir]['installed']) AND message(-1, lang('plugin_not_installed'));
	plugin_lock_start();
	if(plugin_unstall($dir) === FALSE) {
		plugin_lock_end();
		message(-1, lang('write_to_file_failed'));
	}
	$file = plugin_script_file($dir, 'unstall');
	if($file !== FALSE) {
		include plugin_include($file);
	}
	plugin_lock_end();
	message(0, jump(lang('plugin_unstall_sucessfully', array('name'=>$name, 'dir'=>"plugin/$dir")), http_referer(), 5));

} elseif($action === 'enable') {

	$dir = param_word(2);
	$name = plugin_action_check($dir, 'install');
	empty($plugins[$dir]['installed']) AND message(-1, lang('plugin_not_installed'));
	plugin_lock_start();
	if(plugin_enable($dir) === FALSE) {
		plugin_lock_end();
		message(-1, lang('write_to_file_failed'));
	}
	plugin_lock_end();
	message(0, jump(lang('plugin_enable_sucessfully', array('name'=>$name)), http_referer(), 1));

} elseif($action === 'disable') {

	$dir = param_word(2);
	$name = plugin_action_check($dir, 'unstall');
	empty($plugins[$dir]['installed']) AND message(-1, lang('plugin_not_installed'));
	plugin_lock_start();
	if(plugin_disable($dir) === FALSE) {
		plugin_lock_end();
		message(-1, lang('write_to_file_failed'));
	}
	plugin_lock_end();
	message(0, jump(lang('plugin_disable_sucessfully', array('name'=>$name)), http_referer(), 3));

} elseif($action === 'setting') {

	$dir = param_word(2);
	$file = plugin_script_file($dir, 'setting');
	$file === FALSE AND message(-1, lang('plugin_not_exists'));
	include plugin_include($file);

} else {

	$pluginlist = $plugins;
	$header['title'] = lang('local_plugin');
	$header['mobile_title'] = lang('local_plugin');
	include plugin_include(ADMIN_PATH.'view/htm/plugin_list.htm');
}

// 校验目录与依赖必须在加锁前完成：message() 会直接 exit，校验失败不应留下锁文件
function plugin_action_check($dir, $action) {
	global $plugins;
	plugin_check_exists($dir);
	$dep = ($action === 'install' || $action === 'enable') ? 'install' : 'unstall';
	plugin_check_dependency($dir, $dep);
	return $plugins[$dir]['name'];
}

function plugin_check_dependency($dir, $action = 'install') {
	global $plugins;
	$name = $plugins[$dir]['name'];
	if($action === 'install') {
		$arr = plugin_dependencies($dir);
		!empty($arr) AND message(-1, lang('plugin_dependency_following', array('name'=>$name, 's'=>plugin_dependency_arr_to_links($arr))));
	} else {
		$arr = plugin_by_dependencies($dir);
		!empty($arr) AND message(-1, lang('plugin_being_dependent_cant_delete', array('name'=>$name, 's'=>plugin_dependency_arr_to_links($arr))));
	}
}

function plugin_dependency_arr_to_links($arr) {
	global $plugins;
	$s = '';
	foreach($arr as $dir=>$version) {
		$name = $plugins[$dir]['name'] ?? $dir;
		$url = form_esc(url("plugin-read-$dir"));
		$s .= ' <a href="'.$url.'">【'.form_esc($name).'】</a> ';
	}
	return $s;
}

function plugin_check_exists($dir) {
	global $plugins;
	!is_word($dir) AND message(-1, lang('plugin_name_error'));
	!isset($plugins[$dir]) AND message(-1, lang('plugin_not_exists'));
}

// 插件脚本路径统一校验：目录须为已登记插件，脚本名限定白名单；不存在返回 FALSE
// 调用方必须在全局作用域 include 返回的路径，插件脚本才能访问 $conf/$plugins/$user 等全局变量
function plugin_script_file($dir, $script) {
	!in_array($script, array('install', 'unstall', 'setting'), TRUE) AND message(-1, lang('plugin_not_exists'));
	plugin_check_exists($dir);
	$file = APP_PATH."plugin/$dir/$script.php";
	return is_file($file) ? $file : FALSE;
}

function plugin_lock_start() {
	global $route, $action;
	!xn_lock_start($route.'_'.$action) AND message(-1, lang('plugin_task_locked'));
}

function plugin_lock_end() {
	global $route, $action;
	xn_lock_end($route.'_'.$action);
}
