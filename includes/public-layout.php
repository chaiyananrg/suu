<?php
declare(strict_types=1);
if (!defined('SUU_PUBLIC')) {http_response_code(404);exit;}
require_once __DIR__.'/public-settings.php';
function pe($v):string {return htmlspecialchars((string)$v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');}
function public_link(string $key):string {return suu_pages()[$key]['path'];}
function public_head(string $key):void{
 $pages=suu_pages();$is404=$key==='404';
 $p=$is404?['path'=>'/404.php','label'=>'ไม่พบหน้า','title'=>'ไม่พบหน้า | suu','description'=>'ไม่พบหน้าที่คุณต้องการ']:($pages[$key]??$pages['home']);
 $canonical=SUU_PUBLIC_ORIGIN.$p['path'];$logo=SUU_PUBLIC_ORIGIN.'/assets/public/logo.png';$share=SUU_PUBLIC_ORIGIN.'/assets/public/social-card.png';
 if($is404){http_response_code(404);header('X-Robots-Tag: noindex, follow');}
 header('Content-Type: text/html; charset=UTF-8');
 header('X-Content-Type-Options: nosniff');
 header('Referrer-Policy: strict-origin-when-cross-origin');
 $graph=[];
 if($key==='home'){
   $graph[]=['@type'=>'WebSite','@id'=>SUU_PUBLIC_ORIGIN.'/#website','url'=>SUU_PUBLIC_ORIGIN.'/','name'=>SUU_PUBLIC_NAME,'alternateName'=>[SUU_PUBLIC_FULL_NAME,'suu.ct.ws'],'inLanguage'=>'th-TH','description'=>$p['description'],'image'=>['@type'=>'ImageObject','url'=>$logo,'width'=>450,'height'=>223],'creator'=>['@id'=>SUU_PUBLIC_ORIGIN.'/#developer']];
   $graph[]=['@type'=>'Person','@id'=>SUU_PUBLIC_ORIGIN.'/#developer','name'=>SUU_PUBLIC_DEVELOPER,'url'=>SUU_PUBLIC_ORIGIN.'/about/'];
 }
 if(!$is404){
   $type=match($key){'about'=>'AboutPage','contact'=>'ContactPage',default=>'WebPage'};
   $page=['@type'=>$type,'@id'=>$canonical.'#webpage','url'=>$canonical,'name'=>$p['title'],'description'=>$p['description'],'inLanguage'=>'th-TH','isPartOf'=>['@id'=>SUU_PUBLIC_ORIGIN.'/#website'],'primaryImageOfPage'=>['@type'=>'ImageObject','url'=>$share,'width'=>1200,'height'=>630]];
   if($key!=='home'){
    $page['breadcrumb']=['@id'=>$canonical.'#breadcrumb'];
    $graph[]=['@type'=>'BreadcrumbList','@id'=>$canonical.'#breadcrumb','itemListElement'=>[['@type'=>'ListItem','position'=>1,'name'=>'หน้าแรก','item'=>SUU_PUBLIC_ORIGIN.'/'],['@type'=>'ListItem','position'=>2,'name'=>$p['label'],'item'=>$canonical]]];
   }
   $graph[]=$page;
 }
 ?><!doctype html>
 <html lang="th"><head>
 <meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1,viewport-fit=cover">
 <title><?=pe($p['title'])?></title>
 <meta name="description" content="<?=pe($p['description'])?>">
 <meta name="robots" content="<?=$is404?'noindex, follow':'index, follow, max-image-preview:large, max-snippet:-1, max-video-preview:-1'?>">
 <?php if(!$is404):?><link rel="canonical" href="<?=pe($canonical)?>"><?php if(in_array($key,['home','about','portfolio','mali','museum','guide','faq','security','contact'],true)):?><link rel="alternate" hreflang="en" href="<?=pe(SUU_PUBLIC_ORIGIN.'/en'.($p['path']))?>"><link rel="alternate" hreflang="th" href="<?=pe($canonical)?>"><link rel="alternate" hreflang="x-default" href="<?=pe($canonical)?>"><?php endif?><?php endif?>
 <meta name="theme-color" content="#f5f5f3"><meta name="application-name" content="suu">
 <meta name="color-scheme" content="light">
 <link rel="icon" type="image/png" sizes="192x192" href="/assets/public/favicon.png">
 <link rel="apple-touch-icon" href="/assets/public/favicon.png">
 <?php if(SUU_GOOGLE_SITE_VERIFICATION!=='' && $key==='home'):?><meta name="google-site-verification" content="<?=pe(SUU_GOOGLE_SITE_VERIFICATION)?>"><?php endif?>
 <?php if(!$is404):?>
 <meta property="og:type" content="website"><meta property="og:site_name" content="suu"><meta property="og:locale" content="th_TH">
 <meta property="og:title" content="<?=pe($p['title'])?>"><meta property="og:description" content="<?=pe($p['description'])?>"><meta property="og:url" content="<?=pe($canonical)?>">
 <meta property="og:image" content="<?=pe($share)?>"><meta property="og:image:secure_url" content="<?=pe($share)?>"><meta property="og:image:width" content="1200"><meta property="og:image:height" content="630"><meta property="og:image:type" content="image/png"><meta property="og:image:alt" content="suu — Student Unlock to University">
 <meta name="twitter:card" content="summary_large_image"><meta name="twitter:title" content="<?=pe($p['title'])?>"><meta name="twitter:description" content="<?=pe($p['description'])?>"><meta name="twitter:image" content="<?=pe($share)?>"><meta name="twitter:image:alt" content="suu — Student Unlock to University">
 <script type="application/ld+json"><?=json_encode(['@context'=>'https://schema.org','@graph'=>$graph],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT)?></script>
 <?php endif?>
 <link rel="stylesheet" href="/assets/public/site.css?v=20261222">
 </head><body class="<?=$key==='home'?'home-page':'inner-page'?>">
 <a class="skip-link" href="#main-content">ข้ามไปยังเนื้อหา</a>
 <header class="site-header"><div class="site-nav wrap">
  <a class="brand" href="/" aria-label="suu หน้าแรก"><img src="/assets/suu-logo.svg" width="78" height="39" alt="suu"></a>
  <nav class="desktop-nav" aria-label="เมนูหลัก"><?php foreach(['home','portfolio','mali','museum','guide','about'] as $item):?><a href="<?=pe($pages[$item]['path'])?>" <?=$key===$item?'aria-current="page"':''?>><?=pe($pages[$item]['label'])?></a><?php endforeach?></nav>
  <?php if(in_array($key,['home','about','portfolio','mali','museum','guide','faq','security','contact'],true)):?><a class="language-switch" lang="en" href="<?=pe('/en'.$p['path'])?>">EN</a><?php endif?><a class="button nav-cta" href="/user/">เข้าสู่ระบบ <span aria-hidden="true">↗</span></a>
  <details class="mobile-menu"><summary aria-label="เปิดเมนู"><span></span><span></span><span></span></summary><nav aria-label="เมนูมือถือ"><?php foreach(['home','portfolio','mali','museum','guide','about','faq','contact'] as $item):?><a href="<?=pe($pages[$item]['path'])?>" <?=$key===$item?'aria-current="page"':''?>><?=pe($pages[$item]['label'])?></a><?php endforeach?><a class="button" href="/user/">เข้าสู่ระบบ ↗</a></nav></details>
 </div></header>
 <main id="main-content">
 <?php if($key!=='home'&&!$is404):?><div class="wrap breadcrumb"><a href="/">หน้าแรก</a><span aria-hidden="true">/</span><span aria-current="page"><?=pe($p['label'])?></span></div><?php endif?>
 <?php
}
function public_foot():void{ $pages=suu_pages();?>
 </main>
 <footer class="site-footer"><div class="wrap footer-layout">
 <div class="footer-brand"><a href="/"><img src="/assets/suu-logo.svg" width="98" height="49" alt="suu"></a><p>Student Unlock to University</p><p class="muted">ปลดล็อกความสำเร็จ เปิดประตูสู่อนาคต</p></div>
 <div class="footer-col"><h2>ผลิตภัณฑ์</h2><?php foreach(['portfolio','mali','museum','guide'] as $k):?><a href="<?=pe($pages[$k]['path'])?>"><?=pe($pages[$k]['label'])?></a><?php endforeach?></div>
 <div class="footer-col"><h2>ข้อมูลและความช่วยเหลือ</h2><?php foreach(['about','faq','security','contact'] as $k):?><a href="<?=pe($pages[$k]['path'])?>"><?=pe($pages[$k]['label'])?></a><?php endforeach?></div>
 <div class="footer-col"><h2>ข้อกำหนดและข้อมูล</h2><?php foreach(['privacy','terms','cookies'] as $k):?><a href="<?=pe($pages[$k]['path'])?>"><?=pe($pages[$k]['label'])?></a><?php endforeach?></div>
 </div><div class="wrap footer-bottom"><span>© <?=date('Y')?> suu · <?=pe(SUU_PUBLIC_DEVELOPER)?></span><a href="mailto:<?=pe(SUU_PUBLIC_EMAIL)?>"><?=pe(SUU_PUBLIC_EMAIL)?></a></div></footer>
 </body></html><?php
}
function public_intro(string $heading,string $desc):void{?><section class="wrap page-intro"><h1><?=pe($heading)?></h1><p><?=pe($desc)?></p></section><?php }
function public_cta(string $title='เริ่มจัดเก็บเกียรติบัตรของคุณ'):void{?><section class="wrap cta-wrap"><div class="cta-card"><div><h2><?=pe($title)?></h2><p>ลงชื่อเข้าใช้ด้วย Google เพื่อเปิดคลังผลงานส่วนตัว</p></div><a href="/user/" class="button">เริ่มใช้งาน suu <span aria-hidden="true">↗</span></a></div></section><?php }
function public_updated():void{?><p class="updated">ปรับปรุงล่าสุด <?=pe(date('d/m/Y',strtotime(SUU_PUBLIC_UPDATED)))?></p><?php }
