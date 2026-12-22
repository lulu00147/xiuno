<?php

// 依赖 PHP 官方 zip 扩展
function xn_zip($zipfile, $extdir) {
	$extdir = rtrim($extdir, '/\\').'/';
	$pathinfo = pathinfo(substr($extdir, 0, -1));
	$parentpath = $pathinfo['dirname'];
	$dirname = $pathinfo['basename'];

	xn_unlink($zipfile);
	$z = new ZipArchive();
	if($z->open($zipfile, ZipArchive::CREATE) !== TRUE) return FALSE;
	$z->addEmptyDir($dirname);
	xn_dir_to_zip($z, $extdir, strlen("$parentpath/"));
	return $z->close();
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
	$extdir = rtrim($extdir, '/\\').'/';
	$ok = $z->extractTo($extdir);
	$z->close();
	if(!$ok) return FALSE;

	// 仅当根目录只有一个与目标同名的顶层目录时去掉一层，与调用方是否带末尾斜杠无关。
	// /path/dir1/dir1/a/b   ->   /path/dir1/a/b
	$extdirparent = substr($extdir, 0, -1);
	$extdirlast = basename($extdirparent);
	$entries = is_dir($extdirparent) ? scandir($extdirparent) : FALSE;
	if($entries !== FALSE && count($entries) === 3 && is_dir($extdir.$extdirlast)) {
		$extdirtmp = $extdirparent.'__xn__tmp__dir__';
		if(file_exists($extdirtmp) || !rename($extdirparent, $extdirtmp)) return FALSE;
		if(!rename($extdirtmp.'/'.$extdirlast, $extdirparent)) {
			rename($extdirtmp, $extdirparent);
			return FALSE;
		}
		if(!rmdir($extdirtmp)) return FALSE;
	}
	return TRUE;
}

function xn_dir_to_zip($z, $zippath, $prelen = 0) {
	substr($zippath, -1) != '/' AND $zippath .= '/';
	$filelist = glob($zippath."*");
	if(!is_array($filelist)) return;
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
