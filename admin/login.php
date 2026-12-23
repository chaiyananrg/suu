<?php
declare(strict_types=1);
define('SUU_ADMIN',true);require __DIR__.'/bootstrap.php';require __DIR__.'/header.php';
if(!empty($_SESSION['admin_token'])) {$existing=require_admin($db,true);redirect_admin((int)$existing['must_change']?'security.php':'index.php');}
$error='';
if ($_SERVER['REQUEST_METHOD']==='POST'){
    post_guard();
    $name=trim((string)($_POST['username']??''));$pass=(string)($_POST['password']??'');
    $allowed=rate($db,'login-ip:'.($_SERVER['REMOTE_ADDR']??''),8);
    $global=rate($db,'login-global',40);
    $a=q($db,'SELECT * FROM suu_admins WHERE username=? AND enabled=1',[$name])->fetch();
    // Equalize the cost for unknown users without embedding a password hash.
    if ($a) { $valid=password_verify($pass,$a['password_hash']); }
    else { password_hash($pass,PASSWORD_BCRYPT,['cost'=>12]); $valid=false; }
    if($allowed && $global && $a && $valid){
        session_regenerate_id(true);$_SESSION=['admin_token'=>bin2hex(random_bytes(32))];
        q($db,'DELETE FROM suu_admin_sessions WHERE last_seen<NOW()-INTERVAL 15 MINUTE OR created_at<NOW()-INTERVAL 8 HOUR');
        q($db,'INSERT INTO suu_admin_sessions(token_hash,admin_id,created_at,last_seen) VALUES(?,?,NOW(),NOW())',[admin_token(),$a['id']]);
        audit($db,(int)$a['id'],'admin_login');redirect_admin((int)$a['must_change']?'security.php':'index.php');
    }
    audit($db,null,'login_failed');$error='เข้าสู่ระบบไม่สำเร็จ หรือเกินจำนวนครั้งที่อนุญาต โปรดลองใหม่ภายหลัง';
}
admin_head('เข้าสู่ระบบ');
?><div class="login-layout"><section class="login-visual" aria-label="suu"><div class="brand-art"><div class="orb orb-one"></div><div class="orb orb-two"></div><div class="logo-tile"><img src="/assets/suu-logo.svg" alt="suu"></div><div class="secure-tile"><?php admin_icon('lock')?></div></div><div class="login-visual-copy"><h2>Student Unlock<br>to University</h2><p>พื้นที่จัดการระบบสำหรับผู้ดูแล</p></div></section><section class="panel login-panel"><div class="login-icon"><?php admin_icon('lock')?></div><h1>ผู้ดูแลระบบ</h1><p class="muted">เข้าสู่ระบบด้วยบัญชีผู้ดูแล suu</p><?php if($error):?><div class="notice"><?=h($error)?></div><?php endif?><form method="post"><?php csrf_field()?><label for="username">ชื่อผู้ใช้</label><input id="username" name="username" maxlength="64" required autocomplete="username"><label for="password">รหัสผ่าน</label><input id="password" name="password" type="password" required maxlength="128" autocomplete="current-password"><button type="submit">เข้าสู่ระบบ <?php admin_icon('arrow')?></button></form></section></div><?php admin_foot();?>
