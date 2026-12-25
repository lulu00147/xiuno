<?php

// 仅使用 PHP 官方 Memcached 扩展
class cache_memcached {

	public $conf = array();
	public $link = NULL;
	public $cachepre = '';
	public $errno = 0;
	public $errstr = '';

	public function __construct(array $conf = array()) {
		if(!extension_loaded('Memcached')) {
			$this->error(-1, 'Memcached 扩展没有加载，请检查您的 PHP 版本');
			return;
		}
		$this->conf = $conf;
		$this->cachepre = $conf['cachepre'] ?? 'pre_';
	}

	public function connect() {
		if($this->link) return $this->link;
		if(!extension_loaded('Memcached')) return $this->error(-1, 'Memcached 扩展没有加载');
		$memcached = new Memcached();
		if(!$memcached->addServer($this->conf['host'] ?? 'localhost', (int)($this->conf['port'] ?? 11211))) {
			return $this->error(-1, '连接 Memcached 服务器失败。');
		}
		return $this->link = $memcached;
	}

	public function set($k, $v, $life = 0) {
		if(!$this->link && !$this->connect()) return FALSE;
		return $this->link->set($k, xn_json_encode($v), $life);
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
		$vals = $this->link->getMulti($keys);
		if($vals === FALSE) return FALSE;
		$r = array();
		foreach($keys as $k) $r[$k] = isset($vals[$k]) ? xn_json_decode($vals[$k]) : NULL;
		return $r;
	}
	public function delete($k) {
		if(!$this->link && !$this->connect()) return FALSE;
		return $this->link->delete($k);
	}

	public function truncate() {
		if(!$this->link && !$this->connect()) return FALSE;
		return $this->link->flush();
	}

	public function error($errno = 0, $errstr = '') {
		$this->errno = $errno;
		$this->errstr = $errstr;
		cache_error_log($this->errstr);
	}
}
