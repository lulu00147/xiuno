<?php

// 用法：php tool/resetpw.php <用户名> [新密码]
// 未指定新密码时生成随机密码，避免固定弱口令。仅允许命令行执行。

if(PHP_SAPI !== 'cli') exit('CLI only.');

define('SKIP_ROUTE', 1);
include __DIR__.'/../index.php';

$username = $argv[1] ?? 'admin';
$password = $argv[2] ?? bin2hex(random_bytes(8));
if(!is_password($password, $err)) exit("新密码不合规：$err\n");

$user = user_read_by_username($username);
if(empty($user)) exit("用户不存在：$username\n");

$r = user_update($user['uid'], array(
	'password' => user_password_hash($password),
));
if($r === FALSE) exit("密码重置失败：$username\n");
sess_delete_by_uid($user['uid']);

echo "$username 密码已重设为：$password\n";
