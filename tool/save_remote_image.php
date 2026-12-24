<?php

/*
	Xiuno BBS 4.0 远程图片本地化（仅命令行）

	用法：php tool/save_remote_image.php [本次最多处理帖子数，默认 100，上限 1000]
	cron 定时执行本脚本即可持续处理，脚本自身不做死循环。
*/

if(PHP_SAPI !== 'cli') exit('CLI only.');

define('SKIP_ROUTE', 1);
include __DIR__.'/../index.php';

global $time;

// 本站点图片无需抓取
$localurls = array(
	'http://bbs.xiuno.com/', 'https://bbs.xiuno.com/',
	'http://plugin.xiuno.com/', 'https://plugin.xiuno.com/',
);

// 公网地址校验由 http_url_is_public() 统一完成（含重定向逐跳校验）

$limit = (int)($argv[1] ?? 100);
$limit = max(1, min(1000, $limit));
$lastpid = intval(kv_get('save_last_pid'));
$processed = 0;

while($processed < $limit) {
	$postlist = db_find('post', array('pid'=>array('>'=>$lastpid)), array('pid'=>1), 1, min(100, $limit - $processed));
	if(empty($postlist)) break;

	$attach_dir_save_rule = array_value($conf, 'attach_dir_save_rule', 'Ymd');
	foreach($postlist as $post) {
		$pid = $post['pid'];
		$day = date($attach_dir_save_rule, $time);
		$attach_dir = $conf['upload_path']."attach/$day/";
		$attach_url = $conf['upload_url']."attach/$day/";
		if(!is_dir($attach_dir) && !xn_mkdir($attach_dir, 0777, TRUE) && !is_dir($attach_dir)) continue;

		$s = $post['message_fmt'];
		$raw = $post['message'];
		preg_match_all('#<img[^>]+src="(https?://[^"]+)"#i', $s, $m);
		$n = 0;
		$done = array();
		foreach($m[1] as $url) {
			if(isset($done[$url])) continue;
			foreach($localurls as $localurl) {
				if(str_starts_with($url, $localurl)) continue 2;
			}
			$ext = strtolower(file_ext((string)parse_url($url, PHP_URL_PATH)));
			if(!in_array($ext, array('gif', 'jpg', 'jpeg', 'png', 'bmp', 'webp'), TRUE)) continue;
			$imgdata = http_get($url, '', 10, 1, array('public_only' => TRUE, 'max_size' => 5242880));
			if($imgdata === FALSE) continue;
			$filesize = strlen($imgdata);
			if($filesize < 10 || $filesize > 5242880) continue;
			$info = getimagesizefromstring($imgdata);
			if($info === FALSE) continue;
			$extmap = array('image/gif'=>'gif','image/jpeg'=>'jpg','image/png'=>'png','image/bmp'=>'bmp','image/webp'=>'webp');
			$real_ext = $extmap[$info['mime']] ?? '';
			if($real_ext === '') continue;
			$ext = $real_ext;

			$filename = xn_rand(16).'.'.$ext;
			if(!file_put_contents_atomic($attach_dir.$filename, $imgdata)) continue;

			$aid = attach_create(array(
				'tid'=>$post['tid'], 'pid'=>$pid, 'uid'=>$post['uid'],
				'filesize'=>$filesize, 'width'=>$info[0], 'height'=>$info[1],
				'filename'=>"$day/$filename", 'orgfilename'=>$filename,
				'filetype'=>'image', 'create_date'=>$time, 'comment'=>'',
				'downloads'=>0, 'isimage'=>1,
			));
			if(!$aid) {
				xn_unlink($attach_dir.$filename);
				continue;
			}
			$s = str_replace($url, $attach_url.$filename, $s);
			$raw = str_replace($url, $attach_url.$filename, $raw);
			$done[$url] = TRUE;
			$n++;
		}

		if($n > 0) {
			$update = array('message'=>$raw, 'message_fmt'=>$s, 'images'=>$post['images'] + $n);
			post__update($pid, $update);
			$post['isfirst'] AND thread__update($post['tid'], array('images'=>$post['images'] + $n));
		}
		$lastpid = $pid;
		kv_set('save_last_pid', $lastpid);
		$processed++;
		echo '.';
	}
}

echo "\n已处理 $processed 篇帖子。\n";
