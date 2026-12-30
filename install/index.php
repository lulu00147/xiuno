<?php

define('DEBUG', 2);
define('APP_PATH', realpath(dirname(__FILE__).'/../').'/');
define('INSTALL_PATH', dirname(__FILE__).'/');

define('MESSAGE_HTM_PATH', INSTALL_PATH.'view/htm/message.htm');

$conf = (include APP_PATH.'conf/conf.default.php');

// 安装界面语言：优先使用上一步选择的语言
$_lang = isset($_COOKIE['lang']) ? $_COOKIE['lang'] : $conf['lang'];
!in_array($_lang, array('zh-cn', 'en-us')) AND $_lang = $conf['lang'];
$conf['lang'] = $_lang;

$conf['log_path'] = APP_PATH.$conf['log_path'];
$conf['tmp_path'] = APP_PATH.$conf['tmp_path'];

include APP_PATH.'xiunophp/xiunophp.php';
include APP_PATH.'model/misc.func.php';
include APP_PATH.'model/plugin.func.php';

$lang = lang_load('bbs', $_lang);
$lang += lang_load('install', $_lang);
$_SERVER['lang'] = $lang;
include APP_PATH.'model/user.func.php';
include APP_PATH.'model/group.func.php';
include APP_PATH.'model/form.func.php';
include APP_PATH.'model/forum.func.php';
include APP_PATH.'model/check.func.php';
include INSTALL_PATH.'install.func.php';

$action = param('action');

// 安装初始化检测,放这里
is_file(APP_PATH.'conf/conf.php') AND message(0, jump(lang('installed_tips'), '../'));


// 第一步，阅读
if(empty($action)) {

	if($method == 'GET') {
		$input = array();
		$input['lang'] = form_select('lang', array('zh-cn'=>'简体中文', 'en-us'=>'English'), $conf['lang']);

		include INSTALL_PATH."view/htm/index.htm";
	} elseif($method == 'POST') {
		$_lang = param('lang');
		!in_array($_lang, array('zh-cn', 'en-us')) AND $_lang = 'zh-cn';
		cookie_set('lang', $_lang, $time + 86400);

		http_location('index.php?action=license');
	} else {
		message(-1, lang('method_error'));
	}

} elseif($action == 'license') {

	$method != 'GET' AND message(-1, lang('method_error'));

	include INSTALL_PATH."view/htm/license.htm";

} elseif($action == 'env') {

	if($method == 'GET') {
		$succeed = 1;
		$env = $write = array();
		install_get_env($env, $write);
		include INSTALL_PATH."view/htm/env.htm";
	} else {
		message(-1, lang('method_error'));
	}

} elseif($action == 'db') {

	!extension_loaded('pdo_sqlite') AND message(-1, lang('evn_not_support_php_sqlite'));
	!extension_loaded('openssl') AND message(-1, lang('evn_not_support_openssl'));

	if($method == 'GET') {

		$succeed = 1;
		$path = './db/xiuno.sqlite';

		include INSTALL_PATH."view/htm/db.htm";

	} elseif($method == 'POST') {

		$adminemail = param('adminemail', '');
		$adminuser = param('adminuser', '');
		$adminpass = param('adminpass', '');

		empty($adminuser) AND message('adminuser', lang('adminuser_is_empty'));
		empty($adminpass) AND message('adminpass', lang('adminpass_is_empty'));
		empty($adminemail) AND message('adminemail', lang('adminemail_is_empty'));
		!is_username($adminuser, $err) AND message('adminuser', $err);
		!is_password($adminpass, $err) AND message('adminpass', $err);
		!is_email($adminemail, $err) AND message('adminemail', $err);

		$path = trim((string)param('path', ''));
		empty($path) AND message('path', lang('dbpath_is_empty'));

		$conf['db'] = array(
			'type' => 'pdo_sqlite',
			'pdo_sqlite' => array(
				'master' => array('host' => $path, 'tablepre' => 'bbs_'),
			),
		);

		$_SERVER['db'] = $db = db_new($conf['db']);
		db_connect($db) === FALSE AND message(-1, form_esc("$errstr (errno: $errno)"));

 		// 安装脚本不再 DROP 表：已有数据库必须明确拒绝，避免“只删 conf”重装时清空整库
 		$tablepre = $conf['db']['pdo_sqlite']['master']['tablepre'];
 		$db->sql_find_one("SELECT name FROM sqlite_master WHERE type='table' AND name=?", array($tablepre.'user')) AND message(-1, lang('db_already_exists'));
 
		// 连接成功以后，开始建表并导入初始数据
		install_sql_file(INSTALL_PATH.'install_sqlite.sql');

		// 缓存复用当前数据库连接
		$_SERVER['cache'] = $cache = !empty($conf['cache']) ? cache_new($conf['cache'], $db) : NULL;

		// 管理员密码（先写数据，最后写配置，避免中途失败留下 installed=1 的半成品配置）
		$update = array('username'=>$adminuser, 'email'=>$adminemail, 'password'=>user_password_hash($adminpass), 'create_date'=>$time, 'create_ip'=>$longip);
		db_update('user', array('uid'=>1), $update) === FALSE AND message(-1, lang('install_failed'));

		// 处理语言包
		foreach(array(0, 1, 2, 4, 5, 6, 7, 101) as $gid) {
			group_update($gid, array('name'=>lang('group_'.$gid))) === FALSE AND message(-1, lang('install_failed'));
		}

		forum_update(1, array('name'=>lang('default_forum_name'), 'brief'=>lang('default_forum_brief'))) === FALSE AND message(-1, lang('install_failed'));

		foreach(array('upload', 'upload/tmp', 'upload/attach', 'upload/avatar', 'upload/forum') as $dir) {
			$dir = APP_PATH.$dir;
			(!is_dir($dir) && !xn_mkdir($dir, 0777)) AND message(-1, lang('directory_create_failed'));
		}

		// 最后写入配置
		$conffile = APP_PATH.'conf/conf.php';
		copy(APP_PATH.'conf/conf.default.php', $conffile) OR message(-1, lang('please_set_conf_file_writable'));
		$replace = array();
		$replace['db'] = $conf['db'];
		$replace['lang'] = $_lang;
		$replace['auth_key'] = xn_rand(64);
		$replace['installed'] = 1;
		if(file_replace_var($conffile, $replace) === FALSE) {
			xn_unlink($conffile);
			xn_unlink(file_backname($conffile));
			message(-1, lang('please_set_conf_file_writable'));
		}

		message(0, jump(lang('conguralation_installed'), '../'));
	} else {
		message(-1, lang('method_error'));
	}
}

?>
