<?php

define('ADMIN_PATH', dirname(__FILE__).'/'); // __DIR__
define('MESSAGE_HTM_PATH', ADMIN_PATH.'view/htm/message.htm');

define('SKIP_ROUTE', TRUE);
include __DIR__.'/../index.php';

$lang += lang_load('admin');
$_SERVER['lang'] = $lang;

include plugin_include(ADMIN_PATH."admin.func.php");
$menu = include plugin_include(ADMIN_PATH.'menu.conf.php');
include plugin_include(ADMIN_PATH.'index.inc.php');

?>