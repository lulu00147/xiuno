<?php

// 将变量写入到文件，根据后缀判断文件格式，先备份，再写入，写入失败，还原备份
function file_replace_var($filepath, $replace = array(), $pretty = FALSE) {
	$ext = file_ext($filepath);
	if($ext == 'php') {
		$arr = include $filepath;
		$arr = array_merge($arr, $replace);
		$s = "<?php\r\nreturn ".var_export($arr, true).";\r\n?>";
		// 备份文件
		file_backup($filepath);
		$r = file_put_contents_atomic($filepath, $s);
		$r != strlen($s) ? file_backup_restore($filepath) : file_backup_unlink($filepath);
		return $r;
	} elseif($ext == 'js' || $ext == 'json') {
		$s = file_get_contents_try($filepath);
		$arr = xn_json_decode($s);
		if(empty($arr)) return FALSE;
		$arr = array_merge($arr, $replace);
		$s = xn_json_encode($arr, $pretty);
		file_backup($filepath);
		$r = file_put_contents_atomic($filepath, $s);
		$r != strlen($s) ? file_backup_restore($filepath) : file_backup_unlink($filepath);
		return $r;
	}
}

function file_backname($filepath) {
	
	$dirname = dirname($filepath);
	//$filename = file_name($filepath);
	$filepre = file_pre($filepath);
	$fileext = file_ext($filepath);
	$s = "$filepre.backup.$fileext";
	return $s;
}

function is_backfile($filepath) {
	return strpos($filepath, '.backup.') !== FALSE;
}

// 备份文件
function file_backup($filepath) {
	$backfile = file_backname($filepath);
	if(is_file($backfile)) return TRUE; // 备份已经存在
	$r = xn_copy($filepath, $backfile);
	clearstatcache();
	return $r && filesize($backfile) == filesize($filepath);
}

// 还原备份
function file_backup_restore($filepath) {
	$backfile = file_backname($filepath);
	$r = xn_copy($backfile, $filepath);
	clearstatcache();
	$r && filesize($backfile) == filesize($filepath) && xn_unlink($backfile);
	return $r;
}

// 删除备份
function file_backup_unlink($filepath) {
	$backfile = file_backname($filepath);
	$r = xn_unlink($backfile);
	return $r;
}

function file_get_contents_try($file, $times = 3) {
	$file = (string)$file;
	while($times-- > 0) {
		if(!is_file($file) || !is_readable($file)) {
			usleep(100000);
			continue;
		}
		$s = file_get_contents($file);
		if($s !== FALSE) return $s;
		usleep(100000);
	}
	return FALSE;
}

// 原地更新文件并加排他锁：先锁再截断，失败不提前破坏原内容
function file_put_contents_try($file, $s, $times = 3) {
	$file = (string)$file;
	if($file === '' || str_contains($file, "\0")) return FALSE;
	$dir = dirname($file);
	while($times-- > 0) {
		$ok = is_file($file) ? is_writable($file) : (is_dir($dir) && is_writable($dir));
		$fp = $ok ? fopen($file, 'c+b') : FALSE;
		if($fp) {
			$locked = flock($fp, LOCK_EX);
			if($locked) {
				ftruncate($fp, 0);
				rewind($fp);
				$n = fwrite($fp, $s);
				fflush($fp);
				flock($fp, LOCK_UN);
				fclose($fp);
				clearstatcache(TRUE, $file);
				return $n;
			}
			fclose($fp);
		}
		usleep(100000);
	}
	return FALSE;
}

// 原子写入：同目录临时文件写完后 rename 替换，避免并发读到半截文件
function file_put_contents_atomic($file, $s) {
	$file = (string)$file;
	if($file === '' || str_contains($file, "\0")) return FALSE;
	$dir = dirname($file);
	if(!is_dir($dir) || !is_writable($dir)) return FALSE;
	$tmp = $file.'.'.bin2hex(random_bytes(6)).'.tmp';
	$n = file_put_contents($tmp, $s, LOCK_EX);
	if($n === FALSE || $n !== strlen($s)) {
		is_file($tmp) AND unlink($tmp);
		return FALSE;
	}
	if(!rename($tmp, $file)) {
		is_file($tmp) AND unlink($tmp);
		return FALSE;
	}
	clearstatcache(TRUE, $file);
	return $n;
}

// 判断一个字符串是否在另外一个字符串里面，分隔符 ,
function in_string($s, $str) {
	if(!$s || !$str) return FALSE;
	$s = ",$s,";
	$str = ",$str,";
	return strpos($str, $s) !== FALSE;
}

function move_upload_file($srcfile, $destfile) {
	//$r = move_uploaded_file($srcfile, $destfile);
	$r = xn_copy($srcfile, $destfile);
	return $r;
}

