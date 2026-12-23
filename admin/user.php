<?php
declare(strict_types=1);define('SUU_ADMIN',true);require __DIR__.'/bootstrap.php';require __DIR__.'/header.php';$a=require_admin($db);
$id=(int)($_GET['id']??0);$u=q($db,'SELECT * FROM users WHERE id=?',[$id])->fetch();if(!$u){http_response_code(404);exit('ไม่พบบัญชี');}
if($_SERVER['REQUEST_METHOD']==='POST'){
 post_guard();if(!reauth($db,$a)){flash('ยืนยันรหัสผ่านไม่สำเร็จ');redirect_admin('user.php?id='.$id);}
 $action=$_POST['action']??'';
 if(!in_array($action,['kick','disable','enable'],true)){http_response_code(400);exit;}
 $db->beginTransaction();$state=suu_lock_user($db,$id);
 if($action==='enable' && $state['moved_to']){$db->rollBack();flash('บัญชีที่ย้ายแล้วไม่สามารถเปิดคืนจากหน้านี้');redirect_admin('user.php?id='.$id);}
 revoke_user($db,$id);
 if($action!=='kick')q($db,'UPDATE suu_user_control SET disabled=? WHERE user_id=?',[$action==='disable'?1:0,$id]);
 audit($db,(int)$a['id'],'user_'.$action,$id);$db->commit();flash('ดำเนินการแล้ว เซสชันเดิมจะใช้ต่อไม่ได้');redirect_admin('user.php?id='.$id);
}
audit($db,(int)$a['id'],'view_user',$id);
$state=suu_control($db,$id);$page=max(1,min(100000,(int)($_GET['page']??1)));$offset=($page-1)*24;
$total=count_value($db,'SELECT COUNT(*) FROM certificates WHERE user_id=?',[$id]);
$certs=q($db,"SELECT id,title,category,shape,weight,image_path,selected FROM certificates WHERE user_id=? ORDER BY id DESC LIMIT 24 OFFSET $offset",[$id])->fetchAll();
admin_head('รายละเอียดบัญชี','users.php',$a);
?><a class="back-link" href="/admin/users">← บัญชีผู้ใช้</a><h1><?=h($u['name'])?></h1><p><?=h($u['email'])?> · #<?=$id?> <span class="badge <?=$state['disabled']?'warn':'ok'?>"><?=$state['moved_to']?'ย้ายแล้ว':($state['disabled']?'ระงับ':'ใช้งานได้')?></span></p><section class="panel"><h2>จัดการบัญชี</h2><p class="muted">เตะออกจะยกเลิกทุกเซสชันและการจดจำอุปกรณ์ ผู้ใช้ที่ไม่ถูกระงับสามารถล็อกอินใหม่ได้</p><form method="post"><?php csrf_field()?><label>รหัสผ่านผู้ดูแล<input name="password" type="password" autocomplete="current-password" required></label><div class="actions"><button name="action" value="kick" class="outline">เตะออกทุกอุปกรณ์</button><?php if(!$state['disabled']):?><button name="action" value="disable" class="danger">ระงับบัญชี</button><?php elseif(!$state['moved_to']):?><button name="action" value="enable">เปิดใช้งานอีกครั้ง</button><?php endif?></div></form><?php if($state['moved_to']):?><p>ย้ายไปยัง <a href="/admin/user?id=<?=h($state['moved_to'])?>">#<?=h($state['moved_to'])?></a></p><?php endif?></section><section class="panel"><h2>เกียรติบัตร (<?=number_format($total)?>)</h2><div class="cert-grid"><?php foreach($certs as $c):?><article class="card cert"><?php if($c['image_path']):?><a href="/admin/certificate?id=<?=h($c['id'])?>"><img loading="lazy" src="/admin/certificate?id=<?=h($c['id'])?>" alt="เกียรติบัตร <?=h($c['title'])?>"></a><?php endif?><h3><?=h($c['title'])?></h3><small><?=h($c['category'])?> · คะแนน <?=h($c['weight'])?> · #<?=h($c['id'])?></small></article><?php endforeach?></div><?php if(!$certs):?><p>ไม่มีเกียรติบัตร</p><?php endif?><div class="actions"><?php if($page>1):?><a href="?id=<?=$id?>&amp;page=<?=$page-1?>">ก่อนหน้า</a><?php endif?> หน้า <?=$page?> <?php if($page*24<$total):?><a href="?id=<?=$id?>&amp;page=<?=$page+1?>">ถัดไป</a><?php endif?></div></section><?php admin_foot();?>
