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
	$path = $p['path'] ?? '/';
	if($loc === '' || $loc[0] === '?') return $scheme.'://'.$host.$path.$loc;
	$dir = preg_replace('#/[^/]*$#', '/', $path);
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
		$req_method = $method;
		$req_post = $post;
		$retry = FALSE;
		while(TRUE) {
			if(!preg_match('#^https?://#i', $current)) {
				$err = 'invalid url scheme';
				break;
			}
			if($options['public_only'] && !http_url_is_public($current)) {
				$err = 'url is not a public address';
				break;
			}
			$body = '';
			$location = '';
			$limit = (int)$options['max_size'];
			$header = array('X-Requested-With: XMLHttpRequest');
			foreach((array)$options['headers'] as $h) $header[] = $h;
			if($cookie !== '') $header[] = 'Cookie: '.$cookie;
			$ch = curl_init($current);
			curl_setopt_array($ch, array(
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
			));
			if($req_method === 'POST') {
				curl_setopt($ch, CURLOPT_POST, TRUE);
				curl_setopt($ch, CURLOPT_POSTFIELDS, $req_post);
			}
			$ok = curl_exec($ch);
			if($ok === FALSE) {
				$err = curl_error($ch);
				unset($ch);
				$retry = TRUE; // 仅网络层失败重试，URL/公网校验等确定性错误直接返回
				break;
			}
			$status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
			unset($ch);
			if($options['follow_redirects'] && $status >= 300 && $status < 400 && $location !== '') {
				if(++$redirects > (int)$options['max_redirects']) {
					$err = 'too many redirects';
					break;
				}
				// 与浏览器一致：301/302/303 将 POST 转为 GET，307/308 保留原方法
				if($req_method === 'POST' && in_array($status, array(301, 302, 303), TRUE)) {
					$req_method = 'GET';
					$req_post = '';
				}
				$current = http_url_join($current, $location);
				continue;
			}
			if($status < 200 || $status >= 300) {
				return xn_error(-1, 'http request failed: http status: '.$status);
			}
			return $body;
		}
		if($retry) continue;
		return xn_error(-1, 'http request failed: '.$err);
	}
	return xn_error(-1, 'http request failed: '.$err);
}

// 安全请求一个 URL（默认仅允许公网地址）
function http_get($url, $cookie = '', $timeout = 30, $times = 3, $options = array()) {
	return http_request($url, 'GET', '', $cookie, $timeout, $times, $options);
}

// 获取当前站点的根地址（可信代理场景由 request_is_https 判定协议）
function http_url_path() {
	$host = (string)_SERVER('HTTP_HOST', '');
	$self = (string)_SERVER('PHP_SELF', '/');
	$path = substr($self, 0, (int)strrpos($self, '/'));
	return (request_is_https() ? 'https' : 'http')."://$host$path/";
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
 */
function xn_url_parse($request_url) {
	$request_url = (string)$request_url;
	$pos = strpos($request_url, '?');
	if($pos !== FALSE && $pos > 0 && $request_url[$pos - 1] === '/') {
		$request_url = substr($request_url, 0, $pos).substr($request_url, $pos + 1);
	}
	$arr = parse_url($request_url);
	$arr === FALSE AND $arr = array();
	
	$q = (string)array_value($arr, 'path', '');
	$pos = strrpos($q, '/');
	$pos === FALSE AND $pos = -1;
	$q = substr($q, $pos + 1);
	$sep = strpos($q, '?') === FALSE ? strpos($q, '&') : FALSE;
	if($sep !== FALSE) {
		$front = substr($q, 0, $sep);
		$behind = substr($q, $sep + 1);
	} else {
		$front = $q;
		$behind = '';
	}
	
	if(str_ends_with($front, '.htm') || str_ends_with($front, '.php')) $front = substr($front, 0, -4);
	$r = $front !== '' ? explode('-', $front) : array();
	
	$arr1 = $arr2 = array();
	$behind !== '' AND xn_parse_str($behind, $arr1);
	if(!empty($arr['query'])) {
		xn_parse_str($arr['query'], $arr2);
	} else {
		!empty($_GET) AND $_GET = array();
	}
	$arr3 = $arr1 + $arr2;
	if($arr3) {
		count($arr3) != count($_GET) AND $_GET = $arr3;
	} else {
		!empty($_GET) AND $_GET = array();
	}
	$r += $arr3;
	
	$uri = (string)_SERVER('REQUEST_URI', '');
	$qpos = strpos($uri, '?');
	$path = $qpos === FALSE ? $uri : substr($uri, 0, $qpos);
	$pos = strrpos($path, '/');
	$_SERVER['REQUEST_URI_NO_PATH'] = substr($uri, $pos === FALSE ? 0 : $pos + 1);
	
	$conf = _SERVER('conf');
	// 伪静态 2/3 的请求路径都是 /route/param 形式（模式 2 只是生成链接时多一个 ?），统一按路径格式解析
	if(!empty($conf['url_rewrite_on']) && (int)$conf['url_rewrite_on'] >= 2) {
		// 用传入的 URL 而非全局 REQUEST_URI，保证函数只依赖入参
		$r = xn_url_parse_path_format($request_url) + $r;
	}
	return $r;
}

// 支持 URL format: http://www.domain.com/user/login?a=1&b=2
function xn_url_parse_path_format($s) {
	$s = (string)$s;
	substr($s, 0, 1) === '/' AND $s = substr($s, 1);
	$arr = explode('/', $s);
	$last = array_pop($arr);
	$get = $arr;
	// 查询串可能以 ? 或 & 开头（模式 2 的附加参数落在规范化后的路径尾部）
	$pos = strcspn($last, '?&');
	if($pos < strlen($last)) {
		$query = substr($last, $pos + 1);
		$last = substr($last, 0, $pos);
		xn_parse_str($query, $params);
		// 用 + 保留位置路由的数字键，避免 array_merge 重排后查询串数字键篡改路由参数
		$get[] = $last;
		$get = $get + $params;
	} else {
		$get[] = $last;
	}
	return $get;
}
