<?php
declare(strict_types=1);define('SUU_APP',true);require dirname(__DIR__).'/config/db.php';require dirname(__DIR__).'/config/remember.php';require __DIR__.'/includes/header.php';
header('Cache-Control: private, no-store');
suu_start_session();$db=suu_db();suu_restore_device($db);require_once dirname(__DIR__).'/config/legal.php';suu_legal_gate($db);
if(empty($_SESSION['user']['id'])){$_SESSION['user_next']='/user/recovery';header('Location: /user/login');exit;}
$uid=(int)$_SESSION['user']['id'];suu_activity($db,$uid);$error='';
if($_SERVER['REQUEST_METHOD']==='POST'){
 if(!suu_verify_csrf((string)($_POST['csrf_token']??''))){http_response_code(403);exit;}
 $email=trim((string)($_POST['old_email']??''));$oldname=trim((string)($_POST['old_name']??''));$evidence=trim((string)($_POST['evidence']??''));
 if(!filter_var($email,FILTER_VALIDATE_EMAIL)||strlen($email)>254||strcasecmp($email,$_SESSION['user']['email'])===0||mb_strlen($oldname)<1||mb_strlen($oldname)>255||mb_strlen($evidence)<10||mb_strlen($evidence)>3000){$error='กรอกอีเมลเก่า ชื่อ และหลักฐานให้ครบถ้วนและถูกต้อง';}
 else{
  $db->beginTransaction();$state=suu_lock_user($db,$uid);
  $q=$db->prepare("SELECT COUNT(*) FROM suu_transfer_requests WHERE requester_id=? AND (status='pending' OR created_at>NOW()-INTERVAL 1 DAY)");$q->execute([$uid]);
  if((int)$state['disabled']||(int)$state['version']!==(int)$_SESSION['user_version']){$db->rollBack();http_response_code(401);exit;}
  if($q->fetchColumn()>0){$db->rollBack();$error='มีคำขอรอตรวจสอบ หรือเพิ่งส่งคำขอ กรุณารออย่างน้อย 24 ชั่วโมง';}
  else{$db->prepare('INSERT INTO suu_transfer_requests(requester_id,old_email,old_name,evidence) VALUES(?,?,?,?)')->execute([$uid,$email,$oldname,$evidence]);$db->commit();header('Location: /user/recovery',true,303);exit;}
 }
}
$q=$db->prepare('SELECT id,old_email,status,created_at,resolved_at,moved_count FROM suu_transfer_requests WHERE requester_id=? ORDER BY id DESC LIMIT 30');$q->execute([$uid]);$rows=$q->fetchAll();
function e($s):string{return htmlspecialchars((string)$s,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');}
?><!doctype html><html lang="th"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>suu — ย้ายบัญชี</title><link rel="stylesheet" href="/user/recovery.css"><?php suu_header_assets();?></head><body><?php suu_render_header($_SESSION['user'],'recovery');?><main><a href="/user/">← กลับคลังผลงาน</a><h1>ย้ายบัญชี</h1><p>หากเข้า Google บัญชีเดิมไม่ได้ ให้ลงชื่อเข้าใช้ด้วยบัญชี Google ใหม่ แล้วส่งคำขอให้ผู้ดูแลตรวจสอบ</p><section class="panel"><h2>ส่งคำขอ</h2><p>บัญชีปลายทาง: <b><?=e($_SESSION['user']['email'])?></b></p><div class="notice">ระบุเกียรติบัตรที่เคยเพิ่ม เช่น ชื่อรางวัล ผู้ออก วันเดือนปี หรือข้อมูลเฉพาะที่ตรวจสอบได้ อย่าใส่รหัสผ่านGoogle, OTP หรือเลขบัตรประชาชน</div><?php if($error):?><p class="notice"><?=e($error)?></p><?php endif?><form method="post"><input type="hidden" name="csrf_token" value="<?=e(suu_csrf_token())?>"><label>อีเมล Google เดิม<input type="email" name="old_email" maxlength="254" required></label><label>ชื่อบัญชีเดิม<input name="old_name" maxlength="255" required></label><label>หลักฐานหรือรายละเอียดเกียรติบัตร<textarea name="evidence" minlength="10" maxlength="3000" required></textarea></label><div class="actions"><button>ส่งคำขอตรวจสอบ</button></div></form></section><section class="panel"><h2>คำขอของฉัน</h2><?php if(!$rows):?><p>ยังไม่มีคำขอ</p><?php endif?><div class="table-wrap"><table><tr><th>คำขอ</th><th>อีเมลเดิม</th><th>สถานะ</th><th>วันที่ส่ง</th></tr><?php foreach($rows as $r):?><tr><td>#<?=e($r['id'])?></td><td><?=e($r['old_email'])?></td><td><?=e(['pending'=>'รอตรวจสอบ','approved'=>'อนุมัติแล้ว','rejected'=>'ไม่อนุมัติ'][$r['status']]??$r['status'])?> <?= $r['moved_count']!==null?'('.e($r['moved_count']).' ใบ)':''?></td><td><?=e($r['created_at'])?></td></tr><?php endforeach?></table></div></section></main></body></html>
