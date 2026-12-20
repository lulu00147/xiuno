<?php

// 依赖 PHP 官方 zip 扩展（PHP 8.6.1 标配），不再提供纯 PHP 降级实现。
function xn_zip($zipfile, $extdir) {
	$pathinfo = pathinfo($extdir);
	$parentpath = $pathinfo['dirname'];
	$dirname = $pathinfo['basename'];

	xn_unlink($zipfile);
	$z = new ZipArchive();
	$z->open($zipfile, ZipArchive::CREATE);
	$z->addEmptyDir($dirname);
	xn_dir_to_zip($z, $extdir, strlen("$parentpath/"));
	$z->close();
}

function xn_unzip($zipfile, $extdir) {
	$z = new ZipArchive();
	if($z->open($zipfile) !== TRUE) return FALSE;
	// 拒绝绝对路径、盘符、.. 与空字节条目，防 Zip Slip
	for($i = 0; $i < $z->numFiles; $i++) {
		$name = str_replace('\\', '/', (string)$z->getNameIndex($i));
		if($name === '' || str_contains($name, "\0") || str_starts_with($name, '/') || preg_match('#^[A-Za-z]:#', $name) || in_array('..', explode('/', $name), TRUE)) {
			$z->close();
			return FALSE;
		}
	}
	$ok = $z->extractTo($extdir);
	$z->close();
	if(!$ok) return FALSE;

	// 如果解压出来多了一层，则去掉一层。
	// /path/dir1/dir1/a/b   ->   /path/dir1/a/b
	$extdirlast = substr(strrchr(substr($extdir, 0, -1), '/'), 1); // /path/dir1/ -> /dir1 -> dir1
	$extdirp = substr(substr($extdir, 0, -1), 0, strpos($extdir, '/') + 1); // 上一级目录 /path/
	if(is_dir($extdir.$extdirlast)) { // /path/dir1/dir1
		$extdirtmp = substr($extdir, 0, -1).'__xn__tmp__dir__/'; // path/dir1__xn__tmp__dir__/
		rename(substr($extdir, 0, -1), substr($extdirtmp, 0, -1)); // rename('/path/dir1', '/path/dir1__xn__tmp__dir__');
		rename($extdirtmp.$extdirlast, substr($extdir, 0, -1)); // rename('/path/dir1__xn__tmp__dir__/dir1', '/path/dir1');
	}
	return TRUE;
}

function xn_dir_to_zip($z, $zippath, $prelen = 0) {
	substr($zippath, -1) != '/' AND $zippath .= '/';
	$filelist = glob($zippath."*");
	foreach($filelist as $filepath) {
		$localpath = substr($filepath, $prelen);
		if(is_file($filepath)) {
			$z->addFile($filepath, $localpath);
		} elseif(is_dir($filepath)) {
			$z->addEmptyDir($localpath);
			xn_dir_to_zip($z, $filepath, $prelen);
		}
	}
}

// 第一层的目录名称，用来兼容多层打包
function xn_zip_unwrap_path($zippath, $dirname = '') {
	substr($zippath, -1) != '/' AND $zippath .= '/';
	$arr = glob("$zippath*");
	if(empty($arr)) return array($zippath, '');
	$arr[0] = str_replace('\\', '/', $arr[0]);
	$tmparr = explode('/', $arr[0]);
	$wrapdir = array_pop($tmparr);
	$lastpath = $arr[0].'/';
	if(!$dirname) return count($arr) == 1 ? array($lastpath, $wrapdir) : array($zippath, '');
	if($dirname && $dirname == $wrapdir) {
		return array($lastpath, $wrapdir);
	} else {
		return array($zippath, '');
	}
}
