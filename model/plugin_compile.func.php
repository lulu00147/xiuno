<?php

// 模板/源码编译与插件钩子合并（独立于后台插件管理）

$g_include_slot_kv = array();

function plugin_include($srcfile) {
	global $conf, $g_include_slot_kv;
	$len = strlen(APP_PATH);
	$tmpfile = $conf['tmp_path'].substr(str_replace(array('/', '\\'), '_', $srcfile), $len);
	clearstatcache(TRUE, $srcfile);
	clearstatcache(TRUE, $tmpfile);
	$stale = !is_file($tmpfile) || DEBUG > 1 || plugin_template_mtime($srcfile) > filemtime($tmpfile);
	if($stale) {
		$s = plugin_compile_srcfile($srcfile);
		$g_include_slot_kv = array();
		for($i = 0; $i < 10; $i++) {
			$s = preg_replace_callback('#<template\sinclude="(.*?)">(.*?)</template>#is', 'plugin_include_slot', $s);
			if(!str_contains($s, '<template')) break;
		}
		$s = plugin_compile_content($s);
		if(file_put_contents_atomic($tmpfile, $s) === FALSE) return $srcfile;
	}
	return $tmpfile;
}

// 模板路径统一解析：相对路径按 APP_PATH 定位，绝对路径原样返回
function plugin_template_path($file) {
	$file = (string)$file;
	if(preg_match('#^([A-Za-z]:[\\\\/]|/)#', $file)) return $file;
	return APP_PATH.preg_replace('#^\\./#', '', $file);
}

// 模板文件及其 <template include> 依赖的最新修改时间，避免被包含模板更新后仍命中旧编译缓存
function plugin_template_mtime($srcfile) {
	$mtime = is_file($srcfile) ? filemtime($srcfile) : 0;
	if(!str_ends_with((string)$srcfile, '.htm')) return $mtime;
	$pending = array($srcfile);
	$seen = array();
	for($i = 0; $i < 10 && $pending; $i++) {
		$next = array();
		foreach($pending as $file) {
			$filekey = (string)$file;
			if(isset($seen[$filekey]) || !is_file($filekey)) continue;
			$seen[$filekey] = TRUE;
			$s = file_get_contents($filekey);
			if($s === FALSE || !str_contains($s, '<template')) continue;
			if(!preg_match_all('#<template\s+include="([^"]+)"#i', $s, $m)) continue;
			foreach($m[1] as $inc) {
				$inc = plugin_template_path($inc);
				clearstatcache(TRUE, $inc);
				if(!is_file($inc)) continue;
				$t = filemtime($inc);
				if($t > $mtime) $mtime = $t;
				$next[] = $inc;
			}
		}
		$pending = $next;
	}
	return $mtime;
}

function plugin_include_slot($m) {
	global $g_include_slot_kv;
	$file = plugin_template_path($m[1]);
	$r = is_file($file) ? (string)file_get_contents($file) : '';
	preg_match_all('#<slot\sname="(.*?)">(.*?)</slot>#is', $m[2], $m2);
	if(!empty($m2[1])) {
		$g_include_slot_kv += array_combine($m2[1], $m2[2]);
		foreach($g_include_slot_kv as $slot=>$content) {
			$r = preg_replace_callback('#<slot\sname="'.preg_quote($slot, '#').'"\s*/>#is', function() use ($content) {
				return $content;
			}, $r);
		}
	}
	return $r;
}

// 已启用并安装的插件目录与配置
function plugin_paths_enabled() {
	static $loaded = FALSE, $return_paths = array();
	if($loaded) return $return_paths;
	$loaded = TRUE;
	$plugin_paths = glob(APP_PATH.'plugin/*', GLOB_ONLYDIR);
	if(!is_array($plugin_paths)) return $return_paths;
	foreach($plugin_paths as $path) {
		$conffile = $path.'/conf.json';
		if(!is_file($conffile)) continue;
		$pconf = xn_json_decode(file_get_contents($conffile));
		if(empty($pconf['enable']) || empty($pconf['installed'])) continue;
		$return_paths[$path] = $pconf;
	}
	return $return_paths;
}

// 编译源文件，把插件合并到该文件
function plugin_compile_srcfile($srcfile) {
	global $conf;
	if(!empty($conf['disabled_plugin'])) return (string)file_get_contents($srcfile);
	$srcfile = plugin_find_overwrite($srcfile);
	return plugin_compile_content((string)file_get_contents($srcfile));
}

// 对已读入的源码执行钩子合并，最多支持 10 层
function plugin_compile_content($s) {
	global $conf;
	if(!empty($conf['disabled_plugin'])) return $s;
	for($i = 0; $i < 10; $i++) {
		if(!str_contains($s, '<!--{hook') && !str_contains($s, '// hook')) break;
		$s = preg_replace('#<!--{hook\s+(.*?)}-->#', '// hook \\1', $s);
		$s = preg_replace_callback('#//\s*hook\s+(\S+)#is', 'plugin_compile_srcfile_callback', $s);
	}
	return $s;
}

// 只返回一个权重最高的 overwrite 文件
function plugin_find_overwrite($srcfile) {
	$plugin_paths = plugin_paths_enabled();
	$len = strlen(APP_PATH);
	$filepath_half = substr($srcfile, $len);
	$returnfile = $srcfile;
	$maxrank = NULL;
	foreach($plugin_paths as $path=>$pconf) {
		$dir = file_name($path);
		$overwrite_file = APP_PATH."plugin/$dir/overwrite/$filepath_half";
		if(!is_file($overwrite_file)) continue;
		$rank = $pconf['overwrites_rank'][$filepath_half] ?? 0;
		if($maxrank === NULL || $rank > $maxrank) {
			$returnfile = $overwrite_file;
			$maxrank = $rank;
		}
	}
	return $returnfile;
}

function plugin_compile_srcfile_callback($m) {
	static $hooks = NULL;
	if($hooks === NULL) {
		$hooks = array();
		foreach(plugin_paths_enabled() as $path=>$pconf) {
			$dir = file_name($path);
			$hookpaths = glob(APP_PATH."plugin/$dir/hook/*.*");
			if(!is_array($hookpaths)) continue;
			foreach($hookpaths as $hookpath) {
				$hookname = file_name($hookpath);
				$rank = $pconf['hooks_rank'][$hookname] ?? 0;
				$hooks[$hookname][] = array('hookpath'=>$hookpath, 'rank'=>$rank);
			}
		}
		foreach($hooks as $hookname=>$arrlist) {
			$arrlist = arrlist_multisort($arrlist, 'rank', FALSE);
			$hooks[$hookname] = arrlist_values($arrlist, 'hookpath');
		}
	}
	$s = '';
	$hookname = $m[1];
	if(empty($hooks[$hookname])) return $s;
	$fileext = file_ext($hookname);
	foreach($hooks[$hookname] as $path) {
		$t = (string)file_get_contents($path);
		if($fileext === 'php' && preg_match('#^\s*<\?php\s+exit;#is', $t)) {
			$t = preg_replace('#^\s*<\?php\s*exit;(.*?)(?:\?>)?\s*$#is', '\\1', $t);
		}
		$s .= $t;
	}
	return $s;
}
