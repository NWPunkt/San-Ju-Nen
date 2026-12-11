<?php
$_SERVER['HTTP_HOST'] = '127.0.0.1:8899'; $_SERVER['REQUEST_URI'] = '/';
require $argv[1] . '/wp-load.php';
$tok = \HKCBase\Rest\TokenRepository::create(1, 'SJN-Test');
echo $tok['token'];
