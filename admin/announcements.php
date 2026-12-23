<?php
declare(strict_types=1);define('SUU_ADMIN',true);require __DIR__.'/bootstrap.php';require __DIR__.'/header.php';require dirname(__DIR__).'/config/webp.php';
$a=require_admin($db);
if($_SERVER['REQUEST_METHOD']==='POST'){
 post_guard();
 if(!reauth($db,$a)){flash('ยืนยันรหัสผ่านไม่สำเร็จ');redirect_admin('announcements.php');}
 $filePath=null;
 try{
  $op=$_POST['op']??'';
  if($op==='create'){
   $title=trim((string)($_POST['title']??''));$body=trim((string)($_POST['body']??''));$image=null;
   if($title===''||mb_strlen($title)>180||mb_strlen($body)>5000)throw new RuntimeException('Invalid text');
   if(($_FILES['image']['error']??UPLOAD_ERR_NO_FILE)!==UPLOAD_ERR_NO_FILE){
    $bytes=suu_upload_webp($_FILES['image'],1800);$image='announcement_'.bin2hex(random_bytes(16)).'.webp';$filePath=dirname(__DIR__).'/uploads/'.$image;
    if(file_put_contents($filePath,$bytes,LOCK_EX)!==strlen($bytes))throw new RuntimeException('Write failed');
   }
   $db->beginTransaction();q($db,'INSERT INTO suu_announcements(title,body,image_name,published) VALUES(?,?,?,?)',[$title,$body,$image,isset($_POST['published'])?1:0]);
   audit($db,(int)$a['id'],'announcement_created',null,'Created announcement '.(int)$db->lastInsertId());$db->commit();$filePath=null;
  }elseif(in_array($op,['publish','hide'],true)){
   $id=(int)($_POST['id']??0);$db->beginTransaction();q($db,'UPDATE suu_announcements SET published=? WHERE id=?',[$op==='publish'?1:0,$id]);audit($db,(int)$a['id'],'announcement_'.$op,null,'Announcement '.$id);$db->commit();
  }else throw new RuntimeException('Invalid action');
  flash('บันทึกเรียบร้อย');
 }catch(Throwable $e){if($db->inTransaction())$db->rollBack();if($filePath!==null)@unlink($filePath);flash('บันทึกไม่สำเร็จ ตรวจสอบไฟล์ ขนาดภาพ หรือการติดตั้งฐานข้อมูล');}
 redirect_admin('announcements.php');
}
admin_head('ประกาศ','announcements.php',$a);
try{$rows=q($db,'SELECT * FROM suu_announcements ORDER BY id DESC LIMIT 100')->fetchAll();}catch(Throwable $e){echo '<p class="notice">กรุณานำเข้า database/upgrade.sql ก่อน</p>';admin_foot();exit;}
?>
<section class="page-heading"><h1>ประกาศ</h1><p>เผยแพร่ข้อความและภาพให้ผู้ใช้เห็นบนหน้าแรก</p><a class="button outline" href="/admin/image-migration">แปลงรูปเดิมเป็น WebP</a></section>
<section class="card panel"><h2>ประกาศใหม่</h2><form method="post" enctype="multipart/form-data" class="announcement-form"><?php csrf_field()?><input type="hidden" name="op" value="create">
<label>หัวข้อ / Title<input name="title" maxlength="180" required></label>
<label>ข้อความ / Message<textarea name="body" rows="5" maxlength="5000"></textarea></label>
<label>รูปภาพ / Image (JPEG, PNG, WebP)<input type="file" name="image" accept="image/jpeg,image/png,image/webp"></label>
<label><input type="checkbox" name="published" value="1"> เผยแพร่ทันที / Publish now</label>
<label>รหัสผ่านผู้ดูแล<input type="password" name="password" autocomplete="current-password" required></label><button type="submit">บันทึกประกาศ</button>
</form></section>
<section class="announcement-list"><h2>รายการประกาศ</h2>
<?php foreach($rows as $r):?><article class="card panel"><h3><?=h($r['title'])?></h3><p><?=nl2br(h($r['body']))?></p><p><?= $r['published']?'เผยแพร่แล้ว':'ซ่อนอยู่'?> · <?=h($r['created_at'])?></p><?php if($r['published']&&$r['image_name']):?><img class="announcement-image" src="/announcement-image?id=<?=(int)$r['id']?>" alt="<?=h($r['title'])?>"><?php endif?>
<form method="post" class="announcement-form"><?php csrf_field()?><input type="hidden" name="op" value="<?=$r['published']?'hide':'publish'?>"><input type="hidden" name="id" value="<?=(int)$r['id']?>"><label>ยืนยันรหัสผ่าน<input type="password" name="password" autocomplete="current-password" required></label><button class="outline"><?=$r['published']?'ซ่อนประกาศ':'เผยแพร่'?></button></form></article><?php endforeach?>
</section><?php admin_foot();
