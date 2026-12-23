<?php
declare(strict_types=1);
defined('SUU_PUBLIC')||defined('SUU_APP')||exit;
function suu_announcements_list():array{
 try{if(!defined('SUU_APP'))define('SUU_APP',true);require_once dirname(__DIR__).'/config/db.php';$db=suu_db();return $db->query('SELECT id,title,body,image_name,created_at FROM suu_announcements WHERE published=1 ORDER BY id DESC LIMIT 6')->fetchAll(PDO::FETCH_ASSOC);}catch(Throwable $e){return [];}
}
function suu_public_announcements():void{
 $items=suu_announcements_list();if(!$items)return;
 $e=static fn($s)=>htmlspecialchars((string)$s,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
 echo '<section class="wrap home-announcements"><h2>ประกาศ / Announcements</h2><div class="announcement-grid">';
 foreach($items as $r){echo '<article class="announcement-card">';if($r['image_name'])echo '<img loading="lazy" src="/announcement-image?id='.(int)$r['id'].'" alt="'.$e($r['title']).'">';
 echo '<div><small>'.$e(substr($r['created_at'],0,10)).'</small><h3>'.$e($r['title']).'</h3><p>'.nl2br($e($r['body'])).'</p></div></article>'; }
 echo '</div></section>';
}
