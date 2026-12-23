<?php
declare(strict_types=1);define('SUU_ADMIN',true);require __DIR__.'/bootstrap.php';require __DIR__.'/header.php';$a=require_admin($db);
$id=(int)($_GET['id']??0);
$r=q($db,'SELECT r.*,u.email new_email,u.name new_name FROM suu_transfer_requests r JOIN users u ON u.id=r.requester_id WHERE r.id=?',[$id])->fetch();
if(!$r){http_response_code(404);exit('ไม่พบคำขอ');}
if($_SERVER['REQUEST_METHOD']==='POST'){
 post_guard();$action=$_POST['action']??'';$note=trim((string)($_POST['note']??''));
 if(!in_array($action,['approve','reject'],true)||mb_strlen($note)<10||mb_strlen($note)>2000||!reauth($db,$a)){flash('กรอกผลการตรวจสอบอย่างน้อย 10 ตัวอักษรและยืนยันรหัสผ่านให้ถูกต้อง');redirect_admin('transfer.php?id='.$id);}
 try{
  $db->beginTransaction();
  $request=q($db,'SELECT * FROM suu_transfer_requests WHERE id=? FOR UPDATE',[$id])->fetch();
  if(!$request||$request['status']!=='pending')throw new RuntimeException('คำขอนี้ดำเนินการแล้ว');
  if($action==='reject'){
   q($db,"UPDATE suu_transfer_requests SET status='rejected',review_note=?,admin_id=?,resolved_at=NOW() WHERE id=?",[$note,$a['id'],$id]);audit($db,(int)$a['id'],'transfer_rejected',$id);$db->commit();flash('ปฏิเสธคำขอแล้ว');redirect_admin('transfer.php?id='.$id);
  }
  if(($_POST['checked']??'')!=='1'||($_POST['confirmed']??'')!=='TRANSFER')throw new RuntimeException('ยืนยันหลักฐานและพิมพ์ TRANSFER');
  // Verify transactional engines before moving any data.
  $n=count_value($db,"SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME IN ('users','certificates','suu_remember','suu_user_control','suu_transfer_requests','suu_admin_audit') AND ENGINE='InnoDB'");
  if($n!==6)throw new RuntimeException('ต้องใช้ตาราง InnoDB ทั้งหมดก่อนย้ายบัญชี');
  $from=(int)($_POST['source_id']??0);$to=(int)$request['requester_id'];
  if(!$from||$from===$to)throw new RuntimeException('เลือกบัญชีเก่าให้ถูกต้อง');
  $states=[];$ids=[$from,$to];sort($ids);foreach($ids as $uid)$states[$uid]=suu_lock_user($db,$uid);
  $old=q($db,'SELECT email FROM users WHERE id=?',[$from])->fetch();
  if(!$old||strcasecmp($old['email'],$request['old_email'])!==0||$states[$from]['disabled']||$states[$to]['disabled'])throw new RuntimeException('อีเมลไม่ตรงหรือมีบัญชีถูกระงับ/ย้ายแล้ว');
  $moved=q($db,'UPDATE certificates SET user_id=? WHERE user_id=?',[$to,$from])->rowCount();
  revoke_user($db,$from);revoke_user($db,$to);
  q($db,'UPDATE suu_user_control SET disabled=1,moved_to=? WHERE user_id=?',[$to,$from]);
  q($db,"UPDATE suu_transfer_requests SET status='approved',review_note=?,admin_id=?,source_id=?,moved_count=?,resolved_at=NOW() WHERE id=?",[$note,$a['id'],$from,$moved,$id]);
  audit($db,(int)$a['id'],'transfer_approved',$id,'source='.$from.' target='.$to.' certificates='.$moved);
  $db->commit();flash('ย้ายเกียรติบัตรสำเร็จ '.$moved.' ใบ บัญชีเก่าถูกปิดและทั้งสองบัญชีถูกออกจากระบบ');
 }catch(Throwable $e){if($db->inTransaction())$db->rollBack();error_log('SUU transfer failed: '.get_class($e));flash(get_class($e)===RuntimeException::class?$e->getMessage():'ย้ายไม่สำเร็จ ไม่มีการยืนยันการเปลี่ยนแปลง กรุณาตรวจสอบฐานข้อมูล');}
 redirect_admin('transfer.php?id='.$id);
}
audit($db,(int)$a['id'],'view_transfer',$id);
$candidates=q($db,'SELECT id,name,email,(SELECT COUNT(*) FROM certificates WHERE user_id=u.id) cert_count FROM users u WHERE LOWER(u.email)=LOWER(?) AND u.id<>? ORDER BY id LIMIT 20',[$r['old_email'],$r['requester_id']])->fetchAll();
admin_head('ตรวจสอบการย้ายบัญชี','transfers.php',$a);
?><a class="back-link" href="/admin/transfers?status=<?=h($r['status'])?>">← คำขอย้ายบัญชี</a><h1>คำขอ #<?=$id?></h1><span class="badge"><?=h(['pending'=>'รอตรวจสอบ','approved'=>'อนุมัติแล้ว','rejected'=>'ปฏิเสธแล้ว'][$r['status']]??$r['status'])?></span><div class="cards"><section class="card"><h2>ข้อมูลบัญชีเก่าที่แจ้ง</h2><p><?=h($r['old_email'])?><br><?=h($r['old_name'])?></p><h3>หลักฐานจากผู้ร้อง</h3><pre><?=h($r['evidence'])?></pre></section><section class="card"><h2>บัญชีปลายทาง</h2><p><?=h($r['new_email'])?><br><?=h($r['new_name'])?></p><a href="/admin/user?id=<?=h($r['requester_id'])?>">ดูข้อมูลบัญชีใหม่ #<?=h($r['requester_id'])?></a><p class="muted">คำขอส่งจากบัญชี Google ที่ผ่านการเข้าสู่ระบบ</p></section></div><?php if($r['status']==='pending'):?><section class="panel"><h2>บัญชีเก่าที่พบในระบบ</h2><?php foreach($candidates as $c):?><p><a href="/admin/user?id=<?=h($c['id'])?>">#<?=h($c['id'])?> <?=h($c['name'])?> — <?=h($c['email'])?></a> · <?=h($c['cert_count'])?> ใบ</p><?php endforeach?><?php if(!$candidates):?><p>ไม่พบอีเมลที่ตรงกัน ไม่สามารถอนุมัติได้</p><?php endif?><p class="muted">ชื่อ อีเมล และตัวอย่างเกียรติบัตรเป็นข้อมูลประกอบเท่านั้น ต้องตรวจหลักฐานอิสระที่น่าเชื่อถือ เช่น เอกสารต้นฉบับหรือการยืนยันจากผู้ออกเกียรติบัตร ห้ามขอรหัสผ่าน Google หรือ OTP</p><form method="post"><?php csrf_field()?><label>เลือกบัญชีต้นทาง<select name="source_id"><option value="">เลือกบัญชี</option><?php foreach($candidates as $c):?><option value="<?=h($c['id'])?>"><?=h($c['email'])?> #<?=h($c['id'])?></option><?php endforeach?></select></label><label>ผลการตรวจสอบ (บันทึกภายใน)<textarea name="note" minlength="10" maxlength="2000" required></textarea></label><label><input type="checkbox" name="checked" value="1"> ตรวจหลักฐานอิสระและยืนยันว่าเป็นเจ้าของบัญชีเก่าจริงแล้ว</label><label>พิมพ์ TRANSFER เพื่อยืนยันการย้าย<input name="confirmed" placeholder="TRANSFER" autocomplete="off"></label><label>รหัสผ่านผู้ดูแล<input type="password" name="password" autocomplete="current-password" required></label><div class="notice">อนุมัติแล้วเกียรติบัตรทั้งหมดจะถูกรวมกับบัญชีใหม่โดยไม่ลบของเดิม บัญชีเก่าจะถูกปิดถาวรและทั้งสองบัญชีถูกเตะออก</div><div class="actions"><button name="action" value="approve" <?=$candidates?'':'disabled'?>>อนุมัติการย้าย</button><button class="danger" name="action" value="reject">ปฏิเสธคำขอ</button></div></form></section><?php else:?><section class="panel"><h2>ผลการตรวจสอบ</h2><p><?=h($r['resolved_at'])?> · ผู้ดูแล #<?=h($r['admin_id'])?></p><?php if($r['moved_count']!==null):?><p>ย้าย <?=h($r['moved_count'])?> ใบ</p><?php endif?><pre><?=h($r['review_note'])?></pre></section><?php endif?><?php admin_foot();?>
