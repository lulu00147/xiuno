<?php

// HTTP 端到端测试：临时站点副本 + PHP 内置服务器，覆盖安装、登录、CSRF、发帖、后台转义与游标分页
if(PHP_SAPI !== 'cli') exit('CLI only.');
include __DIR__.'/bootstrap.php';
// 大附件边界用例需要构造 20MB 以上的请求体
ini_set('memory_limit', '512M');

if(!extension_loaded('curl') || !extension_loaded('pdo_sqlite')) {
	echo "SKIP 需要 curl 与 pdo_sqlite 扩展\n";
	test_finish();
}

include $root.'/xiunophp/array.func.php';
include $root.'/xiunophp/misc.func.php';
include $root.'/xiunophp/http.func.php';

function e2e_rmdir(string $dir): bool {
	if(!is_dir($dir)) return TRUE;
	set_error_handler(function() { return TRUE; });
	try {
		$items = scandir($dir);
		if($items === FALSE) return FALSE;
		foreach($items as $item) {
			if($item === '.' || $item === '..') continue;
			$p = $dir.'/'.$item;
			if(is_dir($p)) {
				if(!e2e_rmdir($p)) return FALSE;
			} elseif(is_file($p)) {
				// Windows 进程退出后句柄可能延迟释放，失败交由上层重试
				unlink($p);
			}
		}
		return rmdir($dir);
	} finally {
		restore_error_handler();
	}
}

function e2e_req(string $method, string $url, ?array $data = null, bool $ajax = false): array {
	global $cookie_file;
	$ch = curl_init($url);
	$headers = array();
	if($ajax) $headers[] = 'X-Requested-With: XMLHttpRequest';
	curl_setopt_array($ch, array(
		CURLOPT_RETURNTRANSFER => TRUE,
		CURLOPT_HEADER => FALSE,
		CURLOPT_COOKIEJAR => $cookie_file,
		CURLOPT_COOKIEFILE => $cookie_file,
		CURLOPT_FOLLOWLOCATION => FALSE,
		CURLOPT_TIMEOUT => 20,
		CURLOPT_HTTPHEADER => $headers,
		CURLOPT_SSL_VERIFYPEER => FALSE,
	));
	if($method === 'POST') {
		curl_setopt($ch, CURLOPT_POST, TRUE);
		curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($data ?? array()));
	} elseif($method !== 'GET') {
		curl_setopt($ch, CURLOPT_CUSTOMREQUEST, $method);
		strtoupper($method) === 'PUT' AND curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($data ?? array()));
	}
	$body = curl_exec($ch);
	$code = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
	$err = curl_error($ch);
	return array($code, (string)$body, $err);
}

// 直改 conf.php 后把 mtime 前推，迫使服务器 opcache 重新校验（秒级时间戳比较，同秒写入会命中旧脚本）
function e2e_conf_touch(string $file): void {
	clearstatcache(TRUE, $file);
	touch($file, time() + 30);
	clearstatcache(TRUE, $file);
}

function e2e_cli(array $phpcmd, array $args): array {
	$proc = proc_open(array_merge($phpcmd, $args), array(0=>array('pipe','r'), 1=>array('pipe','w'), 2=>array('pipe','w')), $pipes);
	if(!is_resource($proc)) return array(255, '', 'proc_open failed');
	fclose($pipes[0]);
	$out = stream_get_contents($pipes[1]); fclose($pipes[1]);
	$err = stream_get_contents($pipes[2]); fclose($pipes[2]);
	$code = proc_close($proc);
	return array($code, (string)$out, (string)$err);
}

$tmp = sys_get_temp_dir().DIRECTORY_SEPARATOR.'xiuno_e2e_'.getmypid().DIRECTORY_SEPARATOR;
is_dir($tmp) || mkdir($tmp, 0777, TRUE);
// 复制运行所需目录，不含测试、运行时数据与本地配置
foreach(array('admin', 'install', 'lang', 'model', 'route', 'tool', 'xiunophp') as $dir) {
	test_copy_tree($root.'/'.$dir, $tmp.$dir);
}
test_copy_tree($root.'/view/htm', $tmp.'view/htm');
foreach(array('conf', 'db', 'upload', 'log', 'tmp', 'plugin') as $dir) {
	is_dir($tmp.$dir) || mkdir($tmp.$dir, 0777, TRUE);
}
foreach(glob($root.'/conf/*.php') as $f) {
	basename($f) !== 'conf.php' AND copy($f, $tmp.'conf/'.basename($f));
}
foreach(array('index.php', 'index.inc.php', 'model.inc.php') as $f) copy($root.'/'.$f, $tmp.$f);

$extdir = dirname(PHP_BINARY).DIRECTORY_SEPARATOR.'ext';
// 附件上限用例需要更大的 POST 体积与内存；大请求还会落临时文件，必须指向可写目录
$ptmp = $tmp.'ptmp';
is_dir($ptmp) || mkdir($ptmp, 0777, TRUE);
$phpcmd = array(PHP_BINARY, '-n', '-d', 'extension_dir='.$extdir, '-d', 'post_max_size=64M', '-d', 'memory_limit=512M',
	'-d', 'sys_temp_dir='.$ptmp, '-d', 'upload_tmp_dir='.$ptmp);
foreach(array('pdo_sqlite', 'mbstring', 'gd', 'openssl', 'curl') as $name) {
	$file = PHP_OS_FAMILY === 'Windows' ? 'php_'.$name.'.dll' : $name.'.so';
	is_file($extdir.DIRECTORY_SEPARATOR.$file) AND $phpcmd = array_merge($phpcmd, array('-d', 'extension='.$file));
}
// 申请空闲端口
$probe = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
$addr = stream_socket_get_name($probe, FALSE);
fclose($probe);
$port = (int)substr($addr, strrpos($addr, ':') + 1);
$cmd = array_merge($phpcmd, array('-S', '127.0.0.1:'.$port, '-t', $tmp));
$log = $tmp.'server.log';
$proc = proc_open($cmd, array(0=>array('pipe','r'), 1=>array('file',$log,'a'), 2=>array('file',$log,'a')), $pipes);
$ready = FALSE;
set_error_handler(function() { return TRUE; });
for($i = 0; $i < 60; $i++) {
	$s = stream_socket_client('tcp://127.0.0.1:'.$port, $e, $m, 0.2);
	if($s) { fclose($s); $ready = TRUE; break; }
	usleep(100000);
}
restore_error_handler();
ck('内置服务器启动', $ready);
if(!$ready) {
	if(is_resource($proc)) { proc_terminate($proc); proc_close($proc); }
	e2e_rmdir($tmp);
	test_finish();
}

$base = 'http://127.0.0.1:'.$port;
$cookie_file = $tmp.'cookies.txt';
$dbfile = $tmp.'db/xiuno.sqlite';

// 0. http_request：重定向方法语义与错误状态
file_put_contents($tmp.'http_probe.php', <<<'PHP'
<?php
$op = $_GET['op'] ?? '';
if($op === 'status') {
	http_response_code((int)($_GET['code'] ?? 404));
	echo 'status body';
	return;
}
if($op === 'redirect') {
	$code = (int)($_GET['code'] ?? 302);
	header('Location: /http_probe.php?op=echo', TRUE, $code);
	exit;
}
echo $_SERVER['REQUEST_METHOD'].'|'.file_get_contents('php://input');
PHP);
$probe = $base.'/http_probe.php';
$probe_opts = array('public_only'=>FALSE);
ck('http_request 正常返回 2xx 响应', http_request($probe.'?op=echo', 'GET', '', '', 5, 1, $probe_opts) === 'GET|');
ck('http_request 302 后 POST 转 GET', http_request($probe.'?op=redirect&code=302', 'POST', array('a'=>1), '', 5, 1, $probe_opts) === 'GET|');
ck('http_request 307 保留 POST 与请求体', http_request($probe.'?op=redirect&code=307', 'POST', array('a'=>1), '', 5, 1, $probe_opts) === 'POST|a=1');
$errno = 0; $errstr = '';
$r = http_request($probe.'?op=status&code=404', 'GET', '', '', 5, 1, $probe_opts);
ck('http_request 非 2xx 返回 FALSE 并记录错误', $r === FALSE && $errno === -1 && str_contains($errstr, '404'));

// 1. 安装：安装入口不校验前台 CSRF，校验请求方法限制与错误信息转义
list($code, $body) = e2e_req('GET', $base.'/install/index.php?action=env');
ck('安装环境检测列出 OpenSSL 并通过', $code === 200 && preg_match('/OpenSSL.*?text-success/s', $body) === 1);
list($code, $body) = e2e_req('POST', $base.'/install/index.php?action=env', array());
ck('安装环境检测页拒绝 POST', $code === 200 && (str_contains($body, '方法错误') || str_contains($body, 'Method Error')));
list($code, $body) = e2e_req('POST', $base.'/install/index.php?action=license', array());
ck('安装协议页拒绝 POST', $code === 200 && (str_contains($body, '方法错误') || str_contains($body, 'Method Error')));
list($code, $body) = e2e_req('POST', $base.'/install/index.php?action=db', array(
	'path' => './no<x>/xiuno.sqlite', 'adminemail' => 'admin@example.com',
	'adminuser' => 'admin', 'adminpass' => 'Passw0rd!2026',
));
ck('安装失败错误信息已转义', $code === 200 && str_contains($body, '&lt;x&gt;') && !str_contains($body, '<x>'));
list($code, $body) = e2e_req('POST', $base.'/install/index.php?action=db', array(
	'path' => './db/xiuno.sqlite', 'adminemail' => 'admin@example.com',
	'adminuser' => 'admin', 'adminpass' => 'Passw0rd!2026',
));
$pdo = new PDO('sqlite:'.$dbfile, '', '', array(PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC));
$admin = $pdo->query('SELECT * FROM bbs_user WHERE uid=1')->fetch();
ck('安装向导创建站点', $code === 200 && is_file($tmp.'conf/conf.php') && !empty($admin));
ck('管理员密码为官方散列', !empty($admin) && password_verify('Passw0rd!2026', $admin['password']));
$pdo->exec("INSERT INTO bbs_user (gid,email,username,password,create_ip,create_date,login_ip,login_date,logins) VALUES (101,'user1@example.com','user1',".$pdo->quote(password_hash('UserPass!2026', PASSWORD_DEFAULT)).",0,0,0,0,1)");
$pdo = NULL;

// 1.1 安装完成后入口拒绝重装，且不会创建第二个站点库
list($code, $guarded) = e2e_req('GET', $base.'/install/index.php');
ck('安装后入口拒绝重装', $code === 200 && (str_contains($guarded, '程序已经安装过了') || str_contains($guarded, 'have been installed')));
list($code, $guarded2) = e2e_req('POST', $base.'/install/index.php?action=db', array('path'=>'./db/other.sqlite', 'adminemail'=>'x@y.c', 'adminuser'=>'x', 'adminpass'=>'Passw0rd!2026'));
ck('安装后提交不会重建站点', $code === 200 && !is_file($tmp.'db/other.sqlite')
	&& (str_contains($guarded2, '程序已经安装过了') || str_contains($guarded2, 'have been installed')));

// 2. 首页
list($code, $body) = e2e_req('GET', $base.'/index.php');
ck('首页 200', $code === 200 && str_contains($body, 'Xiuno BBS'));

// 3. 登录：无 CSRF 令牌拒绝，令牌有效则重建会话
list($code, $loginhtml) = e2e_req('GET', $base.'/index.php?user-login.htm');
$token = test_csrf_token($loginhtml);
$sid_before = '';
foreach(explode("\n", (string)file_get_contents($cookie_file)) as $line) {
	$cols = explode("\t", trim($line));
	if(count($cols) >= 7 && $cols[5] === 'bbs_sid') $sid_before = $cols[6];
}
ck('登录页输出 CSRF token', strlen($token) === 64);
list($code, $body) = e2e_req('POST', $base.'/index.php?user-login.htm', array('email' => 'user1@example.com', 'password' => 'UserPass!2026'), TRUE);
$j = json_decode($body, TRUE);
ck('缺少 CSRF 的登录被拒绝', is_array($j) && ($j['code'] ?? '') === '-1');
list($code, $body) = e2e_req('POST', $base.'/index.php?user-login.htm', array('email' => 'user1@example.com', 'password' => 'UserPass!2026', '_token' => $token), TRUE);
$j = json_decode($body, TRUE);
ck('带头部/表单 CSRF 登录成功', is_array($j) && ($j['code'] ?? '') === '0');
// 登录失败分支使用独立访客会话，避免影响已登录测试
$loginfail_cookie = $tmp.'cookies_loginfail.txt';
$login_ok_save = $GLOBALS['cookie_file'];
$GLOBALS['cookie_file'] = $loginfail_cookie;
list($code, $lfpage) = e2e_req('GET', $base.'/index.php?user-login.htm');
$lftok = test_csrf_token($lfpage);
list($code, $body) = e2e_req('POST', $base.'/index.php?user-login.htm', array('_token'=>$lftok, 'email'=>'', 'password'=>'x'), TRUE);
$j = json_decode($body, TRUE);
ck('登录空邮箱被拒绝', is_array($j) && ($j['code'] ?? '') === 'email');
list($code, $body) = e2e_req('POST', $base.'/index.php?user-login.htm', array('_token'=>$lftok, 'email'=>'none@example.com', 'password'=>'UserPass!2026'), TRUE);
$j = json_decode($body, TRUE);
ck('登录不存在用户被拒绝', is_array($j) && ($j['code'] ?? '') === 'email');
list($code, $body) = e2e_req('POST', $base.'/index.php?user-login.htm', array('_token'=>$lftok, 'email'=>'user1@example.com', 'password'=>'WrongPass!2026'), TRUE);
$j = json_decode($body, TRUE);
ck('登录错误密码被拒绝', is_array($j) && ($j['code'] ?? '') === 'password');
$GLOBALS['cookie_file'] = $login_ok_save;
// 畸形/超长 Cookie：必须有安全降级，不产生 5xx 或 PHP 警告
$badsid_jar = $tmp.'cookies_bad_sid.txt';
$badtok_jar = $tmp.'cookies_bad_token.txt';
$jar_save = $GLOBALS['cookie_file'];
file_put_contents($badsid_jar, "127.0.0.1\tFALSE\t/\tFALSE\t0\tbbs_sid\t".str_repeat('g', 100)."\n");
file_put_contents($badtok_jar, "127.0.0.1\tFALSE\t/\tFALSE\t0\tbbs_token\t".str_repeat('!', 2000)."\n");
$GLOBALS['cookie_file'] = $badsid_jar;
list($code, $body) = e2e_req('GET', $base.'/index.php');
ck('畸形 bbs_sid 降级为访客', $code === 200 && !str_contains($body, 'Warning') && !str_contains($body, 'Fatal error'));
$GLOBALS['cookie_file'] = $badtok_jar;
list($code, $body) = e2e_req('GET', $base.'/index.php');
ck('畸形 bbs_token 降级为访客', $code === 200 && !str_contains($body, 'Warning') && !str_contains($body, 'Fatal error'));
$GLOBALS['cookie_file'] = $jar_save;
$pdo = new PDO('sqlite:'.$dbfile, '', '', array(PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC));
$sess = $pdo->query('SELECT * FROM bbs_session WHERE uid=2 ORDER BY last_date DESC LIMIT 1')->fetch();
ck('登录后会话记录 uid=2', !empty($sess));
$sid_after = '';
foreach(explode("\n", (string)file_get_contents($cookie_file)) as $line) {
	$cols = explode("\t", trim($line));
	if(count($cols) >= 7 && $cols[5] === 'bbs_sid') $sid_after = $cols[6];
}
ck('会话 ID 登录后重建', !empty($sess) && $sid_after !== '' && $sid_after === ($sess['sid'] ?? '') && $sid_before !== $sid_after);
$oldsess = $pdo->query('SELECT sid FROM bbs_session WHERE sid='.$pdo->quote($sid_before))->fetch();
ck('登录重建会话后旧 sid 行已删除', $sid_before !== '' && empty($oldsess));
$pdo = NULL;

