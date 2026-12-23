<?php

// hook model_check_start.php

function is_word($s) {
	// hook model_is_word_start.php
	return (bool)preg_match('#^\\w{1,32}$#D', $s);
}

function is_email($email, &$err) {
	// hook model_is_email_start.php
	$len = mb_strlen($email, 'UTF-8');
	if($len > 32) {
		$err = lang('email_too_long', array('length'=>$len));
		return FALSE;
	} elseif(!preg_match('/^[\w\-\.]+@[\w\-\.]+(\.\w+)+$/iD', $email)) {
		$err = lang('email_format_mismatch');
		return FALSE;
	}
	// hook model_is_email_end.php
	return TRUE;
}

function is_username($username, &$err = '') {
	// hook model_is_username_start.php
	$len = mb_strlen($username, 'UTF-8');
	if($len > 16) {
		$err = lang('username_too_long', array('length'=>$len));
		return FALSE;
	} elseif(strpos($username, ' ') !== FALSE || strpos($username, '　') !== FALSE) {
		$err = lang('username_cant_include_cn_space');
		return FALSE;
	} elseif(!preg_match('#^[\w\x{4E00}-\x{9FA5}\x{1100}-\x{11FF}\x{3130}-\x{318F}\x{AC00}-\x{D7AF}]+$#uD', $username)) {
		$err = lang('username_format_mismatch');
		return FALSE;
	}
	// hook model_is_username_end.php
	return TRUE;
}

function is_password($password, &$err = '') {
	$len = strlen((string)$password);
	// hook model_is_password_start.php
	if($len == 0) {
		$err = lang('password_is_empty');
		return FALSE;
	} elseif($len < 6 || $len > 64) {
		$err = lang('password_length_incorrect');
		return FALSE;
	}
	// hook model_is_password_end.php
	return TRUE;
}

// hook model_check_end.php

?>