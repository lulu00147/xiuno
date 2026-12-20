<?php

// 将变量写入到文件，根据后缀判断文件格式，先备份，再写入，写入失败还原备份
function file_replace_var($filepath, $replace = array(), $pretty = FALSE) {
	$ext = file_ext($filepath);
	if($ext === 'php') {
		$arr = include $filepath;
		if(!is_array($arr)) $arr = array();
		$arr = array_merge($arr, $replace);
		$s = "<?php\r\nreturn ".var_export($arr, TRUE).";\r\n?>";
	} elseif($ext === 'js' || $ext === 'json') {
		$s = file_get_contents_try($filepath);
		$arr = $s === FALSE ? NULL : xn_json_decode($s);
		if(empty($arr)) return FALSE;
		$arr = array_merge($arr, $replace);
		$s = xn_json_encode($arr, $pretty);
	} else {
		return FALSE;
	}
	file_backup($filepath);
	$r = file_put_contents_atomic($filepath, $s);
	$r != strlen($s) ? file_backup_restore($filepath) : file_backup_unlink($filepath);
	return $r;
}

function file_backname($filepath) {
	return file_pre($filepath).'.backup.'.file_ext($filepath);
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
	return xn_unlink(file_backname($filepath));
}

function file_get_contents_try($file, $times = 3) {
	$file = (string)$file;
	while($times-- > 0) {
		if(is_file($file) && is_readable($file)) {
			$s = file_get_contents($file);
			if($s !== FALSE) return $s;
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

// 判断以逗号分隔的字符串中是否包含某个值
function in_string($s, $str) {
	if(!$s || !$str) return FALSE;
	$s = ",$s,";
	$str = ",$str,";
	return strpos($str, $s) !== FALSE;
}

// 文件后缀名，不包含 .
function file_ext($filename, $max = 16) {
	$pos = strrpos((string)$filename, '.');
	$ext = $pos === FALSE ? '' : strtolower(substr($filename, $pos + 1));
	$ext = xn_urlencode($ext);
	strlen($ext) > $max AND $ext = substr($ext, 0, $max);
	if($ext === '' || !preg_match('#^\w+$#', $ext)) $ext = 'attach';
	return $ext;
}

// 文件的前缀，不包含最后一个 .
function file_pre($filename, $max = 32) {
	$pos = strrpos((string)$filename, '.');
	$pre = $pos === FALSE ? (string)$filename : substr($filename, 0, $pos);
	return substr($pre, 0, $max);
}

// 获取路径中的文件名
function file_name($path) {
	$pos = max((int)strrpos($path, '/'), (int)strrpos($path, '\\'));
	return substr($path, $pos + 1);
}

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
	if($dir == '/' || $dir == './' || $dir == '../') return FALSE;
	if(!is_dir($dir)) return FALSE;
	substr($dir, -1) !== '/' AND $dir .= '/';
	
	$files = glob($dir.'*');
	$files === FALSE AND $files = array();
	$dotfiles = glob($dir.'.*');
	is_array($dotfiles) AND $files = array_merge($files, $dotfiles);
	$filearr = $dirarr = array();
	foreach($files as $file) {
		$base = basename($file);
		if($base === '.' || $base === '..') continue;
		is_dir($file) ? ($dirarr[] = $file) : ($filearr[] = $file);
	}
	foreach($filearr as $file) xn_unlink($file);
	foreach($dirarr as $file) rmdir_recusive($file);
	if(!$keepdir) xn_rmdir($dir);
	return TRUE;
}

function xn_copy($src, $dest) {
	return is_file($src) ? copy($src, $dest) : FALSE;
}

function xn_mkdir($dir, $mod = 0777, $recusive = FALSE) {
	return !is_dir($dir) ? mkdir($dir, $mod, $recusive) : FALSE;
}

function xn_rmdir($dir) {
	return is_dir($dir) ? rmdir($dir) : FALSE;
}

function xn_unlink($file) {
	return is_file($file) ? unlink($file) : FALSE;
}
