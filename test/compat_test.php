<?php

// 收敛回归：校验收敛后的公共函数、模板缓存、路由与前端行为保持等价
if(PHP_SAPI !== 'cli') exit('CLI only.');
include __DIR__.'/bootstrap.php';

$tmp = sys_get_temp_dir().'/xiuno_compat_'.getmypid().'/';
is_dir($tmp) || mkdir($tmp, 0777, TRUE);

// 加载待测的 xiunophp 工具函数
include $root.'/xiunophp/array.func.php';
include $root.'/xiunophp/misc.func.php';
include $root.'/xiunophp/file.func.php';

// ---- AES-256-GCM 加解密往返 ----
include $root.'/xiunophp/xn_encrypt.func.php';
$_SERVER['conf'] = array('auth_key' => 'test-key-1234567890abcdef');
$_SERVER['time'] = time();
$_SERVER['useragent'] = 'SmokeUA';
foreach(array('hello', '中文测试', '', str_repeat('x', 100), 'token:1:1234567890:abcdef') as $i => $plain) {
	$enc = xn_encrypt($plain);
	ck("xn_encrypt 往返 #$i", $enc !== '' && xn_decrypt($enc) === $plain);
}
ck('xn_encrypt 篡改拒绝', xn_decrypt('AAAA'.substr(xn_encrypt('x'), 4)) === '');
ck('xn_key 读配置', xn_key() === 'test-key-1234567890abcdef');

// ---- 官方函数写法检查 ----
ck('str_starts_with 可用', str_starts_with('https://x', 'https://'));
ck('random_int 可用', is_int(random_int(1, 10)));

// ---- 低版本兼容文件清理检查 ----
ck('MySQL 驱动与安装脚本已删除', !is_file($root.'/xiunophp/db_pdo_mysql.class.php') && !is_file($root.'/install/install.sql'));
ck('未使用的 zip 工具及旧降级实现已删除', !is_file($root.'/xiunophp/xn_zip.func.php') && !is_file($root.'/xiunophp/xn_zip_old.func.php'));
ck('md5.js 死文件已删除', !is_file($root.'/view/js/md5.js'));
ck('未引用静态资源已删除', !is_file($root.'/view/js/upload.js') && !is_file($root.'/view/js/bootstrap-plugin.js')
	&& !is_file($root.'/view/js/jquery.qrcode.min.js') && !is_file($root.'/view/img/water-small-xiuno.png'));
ck('第三方前端库与字体已移除', !is_file($root.'/view/js/jquery.min.js') && !is_file($root.'/view/js/popper.min.js')
	&& !is_file($root.'/view/js/bootstrap.min.js') && !is_file($root.'/view/js/bootstrap-plugin.min.js')
	&& !is_file($root.'/view/js/async.min.js') && !is_file($root.'/view/css/bootstrap.min.css')
	&& !is_file($root.'/view/css/bootstrap2.css') && !is_file($root.'/view/css/bootstrap-bbs.css')
	&& !is_file($root.'/view/css/bootstrap-bbs.min.css') && !is_dir($root.'/view/font'));

// ---- 低版本降级分支残留检查（源码级） ----
$encSrc = file_get_contents($root.'/xiunophp/xn_encrypt.func.php');
ck('encrypt 使用官方 AES-GCM 且无公司私有扩展探测', str_contains($encSrc, 'aes-256-gcm') && !str_contains($encSrc, "function_exists('xiuno_"));
$miscSrc = file_get_contents($root.'/xiunophp/misc.func.php');
ck('http 无 curl 降级分支', !str_contains($miscSrc, "function_exists('curl_"));
ck('custom_* 动态覆盖已移除', !str_contains($miscSrc, "function_exists('custom_"));
$cacheSrc = file_get_contents($root.'/xiunophp/cache.func.php');
ck('老扩展缓存类型已移除', !str_contains($cacheSrc, 'cache_xcache') && !str_contains($cacheSrc, 'cache_apc') && !str_contains($cacheSrc, 'cache_yac'));
$dbFuncSrc = file_get_contents($root.'/xiunophp/db.func.php');
ck('MySQL 驱动入口已移除', !str_contains($dbFuncSrc, 'pdo_mysql') && !str_contains($dbFuncSrc, 'db_pdo_mysql'));
ck('SQLite 预处理语句路径存在', str_contains($dbFuncSrc, 'db_cond_to_params') && str_contains(file_get_contents($root.'/xiunophp/db_pdo_sqlite.class.php'), 'run_prepared'));
$confSrc = file_get_contents($root.'/conf/conf.default.php');
ck('默认配置使用 pdo_sqlite', str_contains($confSrc, "'type' => 'pdo_sqlite'") && !str_contains($confSrc, 'pdo_mysql'));
ck('默认开启 session_delay_update', str_contains($confSrc, "'session_delay_update' => 60"));
ck('默认关闭浏览计数写入', str_contains($confSrc, "'update_views_on' => 0"));
ck('cache_mysql 已重命名为 cache_db', !is_file($root.'/xiunophp/cache_mysql.class.php') && is_file($root.'/xiunophp/cache_db.class.php'));
$sqliteSrc = file_get_contents($root.'/xiunophp/db_pdo_sqlite.class.php');
ck('SQLite 默认启用 WAL + NORMAL', str_contains($sqliteSrc, 'journal_mode = WAL') && str_contains($sqliteSrc, 'synchronous = NORMAL'));
$confSrc = file_get_contents($root.'/conf/conf.default.php');
ck('默认配置使用 pdo_sqlite', str_contains($confSrc, "'type' => 'pdo_sqlite'"));
$threadSrc = file_get_contents($root.'/model/thread.func.php');
ck('移除 MySQL 专有 LOW_PRIORITY', !str_contains($threadSrc, 'LOW_PRIORITY'));
$dbSrc = file_get_contents($root.'/xiunophp/db.func.php');
ck('SQL 全面参数化且无 addslashes', str_contains($dbSrc, 'db_cond_to_params') && !str_contains($dbSrc, 'addslashes(') && !str_contains($dbSrc, 'db_cond_to_sqladd'));
ck('缓存/kv 共用 db_upsert 且无 db_create 别名', str_contains($dbSrc, 'function db_upsert') && !str_contains($dbSrc, 'function db_create')
	&& !str_contains(file_get_contents($root.'/xiunophp/cache_db.class.php'), 'ON CONFLICT') && !str_contains(file_get_contents($root.'/model/kv.func.php'), 'ON CONFLICT'));
$installSqlite = file_get_contents($root.'/install/install_sqlite.sql');
ck('SQLite 安装脚本存在且无 MySQL DDL', str_contains($installSqlite, 'CREATE TABLE bbs_thread') && !str_contains($installSqlite, 'ENGINE='));
ck('安装脚本无 mypost/session_data 死表且会话清理有索引', !str_contains($installSqlite, 'bbs_mypost') && !str_contains($installSqlite, 'bbs_session_data') && str_contains($installSqlite, 'bbs_session_last_date'));
ck('置顶列表缓存带统一失效入口', str_contains(file_get_contents($root.'/model/thread_top.func.php'), 'function thread_top_cache_delete()')
	&& str_contains(file_get_contents($root.'/model/thread_top.func.php'), 'function thread_top_map()')
	&& str_contains(file_get_contents($root.'/model/thread_top.func.php'), 'global $g_thread_top_map;')
	&& str_contains(file_get_contents($root.'/model/thread_top.func.php'), "cache_delete('thread_top_map')")
	&& str_contains(file_get_contents($root.'/model/thread.func.php'), 'thread_top_cache_delete();'));

// ---- @ 抑制符为零（token 级扫描，排除注释与字符串） ----
$suppressed = 0;
$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));
foreach($it as $f) {
	$path = str_replace('\\', '/', $f->getPathname());
	if(!str_ends_with($path, '.php') || str_contains($path, '/_php861/')) continue;
	foreach(token_get_all(file_get_contents($path)) as $tok) {
		if($tok === '@') $suppressed++;
	}
}
ck('代码态无 @ 抑制符', $suppressed === 0);

// ---- 格式化函数行为回归 ----
$installSql = file_get_contents($root.'/install/install_sqlite.sql');
ck('password 字段可容纳官方散列', str_contains($installSql, 'password TEXT NOT NULL') && !str_contains($installSql, 'salt'));
ck('官方散列超过旧 char(32)', strlen(password_hash('abc', PASSWORD_DEFAULT)) > 32);
ck('humandate 秒级', str_contains(humandate($_SERVER['time'] - 5), '秒前'));
ck('humannumber 万', humannumber(200000) === '20万');
ck('humannumber 万边界', humannumber(100001) === '10万' && humannumber(105000) === '11万' && humannumber(200001) === '20万');
ck('humansize K', humansize(2048) === '2.00K');
ck('humansize 单位进位', humansize(1024) === '1.00K' && humansize(1048576) === '1.00M' && humansize(1073741824) === '1.00G' && humansize(1023) === '1023B');

// ---- 路由、后台、表单与模板收敛回归 ----
$threadTpl = file_get_contents($root.'/view/htm/thread.htm');
$bbsJs = file_get_contents($root.'/view/js/bbs.js');
ck('删除首帖跳转携带版块号', str_contains($threadTpl, 'data-fid="') && str_contains($bbsJs, "jthis.data('fid')"));

$pluginRoute = file_get_contents($root.'/admin/route/plugin.php');
ck('入口路由参数白名单过滤', str_contains(file_get_contents($root.'/index.inc.php'), 'param_word(0)')
	&& str_contains(file_get_contents($root.'/admin/index.inc.php'), 'param_word(0)'));
ck('后台模板输出完整 DOCTYPE', str_contains(file_get_contents($root.'/admin/view/htm/header.inc.htm'), '<!DOCTYPE html>'));
$threadRoute = file_get_contents($root.'/route/thread.php');
ck('主题关键词分页链接编解码一致', str_contains($threadRoute, "param('keyword', '')") && str_contains($threadRoute, 'xn_urldecode(param(3))')
	&& str_contains($threadRoute, "\$query_extra['keyword'] = \$keyword;"));
ck('缓存删除无请求级静态短路', !str_contains(file_get_contents($root.'/model/forum.func.php'), 'static $deleted'));
ck('后台模板无遗留错误类名/角色', !str_contains(file_get_contents($root.'/admin/view/htm/forum_update.htm'), 'ccustom-checkbox')
	&& !str_contains(file_get_contents($root.'/admin/view/htm/forum_update.htm'), 'c-checkbox')
	&& !str_contains(file_get_contents($root.'/admin/view/htm/group_list.htm'), 'role="btn"'));
ck('前端数字判定接受负错误码', str_contains(file_get_contents($root.'/view/js/xiuno.js'), '/^-?\\d+$/'));
ck('前端编码单引号与服务端一致', str_contains(file_get_contents($root.'/view/js/xiuno.js'), ".replace(/'/g, '%27')"));
ck('版主操作栏覆盖实习版主及以上分组', str_contains(file_get_contents($root.'/view/htm/thread_list_mod.inc.htm'), '$gid <= 5'));
$adminForumRoute = file_get_contents($root.'/admin/route/forum.php');
ck('版块权限表缺省行补齐权限字段', str_contains($adminForumRoute, "'allowread'=>0") && str_contains($adminForumRoute, "\$row['name'] = \$g['name']"));
ck('分页参数统一整数化', str_contains(file_get_contents($root.'/route/index.php'), "intval(param('cursor', 0))")
	&& str_contains(file_get_contents($root.'/route/forum.php'), "intval(param('cursor', 0))")
	&& str_contains(file_get_contents($root.'/route/thread.php'), "intval(param('page', 1))")
	&& str_contains(file_get_contents($root.'/route/thread.php'), "intval(param('cursor', 0))")
	&& str_contains(file_get_contents($root.'/route/user.php'), 'intval(param(3, 1))')
	&& str_contains(file_get_contents($root.'/route/my.php'), 'intval(param(2, 1))'));
