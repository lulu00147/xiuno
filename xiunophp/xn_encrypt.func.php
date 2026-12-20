<?php

// 使用配置文件中的 key（不再探测已废弃的 xiuno.so 扩展）。
function xn_key(): string {
	$conf = _SERVER('conf');
	return isset($conf['auth_key']) ? (string)$conf['auth_key'] : '';
}

// 安全的加密 key，过期时间 100 秒，一般用作数据传输和校验。
function xn_safe_key(): string {
	$time = _SERVER('time');
	$useragent = _SERVER('useragent');
	$key = xn_key();
	$behind = intval(substr($time, -2, 2));
	$t = $behind > 80 ? $time - 20 : ($behind < 20 ? $time - 40 : $time); // 修正范围，防止进位，有效时间窗口
	$front = substr($t, 0, -2);
	return md5($key.$useragent.$front);
}

function xn_encrypt(string $txt, string $key = ''): string {
	$key === '' AND $key = xn_key();
	return xn_urlencode(base64_encode(xxtea_encrypt($txt, $key)));
}

function xn_decrypt(string $txt, string $key = ''): string {
	$key === '' AND $key = xn_key();
	return xxtea_decrypt(base64_decode(xn_urldecode($txt)), $key);
}

// XXTEA 纯 PHP 实现（官方运行时无需任何外部扩展）。
function xxtea_long2str(array $v, bool $w): string {
	$len = count($v);
	$n = ($len - 1) << 2;
	if($w) {
		$m = $v[$len - 1];
		if(($m < $n - 3) || ($m > $n)) return '';
		$n = $m;
	}
	$s = '';
	for($i = 0; $i < $len; $i++) $s .= pack('V', $v[$i]);
	return $w ? substr($s, 0, $n) : $s;
}

function xxtea_str2long(string $s, bool $w): array {
	$v = unpack('V*', $s.str_repeat("\0", (4 - strlen($s) % 4) & 3));
	$v = array_values($v);
	if($w) $v[count($v)] = strlen($s);
	return $v;
}

function xxtea_int32(int $n): int {
	while($n >= 2147483648) $n -= 4294967296;
	while($n <= -2147483649) $n += 4294967296;
	return $n;
}

function xxtea_encrypt(string $str, string $key): string {
	if($str === '') return '';
	$v = xxtea_str2long($str, TRUE);
	$k = xxtea_str2long($key, FALSE);
	for($i = count($k); $i < 4; $i++) $k[$i] = 0;
	$n = count($v) - 1;
	$z = $v[$n];
	$y = $v[0];
	$delta = 0x9E3779B9;
	$q = floor(6 + 52 / ($n + 1));
	$sum = 0;
	while(0 < $q--) {
		$sum = xxtea_int32($sum + $delta);
		$e = $sum >> 2 & 3;
		for($p = 0; $p < $n; $p++) {
			$y = $v[$p + 1];
			$mx = xxtea_int32((($z >> 5 & 0x07ffffff) ^ $y << 2) + (($y >> 3 & 0x1fffffff) ^ $z << 4)) ^ xxtea_int32(($sum ^ $y) + ($k[$p & 3 ^ $e] ^ $z));
			$z = $v[$p] = xxtea_int32($v[$p] + $mx);
		}
		$y = $v[0];
		$mx = xxtea_int32((($z >> 5 & 0x07ffffff) ^ $y << 2) + (($y >> 3 & 0x1fffffff) ^ $z << 4)) ^ xxtea_int32(($sum ^ $y) + ($k[$p & 3 ^ $e] ^ $z));
		$z = $v[$n] = xxtea_int32($v[$n] + $mx);
	}
	return xxtea_long2str($v, FALSE);
}

function xxtea_decrypt(string $str, string $key): string {
	if($str === '') return '';
	$v = xxtea_str2long($str, FALSE);
	$k = xxtea_str2long($key, FALSE);
	for($i = count($k); $i < 4; $i++) $k[$i] = 0;
	$n = count($v) - 1;
	$z = $v[$n];
	$y = $v[0];
	$delta = 0x9E3779B9;
	$q = floor(6 + 52 / ($n + 1));
	$sum = xxtea_int32($q * $delta);
	while($sum != 0) {
		$e = $sum >> 2 & 3;
		for($p = $n; $p > 0; $p--) {
			$z = $v[$p - 1];
			$mx = xxtea_int32((($z >> 5 & 0x07ffffff) ^ $y << 2) + (($y >> 3 & 0x1fffffff) ^ $z << 4)) ^ xxtea_int32(($sum ^ $y) + ($k[$p & 3 ^ $e] ^ $z));
			$y = $v[$p] = xxtea_int32($v[$p] - $mx);
		}
		$z = $v[$n];
		$mx = xxtea_int32((($z >> 5 & 0x07ffffff) ^ $y << 2) + (($y >> 3 & 0x1fffffff) ^ $z << 4)) ^ xxtea_int32(($sum ^ $y) + ($k[$p & 3 ^ $e] ^ $z));
		$y = $v[0] = xxtea_int32($v[0] - $mx);
		$sum = xxtea_int32($sum - $delta);
	}
	return xxtea_long2str($v, TRUE);
}
