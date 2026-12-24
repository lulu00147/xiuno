<?php

// 安全与边界测试：加密、CSRF、HTML 过滤、SSRF、文件/压缩包、配置开关
if(PHP_SAPI !== 'cli') exit('CLI only.');
include __DIR__.'/bootstrap.php';

$tmp = sys_get_temp_dir().'/xiuno_sec_'.getmypid().'/';
is_dir($tmp) || mkdir($tmp, 0777, TRUE);
$conf = array(
	'db'=>array(), 'cache'=>array(),
	'tmp_path'=>$tmp, 'log_path'=>$tmp, 'timezone'=>'Asia/Shanghai',
	'auth_key'=>'secret-key-for-security-test-1234567890',
	'trusted_proxy'=>array('10.0.0.0/8'), 'cdn_on'=>1,
);
$_SERVER['conf'] = $conf;
$_SERVER['time'] = time();
$_SERVER['ip'] = '1.2.3.4';
$_SERVER['useragent'] = 'UA';
$_SERVER['lang'] = array();
include $root.'/xiunophp/xiunophp.php';
include $root.'/model/misc.func.php';
include $root.'/xiunophp/xn_zip.func.php';
include $root.'/model/form.func.php';
include $root.'/model/user.func.php';

// 1. 密码：仅官方 password_hash
$h = user_password_hash('P@ssw0rd!中文');
ck('官方散列长度', strlen($h) >= 60);
ck('官方散列校验', user_password_verify('P@ssw0rd!中文', array('password'=>$h)));
ck('旧 md5 散列拒绝', !user_password_verify('P@ssw0rd!中文', array('password'=>md5(md5('P@ssw0rd!中文').'salt'))));
ck('空散列拒绝', !user_password_verify('x', array('password'=>'')));

// 2. AES-256-GCM 令牌：随机 IV、篡改拒绝
$a = xn_encrypt('payload-中文');
$b = xn_encrypt('payload-中文');
ck('AES-GCM 往返', xn_decrypt($a) === 'payload-中文');
ck('相同明文密文不同（随机 IV）', $a !== $b);
$raw = base64_decode(strtr($a, '-_', '+/'), TRUE);
$raw[strlen($raw) - 1] = chr(ord($raw[strlen($raw) - 1]) ^ 1);
$tampered = rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');
ck('AES-GCM 篡改拒绝', xn_decrypt($tampered) === '');
ck('错误密钥拒绝', xn_decrypt($a, 'other-key') === '');

// 3. CSRF
$_SESSION = array();
$token = csrf_token();
ck('CSRF token 为 64 位十六进制', strlen($token) === 64 && ctype_xdigit($token));
$_SERVER['REQUEST_METHOD'] = 'POST';
$_POST = array('_token' => $token);
ck('CSRF 表单 token 通过', csrf_check());
$_POST = array();
$_SERVER['HTTP_X_CSRF_TOKEN'] = $token;
ck('CSRF 请求头 token 通过', csrf_check());
$_POST = array('_token' => '');
ck('CSRF 空表单 token 回退请求头', csrf_check());
$_POST = array();
$_SERVER['HTTP_X_CSRF_TOKEN'] = str_repeat('0', 64);
ck('CSRF 错误 token 拒绝', !csrf_check());
$_SERVER['REQUEST_METHOD'] = 'GET';
unset($_SERVER['HTTP_X_CSRF_TOKEN']);
ck('GET 不校验 CSRF', csrf_check());
unset($_POST);

// 4. HTML 白名单过滤
$xss = '<p>ok<script>alert(1)</script><a href="javascript:alert(1)" onclick="x()">a</a>'
	.'<img src="x" onerror="alert(2)"><a href="/ok?a=1&amp;b=2">ok</a>'
	.'<div style="color:red;background:url(javascript:alert(3))">d</div>';
$safe = xn_html_safe($xss);
ck('脚本标签与事件属性移除', !str_contains($safe, '<script') && !str_contains($safe, 'onclick') && !str_contains($safe, 'onerror'));
ck('javascript: 协议移除', !str_contains($safe, 'javascript:'));
ck('保留安全标签与相对链接', str_contains($safe, '<p>ok') && str_contains($safe, 'href="/ok?a=1&amp;b=2"'));
ck('危险 style 丢弃', !str_contains($safe, 'javascript'));

