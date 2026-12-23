<?php
declare(strict_types=1);
if ($_SERVER['REQUEST_METHOD']==='POST' && isset($_GET['action'])) {require __DIR__.'/user/index.php';exit;}
define('SUU_PUBLIC',true);require __DIR__.'/includes/public-layout.php';require __DIR__.'/includes/premium-home.php';
public_head('home');suu_premium_home();public_foot();
