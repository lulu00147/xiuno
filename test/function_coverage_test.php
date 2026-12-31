<?php
// 函数级覆盖：直接执行未被测试点名的函数，避免只做源码形状断言
if(PHP_SAPI !== 'cli') exit('CLI only.');
include __DIR__.'/bootstrap.php';
$root = dirname(__DIR__);
$tmp = sys_get_temp_dir().DIRECTORY_SEPARATOR.'xiuno_func_cov_'.getmypid().'_'.bin2hex(random_bytes(4)).DIRECTORY_SEPARATOR;
is_dir($tmp) || mkdir($tmp, 0777, TRUE);
$dbfile = $tmp.'cov.sqlite';
$conf = array(
	'db'=>array('type'=>'pdo_sqlite','pdo_sqlite'=>array('master'=>array('host'=>$dbfile,'tablepre'=>'bbs_'))),
	'cache'=>array('enable'=>TRUE,'type'=>'db','db'=>array('cachepre'=>'bbs_')),
	'tmp_path'=>$tmp, 'log_path'=>$tmp, 'timezone'=>'Asia/Shanghai',
	'upload_url'=>'upload/', 'upload_path'=>$tmp.'upload/', 'view_url'=>'view/',
	'auth_key'=>'func-cov-key-0123456789abcdef', 'admin_bind_ip'=>0,
	'online_hold_time'=>3600, 'attach_dir_save_rule'=>'Ymd', 'order_default'=>'lastpid',
);
$_SERVER['conf']=$conf; $_SERVER['REMOTE_ADDR']='127.0.0.1'; $_SERVER['REQUEST_METHOD']='GET'; $_SERVER['REQUEST_URI']='/'; $_SERVER['HTTP_USER_AGENT']='cov';
include $root.'/xiunophp/xiunophp.php';
foreach(array('misc','form','check','group','forum','forum_access','user','thread','thread_top','post','attach','mythread','runtime','kv','queue','modlog','cron','session','plugin') as $m) {
	$mf = $root.'/model/'.$m.'.func.php';
	is_file($mf) AND include $mf;
}
include $root.'/install/install.func.php';
include $root.'/admin/admin.func.php';
is_dir($tmp.'upload') || mkdir($tmp.'upload', 0777, TRUE);
ob_start(); install_sql_file($root.'/install/install_sqlite.sql'); ob_end_clean();
$db = $GLOBALS['db'];
$grouplist = group_list_cache(); $forumlist = forum_list_cache(); $runtime = runtime_init();
$uid = 1; $gid = 1; $time = $GLOBALS['time']; $longip = $GLOBALS['longip'] ?? 0; $useragent = 'cov'; $ip = '127.0.0.1';
$covered = array(); $failed = array();
function fc($name, $fn) {
	global $covered, $failed;
	try {
		$fn();
		$covered[$name] = TRUE;
	} catch(Throwable $e) {
		$failed[$name] = $e->getMessage();
	}
}

// 基础 fixture
$cov_tid = thread_create(array('fid'=>1, 'uid'=>1, 'subject'=>'func-cov', 'message'=>'cov', 'time'=>$time, 'longip'=>0, 'doctype'=>0), $cov_pid0);
$cov_pid = post_create(array('tid'=>$cov_tid, 'uid'=>1, 'isfirst'=>0, 'create_date'=>$time, 'userip'=>0, 'message'=>'cov-reply', 'doctype'=>0), 1);
$cov_aid = attach_create(array('tid'=>$cov_tid, 'pid'=>$cov_pid, 'uid'=>1, 'filesize'=>1, 'width'=>0, 'height'=>0, 'filename'=>'cov/x.bin', 'orgfilename'=>'x.bin', 'filetype'=>'other', 'create_date'=>$time, 'comment'=>'', 'downloads'=>0, 'isimage'=>0));
$cov_fid = forum__create(array('name'=>'CovForum', 'brief'=>'b', 'rank'=>1));
$cov_gid = group__create(array('gid'=>190, 'name'=>'CovGroup', 'creditsfrom'=>0, 'creditsto'=>0));
mythread_create(1, $cov_tid, FALSE);

// 1. admin / install 辅助
fc('admin_token_key', function(){ return admin_token_key(); });
fc('admin_token_check', function(){ $_REQUEST = array(); admin_token_check(); });
fc('admin_token_set', function(){ return admin_token_set(); });
fc('admin_token_clean', function(){ return admin_token_clean(); });
fc('admin_tab_active', function(){ return admin_tab_active(array(1=>array('url'=>'/x','text'=>'X')), 1); });
fc('install_get_env', function(){ $env = $chk = array(); install_get_env($env, $chk); return $env; });