// 5. SSRF 地址判定
ck('回环地址拒绝', !http_url_is_public('http://127.0.0.1/'));
ck('私网地址拒绝', !http_url_is_public('http://10.1.2.3/') && !http_url_is_public('http://192.168.1.1/'));
ck('链路本地拒绝', !http_url_is_public('http://169.254.169.254/latest/meta-data/'));
ck('公网 IP 允许', http_url_is_public('http://8.8.8.8/'));
ck('非 http 协议拒绝', !http_url_is_public('file:///etc/passwd'));
$_SERVER['REMOTE_ADDR'] = '10.0.0.5';
$_SERVER['HTTPS'] = 'off';
ck('可信代理 https 判定', request_is_https() === FALSE);
$_SERVER['HTTP_X_FORWARDED_PROTO'] = 'https';
ck('可信代理声明 https', request_is_https() === TRUE);
unset($_SERVER['HTTP_X_FORWARDED_PROTO']);

// 5b. jump/pagination 输出转义
$jump = jump('hi<script>', '\"><script>alert(1)</script>');
ck('jump 转义消息与 URL', !str_contains($jump, '\"><script>') && str_contains($jump, '&quot;&gt;&lt;script&gt;'));
ck('pagination_tpl 转义 URL', str_contains(pagination_tpl('"><x>', '1'), '&quot;&gt;&lt;x&gt;'));

// 6. 文件与 JSON 辅助
ck('file_ext 无后缀返回 attach', file_ext('noext') === 'attach');
ck('file_pre 无后缀返回原名', file_pre('noext') === 'noext');
ck('file_pre 保留目录并只截断文件名前缀', file_pre('a/b/c/conf.php') === 'a/b/c/conf'
	&& file_pre('a/b/'.str_repeat('x', 40).'.php') === 'a/b/'.str_repeat('x', 32)
	&& file_backname('a/b/conf.php') === 'a/b/conf.backup.php');
ck('file_name 无分隔符返回完整文件名', file_name('foo.txt') === 'foo.txt' && file_name('foo') === 'foo');
ck('file_name 支持正反斜杠路径', file_name('a/b.txt') === 'b.txt' && file_name('a\\b.txt') === 'b.txt' && file_name('/a.txt') === 'a.txt');
ck('pagination 容忍零页大小', pagination('/?p={page}', 0, 1, 0) === '' && str_contains(pagination('/?p={page}', 5, 1, 0), 'p=5'));
$json = xn_json_encode(array('a'=>1));
ck('xn_urlencode 空格编码为 _20', xn_urlencode('a b') === 'a_20b');
ck('xn_urlencode 加号编码后仍可还原', xn_urlencode('a+b') === 'a_2Bb');
foreach(array('a b', 'a+b', 'a_b', 'a-b', 'a.b', 'a=b', 'a&b', 'a/b', '中文', "a'b", '100%', 'a"b', 'a b  c') as $raw) {
	$enc = xn_urlencode($raw);
	ck('xn_urlencode 往返: '.$raw, xn_urldecode($enc) === $raw);
}
ck('xn_json_encode 默认不格式化', !str_contains($json, "\n"));
ck('xn_json_encode pretty 生效', str_contains(xn_json_encode(array('a'=>1), TRUE), "\n"));
$f = $tmp.'atomic.txt';
ck('原子写入', file_put_contents_atomic($f, 'hello') === 5 && file_get_contents($f) === 'hello');
ck('json decode BOM', xn_json_decode("\xEF\xBB\xBF{\"a\":1}") === array('a'=>1));

// 6b. 同步登录返回地址校验
ck('同步登录允许跨域 http/https 地址', user_return_url_check('http://sub.example.com/path?x=1')
	&& user_return_url_check('https://sub.example.com:8443/'));
$bad_return_urls = array(
	'', 'javascript:alert(1)', '//evil.com/x', 'http:///x', 'http://user@evil.com/',
	'http://user:pass@evil.com/', "http://evil.com/\r\nX-Test: 1", 'http://evil.com/ x', 'http://evil.com\\@good.com',
);
foreach($bad_return_urls as $bad_url) {
	ck('同步登录拒绝非法返回地址: '.str_replace(array("\r", "\n"), '', $bad_url), !user_return_url_check($bad_url));
}

