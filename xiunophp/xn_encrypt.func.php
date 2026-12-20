<?php

// 认证加密：AES-256-GCM（PHP 官方 openssl 扩展），密钥由 auth_key 经 SHA-256 派生。
function xn_key(): string {
	$conf = _SERVER('conf');
	return isset($conf['auth_key']) ? (string)$conf['auth_key'] : '';
}

// 安全的校验 key，过期时间 100 秒，使用 HMAC-SHA256。
function xn_safe_key(): string {
	$time = _SERVER('time');
	$useragent = _SERVER('useragent');
	$key = xn_key();
	$behind = intval(substr($time, -2, 2));
	$t = $behind > 80 ? $time - 20 : ($behind < 20 ? $time - 40 : $time);
	$front = substr($t, 0, -2);
	return hash_hmac('sha256', $useragent.$front, $key);
}

function xn_cipher_key(string $key): string {
	return hash('sha256', $key, TRUE);
}

function xn_encrypt(string $txt, string $key = ''): string {
	$key === '' AND $key = xn_key();
	$iv = random_bytes(12);
	$tag = '';
	$cipher = openssl_encrypt($txt, 'aes-256-gcm', xn_cipher_key($key), OPENSSL_RAW_DATA, $iv, $tag, '', 16);
	if($cipher === FALSE) return '';
	return rtrim(strtr(base64_encode($iv.$tag.$cipher), '+/', '-_'), '=');
}

function xn_decrypt(string $txt, string $key = ''): string {
	$key === '' AND $key = xn_key();
	$raw = base64_decode(strtr($txt, '-_', '+/'), TRUE);
	if($raw === FALSE || strlen($raw) < 28) return '';
	$iv = substr($raw, 0, 12);
	$tag = substr($raw, 12, 16);
	$cipher = substr($raw, 28);
	$r = openssl_decrypt($cipher, 'aes-256-gcm', xn_cipher_key($key), OPENSSL_RAW_DATA, $iv, $tag);
	return $r === FALSE ? '' : $r;
}
