<?php
declare(strict_types=1);define('SUU_PUBLIC',true);require __DIR__.'/includes/announcements.php';
header('Content-Type: application/json; charset=utf-8');header('Cache-Control: no-store');header('X-Content-Type-Options: nosniff');
$items=suu_announcements_list();foreach($items as &$r){$r['image']=$r['image_name']?'/announcement-image?id='.(int)$r['id']:null;unset($r['image_name']);}unset($r);
echo json_encode($items,JSON_UNESCAPED_UNICODE|JSON_INVALID_UTF8_SUBSTITUTE);
