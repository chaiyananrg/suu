<?php
declare(strict_types=1);define('SUU_ADMIN',true);require __DIR__.'/bootstrap.php';require __DIR__.'/header.php';$a=require_admin($db,true);
if($_SERVER['REQUEST_METHOD']==='POST'){
 post_guard();$act=$_POST['action']??'';
 if(!reauth($db,$a)){flash('รหัสผ่านไม่ถูกต้องหรือเกินจำนวนครั้ง');redirect_admin('security.php');}
 if($act==='password'){
  $new=(string)($_POST['new_password']??'');
  if(strlen($new)<16||strlen($new)>72||$new!==($_POST['confirm']??'')||password_verify($new,$a['password_hash'])){flash('ใช้รหัสผ่านใหม่ 16–72 ไบต์ และกรอกให้ตรงกัน');redirect_admin('security.php');}
  $db->beginTransaction();q($db,'UPDATE suu_admins SET password_hash=?,must_change=0 WHERE id=?',[password_hash($new,PASSWORD_DEFAULT),$a['id']]);q($db,'DELETE FROM suu_admin_sessions WHERE admin_id=?',[$a['id']]);audit($db,(int)$a['id'],'password_change');$db->commit();clear_admin();redirect_admin('login.php');
 }
 if($act==='revoke'){q($db,'DELETE FROM suu_admin_sessions WHERE admin_id=? AND token_hash<>?',[$a['id'],admin_token()]);audit($db,(int)$a['id'],'admin_revoke_sessions');flash('ออกจากระบบอุปกรณ์ผู้ดูแลอื่นแล้ว');redirect_admin('security.php');}
 http_response_code(400);exit;
}
admin_head('ความปลอดภัย','security.php',$a);
?><h1>ความปลอดภัย</h1><?php if((int)$a['must_change']):?><div class="notice">ต้องเปลี่ยนรหัสผ่านเริ่มต้นก่อนใช้งานส่วนอื่น</div><?php endif?><div class="split"><section class="panel"><h2>เปลี่ยนรหัสผ่าน</h2><form method="post"><?php csrf_field()?><input type="hidden" name="action" value="password"><label>รหัสผ่านปัจจุบัน<input type="password" name="password" required autocomplete="current-password"></label><label>รหัสผ่านใหม่ (อย่างน้อย 16 ตัวอักษร)<input type="password" name="new_password" minlength="16" maxlength="72" required autocomplete="new-password"></label><label>ยืนยันรหัสผ่านใหม่<input type="password" name="confirm" required autocomplete="new-password"></label><div class="actions"><button>เปลี่ยนรหัสผ่าน</button></div></form></section><section class="panel"><h2>เซสชันของผู้ดูแล</h2><p>เซสชันใช้งานอยู่ <?=count_value($db,'SELECT COUNT(*) FROM suu_admin_sessions WHERE admin_id=? AND last_seen>NOW()-INTERVAL 15 MINUTE AND created_at>NOW()-INTERVAL 8 HOUR',[$a['id']])?> รายการ</p><p class="muted">หมดอายุเมื่อไม่ได้ใช้งาน 15 นาที หรือครบ 8 ชั่วโมง</p><form method="post"><?php csrf_field()?><input type="hidden" name="action" value="revoke"><label>ยืนยันรหัสผ่าน<input type="password" name="password" required autocomplete="current-password"></label><div class="actions"><button class="danger">ออกจากระบบอุปกรณ์อื่นทั้งหมด</button></div></form></section></div><?php admin_foot();?>
