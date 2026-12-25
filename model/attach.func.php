<?php

// hook model_attach_start.php

// 请求内缓存，避免帖子列表逐条查询附件；任何写操作都会整体失效
$g_static_attach_by_pid = array();

// 附件在磁盘上的绝对路径
function attach_path($filename) {
	global $conf;
	return $conf['upload_path'].'attach/'.$filename;
}

// 使请求级附件缓存失效
function attach_cache_clear() {
	global $g_static_attach_by_pid;
	$g_static_attach_by_pid = array();
}

// ------------> 最原生的 CURD，无关联其他数据。

function attach__create($arr) {
	// hook model_attach__create_start.php
	$r = db_insert('attach', $arr);
	attach_cache_clear();
	// hook model_attach__create_end.php
	return $r;
}

function attach__update($aid, $arr) {
	// hook model_attach__update_start.php
	$r = db_update('attach', array('aid'=>$aid), $arr);
	attach_cache_clear();
	// hook model_attach__update_end.php
	return $r;
}

function attach__read($aid) {
	// hook model_attach__read_start.php
	$attach = db_find_one('attach', array('aid'=>$aid));
	// hook model_attach__read_end.php
	return $attach;
}

function attach__delete($aid) {
	// hook model_attach__delete_start.php
	$r = db_delete('attach', array('aid'=>$aid));
	attach_cache_clear();
	// hook model_attach__delete_end.php
	return $r;
}

function attach__find($cond = array(), $orderby = array(), $page = 1, $pagesize = 20) {
	// hook model_attach__find_start.php
	$attachlist = db_find('attach', $cond, $orderby, $page, $pagesize);
	// hook model_attach__find_end.php
	return $attachlist;
}

// ------------> 关联 CURD，主要是强相关的数据，比如缓存。弱相关的大量数据需要另外处理。

function attach_create($arr) {
	// hook model_attach_create_start.php
	$r = attach__create($arr);
	// hook model_attach_create_end.php
	return $r;
}

function attach_update($aid, $arr) {
	// hook model_attach_update_start.php
	$r = attach__update($aid, $arr);
	// hook model_attach_update_end.php
	return $r;
}

function attach_read($aid) {
	// hook model_attach_read_start.php
	$attach = attach__read($aid);
	attach_format($attach);
	// hook model_attach_read_end.php
	return $attach;
}

function attach_delete($aid) {
	// hook model_attach_delete_start.php
	$attach = attach_read($aid);
	if(empty($attach)) return FALSE;
	
	if(db_begin() === FALSE) return FALSE;
	$r = attach__delete($aid);
	if($r === FALSE) return model_tx_rollback();

	// 删除后重新统计所在帖子的附件数量，首帖同步更新主题
	if(!empty($attach['pid'])) {
		$attachinfo = attach_find_by_pid($attach['pid']);
		if($attachinfo === FALSE) return model_tx_rollback(NULL, TRUE);
		list($attachlist, $imagelist, $filelist) = $attachinfo;
		$arr = array('images'=>count($imagelist), 'files'=>count($filelist));
		$post = post__read($attach['pid']);
		if($post && (post__update($attach['pid'], $arr) === FALSE ||
			($post['isfirst'] && thread__update($attach['tid'], $arr) === FALSE))) {
			return model_tx_rollback(NULL, TRUE);
		}
	}
	if(model_tx_commit() === FALSE) return FALSE;
	
	$path = attach_path($attach['filename']);
	is_file($path) AND xn_unlink($path);
	// hook model_attach_delete_end.php
	return $r;
}

// 删除一批附件记录，返回成功删除条数；磁盘文件在提交后再删除，避免回滚留下无文件记录
function attach_delete_list($attachlist, &$unlink_paths = NULL) {
	$deleted = 0;
	foreach($attachlist as $attach) {
		if(attach__delete($attach['aid']) === FALSE) return FALSE;
		$path = attach_path($attach['filename']);
		if($unlink_paths === NULL) is_file($path) AND xn_unlink($path);
		else $unlink_paths[] = $path;
		$deleted++;
	}
	return $deleted;
}

