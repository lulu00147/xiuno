<?php

// 判断 URL 的协议与解析出的全部 IP 是否均为公网地址（防 SSRF）
function http_url_is_public(string $url): bool {
	$p = parse_url($url);
	if($p === FALSE || empty($p['scheme']) || empty($p['host'])) return FALSE;
	if(!in_array(strtolower($p['scheme']), array('http', 'https'), TRUE)) return FALSE;
	$host = trim($p['host'], '[]');
	if(filter_var($host, FILTER_VALIDATE_IP)) {
		$ips = array($host);
	} else {
		$ips = array();
		$records = dns_get_record($host, DNS_A | DNS_AAAA);
		if(is_array($records)) {
			foreach($records as $r) {
				isset($r['ip']) AND $ips[] = $r['ip'];
				isset($r['ipv6']) AND $ips[] = $r['ipv6'];
			}
		}
		if(!$ips) {
			$v4 = gethostbynamel($host);
			$v4 AND $ips = $v4;
		}
	}
	if(!$ips) return FALSE;
	foreach($ips as $ip) {
		if(!filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE)) return FALSE;
	}
	return TRUE;
}

// 相对 Location 解析为绝对 URL
function http_url_join(string $base, string $loc): string {
	if(preg_match('#^https?://#i', $loc)) return $loc;
	$p = parse_url($base);
	$scheme = $p['scheme'] ?? 'http';
	$host = $p['host'] ?? '';
	isset($p['port']) AND $host .= ':'.$p['port'];
	if(str_starts_with($loc, '//')) return $scheme.':'.$loc;
	if(str_starts_with($loc, '/')) return $scheme.'://'.$host.$loc;
	$dir = isset($p['path']) ? preg_replace('#/[^/]*$#', '/', $p['path']) : '/';
	if($loc === '' || $loc[0] === '?') return $scheme.'://'.$host.(isset($p['path']) ? $p['path'] : '/').$loc;
	return $scheme.'://'.$host.$dir.$loc;
}

// 统一 curl 请求：禁止自动重定向，逐跳校验公网地址并限制响应大小
function http_request($url, $method = 'GET', $post = '', $cookie = '', $timeout = 30, $times = 3, $options = array()) {
	$options += array(
		'follow_redirects' => TRUE,
		'max_redirects' => 5,
		'max_size' => 4194304,
		'public_only' => TRUE,
		'headers' => array(),
	);
	if(!extension_loaded('curl')) return xn_error(-1, 'curl extension not loaded');
	is_array($post) AND $post = http_build_query($post);
	is_array($cookie) AND $cookie = http_build_query($cookie);
	$method = strtoupper($method);
	$err = '';
	$attempt = max(1, (int)$times);
	while($attempt-- > 0) {
		$current = $url;
		$redirects = 0;
		while(TRUE) {
			if(!preg_match('#^https?://#i', $current)) {
				$err = 'invalid url scheme';
				$result = FALSE;
				break;
			}
			if($options['public_only'] && !http_url_is_public($current)) {
				$err = 'url is not a public address';
				$result = FALSE;
				break;
			}
			$body = '';
			$location = '';
			$limit = (int)$options['max_size'];
			$ch = curl_init($current);
			$header = array('X-Requested-With: XMLHttpRequest');
			foreach((array)$options['headers'] as $h) $header[] = $h;
			if($cookie !== '') $header[] = 'Cookie: '.$cookie;
			$curlopt = array(
				CURLOPT_RETURNTRANSFER => TRUE,
				CURLOPT_HEADER => FALSE,
				CURLOPT_HTTPHEADER => $header,
				CURLOPT_USERAGENT => (string)_SERVER('HTTP_USER_AGENT', 'XiunoBBS'),
				CURLOPT_SSL_VERIFYPEER => TRUE,
				CURLOPT_SSL_VERIFYHOST => 2,
				CURLOPT_FOLLOWLOCATION => FALSE,
				CURLOPT_TIMEOUT => $timeout,
				CURLOPT_CONNECTTIMEOUT => $timeout,
				CURLOPT_HEADERFUNCTION => function($ch, $line) use (&$location) {
					if(stripos($line, 'location:') === 0) $location = trim(substr($line, 9));
					return strlen($line);
				},
				CURLOPT_WRITEFUNCTION => function($ch, $chunk) use (&$body, $limit) {
					if(strlen($body) + strlen($chunk) > $limit) return 0;
					$body .= $chunk;
					return strlen($chunk);
				},
			);
			if(defined('CURLOPT_PROTOCOLS_STR')) {
				$curlopt[CURLOPT_PROTOCOLS_STR] = 'http,https';
				$curlopt[CURLOPT_REDIR_PROTOCOLS_STR] = 'http,https';
			}
			curl_setopt_array($ch, $curlopt);
			if($method === 'POST') {
				curl_setopt($ch, CURLOPT_POST, TRUE);
				curl_setopt($ch, CURLOPT_POSTFIELDS, $post);
			}
			curl_exec($ch);
			$status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
			if($body === '' && $status === 0) {
				$err = curl_error($ch);
				$result = FALSE;
			} elseif($options['follow_redirects'] && $status >= 300 && $status < 400 && $location !== '') {
				if(++$redirects > $options['max_redirects']) {
					$err = 'too many redirects';
					$result = FALSE;
				} else {
					$current = http_url_join($current, $location);
					unset($ch);
					continue;
				}
			} else {
				$result = $body;
			}
			unset($ch);
			break;
		}
		if($result !== FALSE) return $result;
	}
	return xn_error(-1, 'http request failed: '.$err);
}

