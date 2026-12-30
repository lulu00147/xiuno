<?php
// 会话并发测试的写入进程：读取会话行 → 等待 → CAS 写入自己的标记
if(PHP_SAPI !== 'cli') exit('CLI only.');
$root = rtrim($argv[1], '/\\.').DIRECTORY_SEPARATOR;
$dbfile = (string)$argv[2];
$wid = (int)$argv[4];
$iters = (int)$argv[5];
include $root.'test/bootstrap.php';
$root = rtrim($root, '/\\.').DIRECTORY_SEPARATOR;
$conf = array(
	'db'=>array('type'=>'pdo_sqlite','pdo_sqlite'=>array('master'=>array('host'=>$dbfile,'tablepre'=>'bbs_'))),
	'cache'=>array('enable'=>FALSE),
	'tmp_path'=>dirname($dbfile).DIRECTORY_SEPARATOR, 'log_path'=>dirname($dbfile).DIRECTORY_SEPARATOR,
	'timezone'=>'Asia/Shanghai', 'auth_key'=>'k0123456789abcdef', 'online_hold_time'=>3600,
);
$_SERVER['conf']=$conf; $_SERVER['REMOTE_ADDR']='127.0.0.1'; $_SERVER['REQUEST_METHOD']='GET'; $_SERVER['REQUEST_URI']='/'; $_SERVER['time']=time();
include $root.'xiunophp/xiunophp.php';
include $root.'model/session.func.php';
// session.func.php 会定义 $sid=''，参数必须在其后赋值
$sid = (string)$argv[3];
$succ = 0; $fail = 0; $last = '';
for($i = 0; $i < $iters; $i++) {
	$row = db_find_one('session', array('sid'=>$sid));
	$g = is_array($row) ? $row : array('version'=>0);
	// 模拟请求：读取会话与写回之间有短暂间隔
	usleep(random_int(0, 2000));
	$mark = 'w'.$wid.'_'.$i;
	if(sess_write_cas($sid, array('data'=>$mark, 'useragent'=>'u'.$wid), $g) === TRUE) {
		$succ++;
		$last = $mark;
	} else {
		$fail++;
	}
}
echo json_encode(array('wid'=>$wid, 'succ'=>$succ, 'fail'=>$fail, 'last'=>$last)), PHP_EOL;