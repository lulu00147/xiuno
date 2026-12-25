<?php

function install_get_env(&$env, &$write) {
	$env['php_version']['name'] = lang('php_version');
	$env['php_version']['must'] = TRUE;
	$env['php_version']['current'] = PHP_VERSION;
	$env['php_version']['need'] = '8.6.1';
	$env['php_version']['status'] = version_compare(PHP_VERSION, '8.6.1', '>=');

	$env['pdo_sqlite']['name'] = lang('pdo_sqlite');
	$env['pdo_sqlite']['must'] = TRUE;
	$env['pdo_sqlite']['current'] = extension_loaded('pdo_sqlite') ? 'On' : 'Off';
	$env['pdo_sqlite']['need'] = 'On';
	$env['pdo_sqlite']['status'] = extension_loaded('pdo_sqlite') ? 1 : 0;

	$env['openssl']['name'] = lang('openssl');
	$env['openssl']['must'] = TRUE;
	$env['openssl']['current'] = extension_loaded('openssl') ? 'On' : 'Off';
	$env['openssl']['need'] = 'On';
	$env['openssl']['status'] = extension_loaded('openssl') ? 1 : 0;

	// 必需函数
	$functions = array(
		'glob' => 'function_glob_not_exists',
		'mb_substr' => 'function_mb_substr_not_exists',
	);
	foreach($functions as $fn=>$errkey) {
		$ok = function_exists($fn);
		$env[$fn] = array(
			'name' => $fn.'()',
			'must' => TRUE,
			'need' => lang('supported'),
			'current' => $ok ? lang('supported') : lang('not_supported'),
			'status' => $ok ? 1 : 0,
			'tip' => $ok ? '' : lang($errkey),
		);
	}

	// 目录可写
	$writedir = array(
		'../conf/',
		'../db/',
		'../log/',
		'../tmp/',
		'../upload/',
		'../plugin/'
	);

	$write = array();
	foreach($writedir as $dir) {
		$write[$dir] = xn_is_writable(APP_PATH.substr($dir, 3));
	}
}

function install_sql_file($sqlfile) {
	global $errno, $errstr;
	$s = file_get_contents($sqlfile);
	$s === FALSE AND message(-1, lang('install_failed'));
	$s = str_replace(";\r\n", ";\n", $s);
	$arr = explode(";\n", $s);
	// SQLite 支持事务内 DDL，整包安装合并为一次提交
	db_begin() === FALSE AND message(-1, form_esc("开启事务失败: $errstr (errno: $errno)"));
	foreach($arr as $sql) {
		$sql = trim($sql);
		if($sql === '') continue;
		if(db_exec($sql) === FALSE) {
			$e_errno = $errno;
			$e_errstr = $errstr;
			db_rollback();
			message(-1, form_esc("sql: $sql, errno: $e_errno, errstr: $e_errstr"));
		}
	}
	db_commit() === FALSE AND message(-1, form_esc("提交事务失败: $errstr (errno: $errno)"));
}

?>
