<?php

function cache_new($cacheconf, $db = NULL) {
	// 缓存初始化不建立连接，真正使用时才连接
	if(empty($cacheconf) || empty($cacheconf['enable'])) return NULL;
	$type = $cacheconf['type'] ?? '';
	switch ($type) {
		case 'redis': return new cache_redis($cacheconf['redis'] ?? array());
		case 'memcached': return new cache_memcached($cacheconf['memcached'] ?? array());
		case 'db':
			$conf = $cacheconf['db'] ?? array();
			$db AND $conf['db'] = $db;
			return new cache_db($conf);
		default: return xn_error(-1, '不支持的 cache type:'.$type);
	}
}

// 请求级预取池：批量读取的缓存值存放在内存中，后续 cache_get 直接命中
$g_cache_prefetch = array();

// 统一解析当前缓存实例，允许函数显式传入以覆盖全局缓存
function cache_instance($c = NULL) {
	return $c ?: ($_SERVER['cache'] ?? NULL);
}

// 缓存驱动错误日志统一出口
function cache_error_log($errstr) {
	DEBUG AND error_log('Cache Error:'.$errstr);
}

function cache_key($k, $c) {
	return $c->cachepre.xn_key_normalize($k);
}

// 请求级批量预取：一次查询取回多个缓存键并放入内存池（未命中记 NULL，后续不再回查）
function cache_prefetch($keys, $c = NULL) {
	global $g_cache_prefetch;
	$c = cache_instance($c);
	if(!$c) return FALSE;
	$keymap = array();
	foreach((array)$keys as $k) $keymap[] = cache_key($k, $c);
	if(!$keymap) return TRUE;
	if(!method_exists($c, 'get_multi')) return FALSE;
	$vals = $c->get_multi($keymap);
	if($vals === FALSE) return FALSE;
	foreach($keymap as $key) {
		$g_cache_prefetch[$key] = array_key_exists($key, $vals) ? $vals[$key] : NULL;
	}
	return TRUE;
}

function cache_get($k, $c = NULL) {
	global $g_cache_prefetch;
	$c = cache_instance($c);
	if(!$c) return FALSE;
	$key = cache_key($k, $c);
	if(array_key_exists($key, $g_cache_prefetch)) return $g_cache_prefetch[$key];
	return $c->get($key);
}

function cache_set($k, $v, $life = 0, $c = NULL) {
	global $g_cache_prefetch;
	$c = cache_instance($c);
	if(!$c) return FALSE;
	$key = cache_key($k, $c);
	$r = $c->set($key, $v, $life);
	if($r !== FALSE && array_key_exists($key, $g_cache_prefetch)) $g_cache_prefetch[$key] = $v;
	return $r;
}

function cache_delete($k, $c = NULL) {
	global $g_cache_prefetch;
	$c = cache_instance($c);
	if(!$c) return FALSE;
	$key = cache_key($k, $c);
	unset($g_cache_prefetch[$key]);
	return $c->delete($key);
}

// 尽量避免调用此方法，不会清理保存在 kv 中的数据，逐条 cache_delete() 比较保险
function cache_truncate($c = NULL) {
	global $g_cache_prefetch;
	$c = cache_instance($c);
	if(!$c) return FALSE;
	$g_cache_prefetch = array();
	return $c->truncate();
}

?>
