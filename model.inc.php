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

if(DEBUG) {
	foreach($include_model_files as $model_file) {
		include _include($model_file);
	}
} else {
	$model_min_file = $conf['tmp_path'].'model.min.php';
	$rebuild = !is_file($model_min_file);
	if(!$rebuild) {
		clearstatcache(TRUE, $model_min_file);
		$mtime = filemtime($model_min_file);
		foreach($include_model_files as $model_file) {
			clearstatcache(TRUE, $model_file);
			if(filemtime($model_file) > $mtime) {
				$rebuild = TRUE;
				break;
			}
		}
	}
	if($rebuild) {
		$s = '';
		foreach($include_model_files as $model_file) {
			$t = file_get_contents(_include($model_file));
			$t = trim($t);
			$t = preg_replace('/^<\?php/', '', $t, 1);
			$t = preg_replace('/\?>$/', '', $t, 1);
			$s .= "<?php\r\n".$t."\r\n?>\r\n"; // 每段独立闭合，避免文件内联的闭合标签破坏拼接
		}
		unset($t);
		if(file_put_contents_atomic($model_min_file, $s) === FALSE) {
			foreach($include_model_files as $model_file) include _include($model_file);
			return;
		}
	}
	include $model_min_file;
}

// hook model_inc_end.php

?>