// 3.5 前台注册：字段校验、重复拒绝、自动登录
$reg_cookie = $GLOBALS['cookie_file'];
// 注册开关默认关闭：直接改临时站点 conf，并等过服务器 opcache 的秒级时间戳校验
$confpath = $tmp.'conf/conf.php';
$regconf = include $confpath;
if(empty($regconf['user_create_on'])) {
	$regconf['user_create_on'] = 1;
	file_put_contents($confpath, "<?php\nreturn ".var_export($regconf, TRUE).";\n?>");
	e2e_conf_touch($confpath);
}
$GLOBALS['cookie_file'] = $tmp.'cookies_reg.txt';
list($code, $rp) = e2e_req('GET', $base.'/index.php?user-create.htm');
$rtok = test_csrf_token($rp);
ck('注册页可访问并输出令牌', $code === 200 && strlen($rtok) === 64);
$pdo = new PDO('sqlite:'.$dbfile, '', '', array(PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC));
$uc_before = (int)$pdo->query('SELECT COUNT(*) FROM bbs_user')->fetchColumn();
$pdo = NULL;
list($code, $body) = e2e_req('POST', $base.'/index.php?user-create.htm', array('_token'=>$rtok, 'email'=>'reg@example.com', 'username'=>'reguser', 'password'=>'RegPass!2026'), TRUE);
$j = json_decode($body, TRUE);
$pdo = new PDO('sqlite:'.$dbfile, '', '', array(PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC));
$ru = $pdo->query("SELECT uid, gid FROM bbs_user WHERE username='reguser'")->fetch();
$pdo = NULL;
ck('注册成功并默认会员组', is_array($j) && ($j['code'] ?? '') === '0' && !empty($ru) && (int)$ru['gid'] === 101);
list($code, $rh) = e2e_req('GET', $base.'/index.php');
ck('注册后自动登录', $code === 200 && str_contains($rh, 'reguser'));
$GLOBALS['cookie_file'] = $tmp.'cookies_reg2.txt';
list($code, $rp2) = e2e_req('GET', $base.'/index.php?user-create.htm');
$rtok2 = test_csrf_token($rp2);
list($code, $body) = e2e_req('POST', $base.'/index.php?user-create.htm', array('_token'=>$rtok2, 'email'=>'bad', 'username'=>'regx', 'password'=>'RegPass!2026'), TRUE);
$j = json_decode($body, TRUE);
ck('注册非法邮箱被拒绝', is_array($j) && ($j['code'] ?? '') === 'email');
list($code, $body) = e2e_req('POST', $base.'/index.php?user-create.htm', array('_token'=>$rtok2, 'email'=>'regx@example.com', 'username'=>'bad name', 'password'=>'RegPass!2026'), TRUE);
$j = json_decode($body, TRUE);
ck('注册含空格用户名被拒绝', is_array($j) && ($j['code'] ?? '') === 'username');
list($code, $body) = e2e_req('POST', $base.'/index.php?user-create.htm', array('_token'=>$rtok2, 'email'=>'regx@example.com', 'username'=>'regx', 'password'=>'123'), TRUE);
$j = json_decode($body, TRUE);
ck('注册密码过短被拒绝', is_array($j) && ($j['code'] ?? '') === 'password');
list($code, $body) = e2e_req('POST', $base.'/index.php?user-create.htm', array('_token'=>$rtok2, 'email'=>'longname@example.com', 'username'=>str_repeat('u', 17), 'password'=>'RegPass!2026'), TRUE);
$j = json_decode($body, TRUE);
ck('注册超长用户名被拒绝', is_array($j) && ($j['code'] ?? '') === 'username');
list($code, $body) = e2e_req('POST', $base.'/index.php?user-create.htm', array('_token'=>$rtok2, 'email'=>str_repeat('a', 30).'@example.com', 'username'=>'longmail', 'password'=>'RegPass!2026'), TRUE);
$j = json_decode($body, TRUE);
ck('注册超长邮箱被拒绝', is_array($j) && ($j['code'] ?? '') === 'email');
list($code, $body) = e2e_req('POST', $base.'/index.php?user-create.htm', array('_token'=>$rtok2, 'email'=>'longpass@example.com', 'username'=>'longpass', 'password'=>str_repeat('x', 65)), TRUE);
$j = json_decode($body, TRUE);
ck('注册超长密码被拒绝', is_array($j) && ($j['code'] ?? '') === 'password');
list($code, $body) = e2e_req('POST', $base.'/index.php?user-create.htm', array('_token'=>$rtok2, 'email'=>'user1@example.com', 'username'=>'regy', 'password'=>'RegPass!2026'), TRUE);
$j = json_decode($body, TRUE);
ck('注册重复邮箱被拒绝', is_array($j) && ($j['code'] ?? '') === 'email');
list($code, $body) = e2e_req('POST', $base.'/index.php?user-create.htm', array('_token'=>$rtok2, 'email'=>'regy@example.com', 'username'=>'user1', 'password'=>'RegPass!2026'), TRUE);
$j = json_decode($body, TRUE);
ck('注册重复用户名被拒绝', is_array($j) && ($j['code'] ?? '') === 'username');
$pdo = new PDO('sqlite:'.$dbfile, '', '', array(PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC));
$uc_after = (int)$pdo->query('SELECT COUNT(*) FROM bbs_user')->fetchColumn();
$pdo = NULL;
ck('失败注册不产生用户', $uc_after === $uc_before + 1);
$GLOBALS['cookie_file'] = $reg_cookie;
// 4. 发主题：正文只存原文、输出转义与 HTML 过滤
list($code, $formhtml) = e2e_req('GET', $base.'/index.php?thread-create.htm');
$token2 = test_csrf_token($formhtml);
ck('登录态可访问发帖页', $code === 200 && strlen($token2) === 64);
list($code, $body) = e2e_req('POST', $base.'/index.php?thread-create.htm', array(
	'fid' => 1, 'subject' => '<b>XSS?</b>', 'message' => 'Hello <script>alert(1)</script>', 'doctype' => 0, '_token' => $token2,
), TRUE);
$j = json_decode($body, TRUE);
ck('带 CSRF 发主题成功', is_array($j) && ($j['code'] ?? '') === '0');
$pdo = new PDO('sqlite:'.$dbfile, '', '', array(PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC));
$thread = $pdo->query('SELECT t.*, p.message FROM bbs_thread t JOIN bbs_post p ON p.pid=t.firstpid WHERE t.tid=1')->fetch();
ck('主题标题按原始值入库', !empty($thread) && $thread['subject'] === '<b>XSS?</b>');
ck('正文只存原文，HTML 过滤在读取时进行', !empty($thread) && str_contains($thread['message'], '<script>alert(1)</script>') && !array_key_exists('message_fmt', $thread));
$pdo = NULL;
list($code, $body) = e2e_req('GET', $base.'/index.php?thread-1.htm');
ck('主题页输出转义不出现原始标签', $code === 200 && str_contains($body, '&lt;b&gt;XSS?&lt;/b&gt;') && !str_contains($body, '<b>XSS?</b>'));
ck('主题页不执行脚本标签', !str_contains($body, '<script>alert(1)</script>'));
ck('主题页 footer forumarr 仍为对象', str_contains($body, 'var forumarr = {"1"'));
list($code, $body) = e2e_req('GET', $base.'/index.php?thread-1.htm&0=home');
ck('查询串数字键不篡改路由参数', $code === 200 && str_contains($body, 'class="card card-thread"') && str_contains($body, '&lt;b&gt;XSS?&lt;/b&gt;'));
list($code, $body) = e2e_req('POST', $base.'/index.php?post-create-1.htm', array(
	'message' => 'reply-body', 'doctype' => 1, 'return_html' => 1, 'quotepid' => 0, '_token' => $token2,
), TRUE);
$j = json_decode($body, TRUE);
ck('回帖成功返回楼层 HTML', is_array($j) && ($j['code'] ?? '') === '0' && str_contains((string)($j['message'] ?? ''), 'reply-body'));
// 标题/正文边界：128 字可用、129 字拒绝；空正文与非法 doctype 拒绝且不落库
$subj128 = str_repeat('A', 128);
list($code, $body) = e2e_req('POST', $base.'/index.php?thread-create.htm', array('_token'=>$token2, 'fid'=>1, 'subject'=>$subj128, 'message'=>'len-ok', 'doctype'=>0), TRUE);
$j = json_decode($body, TRUE);
$pdo = new PDO('sqlite:'.$dbfile, '', '', array(PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC));
$ltid = (int)$pdo->query('SELECT MAX(tid) FROM bbs_thread')->fetchColumn();
$lfirst = (int)$pdo->query('SELECT firstpid FROM bbs_thread WHERE tid='.$ltid)->fetchColumn();
$pdo = NULL;
ck('128 字标题可发主题', is_array($j) && ($j['code'] ?? '') === '0' && $ltid > 0);
list($code, $body) = e2e_req('POST', $base.'/index.php?post-delete-'.$lfirst.'.htm', array('_token'=>$token2), TRUE);
$j = json_decode($body, TRUE);
ck('清理边界标题主题', is_array($j) && ($j['code'] ?? '') === '0');
$subj129 = str_repeat('B', 129);
list($code, $body) = e2e_req('POST', $base.'/index.php?thread-create.htm', array('_token'=>$token2, 'fid'=>1, 'subject'=>$subj129, 'message'=>'too-long', 'doctype'=>0), TRUE);
$j = json_decode($body, TRUE);
ck('129 字标题被拒绝', is_array($j) && ($j['code'] ?? '') === 'subject');
$pdo = new PDO('sqlite:'.$dbfile, '', '', array(PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC));
$postcnt_before = (int)$pdo->query('SELECT COUNT(*) FROM bbs_post')->fetchColumn();
$pdo = NULL;
list($code, $body) = e2e_req('POST', $base.'/index.php?post-create-1.htm', array('_token'=>$token2, 'message'=>'', 'doctype'=>0), TRUE);
$j = json_decode($body, TRUE);
list($code, $body2) = e2e_req('POST', $base.'/index.php?post-create-1.htm', array('_token'=>$token2, 'message'=>'x', 'doctype'=>2), TRUE);
$jm = json_decode($body2, TRUE);
$pdo = new PDO('sqlite:'.$dbfile, '', '', array(PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC));
$postcnt_after = (int)$pdo->query('SELECT COUNT(*) FROM bbs_post')->fetchColumn();
$pdo = NULL;
ck('空正文与非法 doctype 被拒绝且不落库', is_array($j) && ($j['code'] ?? '') === 'message'
	&& is_array($jm) && ($jm['code'] ?? '') === '-1' && $postcnt_after === $postcnt_before);

// 5. 后台：退出后以管理员登录，校验二次密码登录与版块编辑输出转义
list($code, $body) = e2e_req('GET', $base.'/index.php?user-logout.htm', null, TRUE);
$j = json_decode($body, TRUE);
ck('GET 退出被拒绝', is_array($j) && ($j['code'] ?? '') === '-1');
$logout_sid = '';
foreach(explode("\n", (string)file_get_contents($GLOBALS['cookie_file'])) as $line) {
	$cols = explode("\t", trim($line));
	if(count($cols) >= 7 && $cols[5] === 'bbs_sid') $logout_sid = $cols[6];
}
list($code, $body) = e2e_req('POST', $base.'/index.php?user-logout.htm', array('_token' => $token2), TRUE);
$j = json_decode($body, TRUE);
ck('POST 退出成功', is_array($j) && ($j['code'] ?? '') === '0');
list($code, $body) = e2e_req('GET', $base.'/index.php?user-synlogin.htm');
ck('同步登录非法 token 返回未授权', $code === 200 && str_contains($body, '未授权') && !str_contains($body, 'Warning'));
$pdo = new PDO('sqlite:'.$dbfile, '', '', array(PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC));
$logout_row = $pdo->query('SELECT sid FROM bbs_session WHERE sid='.$pdo->quote($logout_sid))->fetch();
$pdo = NULL;
ck('登出销毁当前会话行', $logout_sid !== '' && empty($logout_row));
list($code, $body) = e2e_req('GET', $base.'/index.php?thread-1.htm');
ck('默认 runlevel 游客不可读主题', $code === 200 && !str_contains($body, 'reply-body') && str_contains($body, '会员可读写'));
$conffile = $tmp.'conf/conf.php';
$confsrc = file_get_contents($conffile);
$confsrc = preg_replace("/'runlevel'\s*=>\s*3/", "'runlevel' => 4", $confsrc, 1);
file_put_contents($conffile, $confsrc);
e2e_conf_touch($conffile);
list($code, $body) = e2e_req('GET', $base.'/index.php?thread-1.htm');
ck('游客不显示引用/回复入口', $code === 200 && str_contains($body, 'reply-body') && !str_contains($body, 'post_reply'));
$confsrc = preg_replace("/'runlevel'\s*=>\s*4/", "'runlevel' => 3", $confsrc, 1);
file_put_contents($conffile, $confsrc);
e2e_conf_touch($conffile);
// runlevel 0/1/2 的真实 HTTP 行为：停站、仅管理员、会员只读；登录页始终可用
$confsrc = preg_replace("/'runlevel'\s*=>\s*3/", "'runlevel' => 0", $confsrc, 1);
file_put_contents($conffile, $confsrc);
e2e_conf_touch($conffile);
list($code, $body) = e2e_req('GET', $base.'/index.php');
$hcode = $code;
list($code, $login0) = e2e_req('GET', $base.'/index.php?user-login.htm');
 ck('runlevel=0 停站且登录页可用', $hcode === 200 && str_contains($body, 'maintenance') && $code === 200
	&& str_contains($login0, 'name="password"') && strlen(test_csrf_token($login0)) === 64);
$confsrc = preg_replace("/'runlevel'\s*=>\s*0/", "'runlevel' => 1", $confsrc, 1);
file_put_contents($conffile, $confsrc);
e2e_conf_touch($conffile);
list($code, $body) = e2e_req('GET', $base.'/index.php');
$hcode = $code;
list($code, $login1) = e2e_req('GET', $base.'/index.php?user-login.htm');
 ck('runlevel=1 仅管理员可读写', $hcode === 200 && str_contains($body, '管理员可读写') && $code === 200 && str_contains($login1, 'name="password"'));
$confsrc = preg_replace("/'runlevel'\s*=>\s*1/", "'runlevel' => 2", $confsrc, 1);
file_put_contents($conffile, $confsrc);
e2e_conf_touch($conffile);
list($code, $body) = e2e_req('GET', $base.'/index.php');
$hcode = $code;
list($code, $login2) = e2e_req('GET', $base.'/index.php?user-login.htm');
 ck('runlevel=2 游客只读被拒且登录页可用', $hcode === 200 && str_contains($body, '会员只读') && $code === 200 && str_contains($login2, 'name="password"'));
$confsrc = preg_replace("/'runlevel'\s*=>\s*2/", "'runlevel' => 3", $confsrc, 1);
file_put_contents($conffile, $confsrc);
e2e_conf_touch($conffile);
list($code, $loginhtml) = e2e_req('GET', $base.'/index.php?user-login.htm');
$token = test_csrf_token($loginhtml);
list($code, $body) = e2e_req('POST', $base.'/index.php?user-login.htm', array('email' => 'admin@example.com', 'password' => 'Passw0rd!2026', '_token' => $token), TRUE);
$j = json_decode($body, TRUE);
ck('管理员前台登录成功', is_array($j) && ($j['code'] ?? '') === '0');
list($code, $adminhtml) = e2e_req('GET', $base.'/admin/index.php');
$atoken = test_csrf_token($adminhtml);
ck('后台二次登录页输出 CSRF token', $code === 200 && str_contains($adminhtml, 'name="password"') && strlen($atoken) === 64);
list($code, $body) = e2e_req('POST', $base.'/admin/index.php?index-login.htm', array('password' => 'Passw0rd!2026', '_token' => $atoken), TRUE);
$j = json_decode($body, TRUE);
ck('后台二次登录成功', is_array($j) && ($j['code'] ?? '') === '0');
list($code, $formhtml) = e2e_req('GET', $base.'/admin/index.php?forum-update-1.htm');
$itoken = test_csrf_token($formhtml);
ck('后台版块编辑页可访问', $code === 200 && strlen($itoken) === 64);
$forum_name = 'A&B "quote" <x>';
$forum_brief = '<script>alert(1)</script>';
list($code, $body) = e2e_req('POST', $base.'/admin/index.php?forum-update-1.htm', array(
	'name' => $forum_name, 'rank' => 0, 'brief' => $forum_brief, 'announcement' => 'Ann & <b>Hi</b>',
	'modnames' => '', 'accesson' => 0, '_token' => $itoken,
), TRUE);
$j = json_decode($body, TRUE);
ck('后台保存含特殊字符的版块配置', is_array($j) && ($j['code'] ?? '') === '0');
$pdo = new PDO('sqlite:'.$dbfile, '', '', array(PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC));
$f = $pdo->query('SELECT name, brief FROM bbs_forum WHERE fid=1')->fetch();
ck('版块名称/简介按原始值存储', !empty($f) && $f['name'] === $forum_name && $f['brief'] === $forum_brief);
$pdo = NULL;
list($code, $formhtml2) = e2e_req('GET', $base.'/admin/index.php?forum-update-1.htm');
ck('后台编辑页不再二次转义', str_contains($formhtml2, 'value="A&amp;B &quot;quote&quot; &lt;x&gt;"') && !str_contains($formhtml2, '&amp;amp;'));
list($code, $forumhtml) = e2e_req('GET', $base.'/index.php?forum-1.htm');
ck('前台版块名/简介输出转义', str_contains($forumhtml, 'A&amp;B &quot;quote&quot; &lt;x&gt;') && !str_contains($forumhtml, '<script>alert(1)</script>'));

// 6. 版主操作：关闭主题时按 tid 遍历并写入管理日志
list($code, $body) = e2e_req('POST', $base.'/index.php?mod-close.htm', array('tidarr' => array(1), 'close' => 1, '_token' => $itoken), TRUE);
$j = json_decode($body, TRUE);
$pdo = new PDO('sqlite:'.$dbfile, '', '', array(PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC));
$closed = (int)$pdo->query('SELECT closed FROM bbs_thread WHERE tid=1')->fetchColumn();
$logcount = (int)$pdo->query("SELECT COUNT(*) FROM bbs_modlog WHERE tid=1 AND action='close'")->fetchColumn();
ck('版主关闭主题生效并记录日志', is_array($j) && ($j['code'] ?? '') === '0' && $closed === 1 && $logcount === 1);
$pdo = NULL;

// 6.1 版主批量操作：置顶/关闭/移动/删除的参数校验、计数、置顶映射与日志
$pdo = new PDO('sqlite:'.$dbfile, '', '', array(PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC));
$pdo->exec("INSERT INTO bbs_forum (fid, name, brief) VALUES (2, 'F2', '')");
$pdo = NULL;
list($code, $body) = e2e_req('POST', $base.'/index.php?thread-create.htm', array('_token'=>$itoken, 'fid'=>1, 'subject'=>'mod-target', 'message'=>'mt', 'doctype'=>0), TRUE);
$j = json_decode($body, TRUE);
$pdo = new PDO('sqlite:'.$dbfile, '', '', array(PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC));
$mtid = (int)$pdo->query('SELECT MAX(tid) m FROM bbs_thread')->fetch()['m'];
ck('版主测试主题创建', $code === 200 && is_array($j) && ($j['code'] ?? '') === '0' && $mtid > 1);
list($code, $body) = e2e_req('POST', $base.'/index.php?mod-top.htm', array('_token'=>$itoken, 'top'=>'2', 'tidarr'=>array($mtid)), TRUE);
$j = json_decode($body, TRUE);
ck('版主置顶非法等级被拒绝', $code === 200 && is_array($j) && ($j['code'] ?? '') === '-1');
list($code, $body) = e2e_req('POST', $base.'/index.php?mod-top.htm', array('_token'=>$itoken, 'top'=>'1', 'tidarr'=>array($mtid)), TRUE);
$j = json_decode($body, TRUE);
$toprow = $pdo->query('SELECT top FROM bbs_thread WHERE tid='.$mtid)->fetch();
$maprow = $pdo->query('SELECT fid, top FROM bbs_thread_top WHERE tid='.$mtid)->fetch();
$toplogs = (int)$pdo->query("SELECT COUNT(*) FROM bbs_modlog WHERE tid=".$mtid." AND action='top'")->fetchColumn();
ck('版主置顶生效并写日志', is_array($j) && ($j['code'] ?? '') === '0' && (int)($toprow['top'] ?? 0) === 1
	&& (int)($maprow['top'] ?? 0) === 1 && (int)($maprow['fid'] ?? 0) === 1 && $toplogs === 1);
list($code, $body) = e2e_req('POST', $base.'/index.php?mod-close.htm', array('_token'=>$itoken, 'close'=>'2', 'tidarr'=>array($mtid)), TRUE);
$j = json_decode($body, TRUE);
ck('版主关闭参数非法被拒绝', $code === 200 && is_array($j) && ($j['code'] ?? '') === '-1');
list($code, $body) = e2e_req('POST', $base.'/index.php?mod-close.htm', array('_token'=>$itoken, 'close'=>'1', 'tidarr'=>array($mtid)), TRUE);
$j = json_decode($body, TRUE);
$closedrow = $pdo->query('SELECT closed FROM bbs_thread WHERE tid='.$mtid)->fetch();
$closelogs = (int)$pdo->query("SELECT COUNT(*) FROM bbs_modlog WHERE tid=".$mtid." AND action='close'")->fetchColumn();
ck('版主关闭生效并写日志', is_array($j) && ($j['code'] ?? '') === '0' && (int)($closedrow['closed'] ?? 0) === 1 && $closelogs === 1);
list($code, $body) = e2e_req('POST', $base.'/index.php?mod-move.htm', array('_token'=>$itoken, 'newfid'=>'999', 'tidarr'=>array($mtid)), TRUE);
$j = json_decode($body, TRUE);
ck('版主移动到不存在版块被拒绝', $code === 200 && is_array($j) && ($j['code'] ?? '') === '-1');
$f1before = $pdo->query('SELECT threads, todaythreads FROM bbs_forum WHERE fid=1')->fetch();
$f2before = $pdo->query('SELECT threads, todaythreads FROM bbs_forum WHERE fid=2')->fetch();
list($code, $body) = e2e_req('POST', $base.'/index.php?mod-move.htm', array('_token'=>$itoken, 'newfid'=>'2', 'tidarr'=>array($mtid)), TRUE);
$j = json_decode($body, TRUE);
$moved = $pdo->query('SELECT fid FROM bbs_thread WHERE tid='.$mtid)->fetch();
$f1after = $pdo->query('SELECT threads, todaythreads FROM bbs_forum WHERE fid=1')->fetch();
$f2after = $pdo->query('SELECT threads, todaythreads FROM bbs_forum WHERE fid=2')->fetch();
$mapafter = $pdo->query('SELECT fid FROM bbs_thread_top WHERE tid='.$mtid)->fetch();
$movelogs = (int)$pdo->query("SELECT COUNT(*) FROM bbs_modlog WHERE tid=".$mtid." AND action='move'")->fetchColumn();
ck('版主移动生效并同步计数与置顶映射', is_array($j) && ($j['code'] ?? '') === '0' && (int)($moved['fid'] ?? 0) === 2
	&& (int)$f1after['threads'] === (int)$f1before['threads'] - 1 && (int)$f2after['threads'] === (int)$f2before['threads'] + 1
	&& (int)$f1after['todaythreads'] === (int)$f1before['todaythreads'] - 1 && (int)$f2after['todaythreads'] === (int)$f2before['todaythreads'] + 1
	&& (int)($mapafter['fid'] ?? 0) === 2 && $movelogs === 1);
list($code, $body) = e2e_req('POST', $base.'/index.php?mod-delete.htm', array('_token'=>$itoken, 'tidarr'=>array($mtid)), TRUE);
$j = json_decode($body, TRUE);
$f2last = $pdo->query('SELECT threads, todaythreads FROM bbs_forum WHERE fid=2')->fetch();
$delrow = $pdo->query('SELECT tid FROM bbs_thread WHERE tid='.$mtid)->fetch();
$dellogs = (int)$pdo->query("SELECT COUNT(*) FROM bbs_modlog WHERE tid=".$mtid." AND action='delete'")->fetchColumn();
ck('版主删除生效并回退计数', is_array($j) && ($j['code'] ?? '') === '0' && empty($delrow)
	&& (int)$f2last['threads'] === 0 && (int)$f2last['todaythreads'] === 0 && $dellogs === 1);
