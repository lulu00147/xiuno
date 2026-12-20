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

function cache_key($k, $c) {
	$k = (string)$k;
	strlen($k) > 32 AND $k = hash('sha256', $k);
	return $c->cachepre.$k;
}

function cache_get($k, $c = NULL) {
	$c = $c ?: ($_SERVER['cache'] ?? NULL);
	if(!$c) return FALSE;
	return $c->get(cache_key($k, $c));
}

function cache_set($k, $v, $life = 0, $c = NULL) {
	$c = $c ?: ($_SERVER['cache'] ?? NULL);
	if(!$c) return FALSE;
	return $c->set(cache_key($k, $c), $v, $life);
}

function cache_delete($k, $c = NULL) {
	$c = $c ?: ($_SERVER['cache'] ?? NULL);
	if(!$c) return FALSE;
	return $c->delete(cache_key($k, $c));
}

// 尽量避免调用此方法，不会清理保存在 kv 中的数据，逐条 cache_delete() 比较保险
function cache_truncate($c = NULL) {
	$c = $c ?: ($_SERVER['cache'] ?? NULL);
	if(!$c) return FALSE;
	return $c->truncate();
}

?>
