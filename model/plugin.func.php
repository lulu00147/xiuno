<?php

require_once APP_PATH.'model/plugin_compile.func.php';

// 本地插件
$plugin_paths = array();
$plugins = array();

// 在安装、卸载插件的时候，需要先初始化
function plugin_init() {
	global $plugin_paths, $plugins;
	$plugin_paths = glob(APP_PATH.'plugin/*', GLOB_ONLYDIR);
	if(!is_array($plugin_paths)) return;
	foreach($plugin_paths as $path) {
		$dir = file_name($path);
		$conffile = $path.'/conf.json';
		if(!is_file($conffile)) continue;
		$arr = xn_json_decode(file_get_contents($conffile));
		if(empty($arr)) continue;
		$plugins[$dir] = $arr;
		$plugins[$dir]['hooks'] = array();
		$hookpaths = glob(APP_PATH."plugin/$dir/hook/*.*");
		if(is_array($hookpaths)) {
			foreach($hookpaths as $hookpath) {
				$plugins[$dir]['hooks'][file_name($hookpath)] = $hookpath;
			}
		}
		$plugins[$dir] = plugin_read_by_dir($dir);
	}
}

// 返回插件依赖的其他插件（未安装/未启用），空数组表示无依赖
function plugin_dependencies($dir) {
	global $plugins;
	$arr = array();
	foreach($plugins[$dir]['dependencies'] ?? array() as $_dir=>$version) {
		if(!isset($plugins[$_dir]) || empty($plugins[$_dir]['enable'])) {
			$arr[$_dir] = $version;
		}
	}
	return $arr;
}

// 返回依赖当前插件的其他插件
function plugin_by_dependencies($dir) {
	global $plugins;
	$arr = array();
	foreach($plugins as $_dir=>$plugin) {
		if(isset($plugin['dependencies'][$dir]) && !empty($plugin['enable'])) {
			$arr[$_dir] = $plugin['version'];
		}
	}
	return $arr;
}

function plugin_enable($dir) {
	global $plugins;
	if(!isset($plugins[$dir])) return FALSE;
	if(file_replace_var(APP_PATH."plugin/$dir/conf.json", array('enable'=>1), TRUE) === FALSE) return FALSE;
	$plugins[$dir]['enable'] = 1;
	plugin_clear_tmp_dir();
	return TRUE;
}

// 清空编译缓存：删除 tmp 下的全部编译产物（模板 .htm 与源码 .php），保留 .lock 等运行期文件
function plugin_clear_tmp_dir() {
	global $conf;
	$ok = TRUE;
	$files = glob($conf['tmp_path'].'*');
	if(is_array($files)) {
		foreach($files as $file) {
			if(!is_file($file) || str_ends_with($file, '.lock')) continue;
			xn_unlink($file) === FALSE AND $ok = FALSE;
		}
	}
	return $ok;
}

// 插件目录的类型后缀（形如 _type），无下划线返回空串
function plugin_dir_suffix($dir) {
	$pos = strpos((string)$dir, '_');
	return $pos === FALSE ? '' : substr($dir, $pos);
}

function plugin_disable($dir) {
	global $plugins;
	if(!isset($plugins[$dir])) return FALSE;
	if(file_replace_var(APP_PATH."plugin/$dir/conf.json", array('enable'=>0), TRUE) === FALSE) return FALSE;
	$plugins[$dir]['enable'] = 0;
	plugin_clear_tmp_dir();
	return TRUE;
}

function plugin_install($dir) {
	global $plugins;
	if(!isset($plugins[$dir])) return FALSE;
	if(file_replace_var(APP_PATH."plugin/$dir/conf.json", array('installed'=>1, 'enable'=>1), TRUE) === FALSE) return FALSE;
	$plugins[$dir]['installed'] = 1;
	$plugins[$dir]['enable'] = 1;
	plugin_clear_tmp_dir();
	return TRUE;
}

function plugin_unstall($dir) {
	global $plugins;
	if(!isset($plugins[$dir])) return TRUE;
	if(file_replace_var(APP_PATH."plugin/$dir/conf.json", array('installed'=>0, 'enable'=>0), TRUE) === FALSE) return FALSE;
	$plugins[$dir]['installed'] = 0;
	$plugins[$dir]['enable'] = 0;
	plugin_clear_tmp_dir();
	return TRUE;
}

// 读取本地插件信息，补齐默认字段与展示 URL
function plugin_read_by_dir($dir) {
	global $plugins;
	$plugin = $plugins[$dir] ?? array();
	if(!$plugin) return array();
	$defaults = array(
		'name'=>'', 'uid'=>0, 'username'=>'', 'brief'=>'', 'version'=>'1.0', 'bbs_version'=>'4.0',
		'installed'=>0, 'enable'=>0, 'hooks'=>array(), 'hooks_rank'=>array(), 'dependencies'=>array(),
	);
	$plugin += $defaults;
	$plugin['icon_url'] = 'plugin/'.$dir.'/icon.png';
	$plugin['setting_url'] = !empty($plugin['installed']) && is_file(APP_PATH."plugin/$dir/setting.php") ? "plugin-setting-$dir.htm" : '';
	return $plugin;
}