$pdo = NULL;
foreach(array('mod-top', 'mod-close') as $mpage) {
	list($code, $body) = e2e_req('GET', $base.'/index.php?'.$mpage.'.htm');
	ck('版主操作页可访问 '.$mpage, $code === 200 && $body !== '' && !str_contains($body, 'lang['));
}
// 6.2 普通会员无版主权限：HTTP 层必须拒绝置顶/删除
$saved_cookie = $GLOBALS['cookie_file'];
$GLOBALS['cookie_file'] = $tmp.'cookies_normal.txt';
list($code, $loginpage) = e2e_req('GET', $base.'/index.php?user-login.htm');
$ntoken = test_csrf_token($loginpage);
list($code, $body) = e2e_req('POST', $base.'/index.php?user-login.htm', array('_token'=>$ntoken, 'email'=>'user1@example.com', 'password'=>'UserPass!2026'), TRUE);
$j = json_decode($body, TRUE);
ck('普通会员登录用于权限校验', $code === 200 && is_array($j) && ($j['code'] ?? '') === '0');
list($code, $page) = e2e_req('GET', $base.'/index.php?thread-1.htm');
$ntoken = test_csrf_token($page);
list($code, $body) = e2e_req('POST', $base.'/index.php?mod-top.htm', array('_token'=>$ntoken, 'top'=>'1', 'tidarr'=>array(1)), TRUE);
$j = json_decode($body, TRUE);
ck('普通会员置顶被拒绝', $code === 200 && is_array($j) && ($j['code'] ?? '') === '-1');
list($code, $body) = e2e_req('POST', $base.'/index.php?mod-delete.htm', array('_token'=>$ntoken, 'tidarr'=>array(1)), TRUE);
$j = json_decode($body, TRUE);
$pdo = new PDO('sqlite:'.$dbfile, '', '', array(PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC));
$still = $pdo->query('SELECT tid FROM bbs_thread WHERE tid=1')->fetch();
$tops = (int)$pdo->query('SELECT COUNT(*) FROM bbs_thread_top WHERE tid=1')->fetchColumn();
$pdo = NULL;
ck('普通会员删除被拒绝且主题未被改动', $code === 200 && is_array($j) && ($j['code'] ?? '') === '-1' && !empty($still) && $tops === 0);
$GLOBALS['cookie_file'] = $saved_cookie;
// 6.3 后台用户 CRUD 与用户组权限写入
list($code, $upage) = e2e_req('GET', $base.'/admin/index.php?user-create.htm');
$utoken = test_csrf_token($upage);
ck('后台新建用户页可访问', $code === 200 && strlen($utoken) === 64);
list($code, $body) = e2e_req('POST', $base.'/admin/index.php?user-create.htm', array('_token'=>$utoken, 'email'=>'crud@example.com', 'username'=>'cruduser', 'password'=>'CrudPass!2026', '_gid'=>101), TRUE);
$j = json_decode($body, TRUE);
$pdo = new PDO('sqlite:'.$dbfile, '', '', array(PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC));
$cu = $pdo->query("SELECT uid, gid FROM bbs_user WHERE username='cruduser'")->fetch();
ck('后台新建用户成功', is_array($j) && ($j['code'] ?? '') === '0' && !empty($cu) && (int)$cu['gid'] === 101);
list($code, $body) = e2e_req('POST', $base.'/admin/index.php?user-create.htm', array('_token'=>$utoken, 'email'=>'user1@example.com', 'username'=>'crudx', 'password'=>'CrudPass!2026', '_gid'=>101), TRUE);
$j = json_decode($body, TRUE);
ck('后台新建用户邮箱重复被拒绝', is_array($j) && ($j['code'] ?? '') === 'email');
list($code, $body) = e2e_req('POST', $base.'/admin/index.php?user-create.htm', array('_token'=>$utoken, 'email'=>'crudy@example.com', 'username'=>'cruduser', 'password'=>'CrudPass!2026', '_gid'=>101), TRUE);
$j = json_decode($body, TRUE);
ck('后台新建用户名重复被拒绝', is_array($j) && ($j['code'] ?? '') === 'username');
list($code, $body) = e2e_req('POST', $base.'/admin/index.php?user-create.htm', array('_token'=>$utoken, 'email'=>'crudz@example.com', 'username'=>'crudz', 'password'=>'CrudPass!2026', '_gid'=>999), TRUE);
$j = json_decode($body, TRUE);
ck('后台新建用户非法用户组被拒绝', is_array($j) && ($j['code'] ?? '') === '_gid');
$cuid = (int)($cu['uid'] ?? 0);
list($code, $epage) = e2e_req('GET', $base.'/admin/index.php?user-update-'.$cuid.'.htm');
$etoken = test_csrf_token($epage);
ck('后台用户编辑页可访问', $code === 200 && $cuid > 0 && strlen($etoken) === 64);
list($code, $body) = e2e_req('POST', $base.'/admin/index.php?user-update-'.$cuid.'.htm', array('_token'=>$etoken, 'email'=>'crud2@example.com', 'username'=>'cruduser2', '_gid'=>101), TRUE);
$j = json_decode($body, TRUE);
$cu2 = $pdo->query('SELECT username, email FROM bbs_user WHERE uid='.$cuid)->fetch();
ck('后台修改用户名/邮箱生效', is_array($j) && ($j['code'] ?? '') === '0' && ($cu2['username'] ?? '') === 'cruduser2' && ($cu2['email'] ?? '') === 'crud2@example.com');
list($code, $body) = e2e_req('POST', $base.'/admin/index.php?user-update-'.$cuid.'.htm', array('_token'=>$etoken, 'email'=>'crud2@example.com', 'username'=>'cruduser2', '_gid'=>101), TRUE);
$j = json_decode($body, TRUE);
ck('后台无变更更新被拒绝', is_array($j) && ($j['code'] ?? '') === '-1');
list($code, $body) = e2e_req('POST', $base.'/admin/index.php?user-update-'.$cuid.'.htm', array('_token'=>$etoken, 'email'=>'crud2@example.com', 'username'=>'cruduser2', 'password'=>'NewPass!2026', '_gid'=>101), TRUE);
$j = json_decode($body, TRUE);
$hash2 = (string)$pdo->query('SELECT password FROM bbs_user WHERE uid='.$cuid)->fetchColumn();
ck('后台重置密码生效', is_array($j) && ($j['code'] ?? '') === '0' && password_verify('NewPass!2026', $hash2));
list($code, $body) = e2e_req('POST', $base.'/admin/index.php?user-update-1.htm', array('_token'=>$etoken, 'email'=>'admin@example.com', 'username'=>'admin', '_gid'=>101), TRUE);
$j = json_decode($body, TRUE);
ck('管理员不能被移出管理员组', is_array($j) && ($j['code'] ?? '') === '_gid');
list($code, $gpage) = e2e_req('GET', $base.'/admin/index.php?group-update-101.htm');
$gtoken = test_csrf_token($gpage);
list($code, $body) = e2e_req('POST', $base.'/admin/index.php?group-update-101.htm', array('_token'=>$gtoken, 'name'=>'会员', 'creditsfrom'=>0, 'creditsto'=>10000000, 'allowread'=>1, 'allowthread'=>1, 'allowpost'=>1, 'allowattach'=>0, 'allowdown'=>1), TRUE);
$j = json_decode($body, TRUE);
$grow = $pdo->query('SELECT allowattach FROM bbs_group WHERE gid=101')->fetch();
ck('后台修改用户组权限生效', is_array($j) && ($j['code'] ?? '') === '0' && (int)($grow['allowattach'] ?? 1) === 0);
list($code, $body) = e2e_req('POST', $base.'/admin/index.php?group-update-101.htm', array('_token'=>$gtoken, 'name'=>'会员', 'creditsfrom'=>0, 'creditsto'=>10000000, 'allowread'=>1, 'allowthread'=>1, 'allowpost'=>1, 'allowattach'=>1, 'allowdown'=>1), TRUE);
$j = json_decode($body, TRUE);
list($code, $body) = e2e_req('POST', $base.'/admin/index.php?group-update-0.htm', array('_token'=>$gtoken, 'name'=>'游客组', 'creditsfrom'=>0, 'creditsto'=>0, 'allowread'=>1, 'allowthread'=>1, 'allowpost'=>1, 'allowattach'=>1, 'allowdown'=>1), TRUE);
$j = json_decode($body, TRUE);
$grow0 = $pdo->query('SELECT allowthread, allowpost, allowattach FROM bbs_group WHERE gid=0')->fetch();
ck('游客组发帖类权限强制关闭', is_array($j) && ($j['code'] ?? '') === '0' && (int)($grow0['allowthread'] ?? 1) === 0
	&& (int)($grow0['allowpost'] ?? 0) === 0 && (int)($grow0['allowattach'] ?? 1) === 0);
$pdo->exec("UPDATE bbs_group SET allowread=1, allowdown=1 WHERE gid=0");
$delcookie = $tmp.'cookies_deluser.txt';
$admin_save = $GLOBALS['cookie_file'];
$GLOBALS['cookie_file'] = $delcookie;
list($code, $dlp) = e2e_req('GET', $base.'/index.php?user-login.htm');
$dltok = test_csrf_token($dlp);
list($code, $body) = e2e_req('POST', $base.'/index.php?user-login.htm', array('_token'=>$dltok, 'email'=>'crud2@example.com', 'password'=>'NewPass!2026'), TRUE);
$j = json_decode($body, TRUE);
$dsess = (int)$pdo->query('SELECT COUNT(*) FROM bbs_session WHERE uid='.$cuid)->fetchColumn();
ck('待删除用户已建立登录会话', is_array($j) && ($j['code'] ?? '') === '0' && $dsess > 0);
$GLOBALS['cookie_file'] = $admin_save;
list($code, $body) = e2e_req('POST', $base.'/admin/index.php?user-update-'.$cuid.'.htm', array(
	'_token'=>$etoken, 'email'=>'crud2@example.com', 'username'=>'cruduser2', 'password'=>'ThirdPass!2026', '_gid'=>101,
), TRUE);
$j = json_decode($body, TRUE);
$dsess_reset = (int)$pdo->query('SELECT COUNT(*) FROM bbs_session WHERE uid='.$cuid)->fetchColumn();
$hash3 = (string)$pdo->query('SELECT password FROM bbs_user WHERE uid='.$cuid)->fetchColumn();
ck('管理员改密后该用户会话全部失效', is_array($j) && ($j['code'] ?? '') === '0' && $dsess_reset === 0
	&& password_verify('ThirdPass!2026', $hash3));
$GLOBALS['cookie_file'] = $delcookie;
list($code, $dlp2) = e2e_req('GET', $base.'/index.php?user-login.htm');
$dltok2 = test_csrf_token($dlp2);
list($code, $body) = e2e_req('POST', $base.'/index.php?user-login.htm', array('_token'=>$dltok2, 'email'=>'crud2@example.com', 'password'=>'NewPass!2026'), TRUE);
$j = json_decode($body, TRUE);
ck('改密后旧密码不能登录', is_array($j) && ($j['code'] ?? '') === 'password');
list($code, $body) = e2e_req('POST', $base.'/index.php?user-login.htm', array('_token'=>$dltok2, 'email'=>'crud2@example.com', 'password'=>'ThirdPass!2026'), TRUE);
$j = json_decode($body, TRUE);
$dsess_new = (int)$pdo->query('SELECT COUNT(*) FROM bbs_session WHERE uid='.$cuid)->fetchColumn();
ck('改密后新密码可登录并建立会话', is_array($j) && ($j['code'] ?? '') === '0' && $dsess_new > 0);
$GLOBALS['cookie_file'] = $admin_save;
list($code, $body) = e2e_req('POST', $base.'/admin/index.php?user-delete.htm', array('_token'=>$utoken, 'uid'=>1), TRUE);
$j = json_decode($body, TRUE);
ck('后台不能删除管理员', is_array($j) && ($j['code'] ?? '') === '-1');
list($code, $body) = e2e_req('POST', $base.'/admin/index.php?user-delete.htm', array('_token'=>$utoken, 'uid'=>$cuid), TRUE);
$j = json_decode($body, TRUE);
$gone = $pdo->query('SELECT uid FROM bbs_user WHERE uid='.$cuid)->fetch();
ck('后台删除用户生效', is_array($j) && ($j['code'] ?? '') === '0' && empty($gone));
$dsess_after = (int)$pdo->query('SELECT COUNT(*) FROM bbs_session WHERE uid='.$cuid)->fetchColumn();
ck('删除用户同时清理其会话', $dsess_after === 0);
$today0 = strtotime('today');
$db_today_users_now = (int)$pdo->query('SELECT COUNT(*) FROM bbs_user WHERE create_date>='.$today0)->fetchColumn();
$rtrow = $pdo->query("SELECT v FROM bbs_cache WHERE k='bbs_runtime'")->fetch();
$rtnow = $rtrow ? json_decode((string)$rtrow['v'], TRUE) : NULL;
ck('删除今日注册用户后 todayusers 同步递减', is_array($rtnow) && (int)($rtnow['todayusers'] ?? -1) === $db_today_users_now);
$pdo = NULL;
// 6.6 插件启停与编译缓存失效
$pdir = $tmp.'plugin/testmarker';
is_dir($pdir.'/hook') || mkdir($pdir.'/hook', 0777, TRUE);
file_put_contents($pdir.'/conf.json', json_encode(array('name'=>'Test Marker', 'uid'=>1, 'username'=>'admin', 'brief'=>'t',
	'version'=>'1.0', 'bbs_version'=>'4.0', 'installed'=>0, 'enable'=>0), JSON_UNESCAPED_UNICODE));
file_put_contents($pdir.'/hook/index_start.htm', '<p id="test-marker">MARK</p>');
file_put_contents($pdir.'/install.php', "<?php\n\$ok = isset(\$conf['sitename']) && isset(\$plugins['testmarker']) && isset(\$user['username']);\nfile_put_contents(APP_PATH.'plugin/testmarker/script-install.txt', \$ok ? 'ok' : 'no-global');\n");
file_put_contents($pdir.'/unstall.php', "<?php\n\$ok = isset(\$conf['sitename']) && isset(\$plugins['testmarker']) && isset(\$user['username']);\nfile_put_contents(APP_PATH.'plugin/testmarker/script-unstall.txt', \$ok ? 'ok' : 'no-global');\n");
file_put_contents($pdir.'/setting.php', "<?php\necho 'setting-script-run';\necho ':'.(isset(\$conf['sitename']) ? 'conf-ok' : 'conf-missing');\necho ':'.(isset(\$plugins['testmarker']) ? 'plugins-ok' : 'plugins-missing');\necho ':'.(isset(\$user['username']) ? 'user-ok' : 'user-missing');\n");
ck('插件测试目录已创建', is_file($pdir.'/conf.json') && is_file($pdir.'/hook/index_start.htm'));
list($code, $body) = e2e_req('POST', $base.'/admin/index.php?plugin-install-testmarker.htm', array('_token'=>$itoken), TRUE);
$j = json_decode($body, TRUE);
ck('插件安装成功', is_array($j) && ($j['code'] ?? '') === '0');
list($code, $pread) = e2e_req('GET', $base.'/admin/index.php?plugin-read-testmarker.htm');
ck('插件详情页正常渲染', $code === 200 && str_contains($pread, 'Test Marker') && !str_contains($pread, 'lang['));
ck('插件安装脚本可访问全局配置', is_file($pdir.'/script-install.txt') && trim((string)file_get_contents($pdir.'/script-install.txt')) === 'ok');
list($code, $h1) = e2e_req('GET', $base.'/index.php');
ck('插件模板钩子生效', $code === 200 && str_contains($h1, 'test-marker'));
list($code, $body) = e2e_req('POST', $base.'/admin/index.php?plugin-disable-testmarker.htm', array('_token'=>$itoken), TRUE);
$j = json_decode($body, TRUE);
list($code, $h2) = e2e_req('GET', $base.'/index.php');
ck('停用插件后钩子失效', is_array($j) && ($j['code'] ?? '') === '0' && !str_contains($h2, 'test-marker'));
list($code, $body) = e2e_req('POST', $base.'/admin/index.php?plugin-enable-testmarker.htm', array('_token'=>$itoken), TRUE);
$j = json_decode($body, TRUE);
list($code, $h3) = e2e_req('GET', $base.'/index.php');
ck('重新启用插件后钩子恢复', is_array($j) && ($j['code'] ?? '') === '0' && str_contains($h3, 'test-marker'));
// 插件启用状态下清空编译缓存：钩子必须在后续请求中重建并继续生效
list($code, $body) = e2e_req('POST', $base.'/admin/index.php?other-cache.htm', array('_token'=>$itoken, 'clear_tmp'=>1, 'clear_cache'=>1), TRUE);
$j = json_decode($body, TRUE);
clearstatcache(TRUE);
$compiled = glob($tmp.'tmp/*.php');
$compiled = is_array($compiled) ? count($compiled) : 0;
ck('插件启用时清空编译缓存成功', is_array($j) && ($j['code'] ?? '') === '0' && $compiled === 0);
list($code, $h3b) = e2e_req('GET', $base.'/index.php');
clearstatcache(TRUE);
$compiled2 = glob($tmp.'tmp/*.php');
$compiled2 = is_array($compiled2) ? count($compiled2) : 0;
ck('清空后插件钩子重建且继续生效', $code === 200 && str_contains($h3b, 'test-marker') && $compiled2 > 0);
list($code, $setbody) = e2e_req('GET', $base.'/admin/index.php?plugin-setting-testmarker.htm');
ck('插件设置脚本可执行且可访问全局状态', $code === 200 && str_contains($setbody, 'setting-script-run:conf-ok:plugins-ok:user-ok'));
list($code, $body) = e2e_req('POST', $base.'/admin/index.php?plugin-unstall-testmarker.htm', array('_token'=>$itoken), TRUE);
$j = json_decode($body, TRUE);
list($code, $h4) = e2e_req('GET', $base.'/index.php');
$pconf = xn_json_decode(file_get_contents($pdir.'/conf.json'));
ck('卸载插件后钩子消失且状态复位', is_array($j) && ($j['code'] ?? '') === '0' && !str_contains($h4, 'test-marker')
	&& empty($pconf['installed']) && empty($pconf['enable']));
ck('插件卸载脚本可访问全局配置', is_file($pdir.'/script-unstall.txt') && trim((string)file_get_contents($pdir.'/script-unstall.txt')) === 'ok');
e2e_rmdir($pdir);
// 同后缀插件冲突：安装新插件自动卸载旧插件时，必须执行旧插件的 unstall.php
$palpha = $tmp.'plugin/alpha_test';
$pbeta = $tmp.'plugin/beta_test';
foreach(array($palpha, $pbeta) as $pd) {
	is_dir($pd) || mkdir($pd, 0777, TRUE);
	file_put_contents($pd.'/conf.json', json_encode(array('name'=>basename($pd), 'uid'=>1, 'username'=>'admin', 'brief'=>'t',
		'version'=>'1.0', 'bbs_version'=>'4.0', 'installed'=>0, 'enable'=>0), JSON_UNESCAPED_UNICODE));
}
file_put_contents($palpha.'/unstall.php', "<?php\nfile_put_contents(APP_PATH.'plugin/alpha_test/unstalled.txt', 'ok');\n");
list($code, $body) = e2e_req('POST', $base.'/admin/index.php?plugin-install-alpha_test.htm', array('_token'=>$itoken), TRUE);
$j = json_decode($body, TRUE);
ck('安装首个同后缀插件', is_array($j) && ($j['code'] ?? '') === '0');
list($code, $body) = e2e_req('POST', $base.'/admin/index.php?plugin-install-beta_test.htm', array('_token'=>$itoken), TRUE);
$j = json_decode($body, TRUE);
$aconf = xn_json_decode((string)file_get_contents($palpha.'/conf.json'));
$bconf = xn_json_decode((string)file_get_contents($pbeta.'/conf.json'));
clearstatcache(TRUE);
ck('同后缀冲突自动卸载旧插件并执行卸载脚本', is_array($j) && ($j['code'] ?? '') === '0'
	&& empty($aconf['installed']) && !empty($bconf['installed']) && is_file($palpha.'/unstalled.txt'));
e2e_rmdir($palpha);
e2e_rmdir($pbeta);
// 插件依赖矩阵：缺依赖拒绝安装、被依赖拒绝卸载、解除后可卸载
$pbase = $tmp.'plugin/base_test';
$pdep = $tmp.'plugin/dep_test';
is_dir($pbase) || mkdir($pbase, 0777, TRUE);
is_dir($pdep) || mkdir($pdep, 0777, TRUE);
file_put_contents($pbase.'/conf.json', json_encode(array('name'=>'Base', 'uid'=>1, 'username'=>'admin', 'brief'=>'b',
	'version'=>'1.0', 'bbs_version'=>'4.0', 'installed'=>0, 'enable'=>0), JSON_UNESCAPED_UNICODE));
file_put_contents($pdep.'/conf.json', json_encode(array('name'=>'Dep', 'uid'=>1, 'username'=>'admin', 'brief'=>'d',
	'version'=>'1.0', 'bbs_version'=>'4.0', 'installed'=>0, 'enable'=>0, 'dependencies'=>array('base_test'=>'1.0')), JSON_UNESCAPED_UNICODE));
