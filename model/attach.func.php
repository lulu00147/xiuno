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
	if($r === FALSE) {
		db_rollback();
		return FALSE;
	}

	// 删除后重新统计所在帖子的附件数量，首帖同步更新主题
	if(!empty($attach['pid'])) {
		$attachinfo = attach_find_by_pid($attach['pid']);
		if($attachinfo === FALSE) {
			db_rollback();
			attach_cache_clear();
			return FALSE;
		}
		list($attachlist, $imagelist, $filelist) = $attachinfo;
		$arr = array('images'=>count($imagelist), 'files'=>count($filelist));
		$post = post__read($attach['pid']);
		if($post) {
			if(post__update($attach['pid'], $arr) === FALSE ||
				($post['isfirst'] && thread__update($attach['tid'], $arr) === FALSE)) {
				db_rollback();
				attach_cache_clear();
				return FALSE;
			}
		}
	}
	if(db_commit() === FALSE) {
		db_rollback();
		attach_cache_clear();
		return FALSE;
	}
	
	$path = attach_path($attach['filename']);
	is_file($path) AND xn_unlink($path);
	// hook model_attach_delete_end.php
	return $r;
}

// 删除一批附件记录与磁盘文件，返回成功删除条数
function attach_delete_list($attachlist) {
	$deleted = 0;
	foreach($attachlist as $attach) {
		$r = attach__delete($attach['aid']);
		if($r === FALSE) return FALSE;
		$path = attach_path($attach['filename']);
		is_file($path) AND xn_unlink($path);
		$deleted++;
	}
	return $deleted;
}

function attach_delete_by_pid($pid) {
	$n = 0;
	// hook model_attach_delete_by_pid_start.php
	if(db_begin() === FALSE) return FALSE;
	while(TRUE) {
		$attachinfo = attach_find_by_pid($pid);
		if($attachinfo === FALSE) {
			db_rollback();
			return FALSE;
		}
		list($attachlist) = $attachinfo;
		if(empty($attachlist)) break;
		$deleted = attach_delete_list($attachlist);
		if($deleted === FALSE) {
			db_rollback();
			return FALSE;
		}
		$n += $deleted;
		if($deleted == 0 || count($attachlist) < 1000) break;
	}
	if(db_commit() === FALSE) {
		db_rollback();
		return FALSE;
	}
	// hook model_attach_delete_by_pid_end.php
	return $n;
}

function attach_delete_by_uid($uid) {
	$n = 0;
	// hook model_attach_delete_by_uid_start.php
	if(db_begin() === FALSE) return FALSE;
	while(TRUE) {
		$attachlist = attach__find(array('uid'=>$uid), array(), 1, 1000);
		if($attachlist === FALSE) {
			db_rollback();
			return FALSE;
		}
		if(empty($attachlist)) break;
		$deleted = attach_delete_list($attachlist);
		if($deleted === FALSE) {
			db_rollback();
			return FALSE;
		}
		$n += $deleted;
		if($deleted == 0 || count($attachlist) < 1000) break;
	}
	if(db_commit() === FALSE) {
		db_rollback();
		return FALSE;
	}
	// hook model_attach_delete_by_uid_end.php
	return $n;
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

// ------------> 其他方法

function attach_format(&$attach) {
	global $conf;
	if(empty($attach)) return;
	// hook model_attach_format_start.php
	$attach['create_date_fmt'] = date('Y-n-j', $attach['create_date']);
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
		if(!is_dir($path) && !xn_mkdir($path, 0777, TRUE) && !is_dir($path)) {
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
	
	if(!$ok) {
		db_rollback();
		attach_cache_clear();
		foreach($created_files as $f) is_file($f) AND xn_unlink($f);
		return FALSE;
	}
	if(db_commit() === FALSE) {
		db_rollback();
		attach_cache_clear();
		foreach($created_files as $f) is_file($f) AND xn_unlink($f);
		return FALSE;
	}
	
	foreach($unlink_paths as $src) is_file($src) AND xn_unlink($src);
	$_SESSION['tmp_files'] = array();
	
	// hook attach_assoc_post_end.php
	return TRUE;
}


// hook model_attach_end.php

?>