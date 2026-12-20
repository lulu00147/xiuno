<?php

// hook model_modlog_start.php

function modlog__create($arr) {
	// hook model_modlog__create_start.php
	$r = db_create('modlog', $arr);
	// hook model_modlog__create_end.php
	return $r;
}

function modlog_create($arr) {
	// hook model_modlog_create_start.php
	$r = modlog__create($arr);
	// hook model_modlog_create_end.php
	return $r;
}