list($code, $body) = e2e_req('POST', $base.'/admin/index.php?plugin-install-dep_test.htm', array('_token'=>$itoken), TRUE);
$j = json_decode($body, TRUE);
$dconf0 = xn_json_decode((string)file_get_contents($pdep.'/conf.json'));
ck('缺依赖插件安装被拒绝', is_array($j) && ($j['code'] ?? '') === '-1' && empty($dconf0['installed']));
list($code, $body) = e2e_req('POST', $base.'/admin/index.php?plugin-install-base_test.htm', array('_token'=>$itoken), TRUE);
$j = json_decode($body, TRUE);
ck('安装被依赖的基础插件', is_array($j) && ($j['code'] ?? '') === '0');
list($code, $body) = e2e_req('POST', $base.'/admin/index.php?plugin-install-dep_test.htm', array('_token'=>$itoken), TRUE);
$j = json_decode($body, TRUE);
$dconf1 = xn_json_decode((string)file_get_contents($pdep.'/conf.json'));
ck('依赖满足后安装成功', is_array($j) && ($j['code'] ?? '') === '0' && !empty($dconf1['installed']));
list($code, $body) = e2e_req('POST', $base.'/admin/index.php?plugin-unstall-base_test.htm', array('_token'=>$itoken), TRUE);
$j = json_decode($body, TRUE);
$bconf1 = xn_json_decode((string)file_get_contents($pbase.'/conf.json'));
ck('被其他插件依赖时拒绝卸载', is_array($j) && ($j['code'] ?? '') === '-1' && !empty($bconf1['installed']));
list($code, $body) = e2e_req('POST', $base.'/admin/index.php?plugin-unstall-dep_test.htm', array('_token'=>$itoken), TRUE);
$j = json_decode($body, TRUE);
ck('解除依赖后卸载依赖插件', is_array($j) && ($j['code'] ?? '') === '0');
list($code, $body) = e2e_req('POST', $base.'/admin/index.php?plugin-unstall-base_test.htm', array('_token'=>$itoken), TRUE);
$j = json_decode($body, TRUE);
ck('依赖解除后可卸载基础插件', is_array($j) && ($j['code'] ?? '') === '0');
e2e_rmdir($pbase);
e2e_rmdir($pdep);
// 6.4 回帖编辑/引用/删除与关闭主题限制
$admin_cookie = $GLOBALS['cookie_file'];
list($code, $body) = e2e_req('POST', $base.'/index.php?mod-close.htm', array('_token'=>$itoken, 'close'=>'0', 'tidarr'=>array(1)), TRUE);
$j = json_decode($body, TRUE);
ck('管理员重新打开主题', is_array($j) && ($j['code'] ?? '') === '0');
$GLOBALS['cookie_file'] = $tmp.'cookies_normal.txt';
list($code, $tpage) = e2e_req('GET', $base.'/index.php?thread-1.htm');
$ntoken = test_csrf_token($tpage);
list($code, $body) = e2e_req('POST', $base.'/index.php?post-create-1.htm', array('_token'=>$ntoken, 'message'=>'editme', 'doctype'=>0), TRUE);
$j = json_decode($body, TRUE);
$pdo = new PDO('sqlite:'.$dbfile, '', '', array(PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC));
$e_pid = (int)$pdo->query('SELECT MAX(pid) m FROM bbs_post')->fetch()['m'];
ck('会员回帖成功（用于编辑用例）', is_array($j) && ($j['code'] ?? '') === '0' && $e_pid > 0);
list($code, $body) = e2e_req('POST', $base.'/index.php?post-update-'.$e_pid.'.htm', array('_token'=>$ntoken, 'message'=>'edited-by-user', 'doctype'=>0), TRUE);
$j = json_decode($body, TRUE);
$msg1 = (string)$pdo->query('SELECT message FROM bbs_post WHERE pid='.$e_pid)->fetchColumn();
ck('会员编辑自己的回帖生效', is_array($j) && ($j['code'] ?? '') === '0' && $msg1 === 'edited-by-user');
list($code, $body) = e2e_req('POST', $base.'/index.php?post-create-1.htm', array('_token'=>$ntoken, 'message'=>'quoted-body', 'doctype'=>0, 'quotepid'=>$e_pid), TRUE);
$j = json_decode($body, TRUE);
list($code, $qpage) = e2e_req('GET', $base.'/index.php?thread-1.htm');
ck('引用回帖渲染出引用块', is_array($j) && ($j['code'] ?? '') === '0' && str_contains($qpage, '<blockquote') && str_contains($qpage, 'edited-by-user'));
$GLOBALS['cookie_file'] = $admin_cookie;
list($code, $body) = e2e_req('POST', $base.'/index.php?mod-close.htm', array('_token'=>$itoken, 'close'=>'1', 'tidarr'=>array(1)), TRUE);
$GLOBALS['cookie_file'] = $tmp.'cookies_normal.txt';
list($code, $body) = e2e_req('POST', $base.'/index.php?post-update-'.$e_pid.'.htm', array('_token'=>$ntoken, 'message'=>'x1', 'doctype'=>0), TRUE);
$j = json_decode($body, TRUE);
ck('关闭主题后会员不能编辑回帖', is_array($j) && ($j['code'] ?? '') === '-1');
$GLOBALS['cookie_file'] = $admin_cookie;
list($code, $body) = e2e_req('POST', $base.'/index.php?post-update-'.$e_pid.'.htm', array('_token'=>$itoken, 'message'=>'edited-by-admin', 'doctype'=>0), TRUE);
$j = json_decode($body, TRUE);
$msg2 = (string)$pdo->query('SELECT message FROM bbs_post WHERE pid='.$e_pid)->fetchColumn();
ck('版主可编辑关闭主题内的回帖', is_array($j) && ($j['code'] ?? '') === '0' && $msg2 === 'edited-by-admin');
$GLOBALS['cookie_file'] = $tmp.'cookies_normal.txt';
list($code, $body) = e2e_req('POST', $base.'/index.php?post-delete-'.$e_pid.'.htm', array('_token'=>$ntoken), TRUE);
$j = json_decode($body, TRUE);
ck('关闭主题后会员不能删除回帖', is_array($j) && ($j['code'] ?? '') === '-1');
$GLOBALS['cookie_file'] = $admin_cookie;
list($code, $body) = e2e_req('POST', $base.'/index.php?post-delete-'.$e_pid.'.htm', array('_token'=>$itoken), TRUE);
$j = json_decode($body, TRUE);
$gone2 = $pdo->query('SELECT pid FROM bbs_post WHERE pid='.$e_pid)->fetch();
ck('版主删除回帖生效', is_array($j) && ($j['code'] ?? '') === '0' && empty($gone2));
$pdo = NULL;

// 7. CLI 工具：不受运行级别与会话限制，覆盖重置密码与远程图片本地化
list($rc, $out, $err) = e2e_cli($phpcmd, array($tmp.'tool/resetpw.php', 'user1', 'ResetPass!2026'));
$pdo = new PDO('sqlite:'.$dbfile, '', '', array(PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC));
$hash = (string)$pdo->query("SELECT password FROM bbs_user WHERE username='user1'")->fetchColumn();
ck('CLI resetpw 在 runlevel=3 下可执行', $rc === 0 && str_contains($out, 'ResetPass!2026') && password_verify('ResetPass!2026', $hash));
$pdo = NULL;
list($rc, $out, $err) = e2e_cli($phpcmd, array($tmp.'tool/save_remote_image.php', '1'));
ck('CLI save_remote_image 可执行', $rc === 0 && str_contains($out, '已处理 1 篇帖子'));
// CLI png2jpg：PNG 转 JPEG 写回原文件名，并保留 .backup_png 原图
$gpng = $tmp.'upload/png2jpg-test.png';
$gim = imagecreatetruecolor(4, 4);
imagealphablending($gim, FALSE);
imagesavealpha($gim, TRUE);
imagefill($gim, 0, 0, imagecolorallocatealpha($gim, 255, 0, 0, 64));
ob_start(); imagepng($gim); $gorig = (string)ob_get_clean(); imagedestroy($gim);
file_put_contents($gpng, $gorig);
clearstatcache(TRUE);
list($rc, $out, $err) = e2e_cli($phpcmd, array($tmp.'tool/png2jpg.php'));
clearstatcache(TRUE);
$ginfo = is_file($gpng) ? getimagesize($gpng) : FALSE;
$gbackup = is_file($gpng.'.backup_png') ? file_get_contents($gpng.'.backup_png') : '';
ck('CLI png2jpg 转换并保留备份', $rc === 0 && str_contains($out, '已转换') && is_array($ginfo)
	&& $ginfo[2] === IMAGETYPE_JPEG && $gbackup === $gorig);
is_file($gpng) AND unlink($gpng);
is_file($gpng.'.backup_png') AND unlink($gpng.'.backup_png');

// 8. 插件写操作拒绝 GET 请求
list($code, $body) = e2e_req('GET', $base.'/admin/index.php?plugin-enable-nonexistent.htm', null, TRUE);
$j = json_decode($body, TRUE);
ck('后台插件写操作拒绝 GET', is_array($j) && ($j['code'] ?? '') === '-1');

// 9. 后台各列表页正常渲染（模板变量与转义）
$admin_pages = array(
	'index' => '后台首页',
	'setting-base' => '站点设置',
	'group-list' => '用户组管理',
	'user-list' => '用户管理',
	'thread-list' => '主题管理',
	'other-cache' => '缓存管理',
	'plugin-local' => '插件管理',
);
foreach($admin_pages as $q => $label) {
	list($code, $body) = e2e_req('GET', $base.'/admin/index.php?'.$q.'.htm');
	ck($label.'页面正常渲染', $code === 200 && $body !== '' && !str_contains($body, 'lang['));
}

// 9.1 后台缓存清理：清空持久缓存与编译缓存后站点仍可自愈
list($code, $body) = e2e_req('POST', $base.'/admin/index.php?other-cache.htm', array('_token'=>$itoken, 'clear_tmp'=>1, 'clear_cache'=>1), TRUE);
$j = json_decode($body, TRUE);
$pdo = new PDO('sqlite:'.$dbfile, '', '', array(PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC));
$cachecnt = (int)$pdo->query('SELECT COUNT(*) FROM bbs_cache')->fetchColumn();
$pdo = NULL;
$tmpfiles = glob($tmp.'tmp/*.php');
$tmpfiles = is_array($tmpfiles) ? $tmpfiles : array();
ck('后台清缓存清空持久缓存', is_array($j) && ($j['code'] ?? '') === '0' && $cachecnt === 0);
ck('后台清缓存清空编译产物', count($tmpfiles) === 0);
list($code, $home2) = e2e_req('GET', $base.'/index.php');
ck('清缓存后首页自愈', $code === 200 && $home2 !== '' && str_contains($home2, 'Xiuno BBS'));
$pdo = new PDO('sqlite:'.$dbfile, '', '', array(PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC));
$cachecnt2 = (int)$pdo->query('SELECT COUNT(*) FROM bbs_cache')->fetchColumn();
$pdo = NULL;
ck('首页请求重建缓存', $cachecnt2 > 0);
// 9.2 后台主题批量：扫描入队、关闭/打开、删除与非法参数；后台用户搜索
list($code, $body) = e2e_req('POST', $base.'/index.php?thread-create.htm', array('_token'=>$itoken, 'fid'=>1, 'subject'=>'batch-target', 'message'=>'bt', 'doctype'=>0), TRUE);
$j = json_decode($body, TRUE);
$pdo = new PDO('sqlite:'.$dbfile, '', '', array(PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC));
$btid = (int)$pdo->query("SELECT tid FROM bbs_thread WHERE subject='batch-target'")->fetchColumn();
$pdo = NULL;
ck('批量测试主题创建', is_array($j) && ($j['code'] ?? '') === '0' && $btid > 0);
list($code, $tp) = e2e_req('GET', $base.'/admin/index.php?thread-list.htm');
ck('后台主题列表页可访问（初始化队列）', $code === 200 && $tp !== '');
list($code, $body) = e2e_req('POST', $base.'/admin/index.php?thread-scan.htm', array('_token'=>$itoken, 'fid'=>1, 'uid'=>'', 'create_date_start'=>'', 'create_date_end'=>'', 'userip'=>'', 'keyword'=>'batch-target', 'page'=>1), TRUE);
$j = json_decode($body, TRUE);
$scanned = is_array($j) && is_array($j['message'] ?? NULL) ? array_map('intval', $j['message']) : array();
ck('后台主题扫描按关键词入队', is_array($j) && ($j['code'] ?? '') === '0' && in_array($btid, $scanned, TRUE));
list($code, $foundpage) = e2e_req('GET', $base.'/admin/index.php?thread-found.htm');
ck('后台队列主题页正常渲染', $code === 200 && !str_contains($foundpage, 'lang[') && !str_contains($foundpage, 'Warning'));
list($code, $body) = e2e_req('POST', $base.'/admin/index.php?thread-operation-close.htm', array('_token'=>$itoken), TRUE);
$j = json_decode($body, TRUE);
$pdo = new PDO('sqlite:'.$dbfile, '', '', array(PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC));
$closed = (int)$pdo->query('SELECT closed FROM bbs_thread WHERE tid='.$btid)->fetchColumn();
$qleft = (int)$pdo->query('SELECT COUNT(*) FROM bbs_queue')->fetchColumn();
$pdo = NULL;
ck('批量扫描主题关闭生效并出队', is_array($j) && ($j['code'] ?? '') === '0' && $closed === 1 && $qleft === 0);
list($code, $body) = e2e_req('POST', $base.'/admin/index.php?thread-scan.htm', array('_token'=>$itoken, 'fid'=>1, 'uid'=>'', 'create_date_start'=>'', 'create_date_end'=>'', 'userip'=>'', 'keyword'=>'batch-target', 'page'=>1), TRUE);
$j = json_decode($body, TRUE);
list($code, $body) = e2e_req('POST', $base.'/admin/index.php?thread-operation-open.htm', array('_token'=>$itoken), TRUE);
$j = json_decode($body, TRUE);
$pdo = new PDO('sqlite:'.$dbfile, '', '', array(PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC));
$closed2 = (int)$pdo->query('SELECT closed FROM bbs_thread WHERE tid='.$btid)->fetchColumn();
$pdo = NULL;
ck('批量扫描主题打开生效', is_array($j) && ($j['code'] ?? '') === '0' && $closed2 === 0);
list($code, $body) = e2e_req('POST', $base.'/admin/index.php?thread-operation-move.htm', array('_token'=>$itoken), TRUE);
$j = json_decode($body, TRUE);
ck('批量操作非法动作被拒绝', is_array($j) && ($j['code'] ?? '') === '-1');
list($code, $body) = e2e_req('POST', $base.'/admin/index.php?thread-scan.htm', array('_token'=>$itoken, 'fid'=>1, 'uid'=>'nosuchuser', 'create_date_start'=>'bad-date', 'create_date_end'=>'', 'userip'=>'bad-ip', 'keyword'=>'<x>', 'page'=>1), TRUE);
$j = json_decode($body, TRUE);
ck('批量扫描非法过滤条件安全返回空集', is_array($j) && ($j['code'] ?? '') === '0' && is_array($j['message'] ?? NULL) && count($j['message']) === 0);
list($code, $body) = e2e_req('POST', $base.'/admin/index.php?thread-scan.htm', array('_token'=>$itoken, 'fid'=>1, 'uid'=>'', 'create_date_start'=>'', 'create_date_end'=>'', 'userip'=>'', 'keyword'=>'batch-target', 'page'=>1), TRUE);
$j = json_decode($body, TRUE);
list($code, $body) = e2e_req('POST', $base.'/admin/index.php?thread-operation-delete.htm', array('_token'=>$itoken), TRUE);
$j = json_decode($body, TRUE);
$pdo = new PDO('sqlite:'.$dbfile, '', '', array(PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC));
$gone = $pdo->query('SELECT tid FROM bbs_thread WHERE tid='.$btid)->fetch();
$qleft2 = (int)$pdo->query('SELECT COUNT(*) FROM bbs_queue')->fetchColumn();
$pdo = NULL;
ck('批量删除生效并清空队列', is_array($j) && ($j['code'] ?? '') === '0' && empty($gone) && $qleft2 === 0);
// 后台扫描的有效日期区间与 UID/用户名过滤
list($code, $body) = e2e_req('POST', $base.'/index.php?thread-create.htm', array('_token'=>$itoken, 'fid'=>1, 'subject'=>'scan-date-target', 'message'=>'scan body', 'doctype'=>0), TRUE);
$j = json_decode($body, TRUE);
$pdo = new PDO('sqlite:'.$dbfile, '', '', array(PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC));
$stid = (int)$pdo->query("SELECT tid FROM bbs_thread WHERE subject='scan-date-target'")->fetchColumn();
$sfirst = (int)$pdo->query('SELECT firstpid FROM bbs_thread WHERE tid='.$stid)->fetchColumn();
$pdo = NULL;
ck('扫描过滤测试主题创建', is_array($j) && ($j['code'] ?? '') === '0' && $stid > 0);
list($code, $tp2) = e2e_req('GET', $base.'/admin/index.php?thread-list.htm');
ck('扫描前初始化队列', $code === 200 && $tp2 !== '');
$today = date('Y-m-d');
list($code, $body) = e2e_req('POST', $base.'/admin/index.php?thread-scan.htm', array('_token'=>$itoken, 'fid'=>1, 'uid'=>'admin', 'create_date_start'=>$today, 'create_date_end'=>$today, 'userip'=>'', 'keyword'=>'', 'page'=>1), TRUE);
$j = json_decode($body, TRUE);
$scanned = is_array($j['message'] ?? NULL) ? array_map('intval', $j['message']) : array();
ck('扫描按今天日期区间命中', is_array($j) && ($j['code'] ?? '') === '0' && in_array($stid, $scanned, TRUE));
$tomorrow = date('Y-m-d', strtotime('+1 day'));
list($code, $body) = e2e_req('POST', $base.'/admin/index.php?thread-scan.htm', array('_token'=>$itoken, 'fid'=>1, 'uid'=>'', 'create_date_start'=>$tomorrow, 'create_date_end'=>'', 'userip'=>'', 'keyword'=>'', 'page'=>1), TRUE);
$j = json_decode($body, TRUE);
$future = is_array($j['message'] ?? NULL) ? array_map('intval', $j['message']) : array();
ck('扫描未来起始日期不命中', is_array($j) && ($j['code'] ?? '') === '0' && !in_array($stid, $future, TRUE));
list($code, $body) = e2e_req('POST', $base.'/index.php?post-delete-'.$sfirst.'.htm', array('_token'=>$itoken), TRUE);
$j = json_decode($body, TRUE);
ck('扫描过滤测试主题清理', is_array($j) && ($j['code'] ?? '') === '0');
foreach(array(
	'user-list-username-user1.htm' => 'user1',
	'user-list-uid-2.htm' => 'user1',
	'user-list-gid-101.htm' => 'user1',
	'user-list-create_ip-0.0.0.0.htm' => 'user1',
) as $q => $needle) {
	list($code, $body) = e2e_req('GET', $base.'/admin/index.php?'.$q);
	ck('后台用户搜索 '.$q, $code === 200 && str_contains($body, $needle));
}
list($code, $body) = e2e_req('GET', $base.'/admin/index.php?user-list-gid-101-2.htm');
ck('后台用户搜索分页越界仍渲染', $code === 200 && $body !== '' && !str_contains($body, 'lang['));
list($code, $body) = e2e_req('GET', $base.'/admin/index.php?user-list-badtype-nomatch.htm');
$pdo = new PDO('sqlite:'.$dbfile, '', '', array(PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC));
$pdo = NULL;
ck('后台用户搜索非法字段回退不报错', $code === 200 && $body !== '' && !str_contains($body, 'lang['));
// 10. 主题列表纯游标分页：无数字页码，按游标往返
$pdo = new PDO('sqlite:'.$dbfile, '', '', array(PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION));
$stmt = $pdo->prepare('INSERT INTO bbs_thread (fid, uid, subject, create_date, last_date, lastpid) VALUES (1, 1, ?, ?, ?, ?)');
for($i = 0; $i < 25; $i++) $stmt->execute(array('cursor-item-'.$i, time(), time(), 900000 + $i));
$pdo = NULL;
$e2e_abs = function($href) use ($base) {
	$href = html_entity_decode($href, ENT_QUOTES, 'UTF-8');
	if(str_starts_with($href, '?')) return $base.'/index.php'.$href;
	if(str_starts_with($href, '/')) return $base.$href;
	return $base.'/index.php?'.$href;
};
list($code, $page1) = e2e_req('GET', $base.'/index.php');
ck('首页纯游标首页输出下一页且无数字页码', $code === 200 && str_contains($page1, 'cursor-item-24')
	&& str_contains($page1, 'cursor-item-5') && !str_contains($page1, 'cursor-item-4')
	&& preg_match('/href="([^"]*cursor=\d+&amp;dir=next)"/', $page1, $m) === 1
	&& !str_contains($page1, 'index-2.htm'));
list($code, $page2) = e2e_req('GET', $e2e_abs($m[1] ?? ''));
ck('首页纯游标下一页返回剩余主题并提供上一页', $code === 200 && str_contains($page2, 'cursor-item-4')
	&& str_contains($page2, 'cursor-item-0') && !str_contains($page2, 'cursor-item-24')
	&& preg_match('/href="([^"]*cursor=\d+&amp;dir=prev)"/', $page2, $m2) === 1);
list($code, $back) = e2e_req('GET', $e2e_abs($m2[1] ?? ''));
ck('首页纯游标上一页回到首屏', $code === 200 && str_contains($back, 'cursor-item-24')
	&& str_contains($back, 'cursor-item-5') && !str_contains($back, 'cursor-item-4'));
list($code, $forum1) = e2e_req('GET', $base.'/index.php?forum-1.htm');
ck('版块纯游标首页输出下一页且无数字页码', $code === 200 && str_contains($forum1, 'cursor-item-24')
	&& preg_match('/href="([^"]*cursor=\d+&amp;dir=next)"/', $forum1, $mf) === 1
	&& !str_contains($forum1, 'forum-1-2.htm'));