ck('后台用户编辑字段错误不重复弹窗', !str_contains(file_get_contents($root.'/admin/view/htm/user_update.htm'), "alert(message);\n\t\t\tjform.find"));
ck('模型列表查询失败降级为空数组', str_contains(file_get_contents($root.'/model/thread.func.php'), '!is_array($threadlist) AND $threadlist = array();'));
ck('附件目录规则缺省值与配置一致', str_contains(file_get_contents($root.'/model/attach.func.php'), "'attach_dir_save_rule', 'Ymd'"));
ck('附件上传强制 POST 且作者取帖子作者', str_contains(file_get_contents($root.'/route/attach.php'), "\$method != 'POST' AND message(-1, lang('method_error'))")
	&& str_contains(file_get_contents($root.'/model/attach.func.php'), "'uid'=>\$post['uid']"));
ck('后台列表模板无数字类名残留', !str_contains(file_get_contents($root.'/admin/view/htm/forum_list.htm'), 'class="50"')
	&& !str_contains(file_get_contents($root.'/admin/view/htm/group_list.htm'), 'class="50"'));
ck('个人中心模板无死选择器', !str_contains(file_get_contents($root.'/view/htm/my_avatar.htm'), 'data-active="my"')
	&& !str_contains(file_get_contents($root.'/view/htm/my_password.htm'), 'data-active="my"'));
ck('远程图片工具同步原始内容与主题统计', ($toolSrc = file_get_contents($root.'/tool/save_remote_image.php')) && str_contains($toolSrc, "'message'=>\$raw") && str_contains($toolSrc, "\$post['isfirst'] AND thread__update"));
$postModel = file_get_contents($root.'/model/post.func.php');
ck('临时附件列表保留字符串 aid 与临时地址', str_contains($postModel, "str_starts_with(\$aid, '_')")
	&& str_contains($postModel, "form_esc(\$aid).'\">'") && !str_contains($postModel, "'<li aid=\"'.intval(\$attach['aid'])"));
ck('发帖页附件列表追加临时文件不覆盖已有键', str_contains(file_get_contents($root.'/view/htm/post.htm'), "foreach((array)_SESSION('tmp_files') as \$_tmpfile) \$filelist[] = \$_tmpfile;")
	&& !str_contains(file_get_contents($root.'/view/htm/post.htm'), "\$filelist += (array)_SESSION('tmp_files')"));
ck('模板自定义属性统一为 data-*', str_contains(file_get_contents($root.'/view/htm/thread.htm'), 'data-isfirst="1"')
	&& str_contains(file_get_contents($root.'/view/js/bbs.js'), "jthis.data('isfirst')")
	&& str_contains(file_get_contents($root.'/admin/view/htm/forum_list.htm'), 'data-rowid="')
	&& str_contains(file_get_contents($root.'/admin/view/htm/user_list.htm'), 'data-uid="')
	&& !str_contains(file_get_contents($root.'/view/htm/thread.htm'), ' isfirst="1"'));
ck('安装页头部不再使用旧 Bootstrap 折叠类', !str_contains(file_get_contents($root.'/install/view/htm/header.inc.htm'), 'navbar-toggleable-md')
	&& !str_contains(file_get_contents($root.'/view/css/ui.css'), '.navbar-toggleable-md'));
ck('后台主题搜索拦截原生提交', str_contains(file_get_contents($root.'/admin/view/htm/thread_list.htm'), "jsubmit.trigger('click');"));
ck('编辑回帖与个人中心子页设置页面标题', str_contains(file_get_contents($root.'/route/post.php'), "\$header['title'] = lang('post_update');")
	&& str_contains(file_get_contents($root.'/route/my.php'), "\$header['title'] = lang('modify_password');")
	&& str_contains(file_get_contents($root.'/route/my.php'), "\$header['title'] = lang('my_thread');"));
ck('版块图标地址携带版本参数', str_contains(file_get_contents($root.'/model/forum.func.php'), ".png?'.\$forum['icon']"));
ck('后台权限开关值归一为 0/1', str_contains(file_get_contents($root.'/admin/route/forum.php'), "\$accesson = param('accesson', 0) ? 1 : 0;")
	&& str_contains(file_get_contents($root.'/admin/route/group.php'), "\$allowread = param('allowread', 0) ? 1 : 0;"));
ck('失效会话用户降级为游客', str_contains(file_get_contents($root.'/index.inc.php'), "unset(\$_SESSION['uid'])"));
$adminUserRoute = file_get_contents($root.'/admin/route/user.php');
ck('后台编辑用户邮箱必填', str_contains($adminUserRoute, "empty(\$email) AND message('email', lang('please_input_email'));"));
$postRoute = file_get_contents($root.'/route/post.php');
ck('编辑首帖保留当前版块选项', str_contains($postRoute, "\$forumlist_allowthread = array(\$fid => \$forum) + \$forumlist_allowthread;")
	&& str_contains($postRoute, "\$newfid OR \$newfid = \$fid;"));
ck('doctype 参数整数化并统一校验范围', substr_count($postRoute, 'post_message_check($message, $doctype);') === 2
	&& str_contains(file_get_contents($root.'/route/thread.php'), 'post_message_check($message, $doctype);')
	&& str_contains($postModel, "(\$doctype < 0 || \$doctype > 1)"));
ck('表格响应式包裹幂等', str_contains(file_get_contents($root.'/view/htm/thread.htm'), "jtable.parent().hasClass('table-responsive')"));
ck('点击代理忽略空链接', str_contains(file_get_contents($root.'/view/js/bbs.js'), "if(!href || $(window).width() > 992) return;")
	&& str_contains(file_get_contents($root.'/view/js/bbs.js'), 'if(href) window.open(href);'));
ck('首页路由输出经转义', str_contains(file_get_contents($root.'/view/htm/index.htm'), 'form_esc(url("$route"))'));
ck('后台用户分组校验与字段错误码规范', str_contains(file_get_contents($root.'/admin/route/user.php'), "message('_gid', lang('group_not_exists'))")
	&& str_contains(file_get_contents($root.'/admin/route/user.php'), "message('email', \$err)")
	&& !str_contains(file_get_contents($root.'/admin/route/user.php'), "message(2, \$err)"));
$pluginBlock = file_get_contents($root.'/admin/route/plugin.php');
ck('插件脚本执行统一校验且无变量 include', str_contains($pluginBlock, 'include plugin_include($file)')
	&& !str_contains($pluginBlock, 'include $installfile') && !str_contains($pluginBlock, 'include $unstallfile')
	&& !str_contains($pluginBlock, 'include $settingfile'));
$threadModel = file_get_contents($root.'/model/thread.func.php');
$postModel = file_get_contents($root.'/model/post.func.php');
$userModel = file_get_contents($root.'/model/user.func.php');
ck('写操作即时失效请求级缓存', substr_count($threadModel, 'unset($g_thread_cache[$tid])') >= 2
	&& substr_count($postModel, 'unset($g_post_cache[$pid], $g_post_raw_cache[$pid])') >= 2
	&& substr_count($userModel, 'unset($g_static_users[$uid])') >= 2);
ck('插件校验先于加锁', strpos($pluginRoute, 'plugin_action_check($dir') < strpos($pluginRoute, 'plugin_lock_start();'));

$langZh = include $root.'/lang/zh-cn/bbs_install.php';
$langEn = include $root.'/lang/en-us/bbs_install.php';
$installFuncSrc = file_get_contents($root.'/install/install.func.php');
ck('安装环境检测校验 OpenSSL 扩展', str_contains($installFuncSrc, "\$env['openssl']['name'] = lang('openssl');")
	&& str_contains($installFuncSrc, "\$env['openssl']['status'] = extension_loaded('openssl') ? 1 : 0;")
	&& str_contains(file_get_contents($root.'/install/index.php'), "!extension_loaded('openssl') AND message(-1, lang('evn_not_support_openssl'));"));
foreach(array('choose_language', 'next_step', 'loading', 'openssl', 'evn_not_support_openssl') as $key) {
	ck("安装语言键 $key 中英一致", isset($langZh[$key], $langEn[$key]));
}
ck('附件列表标题走语言键', str_contains(file_get_contents($root.'/model/post.func.php'), "lang('uploaded_attach')"));
ck('表名前缀由驱动统一添加', str_contains(file_get_contents($root.'/xiunophp/db_pdo_sqlite.class.php'), 'db_ident($this->tablepre.$table)')
	&& !str_contains(file_get_contents($root.'/xiunophp/db.func.php'), '$d->count($d->tablepre'));

// ---- 前端与后台交互收敛回归 ----
$postTpl = file_get_contents($root.'/view/htm/post.htm');
ck('附件列表标签闭合且进度条变量已声明', !str_contains($postTpl, '<ul class="attachlist"><ul>') && str_contains($postTpl, 'var jprogressbar'));
$xiunoJs = file_get_contents($root.'/view/js/xiuno.js');
$uiJs = file_get_contents($root.'/view/js/ui.js');
ck('AJAX 进度回调走 xhr.upload 且无旧实现残留', str_contains($uiJs, 'xhr.upload.onprogress') && substr_count($uiJs, '$.xpost = function') === 1);
$viewHeader = file_get_contents($root.'/view/htm/header.inc.htm');
$viewFooter = file_get_contents($root.'/view/htm/footer.inc.htm');
$adminHeader = file_get_contents($root.'/admin/view/htm/header.inc.htm');
$adminFooter = file_get_contents($root.'/admin/view/htm/footer.inc.htm');
$installHeader = file_get_contents($root.'/install/view/htm/header.inc.htm');
$installFooter = file_get_contents($root.'/install/view/htm/footer.inc.htm');
ck('前后台与安装页仅引用自有前端资源',
	str_contains($viewHeader, 'css/ui.css') && str_contains($viewHeader, 'css/bbs.css')
	&& str_contains($viewFooter, 'js/ui.js') && str_contains($viewFooter, 'js/xiuno.js')
	&& str_contains($viewFooter, 'js/bbs.js') && !str_contains($viewFooter, 'js/form.js')
	&& str_contains($adminHeader, 'css/ui.css') && str_contains($adminHeader, 'css/bbs.css') && !str_contains($adminHeader, 'admin.css')
	&& str_contains($adminFooter, 'js/ui.js') && str_contains($adminFooter, 'js/xiuno.js')
	&& str_contains($installHeader, 'css/ui.css') && str_contains($installHeader, 'css/bbs.css')
	&& str_contains($installFooter, 'js/ui.js') && str_contains($installFooter, 'js/xiuno.js'));
$allFrontend = $viewHeader.$viewFooter.$adminHeader.$adminFooter.$installHeader.$installFooter.$uiJs.$xiunoJs.$bbsJs;
ck('前端无第三方库引用与旧浏览器兼容分支',
	!preg_match('/jquery|popper|bootstrap\.min|bootstrap-plugin|async\.min|font\.css|is_ie|attachEvent|ActiveXObject|Object\.keys\s*=|xn_urlencode/i', $allFrontend));
ck('eval_script 使用脚本节点执行而非 new Function', str_contains($uiJs, 'script.textContent') && !str_contains($uiJs, 'new Function'));
$adminThreadList = file_get_contents($root.'/admin/view/htm/thread_list.htm');
ck('后台批量操作页码独立于搜索页数组', str_contains($adminThreadList, 'op_pages') && str_contains($adminThreadList, 'each_sync(op_pages'));
$adminThreadRoute = file_get_contents($root.'/admin/route/thread.php');
ck('后台批量操作校验白名单且不销毁当前队列', str_contains($adminThreadRoute, "array('delete', 'close', 'open')")
	&& !str_contains($adminThreadRoute, 'if($page == 1) $queueid AND queue_destroy'));