$syn_user = array('uid'=>2, 'gid'=>101, 'username'=>'syn', 'avatar_url'=>'view/img/avatar.png', 'email'=>'syn@example.com');
$syn_url1 = user_synlogin_url($syn_user, 'http://other.example.com/cb');
$syn_url2 = user_synlogin_url($syn_user, 'http://other.example.com/cb?x=1');
parse_str((string)parse_url($syn_url1, PHP_URL_QUERY), $syn_q1);
parse_str((string)parse_url($syn_url2, PHP_URL_QUERY), $syn_q2);
$syn_data1 = isset($syn_q1['token']) ? xn_json_decode(xn_decrypt($syn_q1['token'])) : array();
ck('同步登录回跳地址按有无查询串拼接 token', str_starts_with($syn_url1, 'http://other.example.com/cb?token=')
	&& str_starts_with($syn_url2, 'http://other.example.com/cb?x=1&token=')
	&& is_array($syn_data1) && ($syn_data1['uid'] ?? 0) === 2 && ($syn_data1['username'] ?? '') === 'syn');
$syn_url3 = user_synlogin_url($syn_user, 'http://other.example.com/cb?x=1#frag');
$syn_url4 = user_synlogin_url($syn_user, 'http://other.example.com/cb?');
ck('同步登录 token 位于锚点前且不重复分隔符', str_starts_with($syn_url3, 'http://other.example.com/cb?x=1&token=') && str_ends_with($syn_url3, '#frag')
	&& str_starts_with($syn_url4, 'http://other.example.com/cb?token=') && !str_contains($syn_url4, '?&'));

// 7. Zip Slip 防护
$zipfile = $tmp.'evil.zip';
$z = new ZipArchive();
$z->open($zipfile, ZipArchive::CREATE);
$z->addFromString('../evil.txt', 'bad');
$z->close();
ck('xn_unzip 拒绝目录穿越条目', xn_unzip($zipfile, $tmp.'dest') === FALSE && !is_file($tmp.'evil.txt'));
$safe_nested = xn_html_safe('<foo><script>alert(1)</script>ok</foo>');
$safe_attr = xn_html_safe('<custom><img src="/a.png" onerror="alert(1)">hi</custom>');
ck('xn_html_safe 展开未知标签后继续过滤子节点', !str_contains($safe_nested, '<script') && str_contains($safe_nested, 'ok')
	&& !str_contains($safe_attr, 'onerror') && str_contains($safe_attr, 'src="/a.png"'));
ck('xn_html_safe 允许 background-image 的 URL 值', str_contains(xn_html_safe('<p style="background-image:url(https://a/b.png);color:red">x</p>'), 'background-image:url(https://a/b.png)'));
ck('xn_html_safe 拒绝含分隔符的 background-image URL', !str_contains(xn_html_safe('<p style="background-image:url(https://a/b.png;evil)">x</p>'), 'background-image'));
ck('xn_html_safe 保留泰文内容', str_contains(xn_html_safe('<p>สวัสดี</p>'), 'สวัสดี'));
ck('Base64 解码统一入口兼容 data URL 与原始串', base64_decode_file_data('data:image/png;base64,aGVsbG8=') === 'hello'
	&& base64_decode_file_data('aGVs bG8=') === 'hello' && base64_decode_file_data('data:image/png,') === ''
	&& base64_decode_file_data('data:image/png') === FALSE);
$_REQUEST['b64_probe'] = 'data:text/plain;base64,aGVsbG8=';
ck('param_base64 复用解码入口并支持长度截断', param_base64('b64_probe') === 'hello' && param_base64('b64_probe', 2) === 'he');
ck('form_style 仅接受合法尺寸值', form_style(100, '80%') === ' style="width: 100px; height: 80%"'
	&& form_style('100px;background:url(x)') === '' && form_style('expression(alert(1))') === '');
$zipfile2 = $tmp.'good.zip';
$z = new ZipArchive();
$z->open($zipfile2, ZipArchive::CREATE);
$z->addFromString('sub/a.txt', 'ok');
$z->close();
ck('xn_unzip 正常解压', xn_unzip($zipfile2, $tmp.'dest2') === TRUE && file_get_contents($tmp.'dest2/sub/a.txt') === 'ok');
is_dir($tmp.'pre') || mkdir($tmp.'pre', 0777, TRUE);
$zipfile3 = $tmp.'pre.zip';
$z = new ZipArchive();
$z->open($zipfile3, ZipArchive::CREATE);
$z->addFromString('pre/a.txt', 'keep');
$z->close();
mkdir($tmp.'pre__xn__tmp__dir__', 0777, TRUE);
ck('xn_unzip 临时目录冲突时保留已解压内容', xn_unzip($zipfile3, $tmp.'pre') === FALSE
	&& file_get_contents($tmp.'pre/pre/a.txt') === 'keep' && is_dir($tmp.'pre__xn__tmp__dir__'));