list($code, $forum2) = e2e_req('GET', $e2e_abs($mf[1] ?? ''));
ck('版块纯游标下一页返回剩余主题', $code === 200 && str_contains($forum2, 'cursor-item-0')
	&& !str_contains($forum2, 'cursor-item-24'));

// 11. 回帖纯游标分页：楼层号随 page 递增，按游标往返
$pdo = new PDO('sqlite:'.$dbfile, '', '', array(PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION));
$ins = $pdo->prepare('INSERT INTO bbs_post (tid, uid, isfirst, create_date, message, files, images, doctype, quotepid) VALUES (1, 1, 0, ?, ?, 0, 0, 0, 0)');
for($i = 0; $i < 103; $i++) $ins->execute(array(time(), 'post-marker-'.$i));
$pdo->exec('UPDATE bbs_thread SET posts = posts + 103 WHERE tid=1');
$pdo = NULL;
list($code, $th1) = e2e_req('GET', $base.'/index.php?thread-1.htm');
ck('主题页纯游标首屏输出下一页且无数字页码', $code === 200 && str_contains($th1, 'post-marker-0')
	&& !str_contains($th1, 'post-marker-102')
	&& preg_match('/href="([^"]*thread-1\.htm[^"]*cursor=\d+&amp;dir=next&amp;page=2)"/', $th1, $mt) === 1
	&& !str_contains($th1, 'thread-1-2.htm'));
list($code, $th2) = e2e_req('GET', $e2e_abs($mt[1] ?? ''));
ck('主题页纯游标下一页返回新回帖并提供上一页', $code === 200 && str_contains($th2, 'post-marker-102')
	&& !str_contains($th2, 'post-marker-0')
	&& preg_match('/href="([^"]*thread-1\.htm[^"]*cursor=\d+&amp;dir=prev&amp;page=1)"/', $th2, $mth) === 1);
list($code, $thback) = e2e_req('GET', $e2e_abs($mth[1] ?? ''));
ck('主题页纯游标上一页回到首屏', $code === 200 && str_contains($thback, 'post-marker-0')
	&& !str_contains($thback, 'post-marker-102'));

// 12. 畸形请求 fuzz：随机路由/游标/页码/异常方法/超长参数，不得 5xx、不得泄露 PHP 错误
$fuzz_before = is_file($log) ? (int)filesize($log) : 0;
mt_srand(20261230, MT_RAND_MT19937);
$fuzz_urls = array(
	$base.'/index.php?x.htm',
	$base.'/index.php?thread-.htm',
	$base.'/index.php?thread-999999.htm',
	$base.'/index.php?forum-999999.htm',
$base.'/index.php?user-0.htm',
$base.'/index.php?user-abc.htm',
$base.'/index.php?user-thread-abc.htm',
$base.'/index.php?user-thread-2--9.htm',
$base.'/index.php?user-thread-2-999999.htm',
$base.'/index.php?attach-download-999999.htm',
$base.'/index.php?attach-delete-abc.htm',
	$base.'/index.php?thread-1.htm?cursor=abc&dir=xyz&page=-9',
	$base.'/index.php?forum-1.htm?cursor=-1&dir=prev&orderby=bad',
	$base.'/index.php?thread-1.htm?keyword='.str_repeat('b', 500),
	$base.'/index.php?'.str_repeat('a', 2000).'-1.htm',
	$base.'/index.php?'.rawurlencode('../../etc/passwd'),
);
for($i = 0; $i < 10; $i++) {
	$fuzz_urls[] = $base.'/index.php?'.substr(str_shuffle('abcdefghij'), 0, 6).'-'.mt_rand(-1000, 999999)
		.'.htm?cursor='.mt_rand(-999, 999999).'&dir='.substr(str_shuffle('xyzn'), 0, 4);
}
$fuzz_bad = array();
foreach($fuzz_urls as $u) {
	list($code, $body) = e2e_req('GET', $u);
	if($code >= 500 || $code === 0) $fuzz_bad[] = 'GET '.$u.' -> '.$code;
	preg_match('#(Fatal error|Uncaught|Stack trace|Warning:|Notice:|Deprecated:)#', $body) AND $fuzz_bad[] = '页面泄露 PHP 错误: '.$u;
}
foreach(array('HEAD', 'OPTIONS', 'PUT', 'DELETE') as $fm) {
	list($code, $body) = e2e_req($fm, $base.'/index.php?thread-1.htm', array('message'=>'x'));
	if($code >= 500 || $code === 0) $fuzz_bad[] = $fm.' thread-1 -> '.$code;
	if($fm !== 'HEAD') preg_match('#(Fatal error|Uncaught|Stack trace)#', $body) AND $fuzz_bad[] = '页面泄露 PHP 错误: '.$fm;
}
list($code, $body) = e2e_req('POST', $base.'/index.php?thread-1.htm', array('message'=>'no-token'));
$code >= 500 AND $fuzz_bad[] = '无令牌 POST -> '.$code;
$fuzz_delta = substr((string)file_get_contents($log), $fuzz_before);
preg_match('/PHP (Fatal|Parse) error/', $fuzz_delta) AND $fuzz_bad[] = '服务器日志出现 PHP 致命错误';
ck('畸形请求与异常方法无 5xx/无错误泄露', !$fuzz_bad);
if($fuzz_bad) foreach(array_slice($fuzz_bad, 0, 5) as $fb) echo '  fuzz: '.$fb."\n";

// 13. 附件上传：扩展名白名单、路径穿越、空数据、方法限制与临时文件删除（AJAX 返回 JSON，写请求带 CSRF 令牌）
$e2e_b64 = base64_encode(str_repeat('x', 64));
list($code, $formhtml) = e2e_req('GET', $base.'/index.php?post-create-1.htm');
$e2e_token = test_csrf_token($formhtml);
ck('附件上传测试取得 CSRF 令牌', strlen($e2e_token) === 64);
$e2e_upload = function(string $name, string $b64, $isimage = 1, $ajax = TRUE) use ($base) {
	global $e2e_token;
	list($code, $body) = e2e_req('POST', $base.'/index.php?attach-create.htm', array('_token'=>$e2e_token, 'name'=>$name, 'data'=>'data:image/png;base64,'.$b64, 'is_image'=>$isimage, 'width'=>1, 'height'=>1), $ajax);
	return array($code, json_decode($body, TRUE), $body);
};
list($code, $j) = $e2e_upload('photo.jpg', $e2e_b64);
$u1 = (string)($j['message']['url'] ?? '');
ck('附件上传合法扩展名成功', $code === 200 && is_array($j) && ($j['code'] ?? '') === '0' && str_ends_with($u1, '.jpg')
	&& is_file($tmp.'upload/tmp/'.basename($u1)));
list($code, $j) = $e2e_upload('evil.php', $e2e_b64);
$u2 = (string)($j['message']['url'] ?? '');
ck('附件上传可执行扩展名被隔离', $code === 200 && ($j['code'] ?? '') === '0' && str_ends_with($u2, '._php')
	&& pathinfo($u2, PATHINFO_EXTENSION) === '_php' && is_file($tmp.'upload/tmp/'.basename($u2)));
list($code, $j) = $e2e_upload('../../evil.gif', $e2e_b64);
$u3 = (string)($j['message']['url'] ?? '');
ck('附件上传拒绝路径穿越', $code === 200 && ($j['code'] ?? '') === '0' && str_ends_with($u3, '.gif')
	&& !str_contains($u3, '..') && is_file($tmp.'upload/tmp/'.basename($u3)));
list($code, $j) = $e2e_upload('evil.PHP', $e2e_b64);
$u4 = (string)($j['message']['url'] ?? '');
$a4 = (string)($j['message']['aid'] ?? '');
ck('附件上传大写扩展名同样隔离', $code === 200 && ($j['code'] ?? '') === '0' && str_ends_with($u4, '._php')
	&& is_file($tmp.'upload/tmp/'.basename($u4)));
list($code, $j) = $e2e_upload("evil.\0png", $e2e_b64);
$u5 = (string)($j['message']['url'] ?? '');
$a5 = (string)($j['message']['aid'] ?? '');
ck('附件上传 NUL 扩展名被安全化', $code === 200 && ($j['code'] ?? '') === '0'
	&& !str_contains($u5, "\0") && !str_contains($u5, '..')
	&& str_starts_with((string)pathinfo($u5, PATHINFO_EXTENSION), '_')
	&& is_file($tmp.'upload/tmp/'.basename($u5)));
foreach(array($a4, $a5) as $taid) {
	$taid !== '' AND e2e_req('POST', $base.'/index.php?attach-delete-'.$taid.'.htm', array('_token'=>$e2e_token), TRUE);
}
list($code, $j) = $e2e_upload('empty.jpg', '');
ck('附件上传空数据被拒绝', $code === 200 && is_array($j) && ($j['code'] ?? '') === '-1');
list($code, $body) = e2e_req('GET', $base.'/index.php?attach-create.htm', NULL, TRUE);
$j = json_decode($body, TRUE);
ck('附件上传强制 POST', $code === 200 && is_array($j) && ($j['code'] ?? '') === '-1');
list($code, $body) = e2e_req('POST', $base.'/index.php?attach-delete-_0.htm', array('_token'=>$e2e_token), TRUE);
$j = json_decode($body, TRUE);
ck('临时附件删除成功', $code === 200 && is_array($j) && ($j['code'] ?? '') === '0');
ck('临时附件删除后磁盘文件清理', !is_file($tmp.'upload/tmp/'.basename($u1)));
// 13.1 附件大小上限边界：恰好 20,480,000 字节放行、+1 拒绝
$big = str_repeat('x', 20480000);
$big64 = base64_encode($big);
list($code, $j, $bigraw) = $e2e_upload('big.bin', $big64, 0);
$bigurl = (string)($j['message']['url'] ?? '');
$bigsize = $bigurl !== '' ? filesize($tmp.'upload/tmp/'.basename($bigurl)) : -1;
unset($big, $big64);
ck('附件上限内上传成功', $code === 200 && is_array($j) && ($j['code'] ?? '') === '0' && $bigsize === 20480000);
$big2 = str_repeat('y', 20480001);
$big64b = base64_encode($big2);
list($code, $j) = $e2e_upload('big2.bin', $big64b, 0);
unset($big2, $big64b);
ck('附件超上限被拒绝', $code === 200 && is_array($j) && ($j['code'] ?? '') === '-1' && str_contains((string)($j['message'] ?? ''), '20M'));


// 14. 附件全链路：清空临时附件 → 上传图片/文件 → 发主题关联 → 下载 → 删帖清理
for($i = 1; $i <= 10; $i++) {
	list($code, $body) = e2e_req('POST', $base.'/index.php?attach-delete-_'.$i.'.htm', array('_token'=>$e2e_token), TRUE);
}
list($code, $j) = $e2e_upload('pic.png', $e2e_b64, 1);
$uimg = (string)($j['message']['url'] ?? '');
list($code, $j) = $e2e_upload('doc.bin', $e2e_b64, 0);
$ufile = (string)($j['message']['url'] ?? '');
list($code, $j) = $e2e_upload('<img src="x" onerror="alert(1)">.txt', $e2e_b64, 0);
$uxss = (string)($j['message']['url'] ?? '');
ck('带 HTML 标签的附件文件名仍按扩展名落盘', str_ends_with($uxss, '.txt') && is_file($tmp.'upload/tmp/'.basename($uxss)));
list($code, $body) = e2e_req('POST', $base.'/index.php?thread-create.htm', array(
 	'_token'=>$e2e_token, 'fid'=>1, 'subject'=>'attach-e2e', 'message'=>'attach-e2e body '.$uimg.' '.$ufile.' '.$uxss, 'doctype'=>0,
), TRUE);
$j = json_decode($body, TRUE);
$pdo = new PDO('sqlite:'.$dbfile, '', '', array(PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC));
$tid2 = (int)$pdo->query('SELECT MAX(tid) m FROM bbs_thread')->fetch()['m'];
$thread2 = $pdo->query('SELECT * FROM bbs_thread WHERE tid='.$tid2)->fetch();
$attach2 = $pdo->query('SELECT * FROM bbs_attach WHERE pid='.(int)($thread2['firstpid'] ?? 0))->fetchAll();
$pdo = NULL;
ck('带附件发主题成功', $code === 200 && is_array($j) && ($j['code'] ?? '') === '0' && !empty($thread2) && str_contains((string)$thread2['subject'], 'attach-e2e'));
 ck('附件关联后计数一致', count($attach2) === 3 && (int)$thread2['images'] === 1 && (int)$thread2['files'] === 2);
 $okfiles = count($attach2) === 3;
foreach($attach2 as $a) {
	$okfiles = $okfiles && is_file($tmp.'upload/attach/'.$a['filename']);
}
ck('附件关联后磁盘文件就位', $okfiles && !str_contains((string)$thread2['firstpid'], 'tmp') && !str_contains((string)($attach2[0]['filename'] ?? ''), '..'));
$msgrow = null;
if($thread2) {
	$pdo2 = new PDO('sqlite:'.$dbfile, '', '', array(PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC));
	$msgrow = $pdo2->query('SELECT message FROM bbs_post WHERE pid='.(int)$thread2['firstpid'])->fetch();
	$pdo2 = NULL;
}
ck('正文临时地址被改写为正式地址', !empty($msgrow) && str_contains((string)$msgrow['message'], 'upload/attach/')
	&& !str_contains((string)$msgrow['message'], 'upload/tmp/'));
list($code, $page) = e2e_req('GET', $base.'/index.php?thread-'.$tid2.'.htm');
ck('主题页展示关联附件', $code === 200 && str_contains($page, 'upload/attach/'));
ck('附件原始文件名在主题页被转义', str_contains($page, '&lt;img src=&quot;x&quot;') && !str_contains($page, '<img src="x"'));
$aidfile = 0;
$afile = '';
foreach($attach2 as $a) {
	if((int)$a['isimage'] === 0) { $aidfile = (int)$a['aid']; $afile = (string)$a['filename']; }
}
list($code, $dl) = e2e_req('GET', $base.'/index.php?attach-download-'.$aidfile.'.htm');
ck('附件下载返回原内容', $aidfile > 0 && $code === 200 && strlen($dl) === 64 && strspn($dl, 'x') === 64);
$pdo = new PDO('sqlite:'.$dbfile, '', '', array(PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC));
$dlcount = (int)$pdo->query('SELECT downloads FROM bbs_attach WHERE aid='.(int)$aidfile)->fetchColumn();
$pdo = NULL;
ck('成功下载后附件计数递增', $dlcount === 1);
// 下载权限：关闭会员组 allowdown 后会员被拒、管理员仍可下载（同时验证改密后重新登录）
list($code, $body) = e2e_req('POST', $base.'/admin/index.php?group-update-101.htm', array('_token'=>$itoken,
	'name'=>'会员', 'creditsfrom'=>0, 'creditsto'=>10000000, 'allowread'=>1, 'allowthread'=>1, 'allowpost'=>1, 'allowattach'=>1, 'allowdown'=>0), TRUE);
$j = json_decode($body, TRUE);
$pdo3 = new PDO('sqlite:'.$dbfile, '', '', array(PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC));
$dlrow = $pdo3->query('SELECT allowdown FROM bbs_group WHERE gid=101')->fetch();
$pdo3 = NULL;
ck('会员组关闭下载权限落库', is_array($j) && ($j['code'] ?? '') === '0' && (int)($dlrow['allowdown'] ?? 1) === 0);
$dl_cookie = $GLOBALS['cookie_file'];
$GLOBALS['cookie_file'] = $tmp.'cookies_dl.txt';
list($code, $lp) = e2e_req('GET', $base.'/index.php?user-login.htm');
$ltok = test_csrf_token($lp);
list($code, $body) = e2e_req('POST', $base.'/index.php?user-login.htm', array('_token'=>$ltok, 'email'=>'user1@example.com', 'password'=>'ResetPass!2026'), TRUE);
$j = json_decode($body, TRUE);
ck('改密后会员重新登录成功', is_array($j) && ($j['code'] ?? '') === '0');
list($code, $body) = e2e_req('GET', $base.'/index.php?attach-download-'.$aidfile.'.htm', NULL, TRUE);
$j = json_decode($body, TRUE);
ck('会员无下载权限被拒绝', is_array($j) && ($j['code'] ?? '') === '-1');
$pdo = new PDO('sqlite:'.$dbfile, '', '', array(PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC));
$dlcount_denied = (int)$pdo->query('SELECT downloads FROM bbs_attach WHERE aid='.(int)$aidfile)->fetchColumn();
$pdo = NULL;
ck('无权限下载不增加附件计数', $dlcount_denied === 1);
$GLOBALS['cookie_file'] = $dl_cookie;
list($code, $dl2) = e2e_req('GET', $base.'/index.php?attach-download-'.$aidfile.'.htm');
ck('管理员下载不受会员组限制', $code === 200 && strlen($dl2) === 64);
$pdo = new PDO('sqlite:'.$dbfile, '', '', array(PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC));
$dlcount2 = (int)$pdo->query('SELECT downloads FROM bbs_attach WHERE aid='.(int)$aidfile)->fetchColumn();
$pdo = NULL;
ck('再次成功下载后附件计数继续递增', $dlcount2 === 2);
list($code, $body) = e2e_req('HEAD', $base.'/index.php?attach-download-'.$aidfile.'.htm', NULL, TRUE);
$pdo = new PDO('sqlite:'.$dbfile, '', '', array(PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC));
$dlcount_head = (int)$pdo->query('SELECT downloads FROM bbs_attach WHERE aid='.(int)$aidfile)->fetchColumn();
$pdo = NULL;
ck('HEAD 探测不增加附件计数', $code === 200 && $body === '' && $dlcount_head === 2);
list($code, $dl3) = e2e_req('GET', $base.'/index.php?attach-download-'.$aidfile.'.htm');
$pdo = new PDO('sqlite:'.$dbfile, '', '', array(PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC));
$dlcount3 = (int)$pdo->query('SELECT downloads FROM bbs_attach WHERE aid='.(int)$aidfile)->fetchColumn();
$pdo = NULL;
ck('HEAD 后正常下载仍递增计数', $code === 200 && strlen($dl3) === 64 && $dlcount3 === 3);
// 13.2 已存附件删除：登录态、权限、行/文件/计数同步
list($code, $body) = e2e_req('POST', $base.'/index.php?attach-delete-999999.htm', array('_token'=>$e2e_token), TRUE);
$j = json_decode($body, TRUE);
ck('删除不存在的附件被拒绝', $code === 200 && ($j['code'] ?? '') === '-1');
$GLOBALS['cookie_file'] = $tmp.'cookies_guest_attach.txt';
list($code, $body) = e2e_req('POST', $base.'/index.php?attach-delete-'.$aidfile.'.htm', array('_token'=>$e2e_token), TRUE);
$j = json_decode($body, TRUE);
ck('未登录删除已存附件被拒绝', $code === 200 && ($j['code'] ?? '') === '-1');
$GLOBALS['cookie_file'] = $dl_cookie;
list($code, $body) = e2e_req('POST', $base.'/index.php?attach-delete-'.$aidfile.'.htm', array('_token'=>$e2e_token), TRUE);
$j = json_decode($body, TRUE);
$pdo = new PDO('sqlite:'.$dbfile, '', '', array(PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC));
$left_attach = (int)$pdo->query('SELECT COUNT(*) FROM bbs_attach WHERE aid='.(int)$aidfile)->fetchColumn();
$t2row = $pdo->query('SELECT images, files FROM bbs_thread WHERE tid='.$tid2)->fetch();
$p2row = $pdo->query('SELECT images, files FROM bbs_post WHERE pid='.(int)($thread2['firstpid'] ?? 0))->fetch();
$pdo = NULL;
clearstatcache(TRUE);
ck('删除已存附件行与磁盘文件同步', is_array($j) && ($j['code'] ?? '') === '0' && $left_attach === 0
	&& $afile !== '' && !is_file($tmp.'upload/attach/'.$afile));
 ck('删除附件后主题/首帖计数同步', is_array($t2row) && is_array($p2row)
 	&& (int)$t2row['files'] === 1 && (int)$t2row['images'] === 1
 	&& (int)$p2row['files'] === 1 && (int)$p2row['images'] === 1);
list($code, $body) = e2e_req('POST', $base.'/admin/index.php?group-update-101.htm', array('_token'=>$itoken,
	'name'=>'会员', 'creditsfrom'=>0, 'creditsto'=>10000000, 'allowread'=>1, 'allowthread'=>1, 'allowpost'=>1, 'allowattach'=>1, 'allowdown'=>1), TRUE);
$j = json_decode($body, TRUE);
ck('会员组下载权限恢复', is_array($j) && ($j['code'] ?? '') === '0');