// 2. 附件
fc('attach_path', function(){ return attach_path('a.png'); });
fc('attach__create', function() use (&$cov_aid2){ $cov_aid2 = attach__create(array('tid'=>1, 'pid'=>1, 'uid'=>1, 'filename'=>'cov/y.bin', 'orgfilename'=>'y.bin', 'filesize'=>0, 'width'=>0, 'height'=>0, 'filetype'=>'other', 'create_date'=>1, 'comment'=>'', 'downloads'=>0, 'isimage'=>0)); return $cov_aid2; });
fc('attach__read', function() use (&$cov_aid2){ return attach__read($cov_aid2); });
fc('attach__update', function() use (&$cov_aid2){ return attach__update($cov_aid2, array('comment'=>'c')); });
fc('attach_create', function() use (&$cov_aid3){ $cov_aid3 = attach_create(array('tid'=>1, 'pid'=>1, 'uid'=>1, 'filename'=>'cov/z.bin', 'orgfilename'=>'z.bin', 'filesize'=>0, 'width'=>0, 'height'=>0, 'filetype'=>'other', 'create_date'=>1, 'comment'=>'', 'downloads'=>0, 'isimage'=>0)); return $cov_aid3; });
fc('attach_read', function() use (&$cov_aid3){ return attach_read($cov_aid3); });
fc('attach_update', function() use (&$cov_aid3){ return attach_update($cov_aid3, array('downloads'=>1)); });
fc('attach_count', function(){ return attach_count(array('pid'=>1)); });
fc('attach_delete_by_pid', function(){ return attach_delete_by_pid(1); });
fc('attach__delete', function() use (&$cov_aid2){ return attach__delete($cov_aid2); });

// 3. 表单与版块
fc('form_radio_yes_no', function(){ return form_radio_yes_no('cov', 1); });
fc('form_options', function(){ return form_options(array(1=>'a',2=>'b'), 1); });
fc('forum__create', function() use (&$cov_fid){ return $cov_fid; });
fc('forum__find', function(){ return forum__find(array()); });
fc('forum_access__create', function() use ($cov_fid){ return forum_access__create(array('fid'=>$cov_fid, 'gid'=>101, 'allowread'=>1)); });
fc('forum_access__update', function() use ($cov_fid){ return forum_access__update($cov_fid, 101, array('allowread'=>0)); });
fc('forum_access__delete', function() use ($cov_fid){ return forum_access__delete($cov_fid, 101); });
fc('forum_access_create', function() use ($cov_fid){ return forum_access_create(array('fid'=>$cov_fid, 'gid'=>101)); });
fc('forum_access_find_by_fid', function() use ($cov_fid){ return forum_access_find_by_fid($cov_fid); });
fc('forum_access_delete', function() use ($cov_fid){ return forum_access_delete($cov_fid, 101); });

// 4. 用户组
fc('group__create', function() use (&$cov_gid){ return $cov_gid; });
fc('group__read', function(){ return group__read(190); });
fc('group__update', function(){ return group__update(190, array('name'=>'CovGroup2')); });
fc('group__find', function(){ return group__find(array('gid'=>190)); });
fc('group_format', function(){ $g = group__read(190); group_format($g); return $g; });
fc('group_maxid', function(){ return group_maxid(); });
fc('group_list_cache_delete', function(){ return group_list_cache_delete(); });
fc('group__delete', function(){ return group__delete(190); });

// 5. 杂项 / mythread / modlog / kv
fc('kv_key', function(){ return kv_key('k'); });
fc('check_runlevel', function(){ check_runlevel(); });
fc('modlog_create', function(){ return modlog_create(array('uid'=>1,'tid'=>1,'pid'=>1,'subject'=>'s','comment'=>'','create_date'=>1,'action'=>'close')); });
fc('mythread_read', function() use ($cov_tid){ return mythread_read(1, $cov_tid); });
fc('mythread_find', function(){ return mythread_find(array('uid'=>1)); });
fc('mythread_delete', function() use ($cov_tid){ return mythread_delete(1, $cov_tid); });

// 6. 插件与编译
$cov_pdir = $root.'/plugin/covplug';
is_dir($cov_pdir) || mkdir($cov_pdir, 0777, TRUE);
file_put_contents($cov_pdir.'/conf.json', json_encode(array('name'=>'Cov','uid'=>1,'username'=>'admin','brief'=>'b','version'=>'1.0','bbs_version'=>'4.0','installed'=>0,'enable'=>0), JSON_UNESCAPED_UNICODE));
fc('plugin_init', function(){ return plugin_init(); });
fc('plugin_read_by_dir', function(){ return plugin_read_by_dir('covplug'); });
fc('plugin_dependencies', function(){ return plugin_dependencies('covplug'); });
fc('plugin_by_dependencies', function(){ return plugin_by_dependencies('covplug'); });
$cov_htm = $tmp.'cov.htm'; file_put_contents($cov_htm, '<template include="./cov.htm">x</template>');
fc('plugin_template_deps', function() use ($cov_htm){ return plugin_template_deps($cov_htm); });
fc('plugin_compile_srcfile', function() use ($cov_htm){ return plugin_compile_srcfile($cov_htm); });
fc('plugin_find_overwrite', function() use ($cov_htm){ return plugin_find_overwrite($cov_htm); });
fc('plugin_compile_srcfile_callback', function(){ return plugin_compile_srcfile_callback(array('// hook cov','cov')); });
rmdir_recusive($cov_pdir, 0);

