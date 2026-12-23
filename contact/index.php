<?php
declare(strict_types=1);define('SUU_PUBLIC',true);require dirname(__DIR__).'/includes/public-layout.php';public_head('contact');
public_intro('ติดต่อเรา','ติดต่อผู้พัฒนา suu เพื่อขอความช่วยเหลือ แจ้งปัญหา หรือสอบถามเกี่ยวกับข้อมูลส่วนบุคคล');
?>
<div class="wrap article-body">
<div class="article-grid"><section class="content-card contact-card"><h2>ช่องทางติดต่อผู้พัฒนา</h2><p class="profile-name"><?=pe(SUU_PUBLIC_DEVELOPER)?></p><p class="muted">ผู้สร้างและผู้พัฒนา suu</p><a class="contact-email" href="mailto:<?=pe(SUU_PUBLIC_EMAIL)?>"><?=pe(SUU_PUBLIC_EMAIL)?></a><a class="button primary" href="mailto:<?=pe(SUU_PUBLIC_EMAIL)?>?subject=suu%20Support">ส่งอีเมล ↗</a><p>ระบุหัวข้อปัญหา อีเมลบัญชี suu ที่เกี่ยวข้อง และรายละเอียดที่จำเป็นเท่านั้น ไม่ส่งรหัสผ่านหรือ OTP</p></section><aside class="content-card"><h2>ช่องทางตามเรื่องที่ต้องการ</h2><h3>ย้ายบัญชี</h3><p>ใช้ <a href="/user/recovery">แบบฟอร์มย้ายบัญชี</a> หลังเข้าสู่บัญชี Google ใหม่</p><h3>คำขอเกี่ยวกับข้อมูลส่วนตัว</h3><p>ติดต่ออีเมลข้างต้นและอ่าน <a href="/privacy/">นโยบายความเป็นส่วนตัว</a> ผู้ดูแลอาจขอข้อมูลยืนยันตัวตนเท่าที่จำเป็น</p><h3>คำถามทั่วไป</h3><p>ดู <a href="/faq/">คำถามที่พบบ่อย</a> และ <a href="/guide/">คู่มือใช้งาน</a> ก่อน</p></aside></div>
</div>
<?php public_foot();?>