// 按条件分批删除附件记录与磁盘文件
function attach_delete_batch($cond) {
	$n = 0;
	$unlink_paths = array();
	if(db_begin() === FALSE) return FALSE;
	while(TRUE) {
		$attachlist = attach__find($cond, array(), 1, 1000);
		if($attachlist === FALSE) return model_tx_rollback();
		if(empty($attachlist)) break;
		$deleted = attach_delete_list($attachlist, $unlink_paths);
		if($deleted === FALSE) return model_tx_rollback();
		$n += $deleted;
		if($deleted == 0 || count($attachlist) < 1000) break;
	}
	if(model_tx_commit() === FALSE) return FALSE;
	foreach($unlink_paths as $path) is_file($path) AND xn_unlink($path);
	return $n;
}

function attach_delete_by_pid($pid) {
	// hook model_attach_delete_by_pid_start.php
	$r = attach_delete_batch(array('pid'=>$pid));
	// hook model_attach_delete_by_pid_end.php
	return $r;
}

function attach_delete_by_uid($uid) {
	// hook model_attach_delete_by_uid_start.php
	$r = attach_delete_batch(array('uid'=>$uid));
	// hook model_attach_delete_by_uid_end.php
	return $r;
}

// 获取 $filelist $imagelist
function attach_find_by_pid($pid) {
	global $g_static_attach_by_pid;
	$pid = intval($pid);
	if(isset($g_static_attach_by_pid[$pid])) return $g_static_attach_by_pid[$pid];

	// hook model_attach_find_by_pid_start.php
	$attachlist = attach__find(array('pid'=>$pid), array(), 1, 1000);
	if($attachlist === FALSE) return FALSE;
	$imagelist = $filelist = array();
	if($attachlist) {
		foreach ($attachlist as $attach) {
			attach_format($attach);
			$attach['isimage'] ? ($imagelist[] = $attach) : ($filelist[] = $attach);
		}
	}
	// hook model_attach_find_by_pid_end.php
	$g_static_attach_by_pid[$pid] = array($attachlist, $imagelist, $filelist);
	return $g_static_attach_by_pid[$pid];
}

// 批量预取多个帖子的附件到请求级缓存，避免帖子列表逐楼 N+1 查询；未命中的 pid 记为空列表
function attach_prefetch_by_pids($pids) {
	global $g_static_attach_by_pid;
	$pids = array_values(array_unique(array_filter(array_map('intval', (array)$pids))));
	$miss = array();
	foreach($pids as $pid) {
		!isset($g_static_attach_by_pid[$pid]) AND $miss[] = $pid;
	}
	if(!$miss) return;
	foreach($miss as $pid) $g_static_attach_by_pid[$pid] = array(array(), array(), array());
	foreach(array_chunk($miss, 100) as $chunk) {
		// hook model_attach_prefetch_by_pids_start.php
		// 不指定 ORDER BY：IN/OR 直接走 attach.pid 索引，排序会额外生成临时 B 树
		$attachlist = attach__find(array('pid'=>$chunk), array(), 1, 100000);
		if($attachlist === FALSE) continue;
		$grouped = array();
		foreach($attachlist as $attach) {
			$grouped[intval($attach['pid'])][] = $attach;
		}
		foreach($grouped as $pid=>$list) {
			$imagelist = $filelist = array();
			foreach($list as $attach) {
				attach_format($attach);
				$attach['isimage'] ? ($imagelist[] = $attach) : ($filelist[] = $attach);
			}
			$g_static_attach_by_pid[$pid] = array($list, $imagelist, $filelist);
		}
	}
	// hook model_attach_prefetch_by_pids_end.php
}

// ------------> 其他方法

function attach_format(&$attach) {
	global $conf;
	if(empty($attach)) return;
	// hook model_attach_format_start.php
	$attach['url'] = $conf['upload_url'].'attach/'.$attach['filename'];
	// hook model_attach_format_end.php
}

function attach_count($cond = array()) {
	// hook model_attach_count_start.php
	$n = db_count('attach', $cond);
	// hook model_attach_count_end.php
	return $n;
}

function attach_type($name, $types) {
	// hook model_attach_type_start.php
	$ext = file_ext($name);
	foreach($types as $type=>$exts) {
		if($type == 'all') continue;
		if(in_array($ext, $exts)) {
			return $type;
		}
	}
	// hook model_attach_type_end.php
	return 'other';
}

// 扫描垃圾的附件，每日清理一次
function attach_gc() {
	global $time, $conf;
	// hook model_attach_gc_start.php
	$tmpfiles = glob($conf['upload_path'].'tmp/*.*');
	if(is_array($tmpfiles)) {
		foreach($tmpfiles as $file) {
			// 清理超过一天还没处理的临时文件
			if($time - filemtime($file) > 86400) xn_unlink($file);
		}
	}
	// hook model_attach_gc_end.php
}