// 安全请求一个 URL（默认仅允许公网地址）
function http_get($url, $cookie = '', $timeout = 30, $times = 3, $options = array()) {
	return http_request($url, 'GET', '', $cookie, $timeout, $times, $options);
}

function http_post($url, $post = '', $cookie = '', $timeout = 30, $times = 3, $options = array()) {
	return http_request($url, 'POST', $post, $cookie, $timeout, $times, $options);
}

// 并发抓取数据，依赖官方 curl 扩展，一般在命令行下执行。
function http_multi_get($urls, $timeout = 3) {
	$data = array_fill_keys(array_keys($urls), FALSE);
	if(!$urls) return $data;

	$multi = curl_multi_init();
	$conn = array();
	foreach($urls as $i => $url) {
		if(!preg_match('#^https?://#i', (string)$url) || !http_url_is_public((string)$url)) continue;
		$ch = curl_init($url);
		curl_setopt_array($ch, array(
			CURLOPT_RETURNTRANSFER => TRUE,
			CURLOPT_CONNECTTIMEOUT => $timeout,
			CURLOPT_TIMEOUT => $timeout,
			CURLOPT_FOLLOWLOCATION => FALSE,
			CURLOPT_SSL_VERIFYPEER => TRUE,
			CURLOPT_SSL_VERIFYHOST => 2,
		));
		curl_multi_add_handle($multi, $ch);
		$conn[$i] = $ch;
	}

	// PHP 8 下 curl_multi_exec() 不再返回 CURLM_CALL_MULTI_PERFORM，只需按 active 循环。
	do {
		$status = curl_multi_exec($multi, $active);
		if($active && curl_multi_select($multi) === -1) {
			usleep(100); // 无描述符时短暂休眠，避免 CPU 空转
		}
	} while($status === CURLM_OK && $active > 0);

	foreach($conn as $i => $ch) {
		$data[$i] = curl_multi_getcontent($ch);
		curl_multi_remove_handle($multi, $ch);
		unset($ch);
	}
	curl_multi_close($multi);
	return $data;
}

// 获取 http://xxx.com/path/
function http_url_path() {
	$port = _SERVER('SERVER_PORT');
	//$portadd = ($port == 80 ? '' : ':'.$port);
	$host = _SERVER('HTTP_HOST');  // host 里包含 port
	$https = strtolower(_SERVER('HTTPS', 'off'));
	$proto = strtolower(_SERVER('HTTP_X_FORWARDED_PROTO'));
	$self = (string)_SERVER('PHP_SELF', '/');
	$path = substr($self, 0, (int)strrpos($self, '/'));
	$http = (($port == 443) || $proto == 'https' || ($https && $https != 'off')) ? 'https' : 'http';
	return  "$http://$host$path/";
}