$otherRoute = file_get_contents($root.'/admin/route/other.php');
ck('后台清临时文件复用插件编译清理', str_contains($otherRoute, 'plugin_clear_tmp_dir();') && !str_contains($otherRoute, 'rmdir_recusive('));
$modRoute = file_get_contents($root.'/route/mod.php');
ck('版主置顶/关闭参数白名单归一化', str_contains($modRoute, "in_array(\$top, array('0', '1', '3'), TRUE)")
	&& str_contains($modRoute, "in_array(\$close, array('0', '1'), TRUE)")
	&& !str_contains($modRoute, "param('close', 0) ? 1 : 0")
	&& str_contains($modRoute, "\$top == 3 && (\$gid != 1 && \$gid != 2) AND message(-1, lang('unauthorized_access'));"));
$settingRoute = file_get_contents($root.'/admin/route/setting.php');
ck('后台设置 runlevel/URL 模式白名单', str_contains($settingRoute, 'in_array($runlevel, array(0, 1, 2, 3, 4, 5), TRUE)')
	&& str_contains($settingRoute, 'in_array($url_rewrite_on, array(0, 1, 2, 3), TRUE)'));
$modelInc = file_get_contents($root.'/model.inc.php');
preg_match('/\\$include_model_files = array\\s*\\((.*?)\\);/s', $modelInc, $mm);
preg_match_all("/APP_PATH\\.'([^']+)'/", $mm[1] ?? '', $m1);
preg_match_all("/include plugin_include\\(APP_PATH\\.'([^']+)'\\)/", $modelInc, $m2);
ck('模型合并清单与静态加载列表一致', !empty($m1[1]) && $m1[1] === $m2[1]);
ck('模型合并产物走常量 include', str_contains($modelInc, 'include MODEL_MIN_FILE;') && !str_contains($modelInc, 'include $model_min_file'));
$cacheRedis = file_get_contents($root.'/xiunophp/cache_redis.class.php');
ck('Redis 缓存带过期时间原子写入', str_contains($cacheRedis, 'setex(') && !str_contains($cacheRedis, '->expire('));
ck('JS 文案字面量安全转义标签', !str_contains(xn_json_encode('</script>&"'), '</script>')
	&& json_decode(xn_json_encode("a'b</script>"), TRUE) === "a'b</script>");

// ---- 健壮性与边界回归 ----
$adminForumRoute = file_get_contents($root.'/admin/route/forum.php');
$adminGroupRoute = file_get_contents($root.'/admin/route/group.php');
ck('后台版块/用户组空提交不触发全量删除',
	str_contains($adminForumRoute, "empty(\$validfids) AND message(-1, lang('data_malformation'))")
	&& str_contains($adminGroupRoute, "empty(\$validgids) AND message(-1, lang('data_malformation'))"));
$forumDelPos = strpos($adminForumRoute, "\$action == 'delete'");
ck('后台版块删除强制 POST', $forumDelPos !== FALSE
	&& strpos($adminForumRoute, "\$method != 'POST' AND message(-1, lang('method_error'))", $forumDelPos) !== FALSE);
ck('游客组更新强制关闭发帖/附件权限', str_contains($adminGroupRoute, '$_gid == 0') && str_contains($adminGroupRoute, '$allowthread = $allowpost = $allowattach = 0;'));
ck('后台主题扫描/操作强制 POST 且分页归一',
	substr_count($adminThreadRoute, "\$method != 'POST' AND message(-1, lang('method_error'))") === 2
	&& str_contains($adminThreadRoute, "\$cond['page'] = max(1, intval(param('page', 1)))")
	&& str_contains($adminThreadRoute, '$page = max(1, intval(param(2, 1)))')
	&& str_contains($adminThreadRoute, 'random_int(0, 999)'));
$attachRoute = file_get_contents($root.'/route/attach.php');
ck('附件临时 ID 校验且临时文件名拼写正确',
	str_contains($attachRoute, "preg_match('/^_\\d+$/', \$aid)")
	&& str_contains($attachRoute, '$tmpname') && !str_contains($attachRoute, '$tmpanme'));
ck('版主路由需登录且版块不存在走全局错误码',
	str_contains($modRoute, "user_login_check();") && !str_contains($modRoute, "message(1, lang('forum_not_exists'))"));
ck('用户令牌单次生成并返回', !str_contains(file_get_contents($root.'/route/user.php'), 'user_token_gen(')
	&& str_contains($userModel, "if(empty(\$uid)) return '';") && str_contains($userModel, 'return $token;'));
ck('头像目录创建复用 xn_mkdir_force', str_contains(file_get_contents($root.'/route/my.php'), 'xn_mkdir_force($path)'));
ck('后台标签页输出转义', str_contains(file_get_contents($root.'/admin/admin.func.php'), "form_esc(\$v['url'])")
	&& str_contains(file_get_contents($root.'/admin/admin.func.php'), "form_esc(\$v['text'])"));
$postRouteSrc = file_get_contents($root.'/route/post.php');
ck('高级回复携带引用主题内 pid', str_contains($postRouteSrc, "\$quotepid = intval(param(4, 0));")
	&& str_contains(file_get_contents($root.'/view/htm/post.htm'), '$quotepid = isset($quotepid) ? intval($quotepid) : 0;'));
ck('关闭主题隐藏引用与回复入口', str_contains(file_get_contents($root.'/route/thread.php'), "forum_access_user(\$fid, \$gid, 'allowpost') && thread_can_reply(\$thread, \$gid)")
	&& !str_contains(file_get_contents($root.'/view/htm/thread.htm'), "attr('readonly', 'readonly')"));
$installSrc = file_get_contents($root.'/install/index.php');
ck('安装失败不残留已安装配置', str_contains($installSrc, "xn_unlink(\$conffile);")
	&& str_contains($installSrc, "xn_unlink(file_backname(\$conffile));")
	&& strpos($installSrc, 'forum_update(1,') < strpos($installSrc, "copy(APP_PATH.'conf/conf.default.php', \$conffile)"));
ck('安装初始化写入失败返回错误', str_contains($installSrc, "group_update(\$gid, array('name'=>lang('group_'.\$gid))) === FALSE AND message(-1, lang('install_failed'));")
	&& str_contains($installSrc, "'brief'=>lang('default_forum_brief'))) === FALSE AND message(-1, lang('install_failed'));")
	&& str_contains($installSrc, "(!is_dir(\$dir) && !xn_mkdir(\$dir, 0777)) AND message(-1, lang('directory_create_failed'));")
	&& !str_contains(file_get_contents($root.'/install/install.func.php'), 'htmlspecialchars('));
ck('安装与后台路由拒绝未知方法', substr_count($installSrc, "message(-1, lang('method_error'))") === 4
	&& substr_count(file_get_contents($root.'/admin/route/user.php'), "message(-1, lang('method_error'))") === 4
	&& substr_count(file_get_contents($root.'/admin/route/index.php'), "message(-1, lang('method_error'))") === 2
	&& substr_count(file_get_contents($root.'/route/user.php'), "message(-1, lang('method_error'))") === 4);
ck('同步登录返回地址校验并覆盖会话', str_contains(file_get_contents($root.'/route/user.php'), "!user_return_url_check(\$return_url) AND message(-1, lang('unauthorized_access'));")
	&& str_contains(file_get_contents($root.'/route/user.php'), "\$_SESSION['return_url'] = \$return_url;")
	&& str_contains(file_get_contents($root.'/model/user.func.php'), 'function user_return_url_check($url)'));
ck('后台列表缺省字段有默认值', str_contains($adminForumRoute, "array_value(\$namearr, \$k, '')")
	&& str_contains($adminForumRoute, "intval(array_value(\$rankarr, \$k, 0))")
	&& str_contains($adminGroupRoute, "intval(array_value(\$creditsfromarr, \$k, 0))")
	&& str_contains($adminThreadRoute, "\$page == 1 AND queue_destroy(\$queueid);"));
ck('表单对象序列化含下划线字段且拒绝原型键', str_contains(file_get_contents($root.'/view/js/ui.js'), 'validate: /^[a-zA-Z_][a-zA-Z0-9_]*')
	&& str_contains(file_get_contents($root.'/view/js/ui.js'), '(__proto__|constructor|prototype)'));
ck('头像上传限制像素尺寸', str_contains(file_get_contents($root.'/route/my.php'), '$info[0] > 1000 || $info[1] > 1000'));
ck('版块图标遵循 upload_path 且删除版块清理图标', str_contains($adminForumRoute, "\$conf['upload_path'].'forum/'")
	&& str_contains($adminForumRoute, '$info[0] <= 2000 && $info[1] <= 2000')
	&& str_contains(file_get_contents($root.'/model/forum.func.php'), 'is_file($iconfile) AND xn_unlink($iconfile)'));
ck('帖子删除检查模型返回值', str_contains($postRouteSrc, '$r = $isfirst ? thread_delete($tid) : post_delete($pid);')
	&& str_contains($postRouteSrc, "\$r === FALSE AND message(-1, lang('delete_failed'));"));
ck('主题非首页不读取首帖正文仅构造权限位', str_contains(file_get_contents($root.'/route/thread.php'), "\$isowner = \$uid > 0 && \$uid == \$thread['uid'];")
	&& str_contains(file_get_contents($root.'/route/thread.php'), "\$first = array('allowupdate'=>\$isowner, 'allowdelete'=>\$isowner);")
	&& !str_contains(file_get_contents($root.'/route/thread.php'), 'post_read($thread[\'firstpid\'])'));
ck('关键词 0 不再被当作空条件', str_contains(file_get_contents($root.'/admin/route/user.php'), "if(\$keyword !== '')")
	&& str_contains($adminThreadRoute, "\$cond['keyword'] !== ''")
	&& str_contains(file_get_contents($root.'/route/thread.php'), "if(\$keyword !== '')"));
ck('后台资源地址辅助函数兼容绝对地址', str_contains(file_get_contents($root.'/admin/admin.func.php'), 'function admin_asset_url')
	&& str_contains(file_get_contents($root.'/admin/view/htm/header_nav.inc.htm'), 'admin_asset_url($user[\'avatar_url\'])')
	&& str_contains(file_get_contents($root.'/admin/view/htm/forum_list.htm'), 'admin_asset_url($_forum[\'icon_url\'])'));
$uiJs = file_get_contents($root.'/view/js/ui.js');
ck('文件控件重复选择复用隐藏域且不清空 name', str_contains($uiJs, 'obj._xnHidden') && str_contains($uiJs, 'obj.files.length') && !str_contains($uiJs, "obj.name = ''"));
$pluginRoute = file_get_contents($root.'/admin/route/plugin.php');
ck('插件状态变更校验安装状态', str_contains($pluginRoute, "plugin_already_installed") && substr_count($pluginRoute, "plugin_not_installed") === 3);
$attachModel = file_get_contents($root.'/model/attach.func.php');
ck('附件关联回写只比较并更新原文', str_contains($attachModel, "\$message_old != \$post['message']") && !str_contains($attachModel, 'message_fmt'));
ck('正文单存原文，读取时按 doctype 渲染', str_contains($postModel, 'function post_message_prepare(&$arr)') && str_contains($postModel, 'function post_message_render($message, $doctype, $gid)') && !str_contains($postModel, 'function post_message_fmt') && str_contains($postModel, "\$post['message_fmt'] = post_message_render(") && !str_contains(file_get_contents($root.'/install/install_sqlite.sql'), 'message_fmt'));
ck('版块图标目录缺失时自动创建', str_contains($adminForumRoute, 'xn_mkdir_force($icondir)'));
ck('版块图标上传控件不带 multiple', !str_contains(file_get_contents($root.'/admin/view/htm/forum_list.htm'), 'type="file" multiple'));

