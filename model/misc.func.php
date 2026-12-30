<?php

// hook model_misc_start.php

// 加载内置语言包：包名与语言均走静态分支，避免拼接路径动态包含
function lang_load($pack, $lang = '') {
	global $conf;
	$lang === '' AND $lang = $conf['lang'] ?? 'zh-cn';
	if($lang === 'en-us') {
		if($pack === 'admin') return include plugin_include(APP_PATH.'lang/en-us/bbs_admin.php');
		if($pack === 'install') return include plugin_include(APP_PATH.'lang/en-us/bbs_install.php');
		return include plugin_include(APP_PATH.'lang/en-us/bbs.php');
	}
	if($pack === 'admin') return include plugin_include(APP_PATH.'lang/zh-cn/bbs_admin.php');
	if($pack === 'install') return include plugin_include(APP_PATH.'lang/zh-cn/bbs_install.php');
	return include plugin_include(APP_PATH.'lang/zh-cn/bbs.php');
}

/*
	url("thread-create-1.htm");
	根据 $conf['url_rewrite_on'] 设置，返回以下四种格式：
	?thread-create-1.htm
	thread-create-1.htm
	?/thread/create/1
	/thread/create/1
*/
function url($url, $extra = array()) {
	$conf = _SERVER('conf');
	$mode = intval($conf['url_rewrite_on'] ?? 0);
	
	// hook model_url_start.php
	
	$r = '';
	if($mode === 0 && !$extra && strpos($url, '/') === FALSE) {
		// 默认模式、无路径与附加参数：直接拼接，跳过路径拆分与分支判断
		$r = '?'.$url.'.htm';
	} else {
		$path = $query = '';
		if(strpos($url, '/') !== FALSE) {
			$path = substr($url, 0, strrpos($url, '/') + 1);
			$query = substr($url, strrpos($url, '/') + 1);
		} else {
			$query = $url;
		}
		if($mode === 1) {
			$r = $path . $query . '.htm';
		} elseif($mode === 2) {
			$r = $path . '?' . str_replace('-', '/', $query);
		} elseif($mode === 3) {
			$r = $path . str_replace('-', '/', $query);
		} else {
			$r = $path . '?' . $query . '.htm';
		}
		// 附加参数
		if($extra) {
			$args = http_build_query($extra);
			$sep = strpos($r, '?') === FALSE ? '?' : '&';
			$r .= $sep.$args;
		}
	}
	
	// hook model_url_end.php
	
	return $r;
}


// 检测站点的运行级别（仅面向 Web 访问；命令行工具不受运行级别限制）
function check_runlevel() {
	global $conf, $method, $gid;
	if(IN_CMD) return;
	
	$rules = array(
		'user'=>array('login', 'create', 'logout', 'synlogin')
	);
	
	// hook model_check_runlevel_start.php
	
	if($gid == 1) return;
	$param0 = param(0);
	$param1 = param(1);
	foreach ($rules as $route=>$actions) {
		if($param0 == $route && (empty($actions) || in_array($param1, $actions))) {
			return;
		}
	}
	
	switch ($conf['runlevel']) {
		case 0: message(-1, $conf['runlevel_reason']); break;
		case 1: message(-1, lang('runlevel_reson_1')); break;
		case 2: ($gid == 0 || $method != 'GET') AND message(-1, lang('runlevel_reson_2')); break;
		case 3: $gid == 0 AND message(-1, lang('runlevel_reson_3')); break;
		case 4: $method != 'GET' AND message(-1, lang('runlevel_reson_4')); break;
	}
	// hook model_check_runlevel_end.php
}

