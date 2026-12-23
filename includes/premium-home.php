<?php
declare(strict_types=1);
defined('SUU_PUBLIC')||exit;
function suu_premium_home(bool $en=false):void{
 $l=static fn(string $th,string $eng)=>$en?$eng:$th;
 $base=$en?'/en':'';
 $login=$en?'/user/login?lang=en':'/user/login';
 ?>
<link rel="stylesheet" href="/assets/public/premium-home.css?v=20261222-3">
<div class="premium-home" data-premium-home data-lang="<?=$en?'en':'th'?>">
<section class="wrap premium-news" id="announcements" aria-labelledby="notice-title" data-announcement-home data-lang="<?=$en?'en':'th'?>">
 <div class="notice-head"><h2 id="notice-title"><span class="news-dot" aria-hidden="true"></span><?=$l('ประกาศ','Announcements')?></h2><div class="notice-nav" hidden><button type="button" data-notice-prev aria-label="<?=$l('ประกาศก่อนหน้า','Previous announcement')?>">‹</button><span data-notice-count aria-live="polite"></span><button type="button" data-notice-next aria-label="<?=$l('ประกาศถัดไป','Next announcement')?>">›</button></div></div>
 <div class="notice-content" data-notice-content aria-live="polite"><div class="notice-loading"><?=$l('กำลังโหลดประกาศ…','Loading announcements…')?></div></div>
 <noscript><p><?=$l('เปิด JavaScript เพื่อดูข่าวสารล่าสุด','Enable JavaScript to view announcements.')?></p></noscript>
 <dialog class="notice-dialog" data-notice-dialog aria-labelledby="notice-dialog-title"><div class="notice-dialog-top"><h2 id="notice-dialog-title"></h2><button type="button" data-notice-close aria-label="<?=$l('ปิดประกาศ','Close announcement')?>">×</button></div><div data-notice-detail></div></dialog>
</section>

<section class="premium-hero" aria-labelledby="premium-heading">
 <div class="wrap hero-intro">
  <div class="hero-label"><img src="/assets/suu-logo.svg" alt="suu"><span>Student Unlock to University</span></div>
  <h1 id="premium-heading"><span><?=$l('ทุกความสำเร็จ','Every achievement')?></span><span><?=$l('คือจุดเริ่มต้น','is a new beginning.')?></span></h1>
  <p><?=$l('จัดเก็บเกียรติบัตร สร้างคลังผลงาน และเตรียม Portfolio ของคุณให้พร้อม ทั้งหมดนี้ในพื้นที่เดียว','Collect certificates, organize your achievements and prepare your portfolio. All in one place.')?></p>
  <div class="hero-buttons"><a class="p-button p-button-dark" href="<?=$login?>"><?=$l('เริ่มต้นใช้งาน','Get started')?><span class="circle-arrow" aria-hidden="true"></span></a><a class="p-button p-button-light" href="#discover"><?=$l('สำรวจการใช้งาน','Explore features')?><span class="thin-arrow down" aria-hidden="true"></span></a></div>
 </div>
 <div class="wrap showcase-wrap">
  <div class="showcase" data-showcase data-scene="collection" aria-label="<?=$l('ตัวอย่างภาพเคลื่อนไหวของผลิตภัณฑ์ suu','Animated product illustration')?>">

   <div class="stage-glow" aria-hidden="true"></div>
   <div class="stage-line" aria-hidden="true"></div>
   <div class="stage-view" data-stage-view aria-hidden="true">
    <!-- Original demonstration UI; not a screenshot or live user data. -->
    <div class="float-card fc-left">
     <div class="float-top"><span class="float-symbol"><img src="/assets/suu/mali-flower.svg" alt=""></span><span>Mali AI</span><span class="float-check">✓</span></div>
     <div class="float-title"><?=$l('อ่านเกียรติบัตร','Certificate reading')?></div><div class="micro-line"></div><div class="micro-line short"></div><div class="micro-line tiny"></div><div class="float-status"><span></span><?=$l('พร้อมตรวจทาน','Ready for review')?></div>
    </div>
    <div class="float-card fc-right"><img class="float-museum" src="/assets/public/gallery-visual.webp" alt=""><div class="float-bottom"><img src="/assets/suu/museum-icon.svg" alt=""><div><strong>Museum</strong><small><?=$l('พื้นที่ผลงานของคุณ','Your exhibition')?></small></div></div></div>
    <div class="paper-float pf-one"><img src="/assets/public/sample-certificate.webp" alt=""></div>
    <div class="paper-float pf-two"><img src="/assets/public/sample-certificate.webp" alt=""></div>
    <div class="device">
     <div class="device-bar"><img src="/assets/suu-logo.svg" alt=""><div class="device-search"><span class="search-icon"></span><?=$l('ค้นหาผลงาน','Search achievements')?></div><span class="device-avatar">s</span></div>
     <div class="device-inner">
      <aside class="device-side"><div class="side-item active"><span>▦</span><?=$l('คลังผลงาน','Collection')?></div><div class="side-item"><img src="/assets/suu/mali-flower.svg" alt="">Mali AI</div><div class="side-item"><img src="/assets/suu/museum-icon.svg" alt="">Museum</div></aside>
      <div class="device-content">
       <div class="device-screen s-collection">
        <div class="device-heading"><div><small><?=$l('พื้นที่ส่วนตัว','Your workspace')?></small><strong><?=$l('คลังเกียรติบัตรของฉัน','My certificates')?></strong></div><span class="mock-add">＋ <?=$l('เพิ่มผลงาน','Add')?></span></div>
        <div class="mock-grid"><article><img src="/assets/public/sample-certificate.webp" alt=""><strong><?=$l('เกียรติบัตรกิจกรรม','Activity')?></strong><small><?=$l('ตัวอย่าง','Sample')?></small></article><article><img src="/assets/public/sample-certificate.webp" alt=""><strong><?=$l('เกียรติบัตรอบรม','Training')?></strong><small><?=$l('ตัวอย่าง','Sample')?></small></article><article><img src="/assets/public/sample-certificate.webp" alt=""><strong><?=$l('เกียรติบัตรการแข่งขัน','Competition')?></strong><small><?=$l('ตัวอย่าง','Sample')?></small></article></div>
        <div class="device-footer"><span class="dot"></span><?=$l('จัดระเบียบผลงานของคุณ','Organize your achievements')?></div>
       </div>
       <div class="device-screen s-mali">
        <div class="device-heading"><div><small><?=$l('ผู้ช่วยอ่านภาพ','Image assistant')?></small><strong>Mali AI</strong></div><img src="/assets/suu/mali-flower.svg" alt="" class="scan-flower"></div>
        <div class="scan-layout"><div class="scan-paper"><img src="/assets/public/sample-certificate.webp" alt=""><div class="scan-beam"></div></div><div class="scan-data"><small><?=$l('ชื่อผลงาน','Title')?></small><b><?=$l('เกียรติบัตรกิจกรรม','Activity certificate')?></b><small><?=$l('หมวดหมู่','Category')?></small><b><?=$l('กิจกรรม','Activity')?></b><span>✓ <?=$l('ตรวจทานข้อมูล','Review details')?></span></div></div>
       </div>
       <div class="device-screen s-museum">
        <div class="device-heading"><div><small><?=$l('พื้นที่จัดแสดง','Exhibition')?></small><strong>suu Museum</strong></div><img src="/assets/suu/museum-icon.svg" alt="" class="scan-flower"></div>
        <div class="museum-screen"><img src="/assets/public/gallery-visual.webp" alt=""><div class="museum-screen-label"><?=$l('สำรวจผลงานในรูปแบบ 3 มิติ','Explore your achievements in 3D')?></div></div>
       </div>
      </div>
     </div>
    </div>
   </div>
   <div class="showcase-bottom"><span class="demo-label"><?=$l('ภาพจำลองผลิตภัณฑ์','Product illustration')?></span><div class="scene-switch" role="group" aria-label="<?=$l('เลือกภาพเคลื่อนไหว','Choose a scene')?>"><button class="scene-tab active" type="button" data-scene-tab="collection" aria-pressed="true"><?=$l('คลังผลงาน','Collection')?></button><button class="scene-tab" type="button" data-scene-tab="mali" aria-pressed="false">Mali AI</button><button class="scene-tab" type="button" data-scene-tab="museum" aria-pressed="false">Museum</button><button type="button" class="motion-toggle" data-motion-toggle aria-label="<?=$l('หยุดภาพเคลื่อนไหว','Pause animation')?>"><span class="motion-icon"></span></button></div></div>
  </div>
 </div>
 <div class="wrap brand-rail"><img src="/assets/suu-logo.svg" alt="suu"><i></i><img src="/assets/suu/mali.svg" alt="Mali AI"><i></i><img src="/assets/suu/museum.svg" alt="suu Museum"></div>
</section>

<section class="wrap premium-features" id="discover">
 <div class="section-title" data-reveal><h2><?=$l('รวมทุกความสำเร็จ<br>ไว้ในที่เดียว','All your achievements.<br>One place.')?></h2><p><?=$l('พื้นที่สำหรับจัดการผลงานตั้งแต่เกียรติบัตรใบแรก จนถึงการเตรียมแฟ้มสะสมผลงาน','From your first certificate to a portfolio that tells your story.')?></p></div>
 <div class="feature-pair">
  <a href="<?=$base?>/portfolio/" class="premium-feature collection-feature" data-reveal>
   <div class="feature-copy"><div class="feature-name"><img src="/assets/suu-logo.svg" alt="suu"></div><h3><?=$l('เก็บทุกความสำเร็จ','Keep every achievement')?></h3><p><?=$l('จัดหมวดหมู่ ค้นหา และเลือกผลงานสำคัญเพื่อเตรียม Portfolio','Organize, search and select your achievements for your portfolio.')?></p><span class="feature-go"><?=$l('สำรวจคลังผลงาน','Explore collection')?><span class="circle-arrow"></span></span></div>
   <div class="collection-art" aria-hidden="true"><div class="art-card art-back"><img src="/assets/public/sample-certificate.webp" alt=""></div><div class="art-card art-middle"><img src="/assets/public/sample-certificate.webp" alt=""></div><div class="art-card art-front"><img src="/assets/public/sample-certificate.webp" alt=""></div><div class="art-chip"><span>✓</span> <?=$l('คลังผลงาน','Collection')?></div></div>
  </a>
  <a href="<?=$base?>/mali-ai/" class="premium-feature mali-feature" data-reveal>
   <div class="feature-copy"><div class="feature-name"><img src="/assets/suu/mali.svg" alt="Mali AI"></div><h3><?=$l('ให้ภาพเล่าเรื่อง','Turn an image into information')?></h3><p><?=$l('อ่านข้อมูลเกียรติบัตรด้วย Mali AI และตรวจทานก่อนบันทึก','Mali AI reads your certificate. You review the information before saving.')?></p><span class="feature-go"><?=$l('รู้จัก Mali AI','Meet Mali AI')?><span class="circle-arrow"></span></span></div>
   <div class="mali-artwork" aria-hidden="true"><div class="mali-doc"><img src="/assets/public/sample-certificate.webp" alt=""><div class="scan-beam"></div></div><div class="mali-bubble"><img src="/assets/suu/mali-flower.svg" alt=""></div><div class="mali-result"><span>✓</span><b><?=$l('พร้อมตรวจทาน','Ready for review')?></b><i></i><i></i></div></div>
  </a>
 </div>
 <a href="<?=$base?>/museum-guide/" class="premium-feature gallery-feature" data-reveal>
  <img src="/assets/public/gallery-visual.webp" alt="<?=$l('ภาพจำลองพิพิธภัณฑ์เกียรติบัตร','Illustration of a certificate gallery')?>" loading="lazy">
  <div class="gallery-copy"><div class="feature-name"><img src="/assets/suu/museum.svg" alt="suu Museum"></div><h3><?=$l('เปิดประตูสู่พื้นที่<br>ของความสำเร็จ','Step inside your own exhibition.')?></h3><p><?=$l('สำรวจเกียรติบัตรของคุณในพิพิธภัณฑ์ผลงาน 3 มิติ','Explore your achievements in a personal 3D gallery.')?></p><span class="feature-go"><?=$l('เดินชมพิพิธภัณฑ์','Explore museum')?><span class="circle-arrow"></span></span></div>
 </a>
</section>
<section class="wrap premium-faq" data-reveal><h2><?=$l('คำถามที่พบบ่อย','Frequently asked questions')?></h2><div>
 <details><summary><?=$l('suu คืออะไร?','What is suu?')?><span></span></summary><p><?=$l('ระบบจัดเก็บเกียรติบัตรออนไลน์และจัดระเบียบผลงานเพื่อเตรียมแฟ้มสะสมผลงาน ไม่ใช่ระบบสมัครมหาวิทยาลัยโดยตรง','An online certificate collection for portfolio preparation, not a university admissions service.')?></p></details>
 <details><summary><?=$l('Mali AI อ่านข้อมูลถูกต้องทุกครั้งหรือไม่?','Is Mali AI always accurate?')?><span></span></summary><p><?=$l('ผล AI อาจผิดพลาด ควรตรวจทานกับภาพต้นฉบับก่อนบันทึก','AI results may contain errors. Check the original before saving.')?></p></details>
 <details><summary><?=$l('เข้า Google บัญชีเดิมไม่ได้ทำอย่างไร?','Lost access to your Google account?')?><span></span></summary><p><?=$l('ติดต่อผู้ดูแลผ่านระบบย้ายบัญชีเพื่อยืนยันความเป็นเจ้าของ','Contact the administrator through account recovery to confirm ownership.')?></p></details>
 <a class="faq-link" href="<?=$base?>/faq/"><?=$l('ดูคำถามทั้งหมด','View all questions')?> →</a>
</div></section>
<section class="wrap premium-cta" data-reveal><div><img src="/assets/suu-logo.svg" alt="suu"><h2><?=$l('ให้ทุกผลงานพาคุณไปต่อ','Take your achievements further.')?></h2><p><?=$l('เริ่มต้นสร้างคลังผลงานด้วยบัญชี Google ของคุณ','Start your personal collection with your Google account.')?></p></div><a class="p-button p-button-dark" href="<?=$login?>"><?=$l('เริ่มต้นใช้งาน','Get started')?><span class="circle-arrow"></span></a></section>
</div>
<script defer src="/assets/public/premium-home.js?v=20261222-3"></script>
<?php }
