<?php

/*
	php 默认的 session 采用文件存储，并使用 flock() 文件锁避免并发访问；这里使用数据表存储会话。
*/
$sid = '';
$g_session = array();
$g_session_fetch = array(); // strict mode 下 validateId() 已取到的行，供 read() 复用，少一次 SELECT

function sess_open($save_path, $session_name) {
	return TRUE;
}

function sess_close() {
	return TRUE;
}

function sess_read($sid) {
	global $g_session, $g_session_fetch;
	if(empty($sid)) {
		sess_new(session_id());
		return '';
	}
	if(isset($g_session_fetch[$sid])) {
		$arr = $g_session_fetch[$sid];
		unset($g_session_fetch[$sid]);
	} else {
		$arr = db_find_one('session', array('sid'=>$sid));
	}
	if(empty($arr)) {
		sess_new($sid);
		return '';
	}
	if($arr['bigdata'] == 1) {
		$arr2 = db_find_one('session_data', array('sid'=>$sid));
		if(empty($arr2)) {
			// session_data 行缺失，回退为空数据并修复 bigdata 标记
			$arr['data'] = '';
			$arr['bigdata'] = 0;
			db_update('session', array('sid'=>$sid), array('bigdata'=>0));
		} else {
			$arr['data'] = $arr2['data'];
		}
	}
	$g_session = $arr;
	return $arr['data'];
}

function sess_new($sid) {
	global $time, $longip, $g_session;
	$arr = array(
		'sid'=>$sid,
		'uid'=>0,
		'fid'=>0,
		'url'=>_SERVER('REQUEST_URI_NO_PATH', ''),
		'last_date'=>$time,
		'data'=>'',
		'ip'=>$longip,
		'useragent'=>(string)_SERVER('HTTP_USER_AGENT', ''),
		'bigdata'=>0,
		'version'=>0,
	);
	$g_session = $arr;
	db_insert('session', $arr);
}

// 重新启动 session，抛弃内存中的 _SESSION 数据并从数据库重新加载
function sess_restart() {
	global $sid;
	session_decode(sess_read($sid));
}

// 登录/退出后重建会话 ID，防止会话固定；同时为新 SID 建立数据行（自定义 handler 不会自动复制）
function sess_regenerate() {
	global $sid, $g_session, $time, $longip;
	$old = $sid;
	session_regenerate_id(TRUE);
	$sid = session_id();
	if($sid === '' || $sid === $old) return;
	$arr = array(
		'sid'=>$sid,
		'uid'=>intval(_SESSION('uid')),
		'fid'=>intval(_SESSION('fid')),
		'url'=>_SERVER('REQUEST_URI_NO_PATH', ''),
		'last_date'=>$time,
		'data'=>'',
		'ip'=>$longip,
		'useragent'=>(string)_SERVER('HTTP_USER_AGENT', ''),
		'bigdata'=>0,
		'version'=>0,
	);
	db_delete('session_data', array('sid'=>$sid));
	$exists = db_find_one('session', array('sid'=>$sid));
	if($exists) {
		db_update('session', array('sid'=>$sid), $arr);
		$arr['version'] = intval($exists['version']);
	} else {
		db_insert('session', $arr);
	}
	$g_session = $arr;
}

