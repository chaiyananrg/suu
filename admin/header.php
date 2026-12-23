<?php
declare(strict_types=1);
defined('SUU_ADMIN') || exit;
/* Static interface icons only, no user input or external dependencies. */
function admin_icon(string $name): void {
    $paths=[
        'overview'=>'<rect x="3" y="3" width="7" height="7" rx="2"/><rect x="14" y="3" width="7" height="7" rx="2"/><rect x="3" y="14" width="7" height="7" rx="2"/><rect x="14" y="14" width="7" height="7" rx="2"/>',
        'users'=>'<path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2"/><circle cx="9" cy="7" r="4"/><path d="M22 21v-2a4 4 0 0 0-3-3.9M16 3.1a4 4 0 0 1 0 7.8"/>',
        'transfer'=>'<path d="M3 7h17m-5-5 5 5-5 5M21 17H4m5-5-5 5 5 5"/>',
        'audit'=>'<rect x="5" y="4" width="14" height="17" rx="2"/><path d="M9 4V2m6 2V2M9 9h6M9 13h6M9 17h4"/>',
        'security'=>'<path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10Z"/><path d="m9 12 2 2 4-4"/>',
        'logout'=>'<path d="M10 17l5-5-5-5m5 5H3m11-9h5a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2h-5"/>',
        'certificate'=>'<rect x="4" y="3" width="16" height="13" rx="2"/><path d="M8 7h8M8 10h5m-4 6v5l3-2 3 2v-5"/>',
        'activity'=>'<path d="M3 12h4l3-7 4 14 3-7h4"/>',
        'plus'=>'<circle cx="12" cy="12" r="9"/><path d="M8 12h8m-4-4v8"/>',
        'arrow'=>'<path d="M5 12h14m-6-6 6 6-6 6"/>',
        'lock'=>'<rect x="5" y="10" width="14" height="11" rx="3"/><path d="M8 10V7a4 4 0 0 1 8 0v3m-4 4v3"/>',
        'clock'=>'<circle cx="12" cy="12" r="9"/><path d="M12 7v5l3 2"/>',
    ];
    echo '<svg class="ui-icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">'.($paths[$name]??$paths['overview']).'</svg>';
}
function admin_head(string $title,string $page='',?array $a=null): void {
    $items=['index.php'=>['ภาพรวม','overview',''], 'users.php'=>['บัญชีผู้ใช้','users','users'], 'transfers.php'=>['ย้ายบัญชี','transfer','transfers'], 'audit.php'=>['ประวัติ','audit','audit'], 'announcements.php'=>['ประกาศ','audit','announcements'], 'security.php'=>['ความปลอดภัย','security','security']];
?><!doctype html>
<html lang="th"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover"><meta name="theme-color" content="#f4f4f3"><title><?=h($title)?> | suu admin</title><link rel="stylesheet" href="/admin/admin.css?v=modern-20261222"><link rel="icon" href="/assets/suu-logo.svg" type="image/svg+xml"></head>
<body class="<?=$a?'admin-shell':'auth-shell'?>">
<a class="skip-link" href="#main-content">ข้ามไปเนื้อหา</a>
<header class="site-header"><div class="nav">
  <a class="brand" href="/admin/" aria-label="suu admin"><img src="/assets/suu-logo.svg" alt="suu"><span>admin</span></a>
  <?php if($a):?>
  <nav class="nav-links" aria-label="เมนูผู้ดูแล"><?php foreach($items as $key=>[$label,$icon,$url]):?>
    <a href="/admin/<?=h($url)?>" <?=$page===$key?'aria-current="page"':''?>><?php admin_icon($icon)?><span><?=h($label)?></span></a>
  <?php endforeach?></nav>
  <div class="account-tools"><div class="admin-chip"><span class="avatar"><?php admin_icon('security')?></span><span class="admin-name"><?=h($a['username']??'admin')?></span></div><form method="post" action="/admin/logout"><?php csrf_field()?><button class="logout-button outline" type="submit" aria-label="ออกจากระบบ" title="ออกจากระบบ"><?php admin_icon('logout')?><span>ออกจากระบบ</span></button></form></div>
  <?php endif?>
</div></header>
<main id="main-content" class="<?=$a?'workspace':'login-main'?>"><?php render_flash();?>
<?php }
function admin_foot(): void {echo '</main><footer>suu <span>·</span> Student Unlock to University</footer></body></html>';}