/*
	message(0, '登录成功');
	message('password', '密码错误');
	message(-1, '数据库连接失败');
	
	code:
		< 0 全局错误，比如：系统错误：数据库丢失连接/文件不可读写
		= 0 正确
		字符串 一般业务逻辑错误，标识具体字段，比如：'password' 表示密码字段错误
*/
function message($code, $message, $extra = array()) {
	global $ajax, $header, $conf;
	
	$arr = $extra;
	$arr['code'] = $code.'';
	$arr['message'] = $message;
	is_array($header) OR $header = array();
	$header['title'] = $conf['sitename'] ?? '';
	
	// hook model_message_start.php
	
	// 防止 message 本身出现错误死循环
	static $called = FALSE;
	if($called) exit(xn_json_encode($arr));
	$called = TRUE;
	if($ajax) {
		echo xn_json_encode($arr);
	} else {
		if(IN_CMD) {
			if(is_array($message) || is_object($message)) {
				print_r($message);
			} else {
				echo $message;
			}
			exit;
		} else {
			if(defined('MESSAGE_HTM_PATH')) {
				include plugin_include(MESSAGE_HTM_PATH);
			} else {
				include plugin_include(APP_PATH."view/htm/message.htm");
			}
		}
	}
	// hook model_message_end.php
	exit;
}

// 上锁
function xn_lock_start($lockname = '', $life = 10) {
	global $conf, $time;
	$lockfile = $conf['tmp_path'].'lock_'.$lockname.'.lock';
	if(strpos($lockfile, "\0") !== FALSE) return FALSE;
	if(is_file($lockfile)) {
		if($time - filemtime($lockfile) > $life) {
			xn_unlink($lockfile);
		} else {
			return FALSE;
		}
	}
	$fp = is_file($lockfile) ? FALSE : fopen($lockfile, 'x');
	if(!$fp) return FALSE;
	$r = fwrite($fp, (string)$time);
	fclose($fp);
	return $r !== FALSE;
}

// 删除锁
function xn_lock_end($lockname = '') {
	global $conf;
	$lockfile = $conf['tmp_path'].'lock_'.$lockname.'.lock';
	if(strpos($lockfile, "\0") !== FALSE) return;
	xn_unlink($lockfile);
}


// 事务内待删除的磁盘文件：只在最外层提交成功后删除，回滚时丢弃
// 否则「删行后文件先删、外层再回滚」会留下指向已消失文件的记录
$g_tx_unlink_paths = array();

// 登记待删文件；不在事务内则立即删除
function model_unlink_defer($paths) {
	global $db, $g_tx_unlink_paths;
	$depth = $db ? (int)$db->tx_depth : 0;
	foreach((array)$paths as $path) {
		$path = (string)$path;
		if($path === '') continue;
		if($depth === 0) {
			is_file($path) AND xn_unlink($path);
		} else {
			$g_tx_unlink_paths[] = array($depth, $path);
		}
	}
}

// 最外层提交成功后统一删除延迟文件
function model_unlink_flush() {
	global $g_tx_unlink_paths;
	$paths = $g_tx_unlink_paths;
	$g_tx_unlink_paths = array();
	foreach($paths as $item) is_file($item[1]) AND xn_unlink($item[1]);
}

// 回滚后丢弃该层及其内层登记的待删文件，外层登记的保留
function model_unlink_discard($keep_depth) {
	global $g_tx_unlink_paths;
	$remain = array();
	foreach($g_tx_unlink_paths as $item) {
		if($item[0] > $keep_depth) continue;
		$remain[] = $item;
	}
	$g_tx_unlink_paths = $remain;
}

// 事务失败统一回滚：恢复请求级统计并按需失效附件缓存
function model_tx_rollback($snapshot = NULL, $clear_attach = FALSE) {
	global $db;
	db_rollback();
	$db AND model_unlink_discard((int)$db->tx_depth);
	$snapshot !== NULL AND runtime_restore($snapshot);
	$clear_attach AND attach_cache_clear();
	return FALSE;
}

// 事务提交失败按同一规则回滚；顶层提交成功后才删除延迟的磁盘文件
function model_tx_commit($snapshot = NULL, $clear_attach = FALSE) {
	global $db, $g_tx_unlink_paths;
	if(db_commit() === FALSE) return model_tx_rollback($snapshot, $clear_attach);
	$db && (int)$db->tx_depth === 0 && $g_tx_unlink_paths AND model_unlink_flush();
	return TRUE;
}

// xn_html_safe 基于 DOMDocument 白名单过滤，实现见 xiunophp/xn_html_safe.func.php
include_once XIUNOPHP_PATH.'xn_html_safe.func.php';

// hook model_misc_end.php

?>