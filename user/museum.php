<?php
declare(strict_types=1);
define('SUU_APP', true);
require_once dirname(__DIR__) . '/config/db.php';

header('Cache-Control: private, no-store');
suu_start_session();
require_once dirname(__DIR__) . '/config/remember.php';

$pdo = suu_db();
suu_restore_device($pdo);require_once dirname(__DIR__).'/config/legal.php';suu_legal_gate($pdo);

if (empty($_SESSION['user']['id'])) {
    $_SESSION['user_next']='/user/museum';
    header('Location: /user/login');
    exit;
}

$user   = $_SESSION['user'];
$userId = (int)$user['id'];

$stmt = $pdo->prepare(
    'SELECT id, title, category, shape, weight, image_path
     FROM certificates WHERE user_id = :uid
     ORDER BY weight DESC, id DESC'
);
$stmt->execute([':uid' => $userId]);
$entries = array_map(static fn(array $r): array => [
    'id'       => (string)$r['id'],
    'title'    => $r['title'],
    'category' => $r['category'],
    'shape'    => $r['shape'],
    'weight'   => (int)$r['weight'],
    'image'    => suu_cert_url((int)$r['id'],(string)$r['image_path']),
], $stmt->fetchAll());
$ownerName = (string)($user['name'] ?? '');
suu_activity($pdo,$userId);
$csrfToken=suu_csrf_token();
require_once __DIR__ . '/includes/header.php';
?>
<!doctype html>
<html lang="th">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1, maximum-scale=1, user-scalable=no, viewport-fit=cover">
<meta name="theme-color" content="#f3f4f6">
<title>suu — พิพิธภัณฑ์ผลงาน</title>
<link rel="icon" type="image/svg+xml" href="/assets/suu/museum-icon.svg?v=2">
<?php suu_header_assets(); ?>