// 文件后缀名，不包含 .
function file_ext($filename, $max = 16) {
	$pos = strrpos($filename, '.');
	$ext = $pos === FALSE ? '' : strtolower(substr($filename, $pos + 1));
	$ext = xn_urlencode($ext);
	strlen($ext) > $max AND $ext = substr($ext, 0, $max);
	if($ext === '' || !preg_match('#^\w+$#', $ext)) $ext = 'attach';
	return $ext;
}

// 文件的前缀，不包含最后一个 .
function file_pre($filename, $max = 32) {
	$pos = strrpos($filename, '.');
	$pre = $pos === FALSE ? $filename : substr($filename, 0, $pos);
	return substr($pre, 0, $max);
}

// 获取路径中的文件名
function file_name($path) {
	$pos = max((int)strrpos($path, '/'), (int)strrpos($path, '\\'));
	return substr($path, $pos + 1);
}

// 在 header 头中发送DEBUG信息
/*function t($name = '') {
	global $starttime;
	header("Time $name:".substr(microtime(1) - $starttime, 0, 7));
}*/

// 递归遍历目录
function glob_recursive($pattern, $flags = 0) {
	$files = glob($pattern, $flags);
	$files === FALSE AND $files = array();
	$dirs = glob(dirname($pattern).'/*', GLOB_ONLYDIR | GLOB_NOSORT);
	if(is_array($dirs)) {
		foreach($dirs as $dir) {
			$files = array_merge($files, glob_recursive($dir.'/'.basename($pattern), $flags));
		}
	}
	return $files;
}

// 递归删除目录，这个函数比较危险，传参一定要小心
function rmdir_recusive($dir, $keepdir = 0) {
	if($dir == '/' || $dir == './' || $dir == '../') return FALSE;// 不允许删除根目录，避免程序意外删除数据。
	if(!is_dir($dir)) return FALSE;
	
	substr($dir, -1) != '/' AND $dir .= '/';
	
	$files = glob($dir.'*'); // +glob($dir.'.*')
	$files === FALSE AND $files = array();
	$dotfiles = glob($dir.'.*');
	is_array($dotfiles) AND $files = array_merge($files, $dotfiles);
	foreach($files as $k => $v) {
		if(substr($v, -1) == '.' || substr($v, -2) == '..') unset($files[$k]);
	}
	$filearr = $dirarr = array();
	if($files) {
		foreach($files as $file) {
			if(is_dir($file)) {
				$dirarr[] = $file;
			} else {
				$filearr[] = $file;
			}
		}
	}
	if($filearr) {
		foreach($filearr as $file) {
			xn_unlink($file);
		}
	}
	if($dirarr) {
		foreach($dirarr as $file) {
			rmdir_recusive($file);
		}
	}
	if(!$keepdir) xn_rmdir($dir);
	return TRUE;
}

function xn_copy($src, $dest) {
	$r = is_file($src) ? copy($src, $dest) : FALSE;
	return $r;
}

function xn_mkdir($dir, $mod = 0777, $recusive = FALSE) {
	$r = !is_dir($dir) ? mkdir($dir, $mod, $recusive) : FALSE;
	return $r;
}

function xn_rmdir($dir) {
	$r = is_dir($dir) ? rmdir($dir) : FALSE;
	return $r;
}

function xn_unlink($file) {
	$r = is_file($file) ? unlink($file) : FALSE;
	return $r;
}

function xn_filemtime($file) {
	return is_file($file) ? filemtime($file) : 0;
}

/*
	实例：
	xn_set_dir(123, APP_PATH.'upload');
	
	000/000/1.jpg
	000/000/100.jpg
	000/000/100.jpg
	000/000/999.jpg
	000/001/1000.jpg
	000/001/001.jpg
	000/002/001.jpg
*/
function xn_set_dir($id, $dir = './') {

	$id = sprintf("%09d", $id);
	$s1 = substr($id, 0, 3);
	$s2 = substr($id, 3, 3);
	$dir1 = $dir.$s1;
	$dir2 = $dir."$s1/$s2";

	!is_dir($dir1) && mkdir($dir1, 0777);
	!is_dir($dir2) && mkdir($dir2, 0777);
	return "$s1/$s2";
}

// 取得路径：001/123
function xn_get_dir($id) {
	$id = sprintf("%09d", $id);
	$s1 = substr($id, 0, 3);
	$s2 = substr($id, 3, 3);
	return "$s1/$s2";
}

// 递归拷贝目录
function copy_recusive($src, $dst) {
	substr($src, -1) == '/' AND $src = substr($src, 0, -1);
	substr($dst, -1) == '/' AND $dst = substr($dst, 0, -1);
	$dir = opendir($src);
	!is_dir($dst) AND mkdir($dst);
	while(FALSE !== ($file = readdir($dir))) {
		if(($file != '.') && ($file != '..')) {
			if(is_dir($src . '/' . $file)) {
				copy_recusive($src.'/'.$file,$dst.'/'.$file);
			}  else {
				xn_copy($src.'/'.$file, $dst.'/'.$file);
			}
		}
	}
	closedir($dir); 
}