// ---- 静态风格六条约束回归 ----
$allSrc = '';
$it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));
foreach($it as $f) {
	$p = str_replace('\\', '/', $f->getPathname());
	// 运行时目录（编译缓存/日志/上传/数据库）不是生产源码：排除后扫描量稳定，避免缓存增长把 token_get_all 撑爆内存
	if(!str_ends_with($p, '.php') || str_contains($p, '/_php861/') || str_contains($p, '/test/') || str_contains($p, '/.git/')
		|| str_contains($p, '/tmp/') || str_contains($p, '/log/') || str_contains($p, '/upload/') || str_contains($p, '/db/')) continue;
	$allSrc .= file_get_contents($p)."\n";
}
$codeOnly = '';
foreach(token_get_all($allSrc) as $tok) {
	if(is_array($tok) && in_array($tok[0], array(T_COMMENT, T_DOC_COMMENT), TRUE)) continue;
	$codeOnly .= is_array($tok) ? $tok[1] : $tok;
}
ck('无 eval 与正则 e 修饰符', !preg_match('/\beval\s*\(|preg_replace\s*\([^;]*[\x27"][^\x27"]*\/e[\x27"]/', $codeOnly));
ck('无 autoload 与 $$var 多重变量', !preg_match('/autoload|\$\$/', $codeOnly));
ck('无 __call/__set/__get 等魔术方法', !preg_match('/function\s+__(callStatic|call|set|get|isset|unset|toString|invoke|sleep|wakeup|serialize|unserialize|set_state)\s*\(/i', $codeOnly));
ck('生产代码无变量 include', !preg_match('/(?<![a-zA-Z0-9_])(?:include|require)(?:_once)?\s+\$/', $codeOnly));
ck('编译包含函数统一 plugin_include 前缀', !preg_match('/(?<![a-zA-Z0-9_])_include\(/', $allSrc) && substr_count($allSrc, 'plugin_include(') >= 80);
ck('删除的静态资源不再被模板引用', !is_file($root.'/view/js/form.js') && !is_file($root.'/admin/view/css/admin.css')
	&& !str_contains(file_get_contents($root.'/admin/view/htm/header.inc.htm'), 'admin.css'));
ck('入口配置/语言加载无变量拼接', !str_contains($allSrc, 'include $conffile')
	&& !str_contains($allSrc, 'lang/$conf[lang]') && !str_contains($allSrc, 'lang/$_lang')
	&& !preg_match('/foreach\s*\(\s*\$include_model_files[^)]*\)\s*include/', file_get_contents($root.'/model.inc.php')));

!defined('DEBUG') AND define('DEBUG', 0);
$conf = array('tmp_path' => $tmp.'/', 'disabled_plugin' => TRUE);
include $root.'/model/plugin_compile.func.php';
include $root.'/model/misc.func.php';
include $root.'/model/check.func.php';
ck('lang_load 中英文包均可用', count(lang_load('bbs', 'zh-cn')) > 200 && count(lang_load('admin', 'en-us')) > 100);
ck('lang_load 非法语言回退中文', lang_load('bbs', '../evil')['group_0'] === '游客组');
ck('disabled_plugin 同时禁用钩子合并', plugin_compile_content("// hook foo\n") === "// hook foo\n");
$cwd = getcwd();
chdir(sys_get_temp_dir());
$g_include_slot_kv = array();
$slot_out = plugin_include_slot(array(1 => './view/htm/my.common.template.htm', 2 => '<slot name="my_body">SLOT-OK</slot>'));
chdir($cwd);
ck('模板槽位相对路径按 APP_PATH 解析', str_contains($slot_out, 'SLOT-OK') && str_contains($slot_out, '<slot name="my_nav" />'));
ck('用户组创建失败不写入权限表', str_contains(file_get_contents($root.'/model/group.func.php'), 'if($r !== FALSE) {'));
ck('版块删除失败不清理权限与缓存', preg_match('/\$r = forum__delete\(\$fid\);\s*if\(\$r !== FALSE\) \{.*?forum_access_delete_by_fid\(\$fid\);/s', file_get_contents($root.'/model/forum.func.php')) === 1);
$pluginRoute = file_get_contents($root.'/admin/route/plugin.php');
preg_match_all('/plugin_(?:enable|disable|install|unstall)\(\$dir\) === FALSE\) \{\s*plugin_lock_end\(\);\s*message\(-1, lang\(\'write_to_file_failed\'\)\);\s*\}/', $pluginRoute, $pm);
ck('插件状态写入失败释放锁并提示', count($pm[0]) === 4
	&& str_contains($pluginRoute, "plugin_unstall(\$_dir) === FALSE AND message(-1, lang('write_to_file_failed'));"));
ck('xn_in_list 逗号分隔精确匹配', xn_in_list(1, '1,11,2') && !xn_in_list(1, '11,21') && !xn_in_list(0, '1,2'));
ck('file_replace_var 拒绝非站点配置 PHP', file_replace_var($tmp.'evil.php', array('x' => 1)) === FALSE && !is_file($tmp.'evil.php'));
$adminUserRoute = file_get_contents($root.'/admin/route/user.php');
ck('后台编辑用户不存在返回全局错误', str_contains($adminUserRoute, "message(-1, lang('uid_not_exists'))")
	&& !str_contains($adminUserRoute, "message('username', lang('uid_not_exists'))"));
$checkSrc = file_get_contents($root.'/model/check.func.php');
ck('用户名/邮箱/单词校验严格匹配串尾', substr_count($checkSrc, '#D') + substr_count($checkSrc, 'iD') + substr_count($checkSrc, 'uD') >= 3
	&& is_username('abc', $e) && !is_username("abc\n", $e) && is_email('a@b.com', $e) && !is_email("a@b.com\n", $e) && is_word('abc') && !is_word("abc\n"));
$uiSrc = file_get_contents($root.'/view/js/ui.js');
ck('弹窗脚本剥离不解释 $ 替换符', str_contains($uiSrc, 'function(all, attrs, body) { return body; }'));
ck('base_href 跳过绝对/协议/锚点地址', str_contains($uiSrc, "return /^(?:[a-z][a-z0-9+.-]*:|\\/|#)/i.test(url) ? url : base + url;"));
$userModel = file_get_contents($root.'/model/user.func.php');
$forumModel = file_get_contents($root.'/model/forum.func.php');
ck('默认头像与版块图标遵循 view_url', str_contains($userModel, "'view/').'img/avatar.png'")
	&& str_contains($userModel, "\$view_url.'img/avatar.png'")
	&& str_contains($forumModel, "'view/').'img/forum.png'")
	&& str_contains($userModel, "'avatar_path');")
	&& str_contains($userModel, 'foreach($private as $k) unset($user[$k]);'));
$pluginModel = file_get_contents($root.'/model/plugin.func.php');
ck('插件图标地址交由 admin_asset_url 统一补全', str_contains($pluginModel, "\$plugin['icon_url'] = 'plugin/'.\$dir.'/icon.png';")
	&& str_contains(file_get_contents($root.'/admin/view/htm/plugin_list.htm'), "admin_asset_url(\$plugin['icon_url'])")
	&& str_contains(file_get_contents($root.'/admin/view/htm/plugin_read.htm'), "admin_asset_url(\$plugin['icon_url'])"));
ck('用户主页删除按钮仅对可删除用户展示', str_contains(file_get_contents($root.'/view/htm/user.htm'), "\$_user['gid'] >= 6"));
$postModel = file_get_contents($root.'/model/post.func.php');
ck('编辑回复默认沿用原引用 pid', str_contains($postModel, "!isset(\$arr['quotepid']) AND \$arr['quotepid'] = intval(\$post['quotepid'] ?? 0);"));
$threadTpl = file_get_contents($root.'/view/htm/thread.htm');
ck('快速回复成功后清理引用状态', str_contains($threadTpl, "$('.postlist .post').removeClass('quote');")
	&& str_contains($threadTpl, 'jform.find(\'input[name="quotepid"]\').val(0);')
	&& str_contains($threadTpl, "xn.url('post-create-' + <?php echo intval(\$tid);?>)"));
ck('图片自适应使用自然尺寸兜底', str_contains($threadTpl, 'this.naturalWidth || this.width'));
$resetpwSrc = file_get_contents($root.'/tool/resetpw.php');
ck('重置密码工具校验密码强度与写入结果', str_contains($resetpwSrc, 'is_password($password, $err)')
	&& str_contains($resetpwSrc, "if(\$r === FALSE) exit("));
ck('后台用户搜索非法 IP 不误命中', str_contains($adminUserRoute, "ip_valid(\$keyword) ? intval(sprintf('%u', ip2long(\$keyword))) : -1"));
$adminThreadSrc = file_get_contents($root.'/admin/route/thread.php');
ck('后台主题扫描结果按 tid 去重', str_contains($adminThreadSrc, 'if(isset($seen[$thread[\'tid\']])) continue;')
	&& str_contains($adminThreadSrc, "\$seen[\$thread['tid']] = TRUE;"));
ck('上传读取文件失败回调', str_contains(file_get_contents($root.'/view/js/xiuno.js'), "complete_callback(-1, '文件读取失败')"));
$userRouteSrc = file_get_contents($root.'/route/user.php');
ck('登录注册退出同步全局用户与分组', str_contains($userRouteSrc, "\$user = \$_user;")
	&& str_contains($userRouteSrc, "\$group = \$grouplist[\$gid] ?? \$grouplist[0];")
	&& str_contains($userRouteSrc, "\$gid = 0;"));

ck('版主弹窗单选必选', str_contains(file_get_contents($root.'/view/htm/mod_top.htm'), 'name="top" value="0" required="required"')
	&& str_contains(file_get_contents($root.'/view/htm/mod_close.htm'), 'name="close" value="1" required="required"'));
ck('删除帖子后同步失效版块列表缓存', preg_match('/forum_list_cache_delete\(\);\s*runtime_save\(\);/', $postModel) === 1);
ck('清理无消费的格式化字段与分页除法', !str_contains(file_get_contents($root.'/model/thread.func.php'), "\$thread['pages']")
	&& !str_contains(file_get_contents($root.'/model/thread.func.php'), "\$thread['forumname']")
	&& !str_contains($postModel, "\$post['user_url']")
	&& !str_contains(file_get_contents($root.'/model/user.func.php'), "online_status"));
$adminForumSrc = file_get_contents($root.'/admin/route/forum.php');
ck('后台版块权限值归一为 0/1', str_contains($adminForumSrc, "'allowread', 'allowthread', 'allowpost', 'allowattach', 'allowdown'")
	&& str_contains($adminForumSrc, "array_value(\$input[\$perm], \$_gid, 0) ? 1 : 0"));
ck('后台主题扫描非法 IP 不误匹配全部主题', str_contains($adminThreadSrc, "ip_valid(\$userip) ? intval(sprintf('%u', ip2long(\$userip))) : -1"));
ck('后台新增版块图标沿用资源路径规则', str_contains(file_get_contents($root.'/admin/view/htm/forum_list.htm'), "admin_asset_url((\$conf['view_url'] ?? 'view/').'img/forum.png')"));
ck('后台新增用户组行保留删除按钮', str_contains(file_get_contents($root.'/admin/view/htm/group_list.htm'), "jclone.find('td').last().html("));
$postTpl = file_get_contents($root.'/view/htm/post.htm');
ck('发帖页版块下拉服务端选中当前版块', str_contains($postTpl, "intval(\$forum['fid']) == intval(\$fid) ? ' selected=\"selected\"' : ''")
	&& !str_contains($postTpl, "jform.find('[name=\"fid\"]').checked("));
$xiunoSrc = file_get_contents($root.'/view/js/xiuno.js');
ck('前端库移除未用的空值判断与解码函数', !str_contains($xiunoSrc, 'xn.urldecode =') && !str_contains($xiunoSrc, 'xn.empty ='));
ck('加载弹窗文案走语言包', str_contains($uiSrc, "lang_text('loading', 'Loading...')")
	&& str_contains(file_get_contents($root.'/lang/zh-cn/bbs.js'), "'loading': '正在加载...'")
	&& str_contains(file_get_contents($root.'/lang/en-us/bbs.js'), "'loading': 'Loading...'"));