<style>
:root{--ink:#20201f;--bg:#f3f4f6;--accent:#ffaf00;--muted:#8a8f98;--ease:cubic-bezier(.16,1,.3,1);--font:"Suu Rounded",-apple-system,"Leelawadee UI",Tahoma,sans-serif}
*{box-sizing:border-box;-webkit-tap-highlight-color:transparent}
html,body{margin:0;height:100%;overflow:hidden;background:var(--bg);color:var(--ink);font-family:var(--font);overscroll-behavior:none;-webkit-user-select:none;user-select:none}
button{font:inherit;color:inherit;border:0;cursor:pointer;touch-action:manipulation}
#c{position:fixed;inset:0;width:100%;height:100%;display:block;touch-action:none;outline:none}
.hidden{display:none!important}

/* boot / menu */
#boot{position:fixed;inset:0;z-index:20;display:flex;flex-direction:column;justify-content:space-between;align-items:center;padding:calc(28px + env(safe-area-inset-top,0px)) 20px calc(24px + env(safe-area-inset-bottom,0px));pointer-events:none;transition:opacity .7s var(--ease),transform .7s var(--ease)}
#boot.out{opacity:0;transform:scale(1.04)}
#boot>*{pointer-events:auto}
.boot-bottom{width:min(440px,100%);display:flex;flex-direction:column;align-items:center;gap:14px;text-align:center}
#boot-msg{margin:0;font-size:15px;color:var(--muted);min-height:24px}
.bar{width:min(260px,70%);height:6px;border-radius:99px;background:rgba(32,32,31,.1);overflow:hidden;transition:opacity .4s}
.bar i{display:block;height:100%;width:0;border-radius:inherit;background:var(--ink);transition:width .35s var(--ease)}
#picker{display:flex;gap:8px;overflow-x:auto;max-width:100%;padding:4px 2px;scrollbar-width:none}
#picker::-webkit-scrollbar{display:none}
#picker button{flex-shrink:0;min-height:38px;padding:6px 16px;border-radius:99px;background:#fff;color:var(--muted);font-size:14px;box-shadow:0 8px 20px -12px rgba(32,32,31,.3);transition:background .25s,color .25s,transform .25s var(--ease)}
#picker button[aria-pressed="true"]{background:var(--ink);color:#fff}
#picker button:active{transform:scale(.94)}
.cta{min-height:52px;padding:0 36px;border-radius:99px;background:var(--ink);color:#fff;font-size:16px;font-weight:700;box-shadow:0 16px 34px -14px rgba(32,32,31,.6);animation:rise .8s var(--ease) backwards;transition:transform .25s var(--ease)}
.cta:active{transform:scale(.96)}

/* hud */
#hud{position:fixed;inset:0;z-index:10;pointer-events:none}
.chip{position:absolute;top:calc(14px + env(safe-area-inset-top,0px));min-height:42px;padding:0 18px;display:inline-flex;align-items:center;gap:6px;border-radius:99px;background:rgba(255,255,255,.88);backdrop-filter:blur(14px);-webkit-backdrop-filter:blur(14px);font-size:14px;font-weight:700;box-shadow:0 10px 26px -14px rgba(32,32,31,.35);pointer-events:auto;text-decoration:none;color:var(--ink)}
#back{left:14px}
#swap{right:14px}
#keys{position:absolute;left:50%;bottom:20px;transform:translateX(-50%);padding:8px 18px;border-radius:99px;background:rgba(32,32,31,.82);color:#fff;font-size:13px;white-space:nowrap;transition:opacity .6s}
#act{position:absolute;left:50%;bottom:calc(92px + env(safe-area-inset-bottom,0px));transform:translateX(-50%);min-height:50px;padding:0 26px;border-radius:99px;background:var(--accent);color:var(--ink);font-weight:700;font-size:15px;box-shadow:0 14px 30px -12px rgba(255,175,0,.7);pointer-events:auto;animation:rise .4s var(--ease)}
#act kbd{display:inline-grid;place-items:center;width:24px;height:24px;margin-right:8px;border-radius:7px;background:var(--ink);color:#fff;font:inherit;font-size:12px}
#pad{position:absolute;inset:0;pointer-events:none}
#joy{position:absolute;left:calc(22px + env(safe-area-inset-left,0px));bottom:calc(26px + env(safe-area-inset-bottom,0px));width:132px;height:132px;border-radius:50%;background:rgba(255,255,255,.55);backdrop-filter:blur(8px);-webkit-backdrop-filter:blur(8px);box-shadow:inset 0 0 0 2px rgba(32,32,31,.08);pointer-events:auto;touch-action:none}
#joy::before{content:"";position:absolute;inset:-34px}
#knob{position:absolute;left:50%;top:50%;width:56px;height:56px;margin:-28px;border-radius:50%;background:var(--ink);box-shadow:0 8px 18px -6px rgba(32,32,31,.6)}
#jump{position:absolute;right:calc(26px + env(safe-area-inset-right,0px));bottom:calc(34px + env(safe-area-inset-bottom,0px));width:84px;height:84px;border-radius:50%;background:rgba(255,255,255,.7);backdrop-filter:blur(8px);-webkit-backdrop-filter:blur(8px);box-shadow:inset 0 0 0 2px rgba(32,32,31,.08);font-size:13px;font-weight:700;pointer-events:auto;touch-action:none;transition:transform .15s,background .15s}
#jump:active,#jump.on{transform:scale(.9);background:var(--accent)}
@media (hover:hover) and (pointer:fine){#pad{display:none}}
@media (hover:none),(pointer:coarse){#keys{display:none}}

/* viewer */
#viewer{position:fixed;inset:0;z-index:30;display:grid;place-items:center;padding:20px;background:rgba(32,32,31,.38);backdrop-filter:blur(10px);-webkit-backdrop-filter:blur(10px);animation:fade .35s var(--ease)}
.card{width:min(560px,100%);max-height:100%;display:flex;flex-direction:column;gap:16px;padding:14px 14px 20px;border-radius:28px;background:#fff;box-shadow:0 40px 80px -30px rgba(32,32,31,.5);animation:pop .5s var(--ease);overflow:auto}
.card .art{border-radius:18px;background:#f5f6f8;display:grid;place-items:center;min-height:160px;overflow:hidden}
.card .art img{display:block;max-width:100%;max-height:52vh;object-fit:contain}
.card h2{margin:0;padding:0 8px;font-size:20px;line-height:1.3}
.card .meta{padding:0 8px;display:flex;align-items:center;justify-content:space-between;gap:10px;color:var(--muted);font-size:14px}
.card .x{align-self:flex-end;min-height:42px;padding:0 22px;border-radius:99px;background:var(--ink);color:#fff;font-weight:700;margin-right:8px}

@keyframes fall{from{opacity:0;transform:translateY(-20px)}}
@keyframes rise{from{opacity:0;transform:translate(var(--tx,0),18px)}}
#act{--tx:-50%}
@keyframes fade{from{opacity:0}}
@keyframes pop{from{opacity:0;transform:translateY(26px) scale(.95)}}
@media (prefers-reduced-motion:reduce){*{animation-duration:.01ms!important;transition-duration:.01ms!important}}
#boot{background:radial-gradient(ellipse at 30% 35%,white,#e7ebed);padding:4vh 5vw;align-items:flex-start;justify-content:center}
.boot-bottom{width:45vw;gap:2vh}
#bar{position:absolute;bottom:5vh}
#picker{display:grid;grid-template-columns:repeat(4,1fr);width:100%;gap:5px}
#picker button{padding:4px;min-height:0;font-size:13px;border-radius:13px;box-shadow:none}
#picker canvas{display:block;height:clamp(30px,13vh,112px);max-width:100%;margin:auto;object-fit:contain}
#preview{position:absolute;left:53%;width:min(44vw,80vh);top:50%;transform:translateY(-50%)}
#start{min-height:40px;background:#ffb800;color:#161616}
#tools,#where{position:absolute;left:50%;transform:translateX(-50%);white-space:nowrap;top:14px}
#where{top:64px;font-size:12px;border-radius:18px;background:#111a;color:white;padding:5px 13px}
#tools button,dialog button,select{pointer-events:auto;border-radius:25px;background:#191a1bec;color:white;padding:9px 13px;font-size:14px}
dialog{pointer-events:auto;max-height:96dvh;border:none;border-radius:22px;padding:17px 24px;overflow:auto}
dialog::backdrop{background:#12121666}
dialog label{display:flex;align-items:center;justify-content:space-between;gap:22px;margin:8px 0}
dialog h3{margin:0}input{accent-color:#ffb000}#resume{background:#ffb000;color:black}
#v-art img{max-height:55dvh;object-fit:contain;cursor:zoom-in}#v-art{min-height:0;display:block;overflow:auto;text-align:center}
.card{max-height:93dvh;gap:7px;overflow:auto}.card h2{font-size:16px}.card .x{min-height:32px}
#v-art.big img{max-height:none;max-width:none;width:190%;cursor:zoom-out}
#rotate{position:fixed;inset:0;background:#f6f7f8;z-index:99;display:none;place-content:center;text-align:center;gap:18px}
@media(pointer:coarse) and (orientation:portrait),(max-width:650px) and (orientation:portrait){#rotate{display:grid}}
@media(max-height:540px){#boot-msg{font-size:12px}.boot-bottom{gap:5px}#picker canvas{height:11vh}#picker button{font-size:11px}#joy{width:102px;height:102px}#knob{width:44px;height:44px;margin:-22px}#jump{width:69px;height:69px}.chip,#tools button{font-size:12px;padding:6px 10px;min-height:34px}#where{top:52px}#act{bottom:30px;min-height:40px}#viewer{padding:4px}.card{padding:9px}#v-art img{max-height:49dvh}}
@media(max-width:650px){#tools button,.chip{font-size:11px;padding:6px}#back{left:4px}#swap{right:4px}}
/* Reserve space for the shared navigation above the game controls. */
.museum-page{
  --museum-header-edge:calc(82px + env(safe-area-inset-top,0px));
}
.museum-page #site-header .ctx-dot{
  width:17px;height:17px;border-radius:0;background:url("/assets/suu/museum-icon.svg?v=2") center/contain no-repeat;
}
.museum-page #site-header nav a[href="/user/museum"]{
  display:inline-flex;align-items:center;gap:6px;
}
.museum-page #site-header nav a[href="/user/museum"]::before{
  content:"";width:17px;height:17px;background:url("/assets/suu/museum-icon.svg?v=2") center/contain no-repeat;
}
.museum-page .scroll-rail{display:none}
.museum-page #rotate{z-index:40}
.museum-page #viewer{z-index:70}
.museum-page:has(#hud:not(.hidden)) #dock{display:none}
.museum-page #hud .chip,.museum-page #tools{
  top:var(--museum-header-edge);
}
.museum-page #where{top:calc(var(--museum-header-edge) + 46px)}
.museum-brand{
  position:absolute;top:calc(var(--museum-header-edge) + 22px);left:6vw;
  display:flex;align-items:center;gap:10px;animation:fall .9s var(--ease) backwards;
}
.museum-brand img{display:block;width:clamp(30px,4vw,52px);height:auto}
.museum-brand svg{display:block;width:clamp(115px,16vw,215px);height:auto}
@media (max-height:540px){
  .museum-page{--museum-header-edge:calc(61px + env(safe-area-inset-top,0px))}
  .museum-page #site-header{top:calc(6px + env(safe-area-inset-top,0px))}
  .museum-page #site-header .top{height:46px}
  .museum-page #site-header .brand svg{height:20px}
  .museum-page #site-header #launch,.museum-page #site-header .user-pill{min-height:32px}
  .museum-page #dock{display:none}
  .museum-page #where{top:calc(var(--museum-header-edge) + 36px)}
  .museum-brand{top:calc(var(--museum-header-edge) + 7px);left:55%;gap:7px}
  .museum-brand img{width:29px}
  .museum-brand svg{width:clamp(104px,19vw,171px)}
  #preview{top:55%;width:min(44vw,64dvh)}
}
</style>
</head>
<body class="museum-page">
<?php suu_render_header($user, 'museum'); ?>
<canvas id="c" tabindex="0"></canvas>

<div id="rotate"><strong>หมุนโทรศัพท์เป็นแนวนอนเพื่อเล่น</strong><button class="cta" id="turn">เปิดเต็มจอ</button></div><div id="boot"><canvas id="preview" width="520" height="520"></canvas>
  <div class="museum-brand" role="img" aria-label="suu Museum">
    <img src="/assets/suu/museum-icon.svg?v=2" alt="" width="52" height="52">
    <svg viewBox="0 0 162.95 26.68" aria-hidden="true" focusable="false"><use href="#brand-museum"/></svg>
  </div>
  <div class="boot-bottom">
    <p id="boot-msg">กำลังโหลดโมเดล 3D…</p>
    <div class="bar" id="bar"><i id="bar-fill"></i></div>
    <div id="picker" class="hidden" aria-label="เลือกตัวละคร"></div>
    <button id="start" class="cta hidden" type="button">เข้าพิพิธภัณฑ์</button>
  </div>
</div>

<div id="hud" class="hidden">
  <a id="back" class="chip" href="/user/">← หน้าหลัก</a>
  <button id="swap" class="chip" type="button">เปลี่ยนตัวละคร</button>
  <div id="tools"><button id="full">⛶ เต็มจอ</button><button id="options">แสง / ภาพ</button><button id="pages">ชุดถัดไป</button></div>
<div id="where"></div>
<dialog id="settings"><h3>ตั้งค่าภาพ</h3>
<label>ความละเอียด<select id="quality"><option value="0">ประหยัด</option><option value="1" selected>ปกติ</option><option value="2">สูง</option></select></label>
<label>แสงแดด<input id="sun" type="range" min="10" max="100" value="82"></label>
<label>ไฟภายใน<input id="warm" type="range" max="150" value="84"></label>
<label>ความสว่าง<input id="exposure" type="range" min="40" max="160" value="100"></label>
<label>เงา<input id="shade" type="range" value="85"></label>
<label>พื้นสะท้อน<input id="mirror" type="range" max="55" value="0"></label>
<button id="photo">บันทึก PNG</button> <button id="resume">เล่นต่อ</button></dialog>
<div id="keys">WASD / ลูกศร เดิน · Shift วิ่ง · Space กระโดด · E ดูผลงาน · ลากเมาส์หมุนกล้อง</div>
  <button id="act" class="hidden" type="button"><kbd>E</kbd><span>ดูผลงาน</span></button>
  <div id="pad">
    <div id="joy"><div id="knob"></div></div>
    <button id="jump" type="button">กระโดด</button>
  </div>
</div>

<div id="viewer" class="hidden" role="dialog" aria-modal="true">
  <div class="card">
    <div class="art" id="v-art"></div>
    <h2 id="v-title"></h2>
    <div class="meta"><span id="v-cat"></span><span id="v-weight"></span></div>
    <button class="x" id="v-close" type="button">ปิด</button>
  </div>
</div>

<script>const ENTRIES = <?= json_encode($entries, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_INVALID_UTF8_SUBSTITUTE) ?>;
const OWNER = <?= json_encode($ownerName, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_INVALID_UTF8_SUBSTITUTE) ?>;
const CHARS = ['Ploy', 'Rio', 'Kite', 'Sky', 'Beam', 'Pip', 'Luna', 'Mochi', 'June', 'Nori', 'Moss', 'Peach'];
</script><script src="/assets/walk/game.js"></script></body></html>