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

// 只抓取公网地址，阻断 127.0.0.0/8、10/8、172.16/12、192.168/16、169.254/16 等内网目标
function remote_image_url_safe(string $url): bool {
	$p = parse_url($url);
	if($p === FALSE || !isset($p['scheme'], $p['host'])) return FALSE;
	if(!in_array(strtolower($p['scheme']), array('http', 'https'), TRUE)) return FALSE;
	$host = $p['host'];
	$ips = filter_var($host, FILTER_VALIDATE_IP) ? array($host) : (gethostbynamel($host) ?: array());
	if(empty($ips)) return FALSE;
	foreach($ips as $ip) {
		if(!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) return FALSE;
	}
	return TRUE;
}

$limit = (int)($argv[1] ?? 100);
$limit = max(1, min(1000, $limit));
$lastpid = intval(kv_get('save_last_pid'));
$processed = 0;

while($processed < $limit) {
	$postlist = db_find('post', array('pid'=>array('>'=>$lastpid)), array('pid'=>1), 1, min(100, $limit - $processed));
	if(empty($postlist)) break;

	foreach($postlist as $post) {
		$pid = $post['pid'];
		$day = date('Ymd', $time);
		$attach_dir = $conf['upload_path']."attach/$day/";
		$attach_url = $conf['upload_url']."attach/$day/";
		xn_mkdir($attach_dir);

		$s = $post['message_fmt'];
		preg_match_all('#<img[^>]+src="(https?://[^"]+)"#i', $s, $m);
		$n = 0;
		foreach($m[1] as $url) {
			foreach($localurls as $localurl) {
				if(str_starts_with($url, $localurl)) continue 2;
			}
			$ext = strtolower(file_ext((string)parse_url($url, PHP_URL_PATH)));
			if(!in_array($ext, array('gif', 'jpg', 'jpeg', 'png', 'bmp'), TRUE)) continue;
			if(!remote_image_url_safe($url)) continue;

			$imgdata = http_get($url, '', 10, 1);
			$filesize = strlen((string)$imgdata);
			if($filesize < 10 || $filesize > 5242880) continue;

			$filename = xn_rand(16).'.'.$ext;
			if(!file_put_contents_try($attach_dir.$filename, $imgdata)) continue;
			$info = getimagesize($attach_dir.$filename);
			if($info === FALSE) {
				xn_unlink($attach_dir.$filename);
				continue;
			}

			attach_create(array(
				'tid'=>$post['tid'], 'pid'=>$pid, 'uid'=>$post['uid'],
				'filesize'=>$filesize, 'width'=>$info[0], 'height'=>$info[1],
				'filename'=>"$day/$filename", 'orgfilename'=>$filename,
				'filetype'=>'image', 'create_date'=>$time, 'comment'=>'',
				'downloads'=>0, 'isimage'=>1,
			));
			$s = str_replace($url, $attach_url.$filename, $s);
			$n++;
		}

		if($n > 0) {
			post__update($pid, array('message_fmt'=>$s, 'images'=>$post['images'] + $n));
		}
		$lastpid = $pid;
		kv_set('save_last_pid', $lastpid);
		$processed++;
		echo '.';
	}
}

echo "\n已处理 $processed 篇帖子。\n";
