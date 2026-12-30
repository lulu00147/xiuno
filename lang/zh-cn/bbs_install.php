<?php

return array(
 	'installed_tips' => '程序已经安装过了，如需重新安装，请删除 conf/conf.php；若原数据库仍在，安装程序会拒绝覆盖，需先删除数据库文件。',
 	'db_already_exists' => '该数据库文件已存在数据表，安装程序不会覆盖现有数据；如需重装，请更换数据库路径或先删除原数据库文件。',
	'please_set_conf_file_writable' => '请设置 conf/conf.php 文件为可写！',
	'evn_not_support_php_sqlite' => '当前 PHP 环境不支持 pdo_sqlite，无法继续安装。',
	'evn_not_support_openssl' => '当前 PHP 环境不支持 openssl 扩展，无法继续安装。',
	'dbpath_is_empty' => '数据库文件路径不能为空',
	'db_path' => '数据库文件',
	'db_path_tips' => '默认 ./db/xiuno.sqlite，相对路径基于站点根目录；请确保 db 目录可写，且不要放在网络文件系统上',
	'adminuser_is_empty' => '管理员用户名不能为空',
	'adminpass_is_empty' => '管理员密码不能为空',
	'adminemail_is_empty' => '管理员邮箱不能为空',
	'conguralation_installed' => '恭喜，安装成功！为了安全请删除 install 目录。',
	
	'step_1_title' => '一、安装环境检测',
	'runtime_env_check' => '网站运行环境检测',
	'required' => '需要',
	'current' => '当前',
	'check_result' => '检测结果',
	'passed' => '通过',
	'not_passed' => '未通过',
	'not_the_best' => '不是最理想的环境',
	'dir_writable_check' => '目录 / 文件 权限检测',
	'writable' => '可写',
	'unwritable' => '不可写',
	'check_again' => '重新检测',
	'os' => '操作系统',
	'php_version' => 'PHP 版本',
	'pdo_sqlite' => 'PDO SQLite 扩展',
	'openssl' => 'OpenSSL 扩展',
	
	'step_2_title' => '二、数据库设置',
	'db_type' => '数据库类型',
	'step_3_title' => '三、管理员信息',
	'admin_email' => '管理员邮箱',
	'admin_username' => '管理员用户名',
	'admin_pw' => '管理员密码',
	'installing_about_moment' => '正在安装，大概需要一分钟左右',
	'license_title' => 'Xiuno BBS 4.0 中文版授权协议',
	'license_content' => '感谢您选择 Xiuno BBS 4.0，它是一款国产、小巧、稳定、支持在大数据量下仍然保持高负载能力的轻论坛。它只有 20 多个表，源代码压缩后 1M 左右，运行速度非常快，处理单次请求在 0.01 秒级别，配合 OPcache 可以跑到 0.00x 秒，对第三方类库依赖极少，仅仅前端依赖 jquery.js，作者认为它就像一辆纯手工打造的法拉利，动力强劲，没有一丝赘肉，方便部署和维护，是一个非常好的二次开发的基石。
	
Xiuno BBS 4.0 采用 Bootstrap 4 + JQuery 3 作为前端类库，全面支持移动端浏览器；后端 XiunoPHP 4.0 支持了 NoSQL 的方式操作各种数据库，这个版本是一个巨大的飞跃。
	
Xiuno 发音“修罗”，英文为 Shura，在佛教里面为六道之一"修罗道"，处于人道和天道之间。

Xiuno BBS 4.0 采用 MIT 协议发布，您可以自由修改、派生版本、商用而不用担心任何法律风险（修改后应保留原来的版权信息）。',
	'license_date' => '发布时间：2018年1月22日',
	'agree_license_to_continue' => '同意协议继续安装',
	'install_title' => 'Xiuno BBS 4.0 安装向导',
	'install_guide' => '安装向导',
	
	'supported' => '支持',
	'not_supported' => '不支持',
	'function_glob_not_exists' => '后台插件功能依赖该函数，请配置 php.ini，设置 disabled_functions = ; 去除对该函数的限制',
	'function_mb_substr_not_exists' => '系统依赖该函数，Linux 主机请添加编译参数 --with-mbstring，Windows 主机请配置 php.ini 注释掉 extension=php_mbstring.dll',
	
	'choose_language' => '选择语言',
	'next_step' => '下一步',
	'loading' => '处理中...',

	// hook lang_zh_cn_bbs_install.php

	'install_failed' => '写入初始化数据失败',
);

?>
