<?php
// 队列并发弹出的消费进程：持续 queue_pop 直到队列为空
if(PHP_SAPI !== 'cli') exit('CLI only.');
$root = rtrim($argv[1], '/\\').DIRECTORY_SEPARATOR;
$dbfile = (string)$argv[2];
include $root.'test/bootstrap.php';
$root = rtrim($root, '/\\').DIRECTORY_SEPARATOR;
$conf = array(
	'db'=>array('type'=>'pdo_sqlite','pdo_sqlite'=>array('master'=>array('host'=>$dbfile,'tablepre'=>'bbs_'))),
	'cache'=>array('enable'=>FALSE),
	'tmp_path'=>dirname($dbfile).DIRECTORY_SEPARATOR, 'log_path'=>dirname($dbfile).DIRECTORY_SEPARATOR,
	'timezone'=>'Asia/Shanghai', 'auth_key'=>'k0123456789abcdef',
);
$_SERVER['conf']=$conf; $_SERVER['REMOTE_ADDR']='127.0.0.1'; $_SERVER['REQUEST_METHOD']='GET'; $_SERVER['REQUEST_URI']='/'; $_SERVER['time']=time();
include $root.'xiunophp/xiunophp.php';
foreach(array('misc','form','check','group','forum','forum_access','user','thread','thread_top','post','attach','mythread','runtime','kv','queue','modlog','cron','session','plugin') as $m) include $root.'model/'.$m.'.func.php';
$got = array();
while(TRUE) {
	$v = queue_pop('q');
	if($v === FALSE) break;
	$got[] = (int)$v;
	if(count($got) > 400) break;
}
echo json_encode($got), PHP_EOL;