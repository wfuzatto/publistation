<?php
// Simulate the HTTPS flag supplied by Apache in the isolated local test server.
$_SERVER['HTTPS']=isset($_GET['insecure'])?'off':'on';
$_SERVER['SERVER_PORT']=80;
require dirname(__DIR__).'/scheduler.php';
