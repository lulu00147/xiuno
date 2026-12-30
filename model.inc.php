<?php

!defined('DEBUG') AND exit('Forbidden');

// 可以合并成一个文件，加快速度
// merge to one file.

// hook model_inc_start.php

$include_model_files = array (
	APP_PATH.'model/kv.func.php',
	APP_PATH.'model/queue.func.php',
	APP_PATH.'model/group.func.php',
	APP_PATH.'model/user.func.php',
	APP_PATH.'model/forum.func.php',
	APP_PATH.'model/forum_access.func.php',
	APP_PATH.'model/thread.func.php',
	APP_PATH.'model/thread_top.func.php',
	APP_PATH.'model/post.func.php',
	APP_PATH.'model/attach.func.php',
	APP_PATH.'model/check.func.php',
	APP_PATH.'model/mythread.func.php',
	APP_PATH.'model/runtime.func.php',
	APP_PATH.'model/cron.func.php',
	APP_PATH.'model/form.func.php',
	APP_PATH.'model/misc.func.php',
	APP_PATH.'model/session.func.php',

	// hook model_inc_file.php

);

// hook model_inc_include_before.php

$model_load_files = TRUE;
if(!DEBUG) {
	define('MODEL_MIN_FILE', $conf['tmp_path'].'model.min.php');
	// 源文件变更检测每 2 秒最多执行一次（与 OPcache revalidate_freq 默认一致），
	// 避免每个请求都对 17 个模型文件逐一 filemtime；请求级 stat 缓存由 PHP 自动重置
	$stampfile = MODEL_MIN_FILE.'.check';
	$mtime = is_file(MODEL_MIN_FILE) ? filemtime(MODEL_MIN_FILE) : FALSE;
	$rebuild = $mtime === FALSE;
	if(!$rebuild) {
		$lastcheck = is_file($stampfile) ? filemtime($stampfile) : 0;
		if(time() - $lastcheck >= 2) {
			foreach($include_model_files as $model_file) {
				if(filemtime($model_file) > $mtime) {
					$rebuild = TRUE;
					break;
				}
			}
			$rebuild OR file_put_contents($stampfile, '');
		}
	}
	if($rebuild) {
		$s = '';
		foreach($include_model_files as $model_file) {
			$t = file_get_contents(plugin_include($model_file));
			$t = trim($t);
			$t = preg_replace('/^<\?php/', '', $t, 1);
			$t = preg_replace('/\?>$/', '', $t, 1);
			$s .= "<?php\r\n".$t."\r\n?>\r\n"; // 每段独立闭合，避免文件内联的闭合标签破坏拼接
		}
		unset($t);
		$model_load_files = file_put_contents_atomic(MODEL_MIN_FILE, $s) === FALSE;
		file_put_contents($stampfile, '');
	} else {
		$model_load_files = FALSE;
	}
}

if($model_load_files) {
	include plugin_include(APP_PATH.'model/kv.func.php');
	include plugin_include(APP_PATH.'model/queue.func.php');
	include plugin_include(APP_PATH.'model/group.func.php');
	include plugin_include(APP_PATH.'model/user.func.php');
	include plugin_include(APP_PATH.'model/forum.func.php');
	include plugin_include(APP_PATH.'model/forum_access.func.php');
	include plugin_include(APP_PATH.'model/thread.func.php');
	include plugin_include(APP_PATH.'model/thread_top.func.php');
	include plugin_include(APP_PATH.'model/post.func.php');
	include plugin_include(APP_PATH.'model/attach.func.php');
	include plugin_include(APP_PATH.'model/check.func.php');
	include plugin_include(APP_PATH.'model/mythread.func.php');
	include plugin_include(APP_PATH.'model/runtime.func.php');
	include plugin_include(APP_PATH.'model/cron.func.php');
	include plugin_include(APP_PATH.'model/form.func.php');
	include plugin_include(APP_PATH.'model/misc.func.php');
	include plugin_include(APP_PATH.'model/session.func.php');
} else {
	include MODEL_MIN_FILE;
}

// hook model_inc_end.php

?>
