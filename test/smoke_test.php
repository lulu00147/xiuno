<?php

// 冒烟测试：URL 路由、SQL 条件拼装、IP、密码散列、表单转义与路由文件完整性（不依赖数据库）
if(PHP_SAPI !== 'cli') exit('CLI only.');
include __DIR__.'/bootstrap.php';

$conf = array(
	'db'=>array(), 'cache'=>array(),
	'tmp_path'=>sys_get_temp_dir().'/', 'log_path'=>sys_get_temp_dir().'/',
	'timezone'=>'Asia/Shanghai',
);
include $root.'/xiunophp/xiunophp.php';
include $root.'/model/form.func.php';
include $root.'/model/user.func.php';

ck('PHP 8.6.1+', version_compare(PHP_VERSION, '8.6.1', '>='));

$route = xn_url_parse('/thread-create-1.htm');
ck('xn_url_parse', ($route[0] ?? '') === 'thread' && ($route[1] ?? '') === 'create' && ($route[2] ?? '') === '1');
$route = xn_url_parse('/admin/index.php');
ck('xn_url_parse 剥离入口脚本后缀', ($route[0] ?? '') === 'index');
$route = xn_url_parse_path_format('/user/login?a=1&b=2');
ck('path 格式 URL 路由段不混入查询串', ($route[0] ?? '') === 'user' && ($route[1] ?? '') === 'login' && ($route['a'] ?? '') === '1');
$route = xn_url_parse_path_format('/user/login?0=evil&a=1');
ck('path 格式 URL 查询串数字键不篡改路由段', ($route[0] ?? '') === 'user' && ($route[1] ?? '') === 'login' && ($route['a'] ?? '') === '1');
// 伪静态 2 生成的链接经规范化后与模式 3 请求同形，必须按路径格式解析
$_SERVER['conf']['url_rewrite_on'] = 2;
$route = xn_url_parse('/thread/create/1');
ck('伪静态模式 2 路径解析', ($route[0] ?? '') === 'thread' && ($route[1] ?? '') === 'create' && ($route[2] ?? '') === '1');
$route = xn_url_parse('/thread/123&page=2');
ck('伪静态模式 2 附加参数解析', ($route[0] ?? '') === 'thread' && ($route[1] ?? '') === '123' && ($route['page'] ?? '') === '2');
$_SERVER['conf']['url_rewrite_on'] = 0;
$_SERVER['REQUEST_URI'] = '/bbs/thread-1.htm?x=/a/b';
xn_url_parse('/bbs/thread-1.htm?x=/a/b');
ck('REQUEST_URI_NO_PATH 不被查询串斜杠截断', ($_SERVER['REQUEST_URI_NO_PATH'] ?? '') === 'thread-1.htm?x=/a/b');
$parsed = xn_url_parse(request_uri_normalize('/index.php?index.htm&cursor=9300043&dir=next'));
ck('纯游标 URL 无页码仍解析路由与游标', ($parsed[0] ?? '') === 'index' && ($parsed['cursor'] ?? '') === '9300043'
	&& ($parsed['dir'] ?? '') === 'next' && !isset($parsed[1]));
$parsed = xn_url_parse('/forum-1.htm?orderby=lastpid&cursor=9300043&dir=prev');
ck('版块游标 URL 保留 fid/orderby 与方向', ($parsed[0] ?? '') === 'forum' && ($parsed[1] ?? '') === '1'
	&& ($parsed['orderby'] ?? '') === 'lastpid' && ($parsed['cursor'] ?? '') === '9300043' && ($parsed['dir'] ?? '') === 'prev');
$_SERVER['REQUEST_URI'] = '/bbs/?thread-1.htm';
xn_url_parse('/bbs/?thread-1.htm');
ck('REQUEST_URI_NO_PATH 根目录查询串', ($_SERVER['REQUEST_URI_NO_PATH'] ?? '') === '?thread-1.htm');
$_GET = array();
$_SERVER['REQUEST_URI'] = '';
$errno = 0; $errstr = '';
db_errno_errstr(FALSE, NULL, 'SELECT 1');
ck('db_errno_errstr 无驱动时不报错', $errno === -1 && $errstr === 'database unavailable');

$h = pagination('/?p={page}', 100, 5, 10, '/?p=4&cursor=11&dir=prev', '/?p=6&cursor=9&dir=next');
$hc = pagination_cursor('/?index.htm&cursor=9&dir=prev', '/?index.htm&cursor=1&dir=next');
ck('pagination_cursor 仅输出上一页/下一页', str_contains($hc, 'cursor=9&amp;dir=prev') && str_contains($hc, 'cursor=1&amp;dir=next')
	&& !str_contains($hc, 'page=') && pagination_cursor('', '') === '');
ck('pagination 相邻页优先使用游标链接', str_contains($h, 'p=4&amp;cursor=11&amp;dir=prev') && str_contains($h, 'p=6&amp;cursor=9&amp;dir=next')
	&& str_contains($h, '>◀<') && str_contains($h, '>▶<') && str_contains($h, 'p=1'));

$p = array();
$sql = db_cond_to_params(array('tid'=>array(2, 3)), $p);
ck('db_cond_to_params 多值', str_contains($sql, '`tid` IN (?,?)') && $p === array(2, 3));
$p = array();
$sql = db_cond_to_params(array('tid'=>array(2)), $p);
ck('db_cond_to_params 单值列表退化为等值', str_contains($sql, '`tid`=?') && $p === array(2));
$p = array();
ck('db_cond_to_params 空值', str_contains(db_cond_to_params(array('tid'=>array()), $p), '1=0'));
$_REQUEST['raw'] = "a'\"<b>";
ck('param 默认返回原始值', param('raw') === "a'\"<b>");

$p = array();
ck('db_cond_to_params 非法操作符不命中', str_contains(db_cond_to_params(array('tid'=>array('DROP'=>'x')), $p), '1=0'));
ck('ip_valid', ip_valid('1.2.3.4') && !ip_valid('999.1.1.1'));
ck('ip_in_list CIDR', ip_in_list('10.0.1.2', array('10.0.0.0/8')) && !ip_in_list('11.0.0.1', array('10.0.0.0/8')));

$pwd = 'SmokeTest-2026';
$hash = user_password_hash($pwd);
ck('password_hash', password_get_info($hash)['algoName'] !== 'unknown');
ck('password_verify', user_password_verify($pwd, array('password'=>$hash)));
ck('旧 md5 散列不再接受', !user_password_verify($pwd, array('password'=>md5(md5($pwd).'abc'))));
ck('错误密码拒绝', !user_password_verify('bad', array('password'=>$hash)));

ck('form 输出转义', str_contains(form_text('x', '"><script>'), '&quot;&gt;&lt;script&gt;'));

$missing = array();
foreach(array('index', 'thread', 'forum', 'user', 'my', 'attach', 'post', 'mod') as $r) {
	is_file("$root/route/$r.php") OR $missing[] = "route/$r.php";
}
foreach(array('index', 'setting', 'forum', 'group', 'other', 'user', 'thread', 'plugin') as $r) {
	is_file("$root/admin/route/$r.php") OR $missing[] = "admin/route/$r.php";
}
ck('路由文件完整', empty($missing));
if($missing) echo '  缺失：'.implode(', ', $missing)."\n";

test_finish();