// parse_str() 遇到 NUL 字节会抛出 ValueError，提前返回空数组
function xn_parse_str($string, &$result) {
	$result = array();
	if(strpos($string, "\0") !== FALSE) return;
	parse_str($string, $result);
}

/**
 * URL format: http://www.domain.com/demo/?user-login.htm?a=b&c=d
 * URL format: http://www.domain.com/demo/?user-login.htm&a=b&c=d
 * URL format: http://www.domain.com/demo/user-login.htm?a=b&c=d
 * URL format: http://www.domain.com/demo/user-login.htm&a=b&c=d
 * array(
 *     0 => user,
 *     1 => login
 *     a => b
 *     c => d
 * )
 */
function xn_url_parse($request_url) {
	// 处理: /demo/?user-login.htm?a=b&c=d
	// 结果：/demo/user-login.htm?a=b&c=d
	$request_url = str_replace('/?', '/', $request_url);
	$arr = parse_url($request_url);
	
	$q = array_value($arr, 'path');
	$pos = strrpos($q, '/');
	$pos === FALSE && $pos = -1;
	$q = substr($q, $pos + 1); // 截取最后一个 / 后面的内容
	// 查找第一个 ? & 进行分割
	$sep = strpos($q, '?') === FALSE ? strpos($q, '&') : FALSE;
	if($sep !== FALSE) {
		// 对后半部分截取，并且分析
		$front = substr($q, 0, $sep);
		$behind = substr($q, $sep + 1);
	} else {
		$front = $q;
		$behind = '';
	}
	
	if(substr($front, -4) == '.htm') $front = substr($front, 0, -4);
	$r = $front ? (array)explode('-', $front) : array();
	
	// 将后半部分合并
	$arr1 = $arr2 = $arr3 = array();
	$behind AND xn_parse_str($behind, $arr1);
	
	// 将 xxx.htm?a=b&c=d 放到后面，并且修正 $_GET
	if(!empty($arr['query'])) {
		xn_parse_str($arr['query'], $arr2);
	} else {
		!empty($_GET) AND $_GET = array();
	}
	$arr3 = $arr1 + $arr2;
	if($arr3) {
		//array_diff_key($arr3, $_GET) || array_diff_key($_GET, $arr3);
		count($arr3) != count($_GET) AND $_GET = $arr3;
	} else {
		!empty($_GET) AND $_GET = array();
	}
	$r += $arr3;
	
	$_SERVER['REQUEST_URI_NO_PATH'] = substr($_SERVER['REQUEST_URI'], strrpos($_SERVER['REQUEST_URI'], '/') + 1);
	
	// 是否开启 /user/login 这种格式的 URL
	$conf = _SERVER('conf');
	if(!empty($conf['url_rewrite_on']) && $conf['url_rewrite_on'] == 3) {
		$r = xn_url_parse_path_format($_SERVER['REQUEST_URI']) + $r;
	}

	isset($r[0]) AND $r[0] == 'index.php' AND $r[0] = 'index';
	return $r;
}

// 将参数添加到 URL
function xn_url_add_arg($url, $k, $v) {
	$pos = strpos($url, '.htm');
	if($pos === FALSE) {
		return strpos($url, '?') === FALSE ? $url."?$k=$v" : $url."&$k=$v";
	} else {
		return substr($url, 0, $pos).'-'.$v.substr($url, $pos);
	}
}

/**
 * 支持 URL format: http://www.domain.com/user/login?a=1&b=2
 * array(
 *     0 => user,
 *     1 => login,
 *     a => 1,
 *     b => 2
 * )
 */
function xn_url_parse_path_format($s) {
	$get = array();
	substr($s, 0, 1) == '/' AND $s = substr($s, 1);
	$arr = explode('/', $s);
	$get = $arr;
	$last = array_pop($arr);
	if(strpos($last, '?') !== FALSE) {
		$get = $arr;
		$arr1 = explode('?', $last);
		xn_parse_str($arr1[1], $arr2);
		$get[] = $arr1[0];
		$get = array_merge($get, $arr2);
	}
	return $get;
}