$remoteSrc = file_get_contents($root.'/tool/save_remote_image.php');
ck('远程图片工具按配置目录规则保存并检查入库', str_contains($remoteSrc, "array_value(\$conf, 'attach_dir_save_rule', 'Ymd')")
	&& str_contains($remoteSrc, "if(!\$aid) {") && str_contains($remoteSrc, "xn_unlink(\$attach_dir.\$filename);"));
$postRouteSrc = file_get_contents($root.'/route/post.php');
ck('帖子与附件 ID 参数整数化', str_contains($postRouteSrc, "\$tid = intval(param(2, 0));")
	&& str_contains($postRouteSrc, "\$pid = intval(param(2, 0));")
	&& substr_count($postRouteSrc, "\$pid = intval(param(2, 0));") >= 2
	&& str_contains(file_get_contents($root.'/route/attach.php'), "\$aid = intval(param(2, 0));"));
ck('核心工具对未初始化超级全局安全兜底', str_contains(file_get_contents($root.'/xiunophp/misc.func.php'), "_SERVER('lang', array())")
	&& str_contains(file_get_contents($root.'/xiunophp/xn_html_safe.func.php'), "\$child = \$first ? \$first : \$next;"));

// ---- 公共函数与路由校验收敛 ----
ck('插件清缓存同时清理模板编译产物并保留锁', str_contains(file_get_contents($root.'/model/plugin.func.php'), "glob(\$conf['tmp_path'].'*')")
	&& str_contains(file_get_contents($root.'/model/plugin.func.php'), "!is_file(\$file) || str_ends_with(\$file, '.lock')"));
$adminGroupRoute = file_get_contents($root.'/admin/route/group.php');
ck('后台用户组提交缺失 _gid 不再默认游客组', str_contains($adminGroupRoute, "param('_gid', array())")
	&& !str_contains($adminGroupRoute, "param('_gid', array(0))"));
$modRoute = file_get_contents($root.'/route/mod.php');
ck('版主批量操作无权限/无主题不返回成功', substr_count($modRoute, "empty(\$threadlist) AND message(-1, lang('thread_not_exists'));") === 4
	&& substr_count($modRoute, "\t\t\tif(!forum_access_mod(") + substr_count($modRoute, "\t\t\tif(!forum_access_close(") === 4
	&& !str_contains($modRoute, "if(forum_access_mod(\$fid, \$gid, 'allowtop')) {"));
$userRouteSrc = file_get_contents($root.'/route/user.php');
$userModelSrc = file_get_contents($root.'/model/user.func.php');
ck('同步登录未登录先登录后补发令牌', str_contains($userRouteSrc, "param('synlogin') && !empty(\$_SESSION['return_url'])")
	&& str_contains($userRouteSrc, "url('user-login', array('synlogin'=>1))")
	&& str_contains($userRouteSrc, 'http_location(user_synlogin_url($user, $return_url));')
	&& str_contains($userModelSrc, 'function user_synlogin_url($user, $return_url)'));
$messageTpl = file_get_contents($root.'/view/htm/message.htm');
ck('消息页数组内容转义输出', str_contains($messageTpl, 'form_esc(print_r($message, 1))') && !str_contains($messageTpl, 'print_r($message, 1) :'));
ck('后端克隆不复制 file input 值', str_contains($uiSrc, "if(src.type !== 'file') dst.value = src.value;"));
ck('后台查找页与缓存页补齐页面标题', str_contains(file_get_contents($root.'/admin/route/thread.php'), "\$header['title'] = lang('thread_admin');")
	&& str_contains(file_get_contents($root.'/admin/route/other.php'), "\$header['title'] = lang('admin_clear_cache');"));
ck('头部 BASE_HREF 与页脚配置值转义', str_contains(file_get_contents($root.'/view/htm/header.inc.htm'), 'form_esc(BASE_HREF)')
	&& str_contains(file_get_contents($root.'/view/htm/footer.inc.htm'), "intval(\$conf['url_rewrite_on'] ?? 0)"));

// ---- 模板编译缓存与路由边界 ----
$xiunophpSrc = file_get_contents($root.'/xiunophp/xiunophp.php');
ck('请求参数合并保留数字键', str_contains($xiunophpSrc, 'array_replace($_COOKIE, $_POST, $_GET, xn_url_parse($_SERVER[\'REQUEST_URI\']));')
	&& !str_contains($xiunophpSrc, 'array_merge($_COOKIE, $_POST, $_GET'));
$pluginCompileSrc = file_get_contents($root.'/model/plugin_compile.func.php');
ck('模板编译缓存校验被包含模板修改时间', str_contains($pluginCompileSrc, 'function plugin_template_mtime($srcfile)')
	&& str_contains($pluginCompileSrc, 'function plugin_template_stale($srcfile, $tmpfile)')
	&& str_contains($pluginCompileSrc, 'function plugin_template_deps_save($srcfile, $tmpfile)')
	&& str_contains($pluginCompileSrc, '$depfile = $tmpfile.\'.deps\';')
	&& str_contains(file_get_contents($root.'/model/plugin.func.php'), '$ok AND clearstatcache(TRUE);'));
$tplInner = $tmp.'tpl_inner.htm';
$tplOuter = $tmp.'tpl_outer.htm';
file_put_contents($tplInner, 'ONE');
file_put_contents($tplOuter, '<template include="'.$tplInner.'"><slot name="x">X</slot></template>');
touch($tplInner, time() - 20);
clearstatcache();
$tpl_mtime1 = plugin_template_mtime($tplOuter);
touch($tplInner, time() + 5);
clearstatcache();
$tpl_mtime2 = plugin_template_mtime($tplOuter);
ck('模板依赖文件更新会刷新编译判断时间', $tpl_mtime2 > $tpl_mtime1 && $tpl_mtime2 >= time() + 4);
// 依赖清单：编译后只比对依赖文件修改时间即可判定过期，无需每请求读取模板全文
$tplCompiled = $tmp.'tpl_outer.compiled';
file_put_contents($tplOuter, '<template include="'.$tplInner.'"><slot name="x">X</slot></template>');
touch($tplInner, time());
touch($tplOuter, time());
file_put_contents($tplCompiled, '<?php // compiled');
touch($tplCompiled, time() + 2);
plugin_template_deps_save($tplOuter, $tplCompiled);
ck('模板编译依赖清单写入并可判定未过期', is_file($tplCompiled.'.deps')
	&& str_contains(file_get_contents($tplCompiled.'.deps'), $tplInner."\t")
	&& plugin_template_stale($tplOuter, $tplCompiled) === FALSE);
touch($tplInner, time() + 5);
clearstatcache();
ck('模板依赖清单检测到被包含模板更新', plugin_template_stale($tplOuter, $tplCompiled) === TRUE);
file_put_contents($tplCompiled.'.deps', '');
touch($tplInner, time());
touch($tplOuter, time());
touch($tplCompiled, time() + 2);
clearstatcache();
ck('空依赖清单快速判定未过期', plugin_template_stale($tplOuter, $tplCompiled) === FALSE);
touch($tplOuter, time() + 5);
clearstatcache();
ck('源模板更新判定过期', plugin_template_stale($tplOuter, $tplCompiled) === TRUE);
unlink($tplCompiled.'.deps');
unlink($tplCompiled);
unlink($tplInner);
unlink($tplOuter);
$threadModelSrc = file_get_contents($root.'/model/thread.func.php');
ck('主题列表权限过滤与扫描不注入置顶帖', str_contains($threadModelSrc, "if(!forum_access_user(\$thread['fid'], \$gid, 'allowread')) {")
	&& !str_contains($threadModelSrc, "if(empty(\$forumlist[\$thread['fid']]['accesson'])) continue;")
	&& str_contains($threadModelSrc, "function thread_find_by_fid(\$fid, \$page = 1, \$pagesize = 20, \$order = 'lastpid', \$withtop = TRUE, \$cursor = NULL, \$dir = 'next')")
	&& str_contains($threadModelSrc, "if(\$move && empty(forum__read(\$arr['fid']))) return FALSE;")
	&& str_contains(file_get_contents($root.'/admin/route/thread.php'), "thread_find_by_fid(\$fid, \$page, \$pagesize, 'lastpid', FALSE)"));
ck('令牌生成失败不写空 Cookie 且同步登录保留锚点', str_contains($userModelSrc, "if(\$token === '') return '';")
	&& str_contains($userModelSrc, "\$pos = strpos(\$return_url, '#');")
	&& str_contains($userModelSrc, "rtrim(\$return_url, '?&')"));
ck('游客不获得回帖与引用入口', str_contains(file_get_contents($root.'/route/thread.php'), "\$allowpost = \$uid > 0 && forum_access_user(\$fid, \$gid, 'allowpost')"));
ck('编辑首帖移动版块不再误判目标版块版主权限', !str_contains($postRouteSrc, "forum_access_mod(\$newfid, \$gid, 'allowupdate')"));
$fallbackRoutes = array('route/my.php', 'route/user.php', 'route/attach.php', 'route/mod.php', 'route/post.php',
	'admin/route/forum.php', 'admin/route/group.php', 'admin/route/user.php', 'admin/route/thread.php', 'admin/route/setting.php', 'admin/route/other.php');
$fallbackOk = TRUE;
foreach($fallbackRoutes as $rf) {
	$fallbackOk = $fallbackOk && preg_match('/else\s*\{\s*message\(-1, lang\(\'method_error\'\)\);\s*\}\s*\/\/ hook/s', file_get_contents($root.'/'.$rf)) === 1;
}
ck('未知路由动作统一返回方法错误', $fallbackOk);
ck('发帖表单字段错误定位到输入框', str_contains($postTpl, 'xn.form_error(jform, jsubmit, code, message);')
	&& str_contains(file_get_contents($root.'/view/js/bbs.js'), 'xn.form_error = function(jform, jsubmit, code, message)')
	&& str_contains(file_get_contents($root.'/view/js/bbs.js'), 'jform.find(\'[name="\'+code+\'"]\').alert(message).focus();'));
ck('注册表单提交前清理校验状态', preg_match('/jform\.on\(\'submit\', function\(\) \{\s*jform\.reset\(\);/', file_get_contents($root.'/view/htm/user_create.htm')) === 1);
ck('快速回复优先插入回复框前', str_contains($threadTpl, "var jnewpost = $('.postlist > .newpost');")
	&& str_contains($threadTpl, "else jli.appendTo('.postlist');"));
ck('HTML 过滤保留泰文文本', !str_contains(file_get_contents($root.'/xiunophp/xn_html_safe.func.php'), '\\p{Thai}'));
ck('远程图片工具按帖子内 URL 去重', str_contains($remoteSrc, '$done = array();')
	&& str_contains($remoteSrc, 'if(isset($done[$url])) continue;')
	&& str_contains($remoteSrc, '$done[$url] = TRUE;'));
$dbTpl = file_get_contents($root.'/install/view/htm/db.htm');
ck('安装模板脚本位于页脚之前且页脚结构闭合', strpos($dbTpl, '<script>') < strpos($dbTpl, 'footer.inc.htm')
	&& !str_contains(file_get_contents($root.'/install/view/htm/footer.inc.htm'), "</div></body>")
	&& str_contains(file_get_contents($root.'/install/view/htm/header.inc.htm'), "form_esc(\$conf['version'])"));
foreach(array('lang/zh-cn/bbs.php', 'lang/en-us/bbs.php', 'lang/zh-cn/bbs_admin.php', 'lang/en-us/bbs_admin.php') as $lf) {
	preg_match_all("/^\s*'([^']+)'\s*=>/m", file_get_contents($root.'/'.$lf), $lm);
	$dups = array_filter(array_count_values($lm[1]), function($n) { return $n > 1; });
	ck('语言包无重复键: '.$lf, empty($dups));
}
ck('中文移动主题文案正确且版块列表复用通用编辑键', str_contains(file_get_contents($root.'/lang/zh-cn/bbs.php'), "'move_thread' => '移动主题'")
	&& str_contains(file_get_contents($root.'/admin/view/htm/forum_list.htm'), "lang('edit')"));

