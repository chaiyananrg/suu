<?php
declare(strict_types=1);define('SUU_APP',true);require __DIR__.'/config/db.php';
header('X-Content-Type-Options: nosniff');header('Cache-Control: no-store');
try{$db=suu_db();$s=$db->prepare('SELECT image_name FROM suu_announcements WHERE id=? AND published=1');$s->execute([(int)($_GET['id']??0)]);$name=$s->fetchColumn();
if(!is_string($name)||!preg_match('/^announcement_[a-f0-9]{32}\.webp$/D',$name))throw new RuntimeException();
$path=__DIR__.'/uploads/'.$name;if(!is_file($path))throw new RuntimeException();header('Content-Type: image/webp');header('Content-Length: '.filesize($path));readfile($path);
}catch(Throwable $e){http_response_code(404);}
