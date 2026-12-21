<?php

// 如果环境支持，可以直接改为 redis get() set() 持久存储相关 API，提高速度。

function kv_key($k) {
	$k = (string)$k;
	return strlen($k) > 32 ? hash('sha256', $k) : $k;
}

// 无缓存
function kv_get($k) {
	global $time;
	$k = kv_key($k);
	$arr = db_find_one('kv', array('k'=>$k));
	if(!$arr) return NULL;
	if($arr['expiry'] && $arr['expiry'] <= $time) {
		db_delete('kv', array('k'=>$k));
		return NULL;
	}
	return xn_json_decode($arr['v']);
}
function kv_set($k, $v, $life = 0) {
	global $time;
	$expiry = $life ? $time + $life : 0;
	return db_upsert('kv', array('k'=>kv_key($k), 'v'=>xn_json_encode($v), 'expiry'=>$expiry));
}
function kv_delete($k) {
	return db_delete('kv', array('k'=>kv_key($k)));
}
