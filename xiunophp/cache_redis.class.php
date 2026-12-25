<?php

class cache_redis {
	
	public $conf = array();
	public $link = NULL;
	public $cachepre = '';
	public $errno = 0;
	public $errstr = '';
	
	public function __construct($conf = array()) {
		if(!extension_loaded('Redis')) {
			$this->error(-1, 'Redis 扩展没有加载');
			return;
		}
		$this->conf = $conf;
		$this->cachepre = $conf['cachepre'] ?? 'pre_';
	}
	
	public function connect() {
		if($this->link) return $this->link;
		if(!extension_loaded('Redis')) return $this->error(-1, 'Redis 扩展没有加载');
		$redis = new Redis();
		if(!$redis->connect($this->conf['host'] ?? 'localhost', (int)($this->conf['port'] ?? 6379))) {
			return $this->error(-1, '连接 Redis 服务器失败。');
		}
		return $this->link = $redis;
	}
	
	public function set($k, $v, $life = 0) {
		if(!$this->link && !$this->connect()) return FALSE;
		$s = xn_json_encode($v);
		return $life ? $this->link->setex($k, $life, $s) : $this->link->set($k, $s);
	}
	
	public function get($k) {
		if(!$this->link && !$this->connect()) return FALSE;
		$r = $this->link->get($k);
		return $r === FALSE ? NULL : xn_json_decode($r);
	}
	
	public function get_multi(array $keys) {
		if(!$this->link && !$this->connect()) return FALSE;
		$keys = array_values($keys);
		if(!$keys) return array();
		$vals = $this->link->mget($keys);
		if($vals === FALSE) {
			$this->error(-1, 'Redis mget failed');
			return FALSE;
		}
		$r = array();
		foreach($keys as $i=>$k) {
			$v = $vals[$i] ?? FALSE;
			$r[$k] = $v === FALSE ? NULL : xn_json_decode($v);
		}
		return $r;
	}
	public function delete($k) {
		if(!$this->link && !$this->connect()) return FALSE;
		return $this->link->del($k) > 0;
	}
	
	public function truncate() {
		if(!$this->link && !$this->connect()) return FALSE;
		return $this->link->flushdb();
	}
	
	public function error($errno = 0, $errstr = '') {
		$this->errno = $errno;
		$this->errstr = $errstr;
		cache_error_log($this->errstr);
	}
}