list($code, $body) = e2e_req('POST', $base.'/index.php?post-delete-'.(int)$thread2['firstpid'].'.htm', array('_token'=>$e2e_token), TRUE);
$j = json_decode($body, TRUE);
ck('删除带附件主题成功', $code === 200 && is_array($j) && ($j['code'] ?? '') === '0');
$left = 0;
clearstatcache(TRUE);
foreach($attach2 as $a) {
	is_file($tmp.'upload/attach/'.$a['filename']) AND $left++;
}
ck('删帖后附件文件清理', $left === 0);

// 6.7 用户主页、主题列表与关键词高亮
list($code, $body) = e2e_req('GET', $base.'/index.php?user-1.htm');
ck('管理员主页可访问并显示用户名', $code === 200 && str_contains($body, 'admin'));
list($code, $body) = e2e_req('GET', $base.'/index.php?user-2.htm');
ck('会员主页可访问并显示用户名', $code === 200 && str_contains($body, 'user1'));
list($code, $body) = e2e_req('GET', $base.'/index.php?user-thread-2.htm');
ck('会员主题列表页可访问', $code === 200 && !str_contains($body, 'Warning'));
list($code, $body) = e2e_req('GET', $base.'/index.php?user-thread-2-99.htm');
ck('主题列表越界页仍渲染', $code === 200 && !str_contains($body, 'Warning'));
list($code, $body) = e2e_req('GET', $base.'/index.php?user-999999.htm');
ck('不存在用户返回友好提示', $code === 200 && str_contains($body, '用户不存在'));
list($code, $body) = e2e_req('GET', $base.'/index.php?thread-1.htm&keyword='.urlencode('XSS?'));
ck('关键词高亮命中且保持转义', $code === 200 && str_contains($body, '<span class="red">XSS?</span>')
	&& str_contains($body, '&lt;b&gt;') && !str_contains($body, '<b>XSS?</b>'));
list($code, $body) = e2e_req('GET', $base.'/index.php?thread-1.htm&keyword='.urlencode('<b>"&'));
ck('关键词含标签与引号被安全转义', $code === 200 && !str_contains($body, '<b>"&') && !str_contains($body, 'Warning'));

// 6.9 我的主页、我的主题与头像上传（GD 生成真实 PNG）
list($code, $body) = e2e_req('GET', $base.'/index.php?my.htm');
ck('我的主页显示登录用户资料', $code === 200 && str_contains($body, 'admin@example.com'));
list($code, $body) = e2e_req('GET', $base.'/index.php?my-thread.htm');
ck('我的主题列表可访问', $code === 200 && !str_contains($body, 'Warning'));
list($code, $avpage) = e2e_req('GET', $base.'/index.php?my-avatar.htm');
$avtoken = test_csrf_token($avpage);
ck('头像上传页可访问', $code === 200 && strlen($avtoken) === 64);
ck('GD 扩展可用于测试', function_exists('imagecreatetruecolor'));
$im = imagecreatetruecolor(2, 2);
imagesetpixel($im, 0, 0, imagecolorallocate($im, 255, 0, 0));
ob_start(); imagepng($im); $png = (string)ob_get_clean(); imagedestroy($im);
$png64 = 'data:image/png;base64,'.base64_encode($png);
list($code, $body) = e2e_req('POST', $base.'/index.php?my-avatar.htm', array('_token'=>$avtoken, 'data'=>$png64), TRUE);
$j = json_decode($body, TRUE);
$avurl = (string)($j['message']['url'] ?? '');
$avpath = $tmp.'upload/avatar/000/1.png';
clearstatcache(TRUE);
ck('头像上传成功并落盘', $code === 200 && ($j['code'] ?? '') === '0' && str_ends_with($avurl, '000/1.png') && is_file($avpath));
$pdo = new PDO('sqlite:'.$dbfile, '', '', array(PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC));
$avrow = $pdo->query('SELECT avatar FROM bbs_user WHERE uid=1')->fetch();
$pdo = NULL;
ck('头像时间戳写入用户表', is_array($avrow) && (int)($avrow['avatar'] ?? 0) > 0);
$im1k = imagecreatetruecolor(1000, 1);
imagefill($im1k, 0, 0, imagecolorallocate($im1k, 0, 200, 0));
ob_start(); imagepng($im1k); $png1k = (string)ob_get_clean(); imagedestroy($im1k);
list($code, $body) = e2e_req('POST', $base.'/index.php?my-avatar.htm', array('_token'=>$avtoken, 'data'=>'data:image/png;base64,'.base64_encode($png1k)), TRUE);
$j = json_decode($body, TRUE);
clearstatcache(TRUE);
$av1kinfo = is_file($avpath) ? getimagesize($avpath) : FALSE;
ck('头像 1000 像素边界可用', $code === 200 && ($j['code'] ?? '') === '0' && is_array($av1kinfo)
	&& $av1kinfo[0] === 1000 && $av1kinfo[1] === 1);
// 重复上传头像：同路径覆盖写必须成功，文件内容更新
$avhash1 = hash_file('sha256', $avpath);
$im2 = imagecreatetruecolor(4, 4);
imagefill($im2, 0, 0, imagecolorallocate($im2, 0, 0, 255));
ob_start(); imagepng($im2); $png2 = (string)ob_get_clean(); imagedestroy($im2);
list($code, $body) = e2e_req('POST', $base.'/index.php?my-avatar.htm', array('_token'=>$avtoken, 'data'=>'data:image/png;base64,'.base64_encode($png2)), TRUE);
$j = json_decode($body, TRUE);
clearstatcache(TRUE);
$avhash2 = is_file($avpath) ? hash_file('sha256', $avpath) : '';
ck('头像重复上传覆盖写成功', $code === 200 && ($j['code'] ?? '') === '0' && $avhash2 !== '' && $avhash2 !== $avhash1);
// 用户主页/我的主题的真实内容：创建主题后各列表可见，删除后清理
$profile_cookie = $tmp.'cookies_dl.txt';
$admin_before_profile = $GLOBALS['cookie_file'];
$GLOBALS['cookie_file'] = $profile_cookie;
list($code, $ptp) = e2e_req('GET', $base.'/index.php?thread-create.htm');
$ptoken = test_csrf_token($ptp);
list($code, $body) = e2e_req('POST', $base.'/index.php?thread-create.htm', array('_token'=>$ptoken, 'fid'=>1, 'subject'=>'profile-thread', 'message'=>'profile body', 'doctype'=>0), TRUE);
$j = json_decode($body, TRUE);
$pdo = new PDO('sqlite:'.$dbfile, '', '', array(PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC));
$ptid = (int)$pdo->query("SELECT tid FROM bbs_thread WHERE subject='profile-thread'")->fetchColumn();
$pfirst = (int)$pdo->query('SELECT firstpid FROM bbs_thread WHERE tid='.$ptid)->fetchColumn();
$pdo = NULL;
list($code, $body) = e2e_req('GET', $base.'/index.php?user-2.htm');
list($code, $ut) = e2e_req('GET', $base.'/index.php?user-thread-2.htm');
list($code, $myt) = e2e_req('GET', $base.'/index.php?my-thread.htm');
ck('用户主题列表显示真实主题', is_array($j) && ($j['code'] ?? '') === '0' && $ptid > 0
	&& str_contains($ut, 'profile-thread') && str_contains($myt, 'profile-thread'));
list($code, $body) = e2e_req('POST', $base.'/index.php?post-delete-'.$pfirst.'.htm', array('_token'=>$ptoken), TRUE);
$j = json_decode($body, TRUE);
$pdo = new PDO('sqlite:'.$dbfile, '', '', array(PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC));
$pgone = $pdo->query('SELECT tid FROM bbs_thread WHERE tid='.$ptid)->fetch();
$pdo = NULL;
ck('清理用户页测试主题', is_array($j) && ($j['code'] ?? '') === '0' && empty($pgone));
$GLOBALS['cookie_file'] = $admin_before_profile;
list($code, $body) = e2e_req('POST', $base.'/index.php?my-avatar.htm', array('_token'=>$avtoken, 'data'=>base64_encode('not-an-image')), TRUE);
$j = json_decode($body, TRUE);
ck('头像非图片数据被拒绝', $code === 200 && ($j['code'] ?? '') === '-1');
list($code, $body) = e2e_req('POST', $base.'/index.php?my-avatar.htm', array('_token'=>$avtoken, 'data'=>base64_encode(str_repeat('x', 40001))), TRUE);
$j = json_decode($body, TRUE);
ck('头像超 40K 被拒绝', $code === 200 && ($j['code'] ?? '') === '-1' && str_contains((string)($j['message'] ?? ''), '40K'));
$im = imagecreatetruecolor(1200, 1);
ob_start(); imagepng($im); $wide = (string)ob_get_clean(); imagedestroy($im);
list($code, $body) = e2e_req('POST', $base.'/index.php?my-avatar.htm', array('_token'=>$avtoken, 'data'=>'data:image/png;base64,'.base64_encode($wide)), TRUE);
$j = json_decode($body, TRUE);
ck('头像超尺寸被拒绝', $code === 200 && ($j['code'] ?? '') === '-1');
list($code, $body) = e2e_req('POST', $base.'/index.php?my-avatar.htm', array('_token'=>$avtoken, 'data'=>''), TRUE);
$j = json_decode($body, TRUE);
ck('空头像数据被拒绝', $code === 200 && ($j['code'] ?? '') === '-1');

// 6.10 后台版块批量保存：删除非空版块必须与详情删除一致，且请求先整体校验
$pdo = new PDO('sqlite:'.$dbfile, '', '', array(PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC));
$f1row = $pdo->query('SELECT name, rank FROM bbs_forum WHERE fid=1')->fetch();
$pdo = NULL;
$fim = imagecreatetruecolor(2, 2);
imagesetpixel($fim, 0, 0, imagecolorallocate($fim, 0, 128, 255));
ob_start(); imagepng($fim); $fraw = (string)ob_get_clean(); imagedestroy($fim);
$ficon64 = 'data:image/png;base64,'.base64_encode($fraw);
$iconpath = $tmp.'upload/forum/2.png';
list($code, $body) = e2e_req('POST', $base.'/admin/index.php?forum-list.htm', array(
	'_token'=>$itoken,
	'fid'=>array(1=>1, 2=>2),
	'name'=>array(1=>(string)($f1row['name'] ?? ''), 2=>'bulk-forum'),
	'rank'=>array(1=>(int)($f1row['rank'] ?? 0), 2=>0),
 	'icon'=>array(1=>'', 2=>$ficon64),
), TRUE);
$j = json_decode($body, TRUE);
ck('后台批量创建版块', is_array($j) && ($j['code'] ?? '') === '0');
list($code, $tp) = e2e_req('GET', $base.'/index.php?thread-create.htm');
$btoken = test_csrf_token($tp);
list($code, $body) = e2e_req('POST', $base.'/index.php?thread-create.htm', array(
	'_token'=>$btoken, 'fid'=>2, 'subject'=>'bulk-thread', 'message'=>'bulk body', 'doctype'=>0,
), TRUE);
$j = json_decode($body, TRUE);
$pdo = new PDO('sqlite:'.$dbfile, '', '', array(PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC));
$bfid = (int)$pdo->query("SELECT fid FROM bbs_forum WHERE name='bulk-forum'")->fetchColumn();
$bficon = (int)$pdo->query('SELECT icon FROM bbs_forum WHERE fid=2')->fetchColumn();
$bthread = $pdo->query("SELECT tid, firstpid FROM bbs_thread WHERE fid=2 AND subject='bulk-thread'")->fetch();
$pdo = NULL;
ck('新版权块与主题已建立', is_array($j) && ($j['code'] ?? '') === '0' && $bfid === 2 && is_array($bthread));
clearstatcache(TRUE);
ck('批量创建版块图标落盘', $bficon > 0 && is_file($iconpath));
$ihash1 = hash_file('sha256', $iconpath);
$im2000 = imagecreatetruecolor(2000, 1);
imagefill($im2000, 0, 0, imagecolorallocate($im2000, 10, 20, 30));
ob_start(); imagepng($im2000); $i2000 = (string)ob_get_clean(); imagedestroy($im2000);
list($code, $body) = e2e_req('POST', $base.'/admin/index.php?forum-list.htm', array(
	'_token'=>$itoken, 'fid'=>array(1=>1, 2=>2),
	'name'=>array(1=>(string)($f1row['name'] ?? ''), 2=>'bulk-forum'),
	'rank'=>array(1=>(int)($f1row['rank'] ?? 0), 2=>0),
	'icon'=>array(1=>'', 2=>'data:image/png;base64,'.base64_encode($i2000)),
), TRUE);
$j = json_decode($body, TRUE);
clearstatcache(TRUE);
$ihash2 = hash_file('sha256', $iconpath);
ck('版块图标 2000 像素边界可用', is_array($j) && ($j['code'] ?? '') === '0' && $ihash2 !== $ihash1 && is_file($iconpath));
$im2001 = imagecreatetruecolor(2001, 1);
imagefill($im2001, 0, 0, imagecolorallocate($im2001, 40, 50, 60));
ob_start(); imagepng($im2001); $i2001 = (string)ob_get_clean(); imagedestroy($im2001);
list($code, $body) = e2e_req('POST', $base.'/admin/index.php?forum-list.htm', array(
	'_token'=>$itoken, 'fid'=>array(1=>1, 2=>2),
	'name'=>array(1=>(string)($f1row['name'] ?? ''), 2=>'bulk-forum'),
	'rank'=>array(1=>(int)($f1row['rank'] ?? 0), 2=>0),
	'icon'=>array(1=>'', 2=>'data:image/png;base64,'.base64_encode($i2001)),
), TRUE);
clearstatcache(TRUE);
$ihash3 = hash_file('sha256', $iconpath);
ck('版块图标 2001 像素被忽略', is_array($j) && ($j['code'] ?? '') === '0' && $ihash3 === $ihash2);
// 这次请求只提交版块 1（省略版块 2），同时改版块 1 名称：应在任何写入前被拒绝
list($code, $body) = e2e_req('POST', $base.'/admin/index.php?forum-list.htm', array(
	'_token'=>$itoken,
	'fid'=>array(1=>1),
	'name'=>array(1=>'partial-update'),
	'rank'=>array(1=>(int)($f1row['rank'] ?? 0)),
	'icon'=>array(1=>''),
), TRUE);
$j = json_decode($body, TRUE);
$pdo = new PDO('sqlite:'.$dbfile, '', '', array(PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC));
$f2after = $pdo->query('SELECT fid FROM bbs_forum WHERE fid=2')->fetch();
$t2after = $pdo->query("SELECT tid FROM bbs_thread WHERE subject='bulk-thread'")->fetch();
$f1after = $pdo->query('SELECT name FROM bbs_forum WHERE fid=1')->fetch();
$pdo = NULL;
ck('批量删除非空版块被拒绝', is_array($j) && ($j['code'] ?? '') === '-1'
	&& (str_contains((string)($j['message'] ?? ''), '批量主题管理') || str_contains((string)($j['message'] ?? ''), 'delete thread')));
ck('被拒绝时无部分更新且主题保留', !empty($f2after) && !empty($t2after)
	&& (string)($f1after['name'] ?? '') === (string)($f1row['name'] ?? ''));
list($code, $body) = e2e_req('POST', $base.'/index.php?post-delete-'.(int)($bthread['firstpid'] ?? 0).'.htm', array('_token'=>$itoken), TRUE);
$j = json_decode($body, TRUE);
ck('删除版块内主题成功', is_array($j) && ($j['code'] ?? '') === '0');
list($code, $body) = e2e_req('POST', $base.'/admin/index.php?forum-list.htm', array(
	'_token'=>$itoken,
	'fid'=>array(1=>1),
	'name'=>array(1=>(string)($f1row['name'] ?? '')),
	'rank'=>array(1=>(int)($f1row['rank'] ?? 0)),
	'icon'=>array(1=>''),
), TRUE);
$j = json_decode($body, TRUE);
$pdo = new PDO('sqlite:'.$dbfile, '', '', array(PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC));
$f2gone = $pdo->query('SELECT fid FROM bbs_forum WHERE fid=2')->fetch();
$t2gone = $pdo->query("SELECT tid FROM bbs_thread WHERE subject='bulk-thread'")->fetch();
$pdo = NULL;
clearstatcache(TRUE);
ck('清空主题后批量删除版块生效', is_array($j) && ($j['code'] ?? '') === '0' && empty($f2gone) && empty($t2gone)
 	&& !is_file($iconpath));
list($code, $body) = e2e_req('POST', $base.'/admin/index.php?forum-delete-1.htm', array('_token'=>$itoken), TRUE);
$j = json_decode($body, TRUE);
ck('系统保留版块不可删除', is_array($j) && ($j['code'] ?? '') === '-1');
list($code, $body) = e2e_req('POST', $base.'/admin/index.php?forum-delete-999999.htm', array('_token'=>$itoken), TRUE);
$j = json_decode($body, TRUE);
ck('删除不存在版块返回错误', is_array($j) && ($j['code'] ?? '') === '-1');

// 6.11 版块独立权限：开启后会员被拒、管理员仍可读；关闭后恢复用户组权限
$pdo = new PDO('sqlite:'.$dbfile, '', '', array(PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC));
$fnow = $pdo->query('SELECT name, rank, brief FROM bbs_forum WHERE fid=1')->fetch();
$pdo = NULL;
$allowall = array();
foreach(array(0, 1, 2, 3, 4, 5, 6, 7, 101) as $gid) {
	$allowall['allowread'][$gid] = $gid === 101 ? 0 : 1;
	$allowall['allowthread'][$gid] = 1;
	$allowall['allowpost'][$gid] = 1;
	$allowall['allowattach'][$gid] = 1;
	$allowall['allowdown'][$gid] = 1;
}
$admin_cookie2 = $GLOBALS['cookie_file'];
list($code, $body) = e2e_req('POST', $base.'/admin/index.php?forum-update-1.htm', $allowall + array(
	'_token'=>$itoken, 'name'=>(string)($fnow['name'] ?? ''), 'rank'=>(int)($fnow['rank'] ?? 0),
	'brief'=>(string)($fnow['brief'] ?? ''), 'announcement'=>'', 'modnames'=>'', 'accesson'=>1,
), TRUE);
$j = json_decode($body, TRUE);
$pdo = new PDO('sqlite:'.$dbfile, '', '', array(PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC));
$acc = $pdo->query('SELECT allowread FROM bbs_forum_access WHERE fid=1 AND gid=101')->fetch();
$pdo = NULL;
ck('开启版块独立权限落库', is_array($j) && ($j['code'] ?? '') === '0' && is_array($acc) && (int)$acc['allowread'] === 0);
$GLOBALS['cookie_file'] = $tmp.'cookies_dl.txt';
list($code, $body) = e2e_req('GET', $base.'/index.php?thread-1.htm');
ck('会员无版块读权限被拒绝', $code === 200 && (str_contains($body, '权限不足') || str_contains($body, 'insufficient')));
$GLOBALS['cookie_file'] = $admin_cookie2;
list($code, $body) = e2e_req('GET', $base.'/index.php?thread-1.htm');
ck('管理员不受版块独立权限限制', $code === 200 && str_contains($body, '&lt;b&gt;XSS?&lt;/b&gt;'));
list($code, $body) = e2e_req('POST', $base.'/admin/index.php?forum-update-1.htm', array(
	'_token'=>$itoken, 'name'=>(string)($fnow['name'] ?? ''), 'rank'=>(int)($fnow['rank'] ?? 0),
	'brief'=>(string)($fnow['brief'] ?? ''), 'announcement'=>'', 'modnames'=>'', 'accesson'=>0,
), TRUE);
$j = json_decode($body, TRUE);
$pdo = new PDO('sqlite:'.$dbfile, '', '', array(PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC));
$acc_left = (int)$pdo->query('SELECT COUNT(*) FROM bbs_forum_access WHERE fid=1')->fetchColumn();
$pdo = NULL;
$GLOBALS['cookie_file'] = $tmp.'cookies_dl.txt';
list($code, $body) = e2e_req('GET', $base.'/index.php?thread-1.htm');
ck('关闭独立权限后会员恢复访问', is_array($j) && ($j['code'] ?? '') === '0' && $acc_left === 0 && $code === 200
	&& str_contains($body, '&lt;b&gt;XSS?&lt;/b&gt;'));
$GLOBALS['cookie_file'] = $admin_cookie2;

// 6.11.2 用户组级权限矩阵：逐项关闭后会员请求被拒
$grp_base = array('name'=>'会员', 'creditsfrom'=>0, 'creditsto'=>10000000,
	'allowread'=>1, 'allowthread'=>1, 'allowpost'=>1, 'allowattach'=>1, 'allowdown'=>1);
$member_cookie = $tmp.'cookies_dl.txt';
$admin_now = $GLOBALS['cookie_file'];
// allowread=0
$gargs = $grp_base; $gargs['allowread'] = 0; $gargs['_token'] = $itoken;
list($code, $body) = e2e_req('POST', $base.'/admin/index.php?group-update-101.htm', $gargs, TRUE);
$j = json_decode($body, TRUE);
$GLOBALS['cookie_file'] = $member_cookie;
list($code, $body) = e2e_req('GET', $base.'/index.php?thread-1.htm');
ck('关闭 allowread 后会员不能读主题', is_array($j) && ($j['code'] ?? '') === '0' && $code === 200
	&& (str_contains($body, '权限不足') || str_contains($body, 'insufficient')));
