<?php
// Unit tests: the plugin's classes without WordPress. WordPress functions are stubbed per test with Brain Monkey.
require_once dirname( __DIR__ ) . '/vendor/autoload.php';
define( 'ABSPATH', sys_get_temp_dir() . '/' );