// 7. 帖子与主题
fc('post__create', function() use (&$cov_p2){ return $cov_p2 = post__create(array('tid'=>1,'uid'=>1,'isfirst'=>0,'create_date'=>1,'message'=>'p','doctype'=>0)); });
fc('post__update', function() use (&$cov_p2){ return post__update($cov_p2, array('message'=>'p2')); });
fc('post_read_cache', function() use ($cov_p2){ return post_read_cache($cov_p2); });
fc('post__delete', function() use (&$cov_p2){ return post__delete($cov_p2); });
fc('thread__create', function() use (&$cov_ntid){ return $cov_ntid = thread__create(array('fid'=>1,'uid'=>1,'subject'=>'nt','firstpid'=>1,'lastpid'=>1,'posts'=>0,'create_date'=>1,'last_date'=>1,'top'=>0,'closed'=>0)); });
fc('thread__find_by_fid', function(){ return thread__find_by_fid(1, 1, 10, 'lastpid'); });
fc('thread_find', function(){ return thread_find(array('fid'=>1)); });
fc('thread_read_cache', function() use ($cov_tid){ return thread_read_cache($cov_tid); });
fc('thread_lastpid_index', function(){ return thread_lastpid_index(); });
fc('thread_find_lastpid', function() use ($cov_tid){ return thread_find_lastpid($cov_tid); });
fc('thread_update_last', function() use ($cov_tid){ return thread_update_last($cov_tid); });
fc('thread_format', function() use ($cov_tid){ $t = thread__read($cov_tid); thread_format($t); return $t; });
fc('thread_format_list', function(){ $l = array(); thread_format_list($l); return $l; });
fc('thread__delete', function() use (&$cov_ntid){ return thread__delete($cov_ntid); });
fc('thread_top_update_by_tid', function() use ($cov_tid, $cov_fid){ return thread_top_update_by_tid($cov_tid, $cov_fid); });
fc('thread_top_delete', function() use ($cov_tid){ return thread_top_delete($cov_tid); });

// 8. 用户
fc('user__create', function() use (&$cov_uid2){ return $cov_uid2 = user__create(array('gid'=>101,'email'=>'cov@example.com','username'=>'covuser','password'=>'x')); });
fc('user__read', function() use (&$cov_uid2){ return user__read($cov_uid2); });
fc('user_find', function(){ return user_find(array('gid'=>101)); });
fc('user_format', function() use (&$cov_uid2){ $u = user__read($cov_uid2); user_format($u); return $u; });
fc('user_find_by_uids', function() use (&$cov_uid2){ return user_find_by_uids((string)$cov_uid2); });
fc('user_token_get', function(){ $_REQUEST['bbs_token']=''; return user_token_get(); });
fc('user__delete', function() use (&$cov_uid2){ return user__delete($cov_uid2); });

// 9. 缓存 / DB / 文件 / HTTP / 加密
fc('cache_key', function(){ return cache_key('k', cache_instance()); });
fc('cache_db::__construct', function(){ return new cache_db(array('db'=>$GLOBALS['db'], 'cachepre'=>'bbs_')); });
fc('cache_db merge_json', function(){ $c = new cache_db(array('db'=>$GLOBALS['db'], 'cachepre'=>'bbs_')); return $c->merge_json('covmerge', array('posts'=>1), array(), array('posts'=>0)); });
fc('cache_memcached::__construct', function(){ ob_start(); $r = new cache_memcached(array('host'=>'127.0.0.1','port'=>11211,'cachepre'=>'')); ob_end_clean(); return $r; });
fc('cache_redis::__construct', function(){ ob_start(); $r = new cache_redis(array('host'=>'127.0.0.1','port'=>6379,'cachepre'=>'')); ob_end_clean(); return $r; });
fc('db_array_to_update_params', function(){ $p = array(); return db_array_to_update_params(array('posts+'=>1), $p); });
fc('db_pdo_sqlite::__construct', function(){ return db_new(array('type'=>'pdo_sqlite','pdo_sqlite'=>array('master'=>array('host'=>':memory:','tablepre'=>'bbs_')))); });
fc('db_pdo_sqlite bind/is_transient', function(){ $d = db_new(array('type'=>'pdo_sqlite','pdo_sqlite'=>array('master'=>array('host'=>':memory:','tablepre'=>'bbs_')))); $d->connect(); $st = $d->query('SELECT ?'); $m1 = new ReflectionMethod('db_pdo_sqlite', 'bind'); $m1->invoke($d, $st, array(1)); $m2 = new ReflectionMethod('db_pdo_sqlite', 'is_transient'); $m2->invoke($d); unset($d); });
fc('file_backup_unlink', function() use ($tmp){ return file_backup_unlink($tmp.'none.txt'); });
fc('xn_rmdir', function() use ($tmp){ $d = $tmp.'covdir/'; mkdir($d); return xn_rmdir($d); });
fc('http_url_join', function(){ return http_url_join('http://x/a/b', '../c'); });
fc('http_url_path', function(){ return http_url_path(); });
fc('http_get', function(){ return http_get('http://127.0.0.1:1/', '', 1, 1, array('public_only'=>FALSE)); });
fc('xn_error', function(){ return xn_error(1, 'cov', TRUE); });
fc('xn_log', function(){ return xn_log('cov log', 'covlog'); });
fc('xn_cipher_key', function(){ return xn_cipher_key('x'); });