// ---- 事务收尾、校验、路径解析与模型清单 ----
$postModelSrc = file_get_contents($root.'/model/post.func.php');
$pluginCompileSrc = file_get_contents($root.'/model/plugin_compile.func.php');
$forumAccessSrc = file_get_contents($root.'/model/forum_access.func.php');
$xiunophpMiscSrc = file_get_contents($root.'/xiunophp/misc.func.php');
$modelMiscSrc = file_get_contents($root.'/model/misc.func.php');
$uiSrc = file_get_contents($root.'/view/js/ui.js');
ck('事务收尾统一由 model_tx_rollback/model_tx_commit 封装', str_contains($modelMiscSrc, 'function model_tx_rollback($snapshot = NULL, $clear_attach = FALSE)')
	&& str_contains($modelMiscSrc, 'function model_tx_commit($snapshot = NULL, $clear_attach = FALSE)')
	&& substr_count($postModelSrc, 'model_tx_') >= 6
	&& substr_count($threadModelSrc, 'model_tx_') >= 4
	&& !preg_match('/db_rollback\(\);\s*runtime_restore\(\$snapshot\);\s*attach_cache_clear\(\);/', $postModelSrc.$threadModelSrc.$userModelSrc.$forumModel));
ck('帖子正文与格式校验收敛到 post_message_check', str_contains($postModelSrc, 'function post_message_check($message, $doctype)')
	&& str_contains($postModelSrc, 'xn_strlen((string)$message) > post_message_maxlen()')
	&& str_contains($postModelSrc, "((string)\$message === '')"));
ck('模板路径解析统一由 plugin_template_path 提供', substr_count($pluginCompileSrc, 'plugin_template_path(') >= 3
	&& !str_contains($pluginCompileSrc, '$file = APP_PATH.preg_replace'));
ck('版主权限判定不保留无失效静态缓存', !str_contains($forumAccessSrc, 'static $result = array();'));
ck('Base64 解码统一复用 base64_decode_file_data', str_contains($xiunophpMiscSrc, '$s = base64_decode_file_data(param($key, \'\'));')
	&& substr_count($xiunophpMiscSrc, "base64_decode(preg_replace('#\\s+#', '', \$data), TRUE)") === 1);
ck('前端库移除未调用的 blur/click 包装方法', !str_contains($uiSrc, '$.fn.blur =') && !str_contains($uiSrc, '$.fn.click ='));
$modelIncSrc = file_get_contents($root.'/model.inc.php');
preg_match_all("/include plugin_include\(APP_PATH\.'([^']+)'\);/", $modelIncSrc, $mInc);
$listPart = substr($modelIncSrc, 0, strpos($modelIncSrc, '$model_load_files = TRUE;'));
preg_match_all("/APP_PATH\.'([^']+)',/", $listPart, $mList);
ck('模型合并清单与静态包含语句一致', $mInc[1] === $mList[1] && count($mInc[1]) === 17);

// ---- 版主弹窗、批量删除与事务收尾 ----
$bbsSrc = file_get_contents($root.'/view/js/bbs.js');
$modScripts = array();
foreach(array('mod_close', 'mod_delete', 'mod_move', 'mod_top') as $mod) {
	$modScripts[$mod] = file_get_contents($root.'/view/htm/'.$mod.'.htm');
}
$modOk = str_contains($bbsSrc, 'xn.mod_submit = function(form, tidarr, args, collect)');
foreach($modScripts as $mod => $src) {
	$modOk = $modOk && substr_count($src, "xn.mod_submit('#{$mod}_form'") === 1
		&& !str_contains($src, '$.xpost(') && !str_contains($src, 'window.location.reload()');
}
ck('版主弹窗提交脚本统一收敛到 xn.mod_submit', $modOk);
$attachModelSrc = file_get_contents($root.'/model/attach.func.php');
$postModelSrc4 = file_get_contents($root.'/model/post.func.php');
ck('附件与帖子批量删除收敛为通用分批函数', str_contains($attachModelSrc, 'function attach_delete_batch($cond)')
	&& str_contains($attachModelSrc, 'function attach_delete_list($attachlist, &$unlink_paths = NULL)')
	&& str_contains($attachModelSrc, '$r = attach_delete_batch(array(\'pid\'=>$pid));')
	&& str_contains($attachModelSrc, '$r = attach_delete_batch(array(\'uid\'=>$uid));')
	&& str_contains($postModelSrc4, 'function post_delete_batch($cond, $orderby = array())')
	&& str_contains($postModelSrc4, '$r = post_delete_batch(array(\'tid\'=>$tid), array(\'pid\'=>1));')
	&& str_contains($postModelSrc4, '$r = post_delete_batch(array(\'uid\'=>$uid));'));
ck('附件磁盘文件延迟到事务提交后删除', ($fz_defer = strpos($attachModelSrc, 'model_unlink_defer($unlink_paths)')) !== FALSE
	&& str_contains(substr($attachModelSrc, $fz_defer, 200), 'model_tx_commit()')
	&& !str_contains($attachModelSrc, 'foreach($unlink_paths as $path)')
	&& str_contains(file_get_contents($root.'/model/misc.func.php'), 'function model_unlink_flush()')
	&& str_contains(file_get_contents($root.'/model/misc.func.php'), 'function model_unlink_discard('));
ck('事务收尾封装覆盖置顶与用户组模型', str_contains(file_get_contents($root.'/model/thread_top.func.php'), 'model_tx_commit()')
	&& str_contains(file_get_contents($root.'/model/group.func.php'), 'model_tx_rollback()')
	&& str_contains($attachModelSrc, 'model_tx_rollback(NULL, TRUE)'));

// ---- 帖路由校验、会话行与插件状态 ----
$routePostSrc = file_get_contents($root.'/route/post.php');
$postModelSrc5 = file_get_contents($root.'/model/post.func.php');
$sessModelSrc = file_get_contents($root.'/model/session.func.php');
$pluginModelSrc = file_get_contents($root.'/model/plugin.func.php');
ck('帖子路由主题与版块校验收敛到 post_route_thread', substr_count($routePostSrc, 'post_route_thread($tid, $gid)') === 3
	&& str_contains($postModelSrc5, 'function post_route_thread($tid, $gid)')
	&& !str_contains($routePostSrc, 'db_rollback();'));
ck('会话行构造统一由 sess_row 提供', str_contains($sessModelSrc, 'function sess_row($sid, $uid = 0, $fid = 0, $version = 0)')
	&& substr_count($sessModelSrc, 'sess_row(') === 3);
ck('插件状态写入统一由 plugin_state_set 封装', str_contains($pluginModelSrc, 'function plugin_state_set($dir, $replace)')
	&& substr_count($pluginModelSrc, 'return plugin_state_set(') === 4);
ck('表单尺寸样式限制合法单位', str_contains(file_get_contents($root.'/model/form.func.php'), "preg_match('#^-?\\d+(?:\\.\\d+)?(?:px|%|em|rem|vw|vh)?$#', \$val)"));
ck('Redis 删除返回值显式比较', str_contains(file_get_contents($root.'/xiunophp/cache_redis.class.php'), '$this->link->del($k) > 0;'));

// ---- 配置写入、图片处理与缓存失败路径 ----
$fileFuncSrc = file_get_contents($root.'/xiunophp/file.func.php');
$forumModelSrc = file_get_contents($root.'/model/forum.func.php');
$attachModelSrc6 = file_get_contents($root.'/model/attach.func.php');
$adminForumSrc6 = file_get_contents($root.'/admin/route/forum.php');
$myRouteSrc6 = file_get_contents($root.'/route/my.php');
$htmlSafeSrc6 = file_get_contents($root.'/xiunophp/xn_html_safe.func.php');
$httpFuncSrc6 = file_get_contents($root.'/xiunophp/http.func.php');
$adminFuncSrc6 = file_get_contents($root.'/admin/admin.func.php');
$cacheDbSrc6 = file_get_contents($root.'/xiunophp/cache_db.class.php');
ck('配置写入失败明确返回 FALSE', str_contains($fileFuncSrc, 'if($r !== strlen($s)) {')
	&& str_contains($fileFuncSrc, 'return FALSE;') && str_contains($fileFuncSrc, 'file_backup_restore($filepath);'));
ck('图片转 PNG 收敛为带透明通道的公共函数', substr_count($fileFuncSrc, 'function xn_image_to_png(') === 1
	&& str_contains($fileFuncSrc, 'imagesavealpha($img, TRUE);')
	&& substr_count($myRouteSrc6, 'xn_image_to_png($data)') === 1
	&& substr_count($adminForumSrc6, 'xn_image_to_png($data)') === 1
	&& !str_contains($myRouteSrc6, 'imagepng(') && !str_contains($adminForumSrc6, 'imagepng('));
ck('提交出口统一由 model_tx_commit 封装', str_contains($attachModelSrc6, 'model_tx_commit(NULL, TRUE)')
	&& str_contains($routePostSrc, 'model_tx_commit(NULL, TRUE)')
	&& str_contains($adminForumSrc6, 'model_tx_commit()')
	&& !str_contains($attachModelSrc6.$routePostSrc.$adminForumSrc6, 'db_commit()'));
ck('当天统计判定收敛到 forum_today_dec', str_contains($forumModelSrc, 'function forum_today_dec(')
	&& substr_count($postModelSrc, 'forum_today_dec(') === 1
	&& substr_count($threadModelSrc, 'forum_today_dec(') === 1);
ck('DOM 过滤与会话 CAS 改为具名前缀函数', str_contains($htmlSafeSrc6, 'function xn_html_safe_node(DOMNode $parent)')
	&& str_contains($sessModelSrc, 'function sess_write_cas(')
	&& !str_contains($htmlSafeSrc6, '$sanitize_children = function')
	&& !str_contains($sessModelSrc, '$sess_update = function'));
ck('令牌过期、请求重试与缓存失败路径收敛', str_contains($adminFuncSrc6, 'function admin_token_expire()')
	&& str_contains($httpFuncSrc6, 'if($retry) continue;')
	&& str_contains($cacheDbSrc6, 'public function fail()')
	// 5 处基础方法 + runtime 原子合并新增 3 处错误出口
	&& substr_count($cacheDbSrc6, 'return $this->fail();') === 8);

// ---- 表单错误处理、目录创建与样式白名单 ----
$formErrorTemplates = array('view/htm/post.htm', 'view/htm/user_create.htm', 'view/htm/user_login.htm',
	'view/htm/my_password.htm', 'admin/view/htm/other_cache.htm', 'admin/view/htm/setting_base.htm',
	'admin/view/htm/user_create.htm', 'admin/view/htm/user_update.htm');
$formErrorOk = TRUE;
foreach($formErrorTemplates as $tpl) {
	$tplSrc = file_get_contents($root.'/'.$tpl);
	$formErrorOk = $formErrorOk && str_contains($tplSrc, 'xn.form_error(jform, jsubmit, code, message);')
		&& !str_contains($tplSrc, 'xn.is_number(code)');
}
ck('表单错误分支收敛到 xn.form_error', $formErrorOk);
ck('递归建目录与键规范化收敛为公共函数',
	substr_count($fileFuncSrc, 'function xn_mkdir_force(') === 1
	&& str_contains($fileFuncSrc, 'xn_mkdir($dir, $mod, TRUE) || is_dir($dir)')
	&& substr_count($myRouteSrc6.$adminForumSrc6.$attachModelSrc6.file_get_contents($root.'/tool/save_remote_image.php'), 'xn_mkdir_force(') === 4
	&& substr_count($xiunophpMiscSrc, 'function xn_key_normalize(') === 1
	&& str_contains(file_get_contents($root.'/xiunophp/cache.func.php'), 'return $c->cachepre.xn_key_normalize($k);')
	&& str_contains(file_get_contents($root.'/model/kv.func.php'), 'return xn_key_normalize($k);'));