// 将会话写回数据库，使用 version CAS 避免覆盖其他请求的修改
function sess_write($sid, $data) {
	global $g_session, $time, $longip, $conf;
	if(empty($g_session)) return TRUE;
	
	$uid = intval(_SESSION('uid'));
	$fid = intval(_SESSION('fid'));
	unset($_SESSION['uid'], $_SESSION['fid']);
	$data = session_encode() ?: '';
	
	$arr = array(
		'uid'=>$uid,
		'fid'=>$fid,
		'url'=>_SERVER('REQUEST_URI_NO_PATH', ''),
		'last_date'=>$time,
		'data'=>$data,
		'ip'=>$longip,
		'useragent'=>(string)_SERVER('HTTP_USER_AGENT', ''),
		'bigdata'=>0,
	);
	
	// 开启 session 延迟更新，减轻压力，会导致不重要的数据(useragent,url)显示有些延迟，单位为秒。
	$session_delay_update_on = !empty($conf['session_delay_update']) && $time - $g_session['last_date'] < $conf['session_delay_update'];
	if($session_delay_update_on) {
		unset($arr['fid'], $arr['url'], $arr['last_date']);
	}
	
	$sess_update = function(array $update) use ($sid, &$g_session) {
		$version = intval($g_session['version'] ?? 0);
		for($i = 0; $i < 3; $i++) {
			$update['version'] = $version + 1;
			$n = db_update('session', array('sid'=>$sid, 'version'=>$version), $update);
			if($n === FALSE) return FALSE;
			if($n > 0) {
				$g_session['version'] = $version + 1;
				return TRUE;
			}
			$latest = db_find_one('session', array('sid'=>$sid));
			if(empty($latest)) return FALSE;
			$version = intval($latest['version']);
		}
		return FALSE;
	};
	
	$len = strlen($data);
	if($len <= 255) {
		$update = array_diff_value($arr, $g_session);
		$update AND $sess_update($update);
		if($g_session['bigdata'] == 1) {
			db_delete('session_data', array('sid'=>$sid));
		}
	} else {
		$arr['data'] = '';
		$arr['bigdata'] = 1;
		$update = array_diff_value($arr, $g_session);
		$update AND $sess_update($update);
		if($g_session['bigdata'] == 0) {
			db_replace('session_data', array('sid'=>$sid, 'last_date'=>$time, 'data'=>$data));
		} else {
			$arr2 = array('data'=>$data, 'last_date'=>$time);
			if($session_delay_update_on) unset($arr2['last_date']);
			$update2 = array_diff_value($arr2, $g_session);
			$update2 AND db_update('session_data', array('sid'=>$sid), $update2);
		}
	}
	$g_session = array_merge($g_session, $arr);
	return TRUE;
}

function sess_destroy($sid) {
	db_delete('session', array('sid'=>$sid));
	db_delete('session_data', array('sid'=>$sid));
	return TRUE;
}

function sess_gc($maxlifetime) {
	global $time;
	$expiry = $time - $maxlifetime;
	$n = db_delete('session', array('last_date'=>array('<'=>$expiry)));
	$m = db_delete('session_data', array('last_date'=>array('<'=>$expiry)));
	return ($n === FALSE || $m === FALSE) ? FALSE : $n + $m;
}

class xn_session_handler implements SessionHandlerInterface, SessionIdInterface, SessionUpdateTimestampHandlerInterface {

	public function open($path, $name): bool {
		return sess_open($path, $name);
	}

	public function close(): bool {
		return sess_close();
	}

	public function read($id): string|false {
		return sess_read($id);
	}

	public function write($id, $data): bool {
		return sess_write($id, $data);
	}

	public function destroy($id): bool {
		return sess_destroy($id);
	}

	public function gc($max_lifetime): int|false {
		return sess_gc($max_lifetime);
	}

	public function create_sid(): string {
		return bin2hex(random_bytes(16));
	}

	public function validateId($id): bool {
		$arr = db_find_one('session', array('sid'=>$id));
		if(empty($arr)) return FALSE;
		$GLOBALS['g_session_fetch'][$id] = $arr;
		return TRUE;
	}

	public function updateTimestamp($id, $data): bool {
		return sess_write($id, $data);
	}
}

function sess_start() {
	global $conf, $sid;
	ini_set('session.name', 'bbs_sid');
	ini_set('session.use_cookies', 'On');
	ini_set('session.use_only_cookies', 'On');
	ini_set('session.use_strict_mode', 'On');
	$cookie_path = trim((string)($conf['cookie_path'] ?? ''));
	$cookie_path === '' AND $cookie_path = '/';
	ini_set('session.cookie_domain', (string)($conf['cookie_domain'] ?? ''));
	ini_set('session.cookie_path', $cookie_path);
	ini_set('session.cookie_secure', request_is_https() ? 'On' : 'Off');
	ini_set('session.cookie_lifetime', 8640000);
	ini_set('session.cookie_httponly', 'On');
	ini_set('session.cookie_samesite', 'Lax');
	ini_set('session.gc_maxlifetime', (string)($conf['online_hold_time'] ?? 3600));
	ini_set('session.gc_probability', '1');
	ini_set('session.gc_divisor', '500');
	
	session_set_save_handler(new xn_session_handler(), FALSE);
	// 这个必须有，否则 ZEND 会提前释放 $db 资源
	register_shutdown_function('session_write_close');
	session_start();
	$sid = session_id();
	return $sid;
}

function online_count() {
	return db_count('session');
}
