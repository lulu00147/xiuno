<?php

/*

	Xiuno BBS 4.0 配置文件
	默认使用 SQLite（单文件、WAL 模式、synchronous=NORMAL），无需额外数据库服务。
	SQLite 文件位于 db/ 目录，Apache 已由 db/.htaccess 禁止访问，Nginx 请自行 deny /db/。
	高流量站点建议把 cache.type 改为 redis 或 memcached，避免缓存写入与业务争用同一个 SQLite 写锁。
	支持 CDN，如果前端开启了 CDN 请设置 cdn_on=>1, 否则获取 IP 会不准确 
	支持临时目录设置，独立 Linux 主机，可以设置为 /dev/shm 通过内存加速
*/
return array (
	'db' => array (
		'type' => 'pdo_sqlite',
		'pdo_sqlite' => array (
			'master' => array (
				'host' => './db/xiuno.sqlite',	// SQLite 文件路径（相对路径基于 APP_PATH）
				'tablepre' => 'bbs_',
				// 'persistent' => TRUE,			// 持久连接：Web SAPI 默认启用、CLI 默认关闭，可显式设为 FALSE 关闭
			),
			'slaves' => array (),
		),
	),
	'cache' => array (
		'enable' => true,
		'type' => 'db',
		'memcached' => array (
			'host' => 'localhost',
			'port' => '11211',
			'cachepre' => 'bbs_',
		),
		'redis' => array (
			'host' => 'localhost',
			'port' => '6379',
			'cachepre' => 'bbs_',
		),
		'db' => array (
			'cachepre' => 'bbs_',
		),
	),
	'tmp_path' => './tmp/',		// 可以配置为 linux 下的 /dev/shm ，通过内存缓存临时文件
	'log_path' => './log/',		// 日志目录
	
	// -------------------> xiuno bbs 4.0 配置

	'view_url' => 'view/',		// 可以配置单独的 CDN 域名：比如：http://static.domain.com/view/
	'upload_url' => 'upload/',	// 可以配置单独的 CDN 域名：比如：http://upload.domain.com/upload/
	'upload_path' => './upload/',	// 物理路径，可以用 NFS 存入到单独的文件服务器
	
	'logo_mobile_url' => 'view/img/logo.png',		// 手机的 LOGO URL
	'logo_pc_url' => 'view/img/logo.png',			// PC 的 LOGO URL
	'logo_water_url' => 'view/img/water-small.png',		// 水印的 LOGO URL
	
	'sitename' => 'Xiuno BBS',
	'sitebrief' => 'Site Brief',
	'timezone' => 'Asia/Shanghai',	// 时区，默认中国
	'lang' => 'zh-cn',
	'runlevel' => 3,		// 0: 站点关闭; 1: 管理员可读写; 2: 会员可读;  3: 会员可读写; 4：所有人只读; 5: 所有人可读写
	'runlevel_reason' => 'The site is under maintenance, please visit later.',
	
	'cookie_domain' => '',
	'cookie_path' => '',
	'auth_key' => 'efdkjfjiiiwurjdmclsldow753jsdj438',
	
	'pagesize' => 20,
	'postlist_pagesize' => 100,
	'cache_thread_list_pages' => 10,
	'online_hold_time' => 3600,	// 在线的时间
	'session_delay_update' => 60,	// 会话低优先级字段（last_date/url/fid）最多每 60 秒落库一次，期间无变化则不写库
	'upload_image_width' => 927,	// 上传图片自动缩略的最大宽度
	'order_default' => 'lastpid',
	'attach_dir_save_rule' => 'Ymd',	// 附件存放规则，附件多用：Ymd，附件少：Ym
	
	'update_views_on' => 0,		// 浏览计数默认关闭（每次浏览一次 UPDATE）；需要时改为 1
	'user_create_on' => 0,
	
	'admin_bind_ip' => 0,		// 后台是否绑定 IP
	
	'cdn_on' => 0,
	'trusted_proxy' => array(),	// 可信反向代理 IP/CIDR；仅 cdn_on=1 且直连地址在此列表时才采信 X-Forwarded-For
	
	/* 支持多种 URL 格式：
		0: ?thread-create-1.htm
		1: thread-create-1.htm
		2: ?/thread/create/1  不支持
		3: /thread/create/1   不支持
	*/
	'url_rewrite_on' => 0,
	
	// 禁止插件
	'disabled_plugin' => 0, 
	  
	'version' => '4.0.6.6',
	'installed' => 0,
);
?>