// 7b. http_referer 仅允许站内地址
$_SERVER['HTTP_HOST'] = 'bbs.test';
$_SERVER['PHP_SELF'] = '/index.php';
$_SERVER['HTTPS'] = 'off';
$_REQUEST = array();
$referer_cases = array(
	'http://bbs.test/?thread-1.htm' => 'http://bbs.test/?thread-1.htm',
	'http://bbs.test/index.php?thread-1.htm' => 'http://bbs.test/index.php?thread-1.htm',
	'http://bbs.test/thread-1.htm?x=1' => 'http://bbs.test/thread-1.htm?x=1',
	'?thread-1.htm' => '?thread-1.htm',
	'https://evil.com/x' => './',
	'//evil.com/x' => './',
	'javascript:alert(1)' => './',
	'http://bbs.test/user-login.htm' => './',
);
foreach($referer_cases as $in=>$expect) {
	$_SERVER['HTTP_REFERER'] = $in;
	ck('http_referer '.$in, http_referer() === $expect);
}

// 8. 生产代码不再使用 md5 / XXTEA / addslashes
$bad = array();
$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));
foreach($it as $file) {
	$path = str_replace('\\', '/', $file->getPathname());
	if(!str_ends_with($path, '.php') || str_contains($path, '/test/') || str_contains($path, '/_php861/') || str_contains($path, '/.workbuddy/')) continue;
	$src = file_get_contents($path);
	if(preg_match('/\bmd5\s*\(/', $src)) $bad[] = str_replace($root.'/', '', $path).'(md5)';
	if(str_contains($src, 'xxtea_')) $bad[] = str_replace($root.'/', '', $path).'(xxtea)';
	if(str_contains($src, 'addslashes(')) $bad[] = str_replace($root.'/', '', $path).'(addslashes)';
}
ck('生产代码无 md5/XXTEA/addslashes', empty($bad));
if($bad) echo '  '.implode(', ', $bad)."\n";

// 9. 插件清缓存不影响运行期锁文件
include $root.'/model/plugin.func.php';
file_put_contents($tmp.'model_user.func.php', '<?php // compiled');
file_put_contents($tmp.'view_htm_index.htm', '<?php // compiled template');
xn_lock_start('plugin_install');
plugin_clear_tmp_dir();
ck('plugin_clear_tmp_dir 清理编译缓存但保留锁', !is_file($tmp.'model_user.func.php') && !is_file($tmp.'view_htm_index.htm') && is_file($tmp.'lock_plugin_install.lock'));
xn_lock_end('plugin_install');
ck('plugin_dir_suffix 提取类型后缀', plugin_dir_suffix('foo_bar') === '_bar' && plugin_dir_suffix('foo') === '' && plugin_dir_suffix('a_b_c') === '_b_c');

$plugins = array(
	'xn_ghost_enable' => array('installed'=>1, 'enable'=>0),
	'xn_ghost_disable' => array('installed'=>1, 'enable'=>1),
	'xn_ghost_install' => array('installed'=>0, 'enable'=>0),
	'xn_ghost_unstall' => array('installed'=>1, 'enable'=>1),
);
file_put_contents($tmp.'keep_compile.php', '<?php // keep');
ck('plugin_enable 写入失败不改状态', plugin_enable('xn_ghost_enable') === FALSE
	&& $plugins['xn_ghost_enable']['enable'] === 0 && is_file($tmp.'keep_compile.php'));
ck('plugin_disable 写入失败不改状态', plugin_disable('xn_ghost_disable') === FALSE
	&& $plugins['xn_ghost_disable']['enable'] === 1 && is_file($tmp.'keep_compile.php'));
ck('plugin_install 写入失败不改状态', plugin_install('xn_ghost_install') === FALSE
	&& $plugins['xn_ghost_install']['installed'] === 0 && $plugins['xn_ghost_install']['enable'] === 0 && is_file($tmp.'keep_compile.php'));
ck('plugin_unstall 写入失败不改状态', plugin_unstall('xn_ghost_unstall') === FALSE
	&& $plugins['xn_ghost_unstall']['installed'] === 1 && $plugins['xn_ghost_unstall']['enable'] === 1 && is_file($tmp.'keep_compile.php'));
ck('plugin_unstall 未登记插件视为成功', plugin_unstall('xn_ghost_missing') === TRUE);

rmdir_recusive($tmp, 0);
test_finish();