// 关联 session 中的临时文件，并更新 images/files 统计
function attach_assoc_post($pid) {
	global $uid, $time, $conf;
	// 没有新上传的临时文件时无需读取/回写 post 与附件统计（新建帖默认 images/files=0）
	$tmp_files = _SESSION('tmp_files');
	if(empty($tmp_files)) return TRUE;
	$post = post__read($pid);
	if(empty($post)) return FALSE;
	
	// hook attach_assoc_post_start.php
	
	$tid = $post['tid'];
	$message_old = $post['message'];
	$message_fmt_old = $post['message_fmt'];
	is_array($tmp_files) OR $tmp_files = array();
	$attach_dir_save_rule = array_value($conf, 'attach_dir_save_rule', 'Ymd');
	$day = date($attach_dir_save_rule, $time);
	$path = $conf['upload_path'].'attach/'.$day;
	$url = $conf['upload_url'].'attach/'.$day;
	
	if(db_begin() === FALSE) return FALSE;
	$ok = TRUE;
	$created_files = array();
	$unlink_paths = array();
	foreach($tmp_files as $file) {
		$src = (string)($file['path'] ?? '');
		$fileurl = (string)($file['url'] ?? '');
		if($src === '' || $fileurl === '' || !is_file($src)) {
			xn_log("tmp attach missing: $src, pid:$pid, tid:$tid", 'php_error');
			$ok = FALSE;
			break;
		}
		$filename = file_name($fileurl);
		if(!xn_mkdir_force($path)) {
			xn_log("mkdir($path) failed, pid:$pid, tid:$tid", 'php_error');
			$ok = FALSE;
			break;
		}
		$destfile = $path.'/'.$filename;
		$desturl = $url.'/'.$filename;
		$r = xn_copy($src, $destfile);
		if(!$r) {
			is_file($destfile) AND xn_unlink($destfile);
			xn_log("xn_copy($src, $destfile) failed, pid:$pid, tid:$tid", 'php_error');
			$ok = FALSE;
			break;
		}
		$created_files[] = $destfile;
		if(!is_file($destfile) || filesize($destfile) != filesize($src)) {
			xn_log("xn_copy($src, $destfile) size mismatch, pid:$pid, tid:$tid", 'php_error');
			$ok = FALSE;
			break;
		}
		$aid = attach_create(array(
			'tid'=>$tid,
			'pid'=>$pid,
			'uid'=>$post['uid'],
			'filesize'=>$file['filesize'] ?? 0,
			'width'=>$file['width'] ?? 0,
			'height'=>$file['height'] ?? 0,
			'filename'=>"$day/$filename",
			'orgfilename'=>$file['orgfilename'] ?? '',
			'filetype'=>$file['filetype'] ?? '',
			'create_date'=>$time,
			'comment'=>'',
			'downloads'=>0,
			'isimage'=>$file['isimage'] ?? 0
		));
		if(!$aid) {
			xn_log("attach_create failed, pid:$pid, tid:$tid", 'php_error');
			$ok = FALSE;
			break;
		}
		$post['message'] = str_replace($fileurl, $desturl, $post['message']);
		$post['message_fmt'] = str_replace($fileurl, $desturl, $post['message_fmt']);
		$unlink_paths[] = $src;
	}
	
	if($ok) {
		$attachinfo = attach_find_by_pid($pid);
		if($attachinfo === FALSE) $ok = FALSE;
	}
	if($ok) {
		list($attachlist, $imagelist, $filelist) = $attachinfo;
		$stat = array('images'=>count($imagelist), 'files'=>count($filelist));
		if($post['isfirst'] && thread__update($tid, $stat) === FALSE) $ok = FALSE;
		if($ok) {
			if($message_old != $post['message'] || $message_fmt_old != $post['message_fmt']) {
				$stat['message'] = $post['message'];
				$stat['message_fmt'] = $post['message_fmt'];
			}
			if(post__update($pid, $stat) === FALSE) $ok = FALSE;
		}
	}
	
	if($ok && model_tx_commit(NULL, TRUE)) {
		foreach($unlink_paths as $src) is_file($src) AND xn_unlink($src);
		$_SESSION['tmp_files'] = array();
		// hook attach_assoc_post_end.php
		return TRUE;
	}
	$ok OR model_tx_rollback(NULL, TRUE);
	foreach($created_files as $f) is_file($f) AND xn_unlink($f);
	return FALSE;
}


// hook model_attach_end.php

?>