ck('CSS 背景图 URL 白名单拒绝分隔符', str_contains($htmlSafeSrc6, '<>();]+\)$#i'));

// ---- 数据库/缓存实例入口与后台权限字段 ----
$dbFuncSrc8 = file_get_contents($root.'/xiunophp/db.func.php');
$cacheFuncSrc8 = file_get_contents($root.'/xiunophp/cache.func.php');
$adminGroupSrc8 = file_get_contents($root.'/admin/route/group.php');
$threadTplSrc8 = file_get_contents($root.'/view/htm/thread.htm');
ck('数据库与缓存实例解析统一入口', substr_count($dbFuncSrc8, 'function db_instance($d = NULL)') === 1
	&& substr_count($dbFuncSrc8, '$d = db_instance($d);') === 17
	&& substr_count($cacheFuncSrc8, 'function cache_instance($c = NULL)') === 1
	&& substr_count($cacheFuncSrc8, '$c = cache_instance($c);') === 5
	&& !str_contains($dbFuncSrc8, '$d = $d ?:') && !str_contains($cacheFuncSrc8, '$c = $c ?:'));
ck('后台权限字段清单渲染与提交共用',
	str_contains($adminGroupSrc8, '$modperms = array(')
	&& str_contains($adminGroupSrc8, 'foreach($modperms as $perm) $input[$perm] = form_checkbox($perm, $_group[$perm]);')
	&& str_contains($adminGroupSrc8, 'foreach($modperms as $perm) $arr[$perm] = param($perm, 0) ? 1 : 0;')
	&& str_contains($adminForumSrc, "foreach(\$perms as \$perm) \$access[\$perm] = array_value(\$input[\$perm], \$_gid, 0) ? 1 : 0;"));
ck('快速回复错误分支统一由 xn.form_error 处理',
	!str_contains($threadTplSrc8, 'xn.is_number(code)')
	&& str_contains($threadTplSrc8, 'xn.form_error(jform, jsubmit, code, message);'));

// ---- URL 参数、用户缓存与错误重试 ----
$httpFuncSrc9 = file_get_contents($root.'/xiunophp/http.func.php');
$dbSqliteSrc9 = file_get_contents($root.'/xiunophp/db_pdo_sqlite.class.php');
$cacheFuncSrc9 = file_get_contents($root.'/xiunophp/cache.func.php');
$userModelSrc9 = file_get_contents($root.'/model/user.func.php');
$xiunophpMiscSrc9 = file_get_contents($root.'/xiunophp/misc.func.php');
ck('路径式 URL 查询串数字键不重排位置参数', str_contains($httpFuncSrc9, '$get = $get + $params;')
	&& !str_contains($httpFuncSrc9, 'array_merge($get, array($last), $params)'));
ck('用户缓存命中的空记录回退游客对象', str_contains($userModelSrc9, '$g_static_users[$uid] = $r ? $r : user_guest();'));
ck('瞬时错误重试与缓存错误日志统一入口', substr_count($dbSqliteSrc9, 'retry_transient($e, $attempt)') === 3
	&& str_contains($dbSqliteSrc9, 'private function retry_transient(PDOException $e, &$attempt)')
	&& str_contains($cacheFuncSrc9, 'function cache_error_log($errstr)')
	&& str_contains($cacheRedis, 'cache_error_log($this->errstr);')
	&& str_contains(file_get_contents($root.'/xiunophp/cache_memcached.class.php'), 'cache_error_log($this->errstr);')
	&& str_contains($xiunophpMiscSrc9, "\$seconds = (int)(isset(\$_SERVER['time']) ? \$_SERVER['time'] : time()) - (int)\$timestamp;"));

// ---- 正文上限、图片尺寸与前端状态机 ----
$xiunoJsSrc10 = file_get_contents($root.'/view/js/xiuno.js');
$uiJsSrc10 = file_get_contents($root.'/view/js/ui.js');
ck('正文上限与图片默认尺寸单一来源', substr_count($postModelSrc, '2028000') === 1
	&& str_contains($postModelSrc, 'function post_message_maxlen()')
	&& str_contains($postModelSrc, "xn_substr(\$arr['message'], 0, post_message_maxlen())")
	&& substr_count($xiunoJsSrc10, 'xn.options.max_width') === 2
	&& substr_count($xiunoJsSrc10, 'xn.options.max_height') === 2
	&& !str_contains($xiunoJsSrc10, 'options.width || 2560'));
ck('前端状态机与下拉关闭收敛', str_contains($uiJsSrc10, 'function closeDropdowns()')
	&& substr_count($uiJsSrc10, 'closeDropdowns();') === 2
	&& str_contains($uiJsSrc10, 'var ok = xhr.status >= 200 && xhr.status < 300;')
	&& str_contains($uiJsSrc10, "finish(ok ? 0 : -1, ok ? 'success' : 'error');")
	&& substr_count($uiJsSrc10, 'xn.eval_script(r.script_sections, eval_args);') === 2);

// ---- 前端尺寸计算与类名工具 ----
$uiJsSrc11 = file_get_contents($root.'/view/js/ui.js');
ck('尺寸计算按方向扣除内边距与边框', str_contains($uiJsSrc11, "var side1 = dimension === 'width' ? 'Left' : 'Top';")
	&& str_contains($uiJsSrc11, "var side2 = dimension === 'width' ? 'Right' : 'Bottom';")
	&& str_contains($uiJsSrc11, "st['padding' + side1]")
	&& !str_contains($uiJsSrc11, 'st.paddingLeft || 0') && !str_contains($uiJsSrc11, 'st.borderLeftWidth || 0'));
ck('类名增删收敛为单一遍历函数', str_contains($uiJsSrc11, 'function eachClassName(collection, names, add)')
	&& str_contains($uiJsSrc11, 'return eachClassName(this, names, true);')
	&& str_contains($uiJsSrc11, 'return eachClassName(this, names, false);'));

// ---- 前端集合筛选与事件取消 ----
$uiJsSrc12 = file_get_contents($root.'/view/js/ui.js');
ck('集合筛选与事件取消收敛为单一入口', str_contains($uiJsSrc12, 'function filterCollection(collection, fn, invert)')
	&& str_contains($uiJsSrc12, 'return filterCollection(this, fn, false);')
	&& str_contains($uiJsSrc12, 'return filterCollection(this, fn, true);')
	&& str_contains($uiJsSrc12, 'function cancelEvent(e)')
	&& substr_count($uiJsSrc12, 'cancelEvent(e);') === 2
	&& str_contains($uiJsSrc12, "if(el.tagName === 'SELECT' && el.multiple)"));

// ---- 按钮复位与样式校验 ----
ck('按钮复位不误清空未记录默认文案且校验样式一次清理',
	str_contains(file_get_contents($root.'/view/js/ui.js'), 'if(default_text !== null && default_text !== undefined) jthis.text(default_text);')
	&& str_contains(file_get_contents($root.'/view/js/ui.js'), "jform.find('.is-invalid, .has-danger, .form-control-danger').removeClass('is-invalid has-danger form-control-danger');"));

// ---- 后台主题开关分支与调试输出 ----
ck('后台主题开关分支合并且调试输出无空语句',
	str_contains(file_get_contents($root.'/admin/route/thread.php'), "thread_update(\$tid, array('closed'=>\$op == 'close' ? 1 : 0))")
	&& !str_contains(file_get_contents($root.'/xiunophp/misc.func.php'), "\$s .= '';"));

// ---- 测试辅助函数 ----
$bootstrapSrc = file_get_contents($root.'/test/bootstrap.php');
$e2eSrc = file_get_contents($root.'/test/http_e2e_test.php');
$stressSrc = file_get_contents($root.'/test/stress_test.php');
ck('测试辅助函数目录复制与 Token 提取单一来源',
	str_contains($bootstrapSrc, 'function test_copy_tree(')
	&& str_contains($bootstrapSrc, 'function test_csrf_token(')
	&& str_contains($e2eSrc, 'test_copy_tree(') && str_contains($stressSrc, 'test_copy_tree(')
	&& str_contains($e2eSrc, 'test_csrf_token(') && str_contains($stressSrc, 'test_csrf_token(')
	&& !str_contains($e2eSrc.$stressSrc, 'function test_copy_tree(')
	&& !str_contains($e2eSrc.$stressSrc, 'function test_csrf_token('));

// ---- 文件读取重试 ----
ck('文件重试读取末次失败不再空等',
	str_contains(file_get_contents($root.'/xiunophp/file.func.php'), "\$times > 0 AND usleep(100000);"));

// ---- 安装消息模板数组消息处理 ----
ck('安装消息模板与前后台一致处理数组消息',
	str_contains(file_get_contents($root.'/install/view/htm/message.htm'), 'is_array($message) ? form_esc(print_r($message, 1)) : $message;')
	&& str_contains(file_get_contents($root.'/admin/view/htm/message.htm'), 'is_array($message) ? form_esc(print_r($message, 1)) : $message;'));

// ---- 会话安全：改密后失效其他会话 ----
$myRouteSec = file_get_contents($root.'/route/my.php');
$adminUserRouteSec = file_get_contents($root.'/admin/route/user.php');
$resetpwSrcSec = file_get_contents($root.'/tool/resetpw.php');
ck('改密/重置密码后失效该用户其他会话', str_contains($sessModelSrc, 'function sess_delete_by_uid($uid, $keep_sid = \'\')')
	&& str_contains($sessModelSrc, "\$cond['sid'] = array('<>'=>\$keep_sid);")
	&& str_contains($myRouteSec, 'sess_delete_by_uid($uid);')
	&& strpos($myRouteSec, 'sess_delete_by_uid($uid);') < strpos($myRouteSec, 'user_token_set($uid);')
	&& str_contains($adminUserRouteSec, "isset(\$update['password']) AND sess_delete_by_uid(\$_uid);")
	&& str_contains($resetpwSrcSec, "sess_delete_by_uid(\$user['uid']);"));

// ---- 性能：多版块索引、写路径与预取 ----
$threadModelPerf = file_get_contents($root.'/model/thread.func.php');
$dbSqlitePerf = file_get_contents($root.'/xiunophp/db_pdo_sqlite.class.php');
$dbFuncPerf = file_get_contents($root.'/xiunophp/db.func.php');
$mythreadModelPerf = file_get_contents($root.'/model/mythread.func.php');
$paginationSrc = file_get_contents($root.'/xiunophp/misc.func.php');
ck('多版块列表避免 IN 临时排序并支持深尾页反向', str_contains($dbSqlitePerf, "\$from .= ' INDEXED BY '.db_ident(\$index);")
	&& str_contains($dbFuncPerf, "function db_find(\$table, \$cond = array(), \$orderby = array(), \$page = 1, \$pagesize = 10, \$key = '', \$col = array(), \$d = NULL, \$index = '', \$offset = NULL)")
	&& str_contains($threadModelPerf, 'function thread_find_fids_index($fids, $order, $offset, $pagesize)')
	&& str_contains($threadModelPerf, "\$db->tablepre.'thread_lastpid'")
	&& str_contains($paginationSrc, 'function xn_page_bounds($total, $page, $pagesize)')
	&& str_contains($paginationSrc, '$reverse = $page > 100 && $page > $totalpage / 2;')
	&& str_contains($paginationSrc, '$offset = $total - $page * $pagesize;')
	&& str_contains($threadModelPerf, '$qs[\'reverse\'] AND $threadlist = array_reverse($threadlist, TRUE);'));