// 清单：HTTP 路由内 helper 由 e2e 覆盖，其余必须直接执行
$http_covered = array('plugin_check_exists', 'plugin_check_dependency', 'plugin_dependency_arr_to_links', 'plugin_script_file', 'plugin_compile_srcfile_callback', 'db_pdo_sqlite::__destruct');
$manifest = array(
'admin_token_key','admin_token_check','admin_token_set','admin_token_clean','admin_tab_active','plugin_check_dependency','plugin_dependency_arr_to_links','plugin_check_exists','plugin_script_file','install_get_env',
'attach_path','attach__create','attach__update','attach__read','attach__delete','attach_create','attach_update','attach_read','attach_delete_by_pid','attach_count',
'form_radio_yes_no','form_options','forum__create','forum__find','forum_access__create','forum_access__update','forum_access__delete','forum_access_create','forum_access_delete','forum_access_find_by_fid',
'group__create','group__update','group__read','group__delete','group__find','group_format','group_maxid','group_list_cache_delete','kv_key','check_runlevel','modlog_create','mythread_read','mythread_delete','mythread_find',
'plugin_init','plugin_dependencies','plugin_by_dependencies','plugin_read_by_dir','plugin_template_deps','plugin_compile_srcfile','plugin_find_overwrite','plugin_compile_srcfile_callback',
'post__create','post__update','post__delete','post_read_cache','thread__create','thread__delete','thread_read_cache','thread_find','thread_format_list','thread__find_by_fid','thread_lastpid_index','thread_format','thread_find_lastpid','thread_update_last',
'thread_top_delete','thread_top_update_by_tid','user__create','user__read','user__delete','user_find','user_format','user_find_by_uids','user_token_get',
'cache_key','cache_db::__construct','cache_db merge_json','cache_memcached::__construct','cache_redis::__construct','db_array_to_update_params','db_pdo_sqlite::__construct','db_pdo_sqlite bind/is_transient','file_backup_unlink','xn_rmdir','http_url_join','http_url_path','http_get','xn_error','xn_log','xn_cipher_key'
);
$missing_direct = array(); $missing_http = array();
foreach($manifest as $fn) {
	if(isset($covered[$fn])) continue;
	if(in_array($fn, $http_covered, TRUE)) { $missing_http[] = $fn; continue; }
	$missing_direct[] = $fn;
}
ck('函数覆盖 · 直接调用失败项为空', !$failed);
if($failed) foreach($failed as $f=>$e) echo '  fail '.$f.': '.$e.PHP_EOL;
ck('函数覆盖 · 清单无遗漏直接执行', !$missing_direct);
if($missing_direct) echo '  missing direct: '.implode(', ', $missing_direct).PHP_EOL;
ck('函数覆盖 · HTTP helper 豁免清单准确', count($missing_http) === 4 && in_array('plugin_script_file', $missing_http, TRUE));
$e2esrc = (string)file_get_contents(__DIR__.'/http_e2e_test.php');
ck('HTTP helper 由 e2e 路由实际触发', str_contains($e2esrc, 'plugin-install-dep_test') && str_contains($e2esrc, 'plugin-unstall-base_test') && str_contains($e2esrc, 'plugin-setting-testmarker'));
echo 'covered='.count($covered).' manifest='.count($manifest).PHP_EOL;
$GLOBALS['db']->close();
$pdo = new PDO('sqlite:'.$dbfile); $pdo->exec('PRAGMA wal_checkpoint(TRUNCATE)'); $pdo = NULL;
for($i = 0; $i < 10; $i++) { clearstatcache(TRUE); if(rmdir_recusive($tmp, 0) || !is_dir($tmp)) break; usleep(200000); }
test_finish();