<?php
declare(strict_types=1);define('SUU_ADMIN',true);require __DIR__.'/bootstrap.php';require __DIR__.'/header.php';require dirname(__DIR__).'/config/webp.php';$a=require_admin($db);
$count=(int)q($db,"SELECT COUNT(*) FROM certificates WHERE (image_path LIKE '%.jpg' OR image_path LIKE '%.jpeg' OR image_path LIKE '%.png')")->fetchColumn();
if($_SERVER['REQUEST_METHOD']==='POST'){
 post_guard();if(!reauth($db,$a)){flash('รหัสผ่านไม่ถูกต้อง');redirect_admin('image-migration.php');}
 $rows=q($db,"SELECT id,user_id,image_path FROM certificates WHERE (image_path LIKE '%.jpg' OR image_path LIKE '%.jpeg' OR image_path LIKE '%.png') AND id>? ORDER BY id LIMIT 5",[(int)($_POST['after']??0)])->fetchAll();
 $done=0;$failed=0;$last=0;
 foreach($rows as $r){
  $last=(int)$r['id'];$old=$r['image_path'];$new=null;
  try{
   if(!preg_match('~^uploads/cert_[0-9]+_[a-f0-9]+\.(jpg|jpeg|png)$~D',$old))throw new RuntimeException();
   $src=dirname(__DIR__).'/'.$old;if(!is_file($src)||filesize($src)>12582912)throw new RuntimeException();
   $out=suu_webp((string)file_get_contents($src));$new='uploads/cert_'.(int)$r['user_id'].'_'.bin2hex(random_bytes(8)).'.webp';
   if(file_put_contents(dirname(__DIR__).'/'.$new,$out,LOCK_EX)!==strlen($out))throw new RuntimeException();
   $db->beginTransaction();$s=q($db,'UPDATE certificates SET image_path=? WHERE id=? AND image_path=?',[$new,$last,$old]);if($s->rowCount()!==1)throw new RuntimeException();
   audit($db,(int)$a['id'],'certificate_webp',null,'Certificate '.$last);$db->commit();$done++;
  }catch(Throwable $e){if($db->inTransaction())$db->rollBack();if($new)@unlink(dirname(__DIR__).'/'.$new);$failed++;}
 }
 flash("แปลงสำเร็จ $done รายการ ข้าม $failed รายการ — ต้นฉบับยังคงเก็บไว้");redirect_admin('image-migration.php?after='.$last);
}
admin_head('แปลงรูปเก่า','announcements.php',$a);
?><section class="card panel"><h1>แปลงเกียรติบัตรเดิมเป็น WebP</h1><p>เหลือ <?=h($count)?> รายการ ระบบจะสร้างไฟล์ใหม่แล้วเปลี่ยนการอ้างอิงทีละ 5 ใบ โดยไม่ลบต้นฉบับ</p><p>สำรองฐานข้อมูลและ uploads ก่อนใช้งาน หากภาพมีปัญหาให้คืนค่าการอ้างอิงจากสำรอง</p><form method="post" class="announcement-form"><?php csrf_field()?><input type="hidden" name="after" value="<?=max(0,(int)($_GET['after']??0))?>"><label>รหัสผ่านผู้ดูแล<input name="password" type="password" autocomplete="current-password" required></label><button>แปลงชุดถัดไป</button></form><p><a href="/admin/image-migration">เริ่มตรวจจากรายการแรก</a> · <a href="/admin/announcements">กลับประกาศ</a></p></section><?php admin_foot();
