<?php

// 如果环境支持，可以直接改为 redis get() set() 持久存储相关 API，提高速度。


// 无缓存
function kv__get($k) {
	global $time;
	$arr = db_find_one('kv', array('k'=>$k));
	if(!$arr) return NULL;
	if($arr['expiry'] && $arr['expiry'] <= $time) {
		db_delete('kv', array('k'=>$k));
		return NULL;
	}
	return xn_json_decode($arr['v']);
}
function kv_get($k) {
	strlen($k) > 32 AND $k = hash('sha256', $k);
	return kv__get($k);
}
function kv_set($k, $v, $life = 0) {
	global $time;
	strlen($k) > 32 AND $k = hash('sha256', $k);
	$expiry = $life ? $time + $life : 0;
	$tablepre = $_SERVER['db']->tablepre;
	$sql = "INSERT INTO `{$tablepre}kv` (`k`,`v`,`expiry`) VALUES (?,?,?) ON CONFLICT(`k`) DO UPDATE SET `v`=excluded.`v`, `expiry`=excluded.`expiry`";
	return db_exec_params($sql, array($k, xn_json_encode($v), $expiry));
}
function kv_delete($k) {
	strlen($k) > 32 AND $k = hash('sha256', $k);
	$r = db_delete('kv', array('k'=>$k));
	return $r;
}
