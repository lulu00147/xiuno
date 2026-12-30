<?php

return array(
 	'installed_tips' => 'You have been installed. To re install, delete conf/conf.php; if the old database still exists, the installer refuses to overwrite it, delete the database file first.',
 	'db_already_exists' => 'This database file already contains tables, so the installer will not overwrite existing data. To reinstall, use another database path or delete the old database file first.',
	'please_set_conf_file_writable' => 'Please set the conf/conf.php file to write!',
	'evn_not_support_php_sqlite' => 'The current PHP environment does not support pdo_sqlite, can not continue to install.',
	'evn_not_support_openssl' => 'The current PHP environment does not support the openssl extension, can not continue to install.',
	'dbpath_is_empty' => 'Database file path cannot be empty',
	'db_path' => 'Database File',
	'db_path_tips' => 'Default ./db/xiuno.sqlite, relative to the site root; keep the db directory writable and do not use a network filesystem',
	'adminuser_is_empty' => 'Administrator user name can not be empty',
	'adminpass_is_empty' => 'Administrator password can not be empty',
	'adminemail_is_empty' => 'Administrator email can not be empty',
	'conguralation_installed' => 'Congratulations, installation success, please remove install directory for security.',
	
	'step_1_title' => '1. Environmental Check',
	'runtime_env_check' => 'Runtime environment detection',
	'required' => 'Required',
	'current' => 'Current',
	'check_result' => 'Check Result',
	'passed' => 'Passed',
	'not_passed' => 'Not Passed',
	'not_the_best' => 'Not the ideal environment',
	'dir_writable_check' => 'Directory / file permissions',
	'writable' => 'Writable',
	'unwritable' => 'Unwritable',
	'check_again' => 'Check Again',
	'os' => 'OS',
	'php_version' => 'PHP Version',
	'pdo_sqlite' => 'PDO SQLite extension',
	'openssl' => 'OpenSSL extension',
	
	'step_2_title' => '2. Database settings',
	'db_type' => 'Database type',
	'step_3_title' => '3. Administrator information',
	'admin_email' => 'Administrator Email',
	'admin_username' => 'Administrator Username',
	'admin_pw' => 'Administrator Password',
	'installing_about_moment' => 'Installing, it takes about a minute or so',
	'license_title' => 'Xiuno BBS 4.0 License Agreement',
	'license_content' => 'Thank you to choose BBS Xiuno 4, it is a domestic, compact, stable, support in the large amount of data is still maintained a high load capacity of light forum. It is only more than 20 table, 1M compression source code about running very fast, processing a single request in 0.01 second level, with OPcache it can run to the 0.00x seconds, to third-party library, very few dependencies, the front only dependent jquery.js, as thought it is just like a car handmade Ferrari, the power is strong, without the slightest throatiness, convenient deployment and maintenance is the cornerstone of a very good secondary development.
Xiuno BBS (bulletin board system) 4.0 using bootstrap 4 + jQuery 3 as a front-end library, full support for mobile browser; the back-end XiunoPHP 4.0 support NoSQL way to operate a variety of databases, this version is a great leap forward.
Xiuno pronunciation "Shura", English Shura, which is one of the six Buddhist "Shura", in between humanity and heaven.
BBS Xiuno 4 using the MIT agreement, you can freely modify, derived version, commercial without fear of any legal risks (the original copyright information should be retained after the modification)。
	',
	'license_date' => 'Release date: Jan 22, 2018',
	'agree_license_to_continue' => 'Agree to continue to install the agreement',
	'install_title' => 'Xiuno BBS 4.0 Installation wizard',
	'install_guide' => 'Installation Wizard',

	
	'supported' => 'Supported',
	'not_supported' => 'Not Supported',
	'function_glob_not_exists' => 'Plugin install dependent on it, please setting php.ini, set disabled_functions = ; Lifting restrictions on this function',
	'function_mb_substr_not_exists' => 'System dependent on it, on Linux server, add compile argument: --with-mbstring, on Windows Server, please setting php.ini open extension=php_mbstring.dll',
	
	'choose_language' => 'Choose Language',
	'next_step' => 'Next',
	'loading' => 'Loading...',

	// hook lang_en_us_bbs_install.php
	'install_failed' => 'Failed to write initial data',
);

?>