$GLOBALS['cookie_file'] = $admin_now;
$gargs = $grp_base; $gargs['allowread'] = 1; $gargs['_token'] = $itoken;
e2e_req('POST', $base.'/admin/index.php?group-update-101.htm', $gargs, TRUE);
// allowpost=0
$gargs = $grp_base; $gargs['allowpost'] = 0; $gargs['_token'] = $itoken;
list($code, $body) = e2e_req('POST', $base.'/admin/index.php?group-update-101.htm', $gargs, TRUE);
$j = json_decode($body, TRUE);
$GLOBALS['cookie_file'] = $member_cookie;
list($code, $tpage3) = e2e_req('GET', $base.'/index.php?thread-1.htm');
$mtok3 = test_csrf_token($tpage3);
$pdo = new PDO('sqlite:'.$dbfile, '', '', array(PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC));
$pc_before = (int)$pdo->query('SELECT COUNT(*) FROM bbs_post')->fetchColumn();
$pdo = NULL;
list($code, $body) = e2e_req('POST', $base.'/index.php?post-create-1.htm', array('_token'=>$mtok3, 'message'=>'deny-reply', 'doctype'=>0), TRUE);
$j = json_decode($body, TRUE);
$pdo = new PDO('sqlite:'.$dbfile, '', '', array(PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC));
$pc_after = (int)$pdo->query('SELECT COUNT(*) FROM bbs_post')->fetchColumn();
$pdo = NULL;
ck('关闭 allowpost 后会员不能回帖', is_array($j) && ($j['code'] ?? '') === '-1' && $pc_after === $pc_before);
$GLOBALS['cookie_file'] = $admin_now;
$gargs = $grp_base; $gargs['allowpost'] = 1; $gargs['_token'] = $itoken;
e2e_req('POST', $base.'/admin/index.php?group-update-101.htm', $gargs, TRUE);
// allowthread=0
$gargs = $grp_base; $gargs['allowthread'] = 0; $gargs['_token'] = $itoken;
list($code, $body) = e2e_req('POST', $base.'/admin/index.php?group-update-101.htm', $gargs, TRUE);
$j = json_decode($body, TRUE);
$GLOBALS['cookie_file'] = $member_cookie;
list($code, $body) = e2e_req('GET', $base.'/index.php?thread-create.htm');
ck('关闭 allowthread 后会员不能发主题', is_array($j) && ($j['code'] ?? '') === '0' && $code === 200
	&& (str_contains($body, '权限不足') || str_contains($body, 'insufficient')));
$GLOBALS['cookie_file'] = $admin_now;
$gargs = $grp_base; $gargs['allowthread'] = 1; $gargs['_token'] = $itoken;
e2e_req('POST', $base.'/admin/index.php?group-update-101.htm', $gargs, TRUE);
// allowattach=0
$gargs = $grp_base; $gargs['allowattach'] = 0; $gargs['_token'] = $itoken;
list($code, $body) = e2e_req('POST', $base.'/admin/index.php?group-update-101.htm', $gargs, TRUE);
$j = json_decode($body, TRUE);
$GLOBALS['cookie_file'] = $member_cookie;
list($code, $tpage4) = e2e_req('GET', $base.'/index.php?thread-create.htm');
$mtok4 = test_csrf_token($tpage4);
list($code, $body) = e2e_req('POST', $base.'/index.php?attach-create.htm', array('_token'=>$mtok4, 'name'=>'deny.png', 'data'=>'data:image/png;base64,'.base64_encode(str_repeat('x', 64)), 'is_image'=>1), TRUE);
$j = json_decode($body, TRUE);
ck('关闭 allowattach 后会员不能上传附件', is_array($j) && ($j['code'] ?? '') === '-1');
$GLOBALS['cookie_file'] = $admin_now;
$gargs = $grp_base; $gargs['_token'] = $itoken;
e2e_req('POST', $base.'/admin/index.php?group-update-101.htm', $gargs, TRUE);

// 6.11.1 仅携带 bbs_token 的自动登录：会话行删除后仍能凭 token 恢复登录
$tokjar = $tmp.'cookies_token.txt';
$GLOBALS['cookie_file'] = $tokjar;
list($code, $lp3) = e2e_req('GET', $base.'/index.php?user-login.htm');
$ltok3 = test_csrf_token($lp3);
list($code, $body) = e2e_req('POST', $base.'/index.php?user-login.htm', array('_token'=>$ltok3, 'email'=>'user1@example.com', 'password'=>'ResetPass!2026'), TRUE);
$j = json_decode($body, TRUE);
$tokval = '';
foreach(explode("\n", (string)file_get_contents($tokjar)) as $line) {
	$cols = explode("\t", trim($line));
	if(count($cols) >= 7 && $cols[5] === 'bbs_token') $tokval = $cols[6];
}
ck('登录下发 bbs_token', is_array($j) && ($j['code'] ?? '') === '0' && $tokval !== '');
$pdo = new PDO('sqlite:'.$dbfile, '', '', array(PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC));
$pdo->exec('DELETE FROM bbs_session WHERE uid=2');
$pdo = NULL;
list($code, $body) = e2e_req('GET', $base.'/index.php?my.htm');
$pdo = new PDO('sqlite:'.$dbfile, '', '', array(PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC));
$tok_sess = (int)$pdo->query('SELECT COUNT(*) FROM bbs_session WHERE uid=2')->fetchColumn();
$pdo = NULL;
ck('仅凭 token 自动登录并重建会话', $code === 200 && str_contains($body, 'user1@example.com') && $tok_sess > 0);
$GLOBALS['cookie_file'] = $admin_cookie2;

// 6.12 用户自助改密：校验旧密码、当前会话保留、其他会话立即失效
$admin_cookie3 = $GLOBALS['cookie_file'];
$pwa = $tmp.'cookies_pw_a.txt';
$GLOBALS['cookie_file'] = $pwa;
list($code, $lp) = e2e_req('GET', $base.'/index.php?user-login.htm');
$ltok = test_csrf_token($lp);
list($code, $body) = e2e_req('POST', $base.'/index.php?user-login.htm', array('_token'=>$ltok, 'email'=>'user1@example.com', 'password'=>'ResetPass!2026'), TRUE);
$j = json_decode($body, TRUE);
ck('改密前用户在新会话登录成功', is_array($j) && ($j['code'] ?? '') === '0');
list($code, $mp) = e2e_req('GET', $base.'/index.php?my-password.htm');
$mtok = test_csrf_token($mp);
list($code, $body) = e2e_req('POST', $base.'/index.php?my-password.htm', array('_token'=>$mtok, 'password_old'=>'WrongPass!2026', 'password_new'=>'NewPass!2026', 'password_new_repeat'=>'NewPass!2026'), TRUE);
$j = json_decode($body, TRUE);
ck('改密拒绝错误旧密码', is_array($j) && ($j['code'] ?? '') === 'password_old');
list($code, $body) = e2e_req('POST', $base.'/index.php?my-password.htm', array('_token'=>$mtok, 'password_old'=>'ResetPass!2026', 'password_new'=>'NewPass!2026', 'password_new_repeat'=>'NewPass!2027'), TRUE);
$j = json_decode($body, TRUE);
ck('改密拒绝两次新密码不一致', is_array($j) && ($j['code'] ?? '') === '-1');
list($code, $body) = e2e_req('POST', $base.'/index.php?my-password.htm', array('_token'=>$mtok, 'password_old'=>'ResetPass!2026', 'password_new'=>'NewPass!2026', 'password_new_repeat'=>'NewPass!2026'), TRUE);
$j = json_decode($body, TRUE);
$pdo = new PDO('sqlite:'.$dbfile, '', '', array(PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC));
$pwrow = $pdo->query("SELECT password FROM bbs_user WHERE username='user1'")->fetch();
$pdo = NULL;
ck('改密成功且新散列落库', is_array($j) && ($j['code'] ?? '') === '0' && password_verify('NewPass!2026', (string)($pwrow['password'] ?? '')));
list($code, $body) = e2e_req('GET', $base.'/index.php?my.htm');
ck('改密后当前会话保持登录', $code === 200 && str_contains($body, 'user1@example.com'));
$GLOBALS['cookie_file'] = $tmp.'cookies_dl.txt';
list($code, $body) = e2e_req('GET', $base.'/index.php?my.htm');
$pdo = new PDO('sqlite:'.$dbfile, '', '', array(PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC));
$pw_sess = (int)$pdo->query('SELECT COUNT(*) FROM bbs_session WHERE uid=2')->fetchColumn();
$pdo = NULL;
ck('改密后其他会话立即失效', !str_contains($body, 'user1@example.com') && $pw_sess === 1);
$GLOBALS['cookie_file'] = $admin_cookie3;

// 6.13 后台用户组批量保存/删除：组内用户迁移到 101，系统组不可删
$pdo = new PDO('sqlite:'.$dbfile, '', '', array(PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC));
$groups = $pdo->query('SELECT gid, name, creditsfrom, creditsto FROM bbs_group ORDER BY gid')->fetchAll();
$pdo = NULL;
$gidsub = array(); $gnamesub = array(); $gfromsub = array(); $gtosub = array();
foreach($groups as $g) {
	$gid = (int)$g['gid'];
	$gidsub[$gid] = $gid; $gnamesub[$gid] = (string)$g['name'];
	$gfromsub[$gid] = (int)$g['creditsfrom']; $gtosub[$gid] = (int)$g['creditsto'];
}
$gidsub[889] = 889; $gnamesub[889] = '迁移组'; $gfromsub[889] = 0; $gtosub[889] = 99999999;
list($code, $body) = e2e_req('POST', $base.'/admin/index.php?group-list.htm', array(
	'_token'=>$itoken, '_gid'=>$gidsub, 'name'=>$gnamesub, 'creditsfrom'=>$gfromsub, 'creditsto'=>$gtosub,
), TRUE);
$j = json_decode($body, TRUE);
$pdo = new PDO('sqlite:'.$dbfile, '', '', array(PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC));
$g889 = $pdo->query('SELECT gid FROM bbs_group WHERE gid=889')->fetchColumn();
$pdo->exec("INSERT INTO bbs_user (gid,email,username,password,create_date) VALUES (889,'mig@example.com','miguser','x',0)");
$mig_uid = (int)$pdo->query("SELECT uid FROM bbs_user WHERE username='miguser'")->fetchColumn();
$uc_before = (int)$pdo->query('SELECT COUNT(*) FROM bbs_user')->fetchColumn();
$pdo = NULL;
ck('批量创建用户组并落库', is_array($j) && ($j['code'] ?? '') === '0' && (int)$g889 === 889 && $mig_uid > 0);
$gidsub = $gnamesub = $gfromsub = $gtosub = array();
foreach($groups as $g) {
	$gid = (int)$g['gid'];
	$gidsub[$gid] = $gid; $gnamesub[$gid] = (string)$g['name'];
	$gfromsub[$gid] = (int)$g['creditsfrom']; $gtosub[$gid] = (int)$g['creditsto'];
}
list($code, $body) = e2e_req('POST', $base.'/admin/index.php?group-list.htm', array(
	'_token'=>$itoken, '_gid'=>$gidsub, 'name'=>$gnamesub, 'creditsfrom'=>$gfromsub, 'creditsto'=>$gtosub,
), TRUE);
$j = json_decode($body, TRUE);
$pdo = new PDO('sqlite:'.$dbfile, '', '', array(PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC));
$g889_gone = $pdo->query('SELECT gid FROM bbs_group WHERE gid=889')->fetch();
$mig_gid = (int)$pdo->query('SELECT gid FROM bbs_user WHERE uid='.$mig_uid)->fetchColumn();
$uc_after = (int)$pdo->query('SELECT COUNT(*) FROM bbs_user')->fetchColumn();
$pdo = NULL;
ck('批量删除有成员的组并迁移到默认组', is_array($j) && ($j['code'] ?? '') === '0' && empty($g889_gone)
	&& $mig_gid === 101 && $uc_after === $uc_before);
// 批量提交省略系统组：0/1/101 必须保留
$gidsub = $gnamesub = $gfromsub = $gtosub = array();
foreach($groups as $g) {
	$gid = (int)$g['gid'];
	if(in_array($gid, array(0, 1, 101), TRUE)) continue;
	$gidsub[$gid] = $gid; $gnamesub[$gid] = (string)$g['name'];
	$gfromsub[$gid] = (int)$g['creditsfrom']; $gtosub[$gid] = (int)$g['creditsto'];
}
list($code, $body) = e2e_req('POST', $base.'/admin/index.php?group-list.htm', array(
	'_token'=>$itoken, '_gid'=>$gidsub, 'name'=>$gnamesub, 'creditsfrom'=>$gfromsub, 'creditsto'=>$gtosub,
), TRUE);
$j = json_decode($body, TRUE);
$pdo = new PDO('sqlite:'.$dbfile, '', '', array(PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC));
$syscnt = (int)$pdo->query('SELECT COUNT(*) FROM bbs_group WHERE gid IN (0,1,101)')->fetchColumn();
$pdo = NULL;
ck('批量删除跳过系统保留组', is_array($j) && ($j['code'] ?? '') === '0' && $syscnt === 3);

// 6.14 批量保存畸形参数：标量代替数组必须拒绝，不能把名称清空
$pdo = new PDO('sqlite:'.$dbfile, '', '', array(PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC));
$fname_before = (string)$pdo->query('SELECT name FROM bbs_forum WHERE fid=1')->fetchColumn();
$gname_before = (string)$pdo->query('SELECT name FROM bbs_group WHERE gid=101')->fetchColumn();
$pdo = NULL;
list($code, $body) = e2e_req('POST', $base.'/admin/index.php?forum-list.htm', array(
	'_token'=>$itoken, 'fid'=>array(1=>1), 'name'=>'SCALAR-NAME', 'rank'=>array(1=>0), 'icon'=>array(1=>''),
), TRUE);
$j = json_decode($body, TRUE);
$pdo = new PDO('sqlite:'.$dbfile, '', '', array(PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC));
$fname_after = (string)$pdo->query('SELECT name FROM bbs_forum WHERE fid=1')->fetchColumn();
$pdo = NULL;
ck('版块批量保存拒绝标量 name', is_array($j) && ($j['code'] ?? '') === '-1' && $fname_after === $fname_before);
list($code, $body) = e2e_req('POST', $base.'/admin/index.php?group-list.htm', array(
	'_token'=>$itoken, '_gid'=>array(101=>101), 'name'=>'SCALAR-GROUP', 'creditsfrom'=>array(101=>0), 'creditsto'=>array(101=>10000),
), TRUE);
$j = json_decode($body, TRUE);
$pdo = new PDO('sqlite:'.$dbfile, '', '', array(PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC));
$gname_after = (string)$pdo->query('SELECT name FROM bbs_group WHERE gid=101')->fetchColumn();
$pdo = NULL;
ck('用户组批量保存拒绝标量 name', is_array($j) && ($j['code'] ?? '') === '-1' && $gname_after === $gname_before);
list($code, $body) = e2e_req('POST', $base.'/admin/index.php?forum-list.htm', array('_token'=>$itoken, 'fid'=>'1', 'name'=>'x'), TRUE);
$j = json_decode($body, TRUE);
ck('版块批量保存拒绝标量 fid', is_array($j) && ($j['code'] ?? '') === '-1');
list($code, $body) = e2e_req('POST', $base.'/admin/index.php?group-list.htm', array('_token'=>$itoken, '_gid'=>'101', 'name'=>'x'), TRUE);
$j = json_decode($body, TRUE);
ck('用户组批量保存拒绝标量 _gid', is_array($j) && ($j['code'] ?? '') === '-1');
$perm_arr = array();
foreach(array(0, 1, 2, 4, 5, 6, 7, 101) as $gid) { $perm_arr[$gid] = 1; }
list($code, $body) = e2e_req('POST', $base.'/admin/index.php?forum-update-1.htm', array(
	'_token'=>$itoken, 'name'=>(string)($fnow['name'] ?? ''), 'rank'=>(int)($fnow['rank'] ?? 0),
	'brief'=>(string)($fnow['brief'] ?? ''), 'announcement'=>'', 'modnames'=>'', 'accesson'=>1,
	'allowread'=>'scalar', 'allowthread'=>$perm_arr, 'allowpost'=>$perm_arr, 'allowattach'=>$perm_arr, 'allowdown'=>$perm_arr,
), TRUE);
$j = json_decode($body, TRUE);
$pdo = new PDO('sqlite:'.$dbfile, '', '', array(PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC));
$foaccess = $pdo->query('SELECT accesson FROM bbs_forum WHERE fid=1')->fetch();
$farows = (int)$pdo->query('SELECT COUNT(*) FROM bbs_forum_access WHERE fid=1')->fetchColumn();
$pdo = NULL;
ck('版块独立权限拒绝标量 allowread', is_array($j) && ($j['code'] ?? '') === '-1'
	&& (int)($foaccess['accesson'] ?? 0) === 0 && $farows === 0);

// 6.5 后台站点设置落盘与参数归一
$curconf = include $tmp.'conf/conf.php';
list($code, $spage) = e2e_req('GET', $base.'/admin/index.php?setting-base.htm');
$stoken = test_csrf_token($spage);
ck('后台站点设置页可访问', $code === 200 && strlen($stoken) === 64);
list($code, $body) = e2e_req('POST', $base.'/admin/index.php?setting-base.htm', array(
	'_token'=>$stoken, 'sitename'=>$curconf['sitename'], 'sitebrief'=>$curconf['sitebrief'], 'runlevel'=>0, 'user_create_on'=>1,
	'lang'=>$curconf['lang'], 'url_rewrite_on'=>0, 'cdn_on'=>0, 'pagesize'=>37, 'postlist_pagesize'=>42,
), TRUE);
$j = json_decode($body, TRUE);
$saved = include $tmp.'conf/conf.php';
ck('后台设置落盘', is_array($j) && ($j['code'] ?? '') === '0' && (int)$saved['pagesize'] === 37 && (int)$saved['postlist_pagesize'] === 42);
list($code, $body) = e2e_req('POST', $base.'/admin/index.php?setting-base.htm', array(
	'_token'=>$stoken, 'sitename'=>$curconf['sitename'], 'sitebrief'=>$curconf['sitebrief'], 'runlevel'=>9, 'user_create_on'=>1,
	'lang'=>$curconf['lang'], 'url_rewrite_on'=>9, 'cdn_on'=>0, 'pagesize'=>0, 'postlist_pagesize'=>0,
), TRUE);
$j = json_decode($body, TRUE);
$saved2 = include $tmp.'conf/conf.php';
// 非法枚举回退到「当时的当前值」；同一秒内连续写配置时 opcache 可能仍给上一版，故只断言落在合法范围
ck('非法设置项归一', is_array($j) && ($j['code'] ?? '') === '0'
	&& in_array((int)$saved2['runlevel'], array(0, 1, 2, 3, 4, 5), TRUE)
	&& in_array((int)$saved2['url_rewrite_on'], array(0, 1, 2, 3), TRUE)
	&& (int)$saved2['pagesize'] === 1 && (int)$saved2['postlist_pagesize'] === 1);
list($code, $body) = e2e_req('POST', $base.'/admin/index.php?setting-base.htm', array(
	'_token'=>$stoken, 'sitename'=>$curconf['sitename'], 'sitebrief'=>$curconf['sitebrief'], 'runlevel'=>(int)$curconf['runlevel'], 'user_create_on'=>1,
	'lang'=>$curconf['lang'], 'url_rewrite_on'=>0, 'cdn_on'=>0, 'pagesize'=>20, 'postlist_pagesize'=>20,
), TRUE);
$j = json_decode($body, TRUE);
$restored = include $tmp.'conf/conf.php';
ck('后台设置恢复默认', is_array($j) && ($j['code'] ?? '') === '0' && (int)$restored['pagesize'] === 20 && (int)$restored['postlist_pagesize'] === 20);
// 6.5.1 伪静态模式 2 的真实 HTTP 请求：?route/param 经规范化后正确路由
$rewconf = include $tmp.'conf/conf.php';
$confsrc2 = preg_replace("/'url_rewrite_on'\s*=>\s*\d+/", "'url_rewrite_on' => 2", file_get_contents($tmp.'conf/conf.php'), 1);
file_put_contents($tmp.'conf/conf.php', $confsrc2);
e2e_conf_touch($tmp.'conf/conf.php');
list($code, $body) = e2e_req('GET', $base.'/index.php?thread/1');
ck('模式 2 主题页路由', $code === 200 && str_contains($body, '&lt;b&gt;XSS?&lt;/b&gt;'));
list($code, $body) = e2e_req('GET', $base.'/index.php?thread/1&page=2');
ck('模式 2 主题第二页路由', $code === 200 && !str_contains($body, 'post_not_exists'));
list($code, $body) = e2e_req('GET', $base.'/index.php?forum/1');
ck('模式 2 版块页路由', $code === 200 && str_contains($body, 'A&amp;B &quot;quote&quot; &lt;x&gt;'));
list($code, $body) = e2e_req('GET', $base.'/index.php?user/2');
ck('模式 2 用户页路由', $code === 200 && str_contains($body, 'user1'));
$confsrc2 = preg_replace("/'url_rewrite_on'\s*=>\s*2/", "'url_rewrite_on' => ".(int)($rewconf['url_rewrite_on'] ?? 0), file_get_contents($tmp.'conf/conf.php'), 1);
file_put_contents($tmp.'conf/conf.php', $confsrc2);
e2e_conf_touch($tmp.'conf/conf.php');