ck('发主题跳过新主题我的主题查重', str_contains($threadModelPerf, 'mythread_create($uid, $tid, FALSE)')
	&& str_contains($mythreadModelPerf, 'function mythread_create($uid, $tid, $check = TRUE)'));

// ---- 性能：游标分页与写路径 RETURNING ----
$dbSqliteCursor = file_get_contents($root.'/xiunophp/db_pdo_sqlite.class.php');
$userModelCursor = file_get_contents($root.'/model/user.func.php');
$indexRouteCursor = file_get_contents($root.'/route/index.php');
$forumRouteCursor = file_get_contents($root.'/route/forum.php');
$paginationSrc = file_get_contents($root.'/xiunophp/misc.func.php');
ck('列表相邻页走游标键集查询', str_contains($threadModelPerf, "function thread_find_cursor(\$cond, \$order, \$cursor, \$pagesize, \$dir = 'next', \$index = '')")
	&& str_contains($threadModelPerf, 'function thread_list_cursor($threadlist, $field, $last = TRUE)')
	&& str_contains($threadModelPerf, "\$cond[\$order] = array(\$prev ? '>' : '<' => \$cursor);")
	&& str_contains($paginationSrc, "function pagination(\$url, \$totalnum, \$page, \$pagesize = 20, \$prev_url = '', \$next_url = '')")
	&& str_contains($indexRouteCursor, "thread_find_by_fids(\$fids, 1, \$pagesize + 1, \$order, \$cursor > 0 ? \$cursor : NULL, \$dir)")
	&& str_contains($forumRouteCursor, "thread_find_by_fid(\$fid, 1, \$pagesize + 1, \$orderby, FALSE, \$cursor > 0 ? \$cursor : NULL, \$dir)"));

// ---- 性能：纯游标分页、引用预取与键集翻页 ----
$cacheDbCursor = file_get_contents($root.'/xiunophp/cache_db.class.php');
$cacheRedisCursor = file_get_contents($root.'/xiunophp/cache_redis.class.php');
$cacheMemCursor = file_get_contents($root.'/xiunophp/cache_memcached.class.php');
$indexIncCursor = file_get_contents($root.'/index.inc.php');
$postModelCursor = file_get_contents($root.'/model/post.func.php');
$threadRouteCursor = file_get_contents($root.'/route/thread.php');
ck('主题列表改纯游标分页，多取一条判定边界', str_contains($paginationSrc, 'function pagination_cursor($prev_url = \'\', $next_url = \'\')')
	&& str_contains($indexRouteCursor, '$has_more = count($threadlist) > $pagesize;')
	&& str_contains($indexRouteCursor, '$has_more AND $threadlist = thread_cursor_trim($threadlist, $pagesize, $dir);')
	&& str_contains($forumRouteCursor, '$has_more = count($threadlist) > $pagesize;')
	&& str_contains($forumRouteCursor, '$has_more AND $threadlist = thread_cursor_trim($threadlist, $pagesize, $dir);')
	&& str_contains($threadModelPerf, 'function thread_cursor_trim($threadlist, $pagesize, $dir)')
	&& str_contains($indexRouteCursor, 'pagination_cursor($prev_url, $next_url)')
	&& str_contains($forumRouteCursor, 'pagination_cursor($prev_url, $next_url)')
	&& !str_contains($threadModelPerf, 'function thread_cursor_exists(')
	&& !str_contains($indexRouteCursor, 'pagination(url(') && !str_contains($forumRouteCursor, 'pagination(url('));
ck('列表游标翻页锚点计算收敛到 thread_cursor_page', str_contains($threadModelPerf, 'function thread_cursor_page($threadlist, $order, $cursor, $dir, $has_more)')
	&& substr_count($indexRouteCursor, 'thread_cursor_page(') === 1 && substr_count($forumRouteCursor, 'thread_cursor_page(') === 1
	&& !str_contains($indexRouteCursor, 'thread_list_cursor(') && !str_contains($forumRouteCursor, 'thread_list_cursor('));
ck('回帖列表改纯游标分页并保留楼层号参数', str_contains($postModelCursor, 'function post_find_page($tid, $pagesize, $cursor = 0, $dir = \'next\', $page = 1, $extra_uids = array())')
	&& str_contains($postModelCursor, 'function post_format_page(&$postlist, $page, $pagesize, $extra_uids = array())')
	&& !str_contains($postModelCursor, 'function post_find_by_tid(')
	&& str_contains($threadRouteCursor, 'list($postlist, $has_more) = post_find_page($tid, $pagesize, $cursor, $dir, $page, array($thread[\'uid\'], $thread[\'lastuid\']));')
	&& str_contains($threadRouteCursor, "'page'=>max(1, \$page - 1)")
	&& str_contains($threadRouteCursor, "'page'=>\$page + 1")
	&& !str_contains($threadRouteCursor, 'pagination(url("thread-'));
ck('引用块渲染批量预取被引用帖', str_contains($postModelCursor, 'function post_raw_prefetch($pids)')
	&& str_contains($postModelCursor, 'function post_raw_read($pid)')
	&& str_contains($postModelCursor, 'post_raw_prefetch($quotepids);')
	&& str_contains($postModelCursor, "post_quote(\$post['quotepid'])"));
ck('用户批量预取非 db 缓存走一次多键读取', str_contains(file_get_contents($root.'/model/user.func.php'), "foreach(array_chunk(\$keys, 500) as \$chunk) cache_prefetch(\$chunk);"));
ck('主题页作者并入回帖用户批量预取', str_contains($threadModelPerf, 'function thread_read_cache_raw($tid)')
	&& str_contains($threadModelPerf, 'function thread_format_cache(&$thread)')
	&& str_contains($threadRouteCursor, '$thread = thread_read_cache_raw($tid);')
	&& str_contains($threadRouteCursor, 'thread_format_cache($thread);'));
ck('请求级缓存批量预取并统一三驱动批量读取', str_contains($cacheFuncSrc8, 'function cache_prefetch($keys, $c = NULL)')
	&& str_contains($cacheFuncSrc8, 'if(array_key_exists($key, $g_cache_prefetch)) return $g_cache_prefetch[$key];')
	&& str_contains($cacheDbCursor, 'public function get_multi(array $keys)')
	&& str_contains($cacheRedisCursor, 'public function get_multi(array $keys)')
	&& str_contains($cacheMemCursor, 'public function get_multi(array $keys)')
	&& str_contains($indexIncCursor, "cache_prefetch(array('grouplist', 'forumlist', 'runtime', 'thread_top_map'));"));
ck('置顶列表缓存与主题作者批量预取', str_contains(file_get_contents($root.'/model/thread_top.func.php'), '$map = cache_get(\'thread_top_map\');')
	&& str_contains(file_get_contents($root.'/model/thread_top.func.php'), "cache_set('thread_top_map', \$map, 60);")
	&& str_contains(file_get_contents($root.'/model/thread_top.func.php'), 'thread_top_cache_delete();')
	&& str_contains(file_get_contents($root.'/model/thread.func.php'), 'user_read_cache_multi(array($thread[\'uid\'], $thread[\'lastuid\']));'));
ck('路由消除重复用户与无引用帖查询', !str_contains(file_get_contents($root.'/route/my.php'), 'user_read($uid)')
	&& str_contains(file_get_contents($root.'/route/user.php'), '$_user = user_read_cache($_uid);')
	&& substr_count(file_get_contents($root.'/route/user.php'), "empty(\$_user['uid']) AND message(-1, lang('user_not_exists'));") === 2
	&& str_contains(file_get_contents($root.'/route/post.php'), '$quotepost = $quotepid > 0 ? post__read($quotepid) : NULL;'));
ck('帖子列表附件批量预取消除逐楼查询', str_contains(file_get_contents($root.'/model/attach.func.php'), 'function attach_prefetch_by_pids($pids)')
	&& str_contains(file_get_contents($root.'/model/attach.func.php'), "attach__find(array('pid'=>\$chunk), array(), 1, 100000)")
	&& str_contains(file_get_contents($root.'/model/post.func.php'), 'attach_prefetch_by_pids($filepids)'));
ck('用户计数更新经 RETURNING 取回并复用分组判定', str_contains($dbSqliteCursor, 'public function exec_fetch($sql, array $params)')
	&& str_contains($dbSqliteCursor, 'public function supports_returning()')
	&& str_contains($dbFuncPerf, 'function db_update_fetch($table, $cond, $update, $cols = array(), $d = NULL)')
	&& str_contains($dbFuncPerf, 'RETURNING $sqlcols')
	&& str_contains($userModelCursor, 'function user__update($uid, $update, $fetch = FALSE)')
	&& str_contains($userModelCursor, 'function user_update_group($uid, $user = FALSE)')
	&& str_contains(file_get_contents($root.'/model/post.func.php'), "user__update(\$uid, array('posts+'=>1), TRUE)")
	&& str_contains(file_get_contents($root.'/model/thread.func.php'), "user__update(\$uid, array('threads+'=>1), TRUE)"));

// ---- 性能：原始行读取与缓存原地合并 ----
$dbFuncCursor2 = file_get_contents($root.'/xiunophp/db.func.php');
$attachRouteCursor2 = file_get_contents($root.'/route/attach.php');
ck('路由只读原始主题行减少无谓格式化', str_contains(file_get_contents($root.'/model/post.func.php'), '$thread = thread_read_cache_raw($tid);')
	&& substr_count($attachRouteCursor2, 'thread__read(') === 2
	&& !str_contains($attachRouteCursor2, 'thread_read('));
ck('更新成功时原地同步请求级缓存', str_contains($dbFuncCursor2, 'function db_update_apply(&$row, $update)')
	&& str_contains($threadModelPerf, 'db_update_apply($g_thread_cache[$tid], $arr);')
	&& str_contains(file_get_contents($root.'/model/user.func.php'), 'db_update_apply($g_static_users[$uid], $update);'));

$dbSqliteDeep = file_get_contents($root.'/xiunophp/db_pdo_sqlite.class.php');
ck('深偏移查询走延迟关联，避免跳过行逐行回表', str_contains($dbSqliteDeep, 'static $pkmap = array(\'thread\'=>\'tid\', \'post\'=>\'pid\'')
	&& str_contains($dbSqliteDeep, 'if($offset >= 1000 && !$col && $key !== \'\' && $key === $pk && $orderby !== \'\')')
	&& str_contains($dbSqliteDeep, 'JOIN (SELECT \'.$keycol.\' FROM \'.$subfrom." $cond$orderby LIMIT $offset,$pagesize) x ON t.$keycol = x.$keycol"')
	&& str_contains($dbSqliteDeep, "\$subfrom = \$table_sql.(\$index !== '' ? ' INDEXED BY '.db_ident(\$index) : '');")
	&& str_contains(file_get_contents($root.'/xiunophp/db.func.php'), 'function db_orderby_to_sqladd($orderby, $prefix = \'\')'));

$stressSrcNew = file_get_contents($root.'/test/stress_test.php');
ck('压测造数使用可配置字数的随机多语言长文正文', str_contains($stressSrcNew, "'msgmin' => 500")
	&& str_contains($stressSrcNew, "'msgmax' => 5000")
	&& str_contains($stressSrcNew, 'function stress_lexicon(): array')
	&& str_contains($stressSrcNew, "'ja' => array(") && str_contains($stressSrcNew, "'ko' => array(")
	&& str_contains($stressSrcNew, "'fr' => array(") && str_contains($stressSrcNew, "'ru' => array(")
	&& str_contains($stressSrcNew, 'function stress_pick_language(): string')
	&& str_contains($stressSrcNew, 'function stress_random_message(array $pools, int $min, int $max): string')
	&& str_contains($stressSrcNew, 'stress_random_message($pools, $msgmin, $msgmax)')
	&& substr_count($stressSrcNew, 'stress_random_message(') >= 4
	&& str_contains($stressSrcNew, '$writeMessages[abs($i) % $wmCount]'));

test_finish();
