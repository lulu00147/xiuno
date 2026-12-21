<?php

/*
	PNG/GIF 转 JPEG（仅命令行）

	用法：php tool/png2jpg.php
	原图备份为 *.backup_png / *.backup_gif，确认无误后可执行：
	find ./upload/ -name "*.backup_*" -delete
	为保持帖子中已有的图片 URL 不变，转换后的 JPEG 仍写回原文件名。
*/

if(PHP_SAPI !== 'cli') exit('CLI only.');

include __DIR__.'/../xiunophp/xiunophp.php';

if(!extension_loaded('gd')) exit("需要 GD 库。\n");

$upload = __DIR__.'/../upload/';
$files = array_merge(glob_recursive($upload.'*.png'), glob_recursive($upload.'*.gif'));
$count = 0;

foreach($files as $file) {
	$info = getimagesize($file);
	if($info === FALSE) continue;

	if($info[2] === IMAGETYPE_PNG) {
		$image = imagecreatefrompng($file);
		$backup = $file.'.backup_png';
	} elseif($info[2] === IMAGETYPE_GIF && filesize($file) > 12000) {
		$image = imagecreatefromgif($file);
		$backup = $file.'.backup_gif';
	} else {
		continue;
	}
	if($image === FALSE) continue;

	if(!is_file($backup) && !xn_copy($file, $backup)) {
		unset($image);
		continue;
	}
	imagepalettetotruecolor($image);
	imagejpeg($image, $file, 80);
	unset($image);
	$count++;
}

echo "已转换 $count 个文件。\n";