// 6.5.2 站名/简介特殊字符：conf 仍为合法 PHP，前台输出转义
$special_name = "A'B \"C\" <x>";
$special_brief = "line1\nline2 <script>alert(1)</script>";
list($code, $body) = e2e_req('POST', $base.'/admin/index.php?setting-base.htm', array(
	'_token'=>$stoken, 'sitename'=>$special_name, 'sitebrief'=>$special_brief, 'runlevel'=>(int)$curconf['runlevel'],
	'user_create_on'=>1, 'lang'=>$curconf['lang'], 'url_rewrite_on'=>0, 'cdn_on'=>0, 'pagesize'=>20, 'postlist_pagesize'=>20,
), TRUE);
$j = json_decode($body, TRUE);
e2e_conf_touch($tmp.'conf/conf.php');
$spconf = include $tmp.'conf/conf.php';
list($code, $body) = e2e_req('GET', $base.'/index.php');
ck('特殊字符站名落盘且前台转义', is_array($j) && ($j['code'] ?? '') === '0'
	&& is_array($spconf) && ($spconf['sitename'] ?? '') === $special_name
	&& str_contains($body, 'A&#039;B &quot;C&quot; &lt;x&gt;')
	&& !str_contains($body, '<script>alert(1)</script>'));
list($code, $body) = e2e_req('POST', $base.'/admin/index.php?setting-base.htm', array(
	'_token'=>$stoken, 'sitename'=>$curconf['sitename'], 'sitebrief'=>$curconf['sitebrief'], 'runlevel'=>(int)$curconf['runlevel'],
	'user_create_on'=>1, 'lang'=>$curconf['lang'], 'url_rewrite_on'=>0, 'cdn_on'=>0, 'pagesize'=>20, 'postlist_pagesize'=>20,
), TRUE);
$j = json_decode($body, TRUE);
e2e_conf_touch($tmp.'conf/conf.php');
$backconf = include $tmp.'conf/conf.php';
ck('特殊字符设置可恢复', is_array($j) && ($j['code'] ?? '') === '0' && ($backconf['sitename'] ?? '') === $curconf['sitename']);
// 6.5.0 设置项必须是标量：数组形式提交不得把 runlevel 变 0（停站）或清空站名
list($code, $body) = e2e_req('POST', $base.'/admin/index.php?setting-base.htm', array(
	'_token'=>$stoken, 'sitename'=>array($curconf['sitename']), 'sitebrief'=>$curconf['sitebrief'],
	'runlevel'=>array(5), 'user_create_on'=>1, 'lang'=>$curconf['lang'], 'url_rewrite_on'=>0, 'cdn_on'=>0,
	'pagesize'=>20, 'postlist_pagesize'=>20,
), TRUE);
$j = json_decode($body, TRUE);
e2e_conf_touch($tmp.'conf/conf.php');
$guardedconf = include $tmp.'conf/conf.php';
list($code, $homebody) = e2e_req('GET', $base.'/index.php');
ck('设置项数组提交被拒绝且站点不停站', is_array($j) && ($j['code'] ?? '') === '-1'
	&& (int)$guardedconf['runlevel'] === (int)$curconf['runlevel']
	&& (string)$guardedconf['sitename'] === (string)$curconf['sitename']
	&& $code === 200 && !str_contains($homebody, 'maintenance'));
$pdo = new PDO('sqlite:'.$dbfile, '', '', array(PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC));
$fname3 = (string)$pdo->query('SELECT name FROM bbs_forum WHERE fid=1')->fetchColumn();
$gname3 = (string)$pdo->query('SELECT name FROM bbs_group WHERE gid=101')->fetchColumn();
$pdo = NULL;
list($code, $body) = e2e_req('POST', $base.'/admin/index.php?forum-update-1.htm', array(
	'_token'=>$itoken, 'name'=>array('X'), 'rank'=>0, 'brief'=>'b', 'announcement'=>'', 'modnames'=>'', 'accesson'=>0,
), TRUE);
$j = json_decode($body, TRUE);
$pdo = new PDO('sqlite:'.$dbfile, '', '', array(PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC));
$fname4 = (string)$pdo->query('SELECT name FROM bbs_forum WHERE fid=1')->fetchColumn();
$pdo = NULL;
ck('版块编辑拒绝数组 name', is_array($j) && ($j['code'] ?? '') === '-1' && $fname4 === $fname3);
list($code, $body) = e2e_req('POST', $base.'/admin/index.php?group-update-101.htm', array(
	'_token'=>$itoken, 'name'=>array('X'), 'creditsfrom'=>0, 'creditsto'=>10000000,
	'allowread'=>1, 'allowthread'=>1, 'allowpost'=>1, 'allowattach'=>1, 'allowdown'=>1,
), TRUE);
$j = json_decode($body, TRUE);
$pdo = new PDO('sqlite:'.$dbfile, '', '', array(PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC));
$gname4 = (string)$pdo->query('SELECT name FROM bbs_group WHERE gid=101')->fetchColumn();
$pdo = NULL;
ck('用户组编辑拒绝数组 name', is_array($j) && ($j['code'] ?? '') === '-1' && $gname4 === $gname3);
$pdo = new PDO('sqlite:'.$dbfile, '', '', array(PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC));
$u1gid = (int)$pdo->query('SELECT gid FROM bbs_user WHERE uid=2')->fetchColumn();
$u1count = (int)$pdo->query("SELECT COUNT(*) FROM bbs_user WHERE username='arraygiduser'")->fetchColumn();
$pdo = NULL;
list($code, $body) = e2e_req('POST', $base.'/admin/index.php?user-update-2.htm', array(
	'_token'=>$itoken, 'email'=>'user1@example.com', 'username'=>'user1', '_gid'=>array(1, 101),
), TRUE);
$j = json_decode($body, TRUE);
$pdo = new PDO('sqlite:'.$dbfile, '', '', array(PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC));
$u1gid_after = (int)$pdo->query('SELECT gid FROM bbs_user WHERE uid=2')->fetchColumn();
$pdo = NULL;
ck('用户编辑拒绝数组 _gid', is_array($j) && ($j['code'] ?? '') === '-1' && $u1gid_after === $u1gid);
list($code, $body) = e2e_req('POST', $base.'/admin/index.php?user-create.htm', array(
	'_token'=>$itoken, 'email'=>'arraygid@example.com', 'username'=>'arraygiduser', 'password'=>'Passw0rd!2026', '_gid'=>array(101),
), TRUE);
$j = json_decode($body, TRUE);
$pdo = new PDO('sqlite:'.$dbfile, '', '', array(PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC));
$arruser = $pdo->query("SELECT uid, gid FROM bbs_user WHERE username='arraygiduser'")->fetch();
$pdo = NULL;
ck('用户创建拒绝数组 _gid', is_array($j) && ($j['code'] ?? '') === '-1' && empty($arruser) && $u1count === 0);
// 6.16 版主批量操作的数组参数：必须拒绝且不改变主题状态
$pdo = new PDO('sqlite:'.$dbfile, '', '', array(PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC));
$t1state = $pdo->query('SELECT closed, top FROM bbs_thread WHERE tid=1')->fetch();
$pdo = NULL;
list($code, $body) = e2e_req('POST', $base.'/index.php?mod-top.htm', array('_token'=>$itoken, 'top'=>array(1), 'tidarr'=>array(1)), TRUE);
$j = json_decode($body, TRUE);
ck('版主置顶拒绝数组 top', is_array($j) && ($j['code'] ?? '') === '-1');
list($code, $body) = e2e_req('POST', $base.'/index.php?mod-close.htm', array('_token'=>$itoken, 'close'=>array(0), 'tidarr'=>array(1)), TRUE);
$j = json_decode($body, TRUE);
list($code, $body) = e2e_req('POST', $base.'/index.php?mod-move.htm', array('_token'=>$itoken, 'tidarr'=>array(1), 'newfid'=>array(2)), TRUE);
$jm = json_decode($body, TRUE);
list($code, $body) = e2e_req('POST', $base.'/index.php?mod-delete.htm', array('_token'=>$itoken, 'tidarr'=>'1'), TRUE);
$jd = json_decode($body, TRUE);
$pdo = new PDO('sqlite:'.$dbfile, '', '', array(PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC));
$t1after2 = $pdo->query('SELECT closed, top FROM bbs_thread WHERE tid=1')->fetch();
$pdo = NULL;
ck('版主关闭拒绝数组 close', is_array($j) && is_array($jm) && is_array($jd)
	&& ($jm['code'] ?? '') === '-1' && ($jd['code'] ?? '') === '-1'
	&& (int)($t1after2['closed'] ?? -1) === (int)($t1state['closed'] ?? -1)
	&& (int)($t1after2['top'] ?? -1) === (int)($t1state['top'] ?? -1));
// 6.17 写路由非 POST 方法矩阵：不得 5xx、不得写入
$pdo = new PDO('sqlite:'.$dbfile, '', '', array(PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC));
$pcv_before = (int)$pdo->query('SELECT COUNT(*) FROM bbs_post')->fetchColumn();
$pdo = NULL;
$m_bad = array();
foreach(array('PUT', 'DELETE', 'OPTIONS') as $fm) {
	list($code, $body) = e2e_req($fm, $base.'/index.php?post-create-1.htm', array('_token'=>$itoken, 'message'=>'method-'.$fm, 'doctype'=>0), TRUE);
	($code >= 500 || $code === 0 || str_contains($body, 'Warning') || str_contains($body, 'Fatal error'))
		AND $m_bad[] = 'post-create '.$fm.' -> '.$code;
	list($code, $body) = e2e_req($fm, $base.'/admin/index.php?setting-base.htm', array('_token'=>$stoken, 'sitename'=>'METHOD-WRITE'), TRUE);
	($code >= 500 || $code === 0 || str_contains($body, 'Warning') || str_contains($body, 'Fatal error'))
		AND $m_bad[] = 'setting '.$fm.' -> '.$code;
}
list($code, $body) = e2e_req('DELETE', $base.'/admin/index.php?user-delete.htm&uid=2', array('_token'=>$itoken), TRUE);
($code >= 500 || $code === 0) AND $m_bad[] = 'user-delete DELETE -> '.$code;
$pdo = new PDO('sqlite:'.$dbfile, '', '', array(PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC));
$pcv_after = (int)$pdo->query('SELECT COUNT(*) FROM bbs_post')->fetchColumn();
$u1still = $pdo->query('SELECT uid FROM bbs_user WHERE uid=2')->fetch();
$pdo = NULL;
$mconf = include $tmp.'conf/conf.php';
ck('写路由非 POST 方法不产生写入或 5xx', !$m_bad && $pcv_after === $pcv_before
	&& !empty($u1still) && ($mconf['sitename'] ?? '') !== 'METHOD-WRITE');

// 6.5.1 站点语言切换：英文模式下页面不得出现缺失的 lang[...] 键
list($code, $body) = e2e_req('POST', $base.'/admin/index.php?setting-base.htm', array(
	'_token'=>$stoken, 'sitename'=>$curconf['sitename'], 'sitebrief'=>$curconf['sitebrief'], 'runlevel'=>(int)$curconf['runlevel'],
	'user_create_on'=>1, 'lang'=>'en-us', 'url_rewrite_on'=>0, 'cdn_on'=>0, 'pagesize'=>20, 'postlist_pagesize'=>20,
), TRUE);
$j = json_decode($body, TRUE);
e2e_conf_touch($tmp.'conf/conf.php');
$saveden = include $tmp.'conf/conf.php';
ck('后台切换到英文', is_array($j) && ($j['code'] ?? '') === '0' && ($saveden['lang'] ?? '') === 'en-us');
$en_bad = array(); $en_login = '';
foreach(array('index.php', 'forum-1.htm', 'thread-1.htm', 'user-login.htm') as $u) {
	list($code, $body) = e2e_req('GET', $base.'/index.php?'.$u);
	($code !== 200 || str_contains($body, 'lang[')) AND $en_bad[] = $u;
	$u === 'user-login.htm' AND $en_login = $body;
}
ck('英文模式页面无缺失语言键', !$en_bad);
ck('英文登录页显示 Login', str_contains($en_login, 'Login'));
list($code, $body) = e2e_req('POST', $base.'/admin/index.php?setting-base.htm', array(
	'_token'=>$stoken, 'sitename'=>$curconf['sitename'], 'sitebrief'=>$curconf['sitebrief'], 'runlevel'=>(int)$curconf['runlevel'],
	'user_create_on'=>1, 'lang'=>$curconf['lang'], 'url_rewrite_on'=>0, 'cdn_on'=>0, 'pagesize'=>20, 'postlist_pagesize'=>20,
), TRUE);
$j = json_decode($body, TRUE);
e2e_conf_touch($tmp.'conf/conf.php');
$savedzh = include $tmp.'conf/conf.php';
ck('切回中文并落盘', is_array($j) && ($j['code'] ?? '') === '0' && ($savedzh['lang'] ?? '') === $curconf['lang']);

// 15. 长会话 WAL 资源不变量：真实 HTTP 请求持续回帖，检查读游标未阻塞被动检查点
list($code, $longpage) = e2e_req('GET', $base.'/index.php?thread-1.htm');
$ltoken = test_csrf_token($longpage);
$pdo = new PDO('sqlite:'.$dbfile, '', '', array(PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC));
$posts_before = (int)$pdo->query('SELECT posts FROM bbs_thread WHERE tid=1')->fetchColumn();
$pdo = NULL;
$walpath = $dbfile.'-wal';
$long_ok = strlen($ltoken) === 64;
$long_start = microtime(TRUE);
for($i = 0; $i < 200; $i++) {
	list($code, $body) = e2e_req('POST', $base.'/index.php?post-create-1.htm', array('_token'=>$ltoken, 'message'=>'wal-stress-'.$i, 'doctype'=>0), TRUE);
	$j = json_decode($body, TRUE);
	if($code !== 200 || !is_array($j) || ($j['code'] ?? '') !== '0') { $long_ok = FALSE; break; }
}
$long_ms = (int)((microtime(TRUE) - $long_start) * 1000);
clearstatcache(TRUE);
$walbytes = is_file($walpath) ? (int)filesize($walpath) : 0;
$dbbytes = (int)filesize($dbfile);
$pdo = new PDO('sqlite:'.$dbfile, '', '', array(PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC));
$ckpt = $pdo->query('PRAGMA wal_checkpoint(PASSIVE)')->fetch();
$posts_after = (int)$pdo->query('SELECT posts FROM bbs_thread WHERE tid=1')->fetchColumn();
$pdo = NULL;
ck('长会话 200 次 HTTP 回帖全部成功', $long_ok && $posts_after === $posts_before + 200);
ck('长会话 WAL 不膨胀且检查点可回收', $walbytes <= 8 * 1024 * 1024 && $dbbytes >= 64 * 1024
	&& (int)($ckpt['busy'] ?? -1) === 0 && (int)($ckpt['log'] ?? 0) === (int)($ckpt['checkpointed'] ?? -1));
echo '  长会话 200 次回帖耗时 '.$long_ms.' ms，WAL '.round($walbytes / 1048576, 2).' MB，主库 '.$dbbytes.' 字节'.PHP_EOL;

// 6.12 后台清理缓存后，今日统计必须按数据库重建，而不是清零
list($code, $cpage) = e2e_req('GET', $base.'/admin/index.php?other-cache.htm');
$ctoken = test_csrf_token($cpage);
ck('清理缓存页可访问', $code === 200 && strlen($ctoken) === 64);
list($code, $body) = e2e_req('POST', $base.'/admin/index.php?other-cache.htm', array('_token'=>$ctoken, 'clear_cache'=>1, 'clear_tmp'=>0), TRUE);
$j = json_decode($body, TRUE);
ck('后台清理缓存成功', is_array($j) && ($j['code'] ?? '') === '0');
list($code, $body) = e2e_req('GET', $base.'/index.php');
$today = strtotime('today');
$pdo = new PDO('sqlite:'.$dbfile, '', '', array(PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC));
$db_today_posts = (int)$pdo->query('SELECT COUNT(*) FROM bbs_post WHERE isfirst=0 AND create_date>='.$today)->fetchColumn();
$db_today_threads = (int)$pdo->query('SELECT COUNT(*) FROM bbs_thread WHERE create_date>='.$today)->fetchColumn();
$db_today_users = (int)$pdo->query('SELECT COUNT(*) FROM bbs_user WHERE create_date>='.$today)->fetchColumn();
$rtraw = (string)$pdo->query("SELECT v FROM bbs_cache WHERE k='bbs_runtime'")->fetchColumn();
$pdo = NULL;
$rtcache = $rtraw !== '' ? json_decode($rtraw, TRUE) : NULL;
ck('清理缓存后今日统计与数据库一致', $code === 200 && is_array($rtcache)
	&& (int)($rtcache['todayposts'] ?? -1) === $db_today_posts
	&& (int)($rtcache['todaythreads'] ?? -1) === $db_today_threads
	&& (int)($rtcache['todayusers'] ?? -1) === $db_today_users);

// 16. 安装向导重装安全：conf 丢失但数据库仍在时，不得覆盖既有数据或留下半成品配置
$conffile = $tmp.'conf/conf.php';
$confbak = $conffile.'.reinstall-bak';
$confsrc = (string)file_get_contents($conffile);
file_put_contents($confbak, $confsrc);
$pdo = new PDO('sqlite:'.$dbfile, '', '', array(PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC));
$u_before = (int)$pdo->query('SELECT COUNT(*) FROM bbs_user')->fetchColumn();
$p_before = (int)$pdo->query('SELECT COUNT(*) FROM bbs_post')->fetchColumn();
$adminhash_before = (string)$pdo->query('SELECT password FROM bbs_user WHERE uid=1')->fetchColumn();
$maxuid_before = (int)$pdo->query('SELECT MAX(uid) FROM bbs_user')->fetchColumn();
$pdo = NULL;
unlink($conffile);
ck('重装测试临时移除配置', !is_file($conffile) && is_file($confbak));
list($code, $body) = e2e_req('POST', $base.'/install/index.php?action=db', array(
	'path'=>$dbfile, 'adminemail'=>'reinstall@example.com', 'adminuser'=>'reinstall', 'adminpass'=>'Reinstall!2026',
));
$pdo = new PDO('sqlite:'.$dbfile, '', '', array(PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC));
$u_after = (int)$pdo->query('SELECT COUNT(*) FROM bbs_user')->fetchColumn();
$p_after = (int)$pdo->query('SELECT COUNT(*) FROM bbs_post')->fetchColumn();
$adminhash_after = (string)$pdo->query('SELECT password FROM bbs_user WHERE uid=1')->fetchColumn();
$maxuid_after = (int)$pdo->query('SELECT MAX(uid) FROM bbs_user')->fetchColumn();
 $pdo = NULL;
 $reinstall_refused = $code === 200 && !is_file($conffile)
 	&& (str_contains($body, '数据库文件已存在') || str_contains($body, 'already contains tables'));
ck('重装既有数据库被拒绝且不覆盖数据', $reinstall_refused
 	&& $u_after === $u_before && $p_after === $p_before
 	&& $adminhash_after === $adminhash_before && $maxuid_after === $maxuid_before);
if(!is_file($conffile)) copy($confbak, $conffile);
is_file($confbak) AND unlink($confbak);
e2e_conf_touch($conffile);
list($code, $body) = e2e_req('GET', $base.'/index.php');
ck('重装失败后恢复配置站点可用', is_file($conffile) && $code === 200 && str_contains($body, 'Xiuno BBS'));

// 停止内置服务器并清理临时目录
if(is_resource($proc)) { proc_terminate($proc); proc_close($proc); }
$logtext = (string)file_get_contents($log);
if($GLOBALS['test_failed'] > 0 && $logtext !== '') {
	echo "--- server.log ---\n".substr($logtext, -3000)."\n";
}
if(preg_match_all('/PHP (Fatal|Parse|Warning|Deprecated)[^\r\n]*/', $logtext, $mm)) {
	foreach(array_slice($mm[0], 0, 5) as $line) echo "  服务器日志异常：$line\n";
}
for($i = 0; $i < 10; $i++) {
	if(e2e_rmdir($tmp) || !is_dir($tmp)) break;
	usleep(200000);
}
test_finish();
