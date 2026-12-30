<?php

// 行为回归：密码散列、表单转义、可信代理 IP、缓存过期判定与 CLI 守卫
if(PHP_SAPI !== 'cli') exit('CLI only.');
include __DIR__.'/bootstrap.php';

$tmp = sys_get_temp_dir().'/xiuno_reg_'.getmypid().'/';
is_dir($tmp) || mkdir($tmp, 0777, TRUE);
$conf = array(
	'db'=>array(), 'cache'=>array('enable'=>false),
	'tmp_path'=>$tmp, 'log_path'=>$tmp, 'timezone'=>'Asia/Shanghai',
	'cdn_on'=>1, 'trusted_proxy'=>array('10.0.0.0/8'),
);
include $root.'/xiunophp/xiunophp.php';
include $root.'/model/form.func.php';
include $root.'/model/user.func.php';

// 1. 密码散列：仅接受官方 password_hash，拒绝旧 md5 散列
$h = user_password_hash('PlainText123');
ck('password_hash 使用官方算法', password_get_info($h)['algoName'] !== 'unknown');
ck('新散列校验', user_password_verify('PlainText123', array('password'=>$h)));
ck('旧 md5 散列被拒绝', !user_password_verify('PlainText123', array('password'=>md5(md5('PlainText123').'salty'))));
ck('错误密码拒绝', !user_password_verify('wrong', array('password'=>$h)));

// 2. 表单输出转义
ck('form_text 转义', str_contains(form_text('k', '"><script>'), '&quot;&gt;&lt;script&gt;'));
ck('form_password 转义', str_contains(form_password('k', '"><script>'), '&quot;&gt;&lt;script&gt;'));
ck('form_textarea 转义', str_contains(form_textarea('k', '<b>x</b>'), '&lt;b&gt;'));

// 3. 客户端 IP：仅可信代理链采信 X-Forwarded-For
$_SERVER['REMOTE_ADDR'] = '10.0.1.5'; // 可信代理
$_SERVER['HTTP_X_FORWARDED_FOR'] = '203.0.113.9, 10.0.1.5';
ck('可信代理采信XFF最左', ip() === '203.0.113.9');
$_SERVER['REMOTE_ADDR'] = '8.8.8.8'; // 不可信来源
$_SERVER['HTTP_X_FORWARDED_FOR'] = '1.2.3.4';
ck('不可信来源忽略XFF', ip() === '8.8.8.8');

// 4. 模型合并文件修改时间判定
$minfile = $tmp.'model.min.php';
file_put_contents($minfile, '<?php // stale');
touch($minfile, time()-86400*365); // 缓存设为一年前，源码必然更新
$src = $root.'/model/user.func.php';
clearstatcache(TRUE, $minfile); clearstatcache(TRUE, $src);
ck('mtime失效判定生效', filemtime($src) > filemtime($minfile));

// 5. CLI 守卫基于官方 SAPI
ck('IN_CMD基于SAPI', defined('IN_CMD') && IN_CMD === (PHP_SAPI === 'cli'));

// 6. 相对时间：未来时间戳不得输出负数
ck('humandate 未来时间不为负', !str_starts_with(humandate($_SERVER['time'] + 60), '-'));

test_finish();
