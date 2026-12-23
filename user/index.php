<?php
declare(strict_types=1);
define('SUU_APP', true);
require_once dirname(__DIR__) . '/config/db.php';

header('Cache-Control: private, no-store');
suu_start_session();
require_once dirname(__DIR__).'/config/remember.php';

$pdo = suu_db();
suu_restore_device($pdo);require_once dirname(__DIR__).'/config/legal.php';suu_legal_gate($pdo);

// บังคับเข้าสู่ระบบก่อนใช้งาน (หากยังไม่ได้ล็อกอิน ส่งไปที่ /user/login)
if (empty($_SESSION['user']['id'])) {
    if ($_SERVER['REQUEST_METHOD']==='POST') {http_response_code(401);header('Content-Type: application/json; charset=utf-8');echo json_encode(['ok'=>false,'error'=>'กรุณาเข้าสู่ระบบอีกครั้ง'],JSON_UNESCAPED_UNICODE);exit;}
    header('Location: /user/login');
    exit;
}

$currentUser = $_SESSION['user'];
$userId      = (int)$currentUser['id'];

$csrfToken   = suu_csrf_token();
suu_activity($pdo,$userId);

// ==========================================
// 2. จัดการคำขอ API ภายในไฟล์เดียว (Add / Star / Delete)
// ==========================================
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_GET['action'])) {
    header('Content-Type: application/json; charset=utf-8');

    $incomingToken = $_POST['csrf_token'] ?? ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
    if (!suu_verify_csrf((string)$incomingToken)) {
        http_response_code(403);
        echo json_encode(['ok' => false, 'error' => 'Invalid CSRF token'], JSON_UNESCAPED_UNICODE);
        exit;
    }

    $action = (string)$_GET['action'];
    $pdo->beginTransaction();
    $control=suu_lock_user($pdo,$userId);
    if ((int)$control['disabled'] || (int)$control['version'] !== (int)($_SESSION['user_version']??-1)) { $pdo->rollBack(); http_response_code(401); echo json_encode(['ok'=>false,'error'=>'Session revoked']); exit; }
    // เพิ่มเกียรติบัตรใหม่
    if ($action === 'add') {
        $title    = trim((string)($_POST['title'] ?? ''));
        $category = (string)($_POST['category'] ?? 'การแข่งขัน');
        $shape    = (string)($_POST['shape'] ?? 'landscape');
        $weight   = max(1, min(100, (int)($_POST['weight'] ?? 80)));

        $allowedCats   = ['การแข่งขัน', 'อบรม', 'กิจกรรม'];
        $allowedShapes = ['landscape', 'portrait', 'square', 'ratio34'];

        if ($title === '' || mb_strlen($title, 'UTF-8') > 120) {
            http_response_code(400);
            echo json_encode(['ok' => false, 'error' => 'กรุณากรอกชื่อผลงาน (ไม่เกิน 120 ตัวอักษร)'], JSON_UNESCAPED_UNICODE);
            exit;
        }
        if (!in_array($category, $allowedCats, true)) $category = 'การแข่งขัน';
        if (!in_array($shape, $allowedShapes, true)) $shape = 'landscape';

        $imagePath = '';
        if (!empty($_FILES['file']['name']) && $_FILES['file']['error'] !== UPLOAD_ERR_NO_FILE) {
            if ($_FILES['file']['error'] !== UPLOAD_ERR_OK) {
                http_response_code(400);
                echo json_encode(['ok' => false, 'error' => 'อัปโหลดไฟล์ไม่สำเร็จ'], JSON_UNESCAPED_UNICODE);
                exit;
            }
            require_once dirname(__DIR__).'/config/webp.php';
            try {$bytes=suu_upload_webp($_FILES['file']);}
            catch(Throwable $e){$pdo->rollBack();http_response_code(400);echo json_encode(['ok'=>false,'error'=>'ไม่สามารถแปลงรูปเป็น WebP']);exit;}
            $uploadDir=dirname(__DIR__).'/uploads';
            $filename='cert_'.$userId.'_'.bin2hex(random_bytes(8)).'.webp';
            if(file_put_contents($uploadDir.'/'.$filename,$bytes,LOCK_EX)!==strlen($bytes)){@unlink($uploadDir.'/'.$filename);$pdo->rollBack();http_response_code(500);echo json_encode(['ok'=>false,'error'=>'บันทึกรูปไม่สำเร็จ']);exit;}
            $imagePath = 'uploads/' . $filename;
        }

        $stmt = $pdo->prepare(
            'INSERT INTO certificates (user_id, title, category, shape, weight, image_path, selected)
             VALUES (:uid, :title, :cat, :shape, :weight, :img, 0)'
        );
        $stmt->execute([
            ':uid'    => $userId,
            ':title'  => $title,
            ':cat'    => $category,
            ':shape'  => $shape,
            ':weight' => $weight,
            ':img'    => $imagePath,
        ]);

        $newId = (int)$pdo->lastInsertId();
        suu_event($pdo,$userId,'certificate_added');
        $pdo->commit();
        echo json_encode([
            'ok'    => true,
            'entry' => [
                'id'       => (string)$newId,
                'title'    => $title,
                'category' => $category,
                'shape'    => $shape,
                'weight'   => $weight,
                'image'    => suu_cert_url($newId,$imagePath),
                'selected' => false,
            ],
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }

    // สลับสถานะคัดเข้าพอร์ต (Star)
    if ($action === 'star') {
        $id = (int)($_POST['id'] ?? 0);
        $stmt = $pdo->prepare('UPDATE certificates SET selected = IF(selected = 1, 0, 1) WHERE id = :id AND user_id = :uid');
        $stmt->execute([':id' => $id, ':uid' => $userId]);

        $check = $pdo->prepare('SELECT selected FROM certificates WHERE id = :id AND user_id = :uid LIMIT 1');
        $check->execute([':id' => $id, ':uid' => $userId]);
        $row = $check->fetch();

        if (!$row) {
            http_response_code(404);
            echo json_encode(['ok' => false, 'error' => 'ไม่พบรายการที่ต้องการ'], JSON_UNESCAPED_UNICODE);
            exit;
        }
        $pdo->commit();
        echo json_encode(['ok' => true, 'selected' => (bool)$row['selected']], JSON_UNESCAPED_UNICODE);
        exit;
    }

    // ลบเกียรติบัตร
    if ($action === 'delete') {
        $id = (int)($_POST['id'] ?? 0);
        $find = $pdo->prepare('SELECT image_path FROM certificates WHERE id = :id AND user_id = :uid LIMIT 1');
        $find->execute([':id' => $id, ':uid' => $userId]);
        $row = $find->fetch();

        if (!$row) {
            http_response_code(404);
            echo json_encode(['ok' => false, 'error' => 'ไม่พบรายการที่ต้องการลบ'], JSON_UNESCAPED_UNICODE);
            exit;
        }

        $del = $pdo->prepare('DELETE FROM certificates WHERE id = :id AND user_id = :uid');
        $del->execute([':id' => $id, ':uid' => $userId]);

        $pdo->commit();
        if (!empty($row['image_path']) && preg_match('~^uploads/cert_[0-9]+_[a-f0-9]+\.(jpg|jpeg|png|webp)$~D',$row['image_path'])) {
            $fullPath = dirname(__DIR__) . '/' . $row['image_path'];
            if (is_file($fullPath)) @unlink($fullPath);
        }

        echo json_encode(['ok' => true], JSON_UNESCAPED_UNICODE);
        exit;
    }

    http_response_code(400);
    echo json_encode(['ok' => false, 'error' => 'Unknown action'], JSON_UNESCAPED_UNICODE);
    exit;
}

// ==========================================
// 3. โหลดรายการเกียรติบัตรของผู้ใช้จาก MySQL
// ==========================================
$stmt = $pdo->prepare(
    'SELECT id, title, category, shape, weight, image_path, selected
     FROM certificates
     WHERE user_id = :uid
     ORDER BY weight DESC, id DESC'
);
$stmt->execute([':uid' => $userId]);
$rows = $stmt->fetchAll();

$dbEntries = array_map(static function (array $r): array {
    return [
        'id'       => (string)$r['id'],
        'title'    => $r['title'],
        'category' => $r['category'],
        'shape'    => $r['shape'],
        'weight'   => (int)$r['weight'],
        'image'    => suu_cert_url((int)$r['id'],(string)$r['image_path']),
        'selected' => (bool)$r['selected'],
    ];
}, $rows);

$totalCount   = count($dbEntries);
$starredCount = 0;
$topWeight    = 0;
$catCounts    = ['การแข่งขัน' => 0, 'อบรม' => 0, 'กิจกรรม' => 0];
foreach ($dbEntries as $e) {
    if (!empty($e['selected'])) $starredCount++;
    if ((int)$e['weight'] > $topWeight) $topWeight = (int)$e['weight'];
    $cat = (string)($e['category'] ?? 'การแข่งขัน');
    if (isset($catCounts[$cat])) $catCounts[$cat]++;
}
$starredPct = $totalCount > 0 ? (int)round(($starredCount / $totalCount) * 100) : 0;
require_once __DIR__ . '/includes/header.php';
?>
<!doctype html>
<html lang="th">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<meta name="theme-color" content="#f3f4f6">
<title>suu — คลังผลงาน</title>
<script>
(() => {
  const navigation = performance.getEntriesByType('navigation')[0];
  if (navigation?.type !== 'reload') return;
  if ('scrollRestoration' in history) history.scrollRestoration = 'manual';
  if (location.hash) history.replaceState(history.state, '', location.pathname + location.search);
  window.scrollTo({ top:0, behavior:'instant' });
  window.addEventListener('pageshow', () => window.scrollTo({ top:0, behavior:'instant' }), { once:true });
})();
</script>

<?php suu_header_assets(); ?>
<style>
:root{
  --bg:#f3f4f6;
  --surface:#ffffff;
  --surface-glass:rgba(255,255,255,.84);
  --soft:#f5f6f8;
  --ink:#20201f;
  --ink-soft:#343432;
  --muted:#7b818c;
  --muted-2:#9ba1ab;
  --line:rgba(32,32,31,.065);
  --line-strong:rgba(32,32,31,.12);
  --accent:#ffaf00;
  --accent-soft:#fff3d1;
  --accent-deep:#8c5d00;
  --danger:#d9382f;
  --danger-soft:#fdecea;
  --cat-comp:#76ad86;--cat-comp-soft:#dfeee3;--cat-comp-deep:#063f3e;
  --cat-train:#fea66a;--cat-train-soft:#fce9da;--cat-train-deep:#a94f22;
  --cat-act:#5f9ea6;--cat-act-soft:#ddeced;--cat-act-deep:#165258;
  --radius-xl:32px;
  --radius-lg:26px;
  --radius-md:20px;
  --radius-sm:16px;
  --shadow-xs:0 2px 10px -2px rgba(32,32,31,.05);
  --shadow:0 14px 36px -16px rgba(32,32,31,.10), 0 2px 8px -2px rgba(32,32,31,.04);
  --shadow-hover:0 24px 52px -20px rgba(32,32,31,.18), 0 6px 16px -6px rgba(32,32,31,.06);
  --shadow-lg:0 36px 80px -28px rgba(32,32,31,.24), 0 8px 22px -8px rgba(32,32,31,.08);
  --shadow-dock:0 18px 44px -12px rgba(32,32,31,.18), 0 2px 10px -2px rgba(32,32,31,.06);
  --ease:cubic-bezier(.16,1,.3,1);
  --spring:cubic-bezier(.22,1.15,.36,1);
  --safe-t:env(safe-area-inset-top,0px);
  --safe-r:env(safe-area-inset-right,0px);
  --safe-b:env(safe-area-inset-bottom,0px);
  --safe-l:env(safe-area-inset-left,0px);
  --font:"Suu Rounded",-apple-system,BlinkMacSystemFont,"Leelawadee UI",Tahoma,sans-serif;
  --hero-p:0;
  --top10-shift:0px;
  color-scheme:light;
}
*,*::before,*::after{box-sizing:border-box}
html{scroll-behavior:smooth;-webkit-text-size-adjust:100%}
body{
  margin:0;
  min-height:100vh;
  min-height:100dvh;
  background:var(--bg);
  color:var(--ink);
  font-family:var(--font);
  font-size:15px;
  line-height:1.58;
  overflow-x:clip;
  -webkit-font-smoothing:antialiased;
  text-rendering:optimizeLegibility;
}
button,input,select{font:inherit;color:inherit;-webkit-tap-highlight-color:transparent}
button{cursor:pointer}
button:disabled{cursor:wait;opacity:.55}
h1,h2,h3,p{margin:0}
img{display:block;max-width:100%}
a{color:inherit;text-decoration:none;-webkit-tap-highlight-color:transparent}
:focus-visible{outline:2px solid var(--ink);outline-offset:3px}
.shell{
  width:min(1180px, calc(100% - 48px - var(--safe-l) - var(--safe-r)));
  margin-inline:auto;
}
.sr{position:absolute;width:1px;height:1px;overflow:hidden;clip-path:inset(50%);white-space:nowrap}

/* ===== living ambient background orbs ===== */
.ambient-bg{position:fixed;inset:0;z-index:-1;pointer-events:none;overflow:hidden}
.orb{position:absolute;border-radius:50%;filter:blur(74px);opacity:.46;will-change:transform}
.orb-1{
  width:520px;height:520px;top:-140px;left:-100px;
  background:radial-gradient(circle, rgba(255,175,0,.36), transparent 70%);
  transform:translate3d(0, calc(var(--hero-p) * -60px), 0);
  animation:orbFloat1 18s ease-in-out infinite alternate;
}
.orb-2{
  width:460px;height:460px;top:60px;right:-120px;
  background:radial-gradient(circle, rgba(95,158,166,.30), transparent 70%);
  transform:translate3d(0, calc(var(--hero-p) * -90px), 0);
  animation:orbFloat2 22s ease-in-out infinite alternate;
}
.orb-3{
  width:440px;height:440px;bottom:-120px;left:32%;
  background:radial-gradient(circle, rgba(118,173,134,.26), transparent 70%);
  animation:orbFloat3 20s ease-in-out infinite alternate;
}

/* ===== buttons ===== */
.btn-primary{
  min-height:42px;padding:9px 20px;
  display:inline-flex;align-items:center;justify-content:center;gap:8px;
  border:0;border-radius:999px;
  background:var(--ink);color:#fff;
  font-size:13.5px;font-weight:600;white-space:nowrap;
  box-shadow:0 10px 22px -10px rgba(32,32,31,.45);
  transition:transform .28s var(--spring), background .2s, box-shadow .25s;
}
.btn-primary:active{transform:scale(.95)}
.btn-ghost{
  min-height:42px;padding:9px 18px;
  display:inline-flex;align-items:center;justify-content:center;gap:8px;
  background:var(--surface);border:1px solid var(--line-strong);
  border-radius:999px;font-size:13.5px;font-weight:600;white-space:nowrap;
  transition:background .2s, border-color .2s, transform .25s var(--spring);
}
.btn-danger-ghost{
  min-height:40px;padding:8px 15px;border-radius:999px;
  border:1px solid rgba(217,56,47,.2);background:var(--danger-soft);
  color:var(--danger);font-size:13px;font-weight:600;
  transition:background .2s, color .2s, border-color .2s;
}
.btn-icon{
  width:38px;height:38px;padding:0;
  display:inline-flex;align-items:center;justify-content:center;
  border-radius:50%;background:var(--soft);border:1px solid var(--line);
  color:#9aa0aa;
  transition:background .25s var(--ease), color .2s, transform .28s var(--spring), border-color .2s;
}

/* Featured certificates */
.featured-track{
  position:relative;
  padding:calc(96px + var(--safe-t)) max(20px, var(--safe-r)) 40px max(20px, var(--safe-l));
  display:flex;flex-direction:column;align-items:center;gap:24px;
}
.certificate-hero{
  --orbit-card-width:clamp(104px, 15vw, 220px);
  display:grid;place-items:center;position:relative;isolation:isolate;
  width:min(1380px,100%);min-height:clamp(520px,calc(100svh - 146px),720px);
  overflow:hidden;overflow:clip;text-align:center;
}
.certificate-orbit{
  position:absolute;inset:0;perspective:1500px;
  z-index:0;pointer-events:none;
}
.orbit-card{
  position:absolute;top:0;left:0;width:var(--orbit-card-width);aspect-ratio:1.48;
  display:grid;place-items:stretch;padding:0;
  border:0;background:none;
  transform-style:preserve-3d;opacity:0;
}
button.orbit-card{pointer-events:auto;cursor:grab;touch-action:pan-y}
button.orbit-card.is-dragged{cursor:grabbing}
.orbit-card figure{position:relative;margin:0;min-width:0;min-height:0;overflow:hidden;pointer-events:none;filter:drop-shadow(0 12px 13px #29251d2b)}
.orbit-card figure::after{
  content:"";position:absolute;inset:0;pointer-events:none;
  background:linear-gradient(115deg,transparent 28%,#fff8 48%,transparent 69%);
  opacity:var(--orbit-sheen,0);translate:var(--orbit-reflection,0px);
}
.orbit-card .picture{object-fit:contain;background:transparent}
.orbit-card .cert{padding:8px;gap:4px;overflow:hidden;aspect-ratio:auto;border:0}
.orbit-card .cert-seal{width:23px;height:23px;border-radius:8px;flex-shrink:0}
.orbit-card .cert-seal svg{width:13px;height:13px}
.orbit-card .cert strong{font-size:clamp(10px,1.15vw,16px);-webkit-line-clamp:2}
.orbit-card .cert small{font-size:9px;padding:0 5px}
.orbit-card.is-placeholder figure{
  background:var(--orbit-paper,#faf6eb);
}
.orbit-card.is-placeholder figure::before{
  content:"";position:absolute;inset:11%;border:1px solid #20201f25;border-radius:2px;
  background:
    radial-gradient(circle at 50% 35%,transparent 0 7%,currentColor 8% 9%,transparent 10%),
    linear-gradient(currentColor,currentColor) center 62% / 38% 1px no-repeat,
    linear-gradient(currentColor,currentColor) center 73% / 26% 1px no-repeat;
  color:#413a265e;
}
.orbit-copy{
  position:relative;z-index:1;display:grid;justify-items:center;gap:13px;
  width:min(600px,76%);padding-block:24px;pointer-events:none;
}
.orbit-copy>*{animation:orbit-copy-in .82s var(--ease) backwards}
.orbit-copy h1{
  font-size:clamp(38px,6vw,88px);font-weight:800;line-height:1.13;letter-spacing:-.053em;
}
.orbit-copy h1 span{display:block}
.orbit-copy h1 .orbit-highlight{
  background:linear-gradient(transparent 67%,#ffb00080 67% 92%,transparent 92%);
  width:max-content;max-width:100%;margin-inline:auto;padding-inline:.08em;
}
.orbit-copy p{color:#625e55;font-size:clamp(13px,1.2vw,16px);max-width:38ch;animation-delay:.10s}
.orbit-actions{display:flex;justify-content:center;flex-wrap:wrap;gap:8px;margin-top:6px;animation-delay:.17s}
.orbit-actions>*{pointer-events:auto}
.orbit-actions .btn-ghost{background:#fffdf8}
.orbit-actions .btn-primary{background:#20201f;color:#fff}
.orbit-actions .btn-primary,.orbit-actions .btn-ghost{min-height:42px;white-space:nowrap}
@media(max-width:680px){
  .featured-track{padding:calc(76px + var(--safe-t)) max(10px,var(--safe-r)) 28px max(10px,var(--safe-l));gap:18px}
  .certificate-hero{--orbit-card-width:clamp(72px,23vw,128px);min-height:clamp(472px,calc(100svh - 148px),620px)}
  .orbit-copy{width:min(320px,88%);gap:10px}
  .orbit-copy h1{font-size:clamp(32px,10.25vw,60px)}
  .orbit-copy p{font-size:12px;max-width:23ch}
  .orbit-actions{gap:5px;margin-top:2px}
  .orbit-actions .btn-primary,.orbit-actions .btn-ghost{padding-inline:10px;min-height:38px;font-size:11px}
  .orbit-card .cert-seal{width:14px;height:14px;border-radius:4px}
  .orbit-card .cert-seal svg{width:10px;height:10px}
  .orbit-card .cert small{display:none}
}
@media(max-height:560px) and (orientation:landscape){
  .featured-track{padding-top:calc(74px + var(--safe-t))}
  .certificate-hero{min-height:410px;--orbit-card-width:clamp(84px,13vw,140px)}
  .orbit-copy h1{font-size:clamp(36px,5.5vw,60px)}
}

/* ===== summary bento strip (scroll-linked reveal) ===== */
.hero-bento{
  width:min(1180px, 100%);
  display:grid;
  grid-template-columns:minmax(260px, 1.35fr) repeat(2, minmax(150px, .72fr)) minmax(230px, 1.12fr);
  gap:16px;margin-top:8px;
}
.bento-card{
  position:relative;overflow:hidden;padding:20px 22px;border-radius:var(--radius-lg);
  background:rgba(255,255,255,.94);
  backdrop-filter:blur(18px) saturate(1.4);-webkit-backdrop-filter:blur(18px) saturate(1.4);
  border:1px solid rgba(255,255,255,.98);box-shadow:var(--shadow);
  display:flex;flex-direction:column;justify-content:space-between;gap:14px;
  transform:translate3d(0, calc((1 - var(--sp, 1)) * 28px), 0) scale(calc(0.96 + var(--sp, 1) * 0.04));
  opacity:calc(0.35 + var(--sp, 1) * 0.65);
  transition:box-shadow .38s var(--ease);
  will-change:transform, opacity;
}
.bento-intro{gap:12px}
.bento-intro h2{font-size:clamp(20px, 2vw, 25px);font-weight:700;letter-spacing:-.03em;line-height:1.22}
.bento-intro p{font-size:13.5px;color:var(--muted);line-height:1.52}
.bento-actions{display:flex;align-items:center;gap:8px;flex-wrap:wrap;padding-top:2px}
.bento-kpi{align-items:flex-start}
.bento-kpi-top{width:100%;display:flex;align-items:center;justify-content:space-between;gap:8px}
.bento-icon{
  width:38px;height:38px;border-radius:14px;background:var(--soft);color:var(--ink);
  display:inline-flex;align-items:center;justify-content:center;
}
.bento-icon svg{width:18px;height:18px;fill:none;stroke:currentColor;stroke-width:1.9;stroke-linecap:round;stroke-linejoin:round}
.bento-num{
  font-size:clamp(32px, 3vw, 40px);font-weight:700;letter-spacing:-.04em;line-height:1;
  font-variant-numeric:tabular-nums;color:var(--ink);
}
.bento-label{font-size:12.5px;font-weight:600;color:var(--muted)}
.bento-chip{
  display:inline-flex;align-items:center;gap:4px;padding:4px 10px;border-radius:999px;
  background:var(--ink);color:#fff;font-size:11.5px;font-weight:600;white-space:nowrap;font-variant-numeric:tabular-nums;
}
.bento-star{background:linear-gradient(145deg, #fff6db 0%, #ffeaad 100%);border-color:rgba(255,175,0,.32)}
.bento-star .bento-icon{background:#fff;color:var(--accent-deep);box-shadow:var(--shadow-xs)}
.bento-star .bento-label{color:var(--accent-deep)}
.bento-star .bento-chip{background:var(--ink);color:var(--accent)}
.mini-ring{width:38px;height:38px;transform:rotate(-90deg)}
.mini-ring circle{fill:none;stroke-width:3.5;stroke-linecap:round}
.mini-ring .ring-bg{stroke:rgba(32,32,31,.08)}
.mini-ring .ring-fg{stroke:var(--ink);transition:stroke-dashoffset 1s var(--ease)}
.bento-mix-head{display:flex;align-items:center;justify-content:space-between;gap:8px}
.bento-mix-head strong{font-size:14px;font-weight:700;letter-spacing:-.01em}
.bento-mix-head span{font-size:12px;font-weight:600;color:var(--muted);font-variant-numeric:tabular-nums}
.mix-bar{width:100%;height:12px;border-radius:999px;background:var(--soft);overflow:hidden;display:flex;gap:2px}
.mix-seg{height:100%;border-radius:999px;transition:width .9s var(--ease);min-width:0}
.mix-seg.comp{background:var(--cat-comp)}
.mix-seg.train{background:var(--cat-train)}
.mix-seg.act{background:var(--cat-act)}
.mix-legend{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:8px}
.mix-item{display:flex;flex-direction:column;gap:1px;min-width:0}
.mix-dot-row{display:flex;align-items:center;gap:5px;font-size:11px;font-weight:600;color:var(--muted);white-space:nowrap}
.mix-dot{width:8px;height:8px;border-radius:50%;flex-shrink:0}
.mix-dot.comp{background:var(--cat-comp)}
.mix-dot.train{background:var(--cat-train)}
.mix-dot.act{background:var(--cat-act)}
.mix-item strong{font-size:16px;font-weight:700;color:var(--ink);font-variant-numeric:tabular-nums;padding-left:13px}

/* ===== top 10 marquee (scroll-linked horizontal glide) ===== */
.top10-section{padding-block:58px 46px;overflow:hidden}
.top10-head,.section-head{display:flex;align-items:flex-end;justify-content:space-between;gap:16px;flex-wrap:wrap;margin-bottom:24px}
.head-stack{display:flex;flex-direction:column;gap:4px}
.head-kicker{font-size:12.5px;font-weight:600;color:var(--muted);letter-spacing:.01em}
h2.title,.top10-head h2,.section-head h2{font-size:clamp(24px, 3vw, 34px);font-weight:700;letter-spacing:-.03em;line-height:1.18}
.marquee-viewport{
  position:relative;width:100%;overflow:hidden;padding-block:12px 30px;
  mask-image:linear-gradient(90deg,transparent,#000 5%,#000 95%,transparent);
  -webkit-mask-image:linear-gradient(90deg,transparent,#000 5%,#000 95%,transparent);
}
.marquee-scroll-shift{
  transform:translate3d(var(--top10-shift), 0, 0);
  will-change:transform;
}
.marquee-track{display:flex;width:max-content;gap:20px;animation:marquee 42s linear infinite}
.marquee-viewport:hover .marquee-track,.marquee-viewport:focus-within .marquee-track{animation-play-state:paused}
.top10-card{
  position:relative;width:304px;flex-shrink:0;display:flex;flex-direction:column;
  background:var(--surface);border:1px solid var(--line);
  border-radius:var(--radius-lg);overflow:hidden;text-align:left;
  padding:10px;box-shadow:var(--shadow);
  transition:transform .38s var(--spring), box-shadow .38s var(--ease);
}
.top10-thumb{position:relative;border-radius:18px;overflow:hidden;background:var(--soft)}
.top10-thumb > *{transition:transform .7s var(--ease)}
.top10-rank{
  position:absolute;top:10px;left:10px;z-index:2;padding:4px 11px;border-radius:999px;
  background:rgba(32,32,31,.84);backdrop-filter:blur(10px);-webkit-backdrop-filter:blur(10px);
  color:#fff;font-size:12px;font-weight:700;font-variant-numeric:tabular-nums;
}
.top10-rank.is-top1{background:var(--accent);color:var(--ink);box-shadow:0 6px 14px -4px rgba(255,175,0,.55)}
.top10-weight{
  position:absolute;top:10px;right:10px;z-index:2;padding:4px 10px;border-radius:999px;
  background:rgba(255,255,255,.92);backdrop-filter:blur(10px);-webkit-backdrop-filter:blur(10px);
  color:var(--ink);font-size:11.5px;font-weight:700;font-variant-numeric:tabular-nums;
}
.top10-meta{padding:12px 6px 6px;display:flex;flex-direction:column;gap:8px}
.top10-meta h3{font-size:15px;font-weight:600;line-height:1.38;display:-webkit-box;-webkit-line-clamp:2;-webkit-box-orient:vertical;overflow:hidden}

/* ===== artwork ===== */
.cert{
  position:relative;display:flex;flex-direction:column;align-items:center;justify-content:center;
  gap:10px;text-align:center;width:100%;height:100%;aspect-ratio:1.58;padding:22px 24px;
  background:radial-gradient(circle at 18% 18%, rgba(255,255,255,.9), transparent 55%), linear-gradient(150deg, var(--cert-soft, var(--soft)) 0%, #ffffff 78%);
  border:1px solid rgba(32,32,31,.045);color:var(--cert-deep, var(--ink));
}
.cert-seal{
  width:42px;height:42px;border-radius:15px;background:#fff;
  box-shadow:0 8px 20px -6px rgba(32,32,31,.14);
  display:inline-flex;align-items:center;justify-content:center;color:var(--cert-accent, var(--accent));
}
.cert-seal svg{width:20px;height:20px;fill:currentColor}
.cert strong{font-size:clamp(15px, 1.8vw, 20px);font-weight:700;letter-spacing:-.02em;line-height:1.3;color:var(--ink);display:-webkit-box;-webkit-line-clamp:3;-webkit-box-orient:vertical;overflow:hidden}
.cert small{font-size:11.5px;font-weight:600;color:var(--cert-deep, var(--muted));background:rgba(255,255,255,.88);padding:3px 11px;border-radius:999px}
.picture{width:100%;height:100%;aspect-ratio:1.58;object-fit:cover;background:var(--soft)}

/* ===== library (scroll-linked cards) ===== */
.library{padding-block:36px 104px}
.library-toolbar{display:flex;align-items:center;justify-content:space-between;gap:14px;flex-wrap:wrap;margin-bottom:26px}
.search-box{position:relative;display:flex;align-items:center;width:min(320px, 100%)}
.search-box svg{position:absolute;left:16px;width:16px;height:16px;color:var(--muted);pointer-events:none}
.search{
  width:100%;min-height:46px;border:1px solid var(--line);border-radius:999px;
  background:var(--surface);padding:10px 18px 10px 44px;font-size:14px;
  box-shadow:var(--shadow-xs);transition:box-shadow .25s, border-color .25s;
}
.search::placeholder{color:var(--muted-2)}
.search:focus{outline:none;border-color:var(--ink);box-shadow:0 0 0 4px rgba(32,32,31,.06)}
.filters-wrap{
  position:relative;display:inline-flex;max-width:100%;padding:4px;
  background:var(--surface);border:1px solid var(--line);border-radius:999px;
  box-shadow:var(--shadow-xs);overflow-x:auto;scrollbar-width:none;
}
.filters-wrap::-webkit-scrollbar{display:none}
.filters{position:relative;display:flex;align-items:center;gap:2px}
.filter-indicator{
  position:absolute;top:0;left:0;height:100%;border-radius:999px;
  background:var(--ink);pointer-events:none;z-index:0;
  transition:transform .42s var(--spring), width .42s var(--spring);
}
.chip{
  position:relative;z-index:1;min-height:38px;padding:7px 18px;border:0;border-radius:999px;
  background:transparent;color:var(--muted);font-size:13.5px;font-weight:500;white-space:nowrap;transition:color .25s;
}
.chip[aria-pressed="true"]{color:#fff;font-weight:600}

.grid{display:grid;grid-template-columns:repeat(12,minmax(0,1fr));grid-auto-rows:88px;grid-auto-flow:dense;gap:20px}
.card{
  position:relative;grid-column:span 3;grid-row:span 3;height:100%;
  display:flex;flex-direction:column;background:var(--surface);border:1px solid var(--line);
  border-radius:var(--radius-lg);overflow:hidden;padding:10px;box-shadow:var(--shadow);
  transform:translate3d(0, calc((1 - var(--cp, 1)) * 26px), 0) scale(calc(0.955 + var(--cp, 1) * 0.045));
  opacity:calc(0.2 + var(--cp, 1) * 0.8);
  transition:box-shadow .38s var(--ease);
  will-change:transform, opacity;
}
.card[data-shape="landscape"]{grid-column:span 6;grid-row:span 3}
.card[data-shape="portrait"]{grid-column:span 3;grid-row:span 5}
.card[data-shape="square"]{grid-column:span 3;grid-row:span 3}
.card[data-shape="ratio34"]{grid-column:span 3;grid-row:span 4}
.card[data-shape="landscape"] .card-open{display:grid;grid-template-columns:minmax(0,1.14fr) minmax(0,.86fr);gap:14px;height:100%}
.card[data-shape="landscape"] .meta{padding:12px 44px 12px 4px;display:flex;flex-direction:column;justify-content:center;gap:10px}
.card[data-shape="landscape"] .meta h3{font-size:clamp(16px,1.55vw,20px)}
.card-open{display:flex;flex-direction:column;background:none;border:0;text-align:left;width:100%;height:100%;padding:0;flex:1;min-height:0}
.card .thumb{position:relative;flex:1;min-height:0;border-radius:18px;background:var(--soft);overflow:hidden;display:flex}
.card .thumb>*{width:100%;height:100%;aspect-ratio:auto;transition:transform .7s var(--ease)}
.card .meta{flex-shrink:0;padding:12px 46px 6px 6px;overflow-wrap:anywhere}
.card .meta h3{font-size:15px;font-weight:600;letter-spacing:-.015em;line-height:1.36;margin-bottom:8px;display:-webkit-box;-webkit-line-clamp:2;-webkit-box-orient:vertical;overflow:hidden}
.meta-tags{display:flex;align-items:center;gap:6px;flex-wrap:wrap}
.cat-tag{display:inline-flex;align-items:center;padding:3px 10px;border-radius:999px;font-size:11.5px;font-weight:600;background:var(--soft);color:var(--ink-soft)}
[data-cat="การแข่งขัน"] .cat-tag,.cat-tag[data-cat="การแข่งขัน"]{background:var(--cat-comp-soft);color:var(--cat-comp-deep)}
[data-cat="อบรม"] .cat-tag,.cat-tag[data-cat="อบรม"]{background:var(--cat-train-soft);color:var(--cat-train-deep)}
[data-cat="กิจกรรม"] .cat-tag,.cat-tag[data-cat="กิจกรรม"]{background:var(--cat-act-soft);color:var(--cat-act-deep)}
.weight-tag{display:inline-flex;align-items:center;padding:3px 9px;border-radius:999px;font-size:11.5px;font-weight:600;background:var(--soft);color:var(--muted);font-variant-numeric:tabular-nums}
.card .star{position:absolute;right:14px;bottom:14px;font-size:16px;z-index:3}
.card .star[aria-pressed="true"]{background:var(--ink);border-color:var(--ink);color:var(--accent);box-shadow:0 8px 16px -6px rgba(32,32,31,.42)}
.card .star.pop{animation:pop .48s var(--spring)}
.card .star:active{transform:scale(.84)}
.spark{position:fixed;width:7px;height:7px;border-radius:50%;pointer-events:none;z-index:90;animation:spark .65s var(--ease) forwards}
.empty{grid-column:1/-1;padding:64px 24px;text-align:center;border-radius:var(--radius-lg);background:var(--surface);border:1px solid var(--line);color:var(--muted);box-shadow:var(--shadow)}
footer{padding:20px 0 calc(42px + var(--safe-b));color:var(--muted);font-size:13px}
.brand-family{
  border-top:1px solid var(--line-strong);padding-top:24px;
}
.brand-family h2{margin:0 0 14px;font-size:16px;font-weight:700;color:var(--ink)}
.brand-family-links{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:10px}
.brand-family-link{
  display:flex;align-items:center;justify-content:center;min-width:0;min-height:91px;
  position:relative;padding:16px 12px;border:1px solid var(--line);border-radius:16px;background:#ffffff9e;
  transition:transform .25s var(--ease),background-color .25s,border-color .25s;
}
.brand-family-link + .brand-family-link::before{
  content:"";position:absolute;top:50%;left:-6px;width:1px;height:28px;
  translate:0 -50%;background:#20201f35;pointer-events:none;
}
.brand-family-link:hover{transform:translateY(-2px);background:#fff;border-color:#ffaf0077}
.brand-family-link svg{display:block;width:auto;max-width:100%;height:30px}
.brand-family-link .family-museum{height:24px}
.brand-footer-note{display:flex;justify-content:space-between;gap:10px;flex-wrap:wrap;padding-top:17px}
@media(max-width:680px){
  .brand-family-link{min-height:67px;border-radius:12px;padding:10px 7px}
  .brand-family-link svg{height:23px}
  .brand-family-link .family-museum{height:18px}
  .brand-family-link + .brand-family-link::before{height:22px}
  .brand-footer-note{font-size:11px}
}

/* ===== dialogs ===== */
dialog{
  border:1px solid rgba(255,255,255,.94);border-radius:var(--radius-xl);
  background:var(--surface);color:var(--ink);padding:28px;
  width:min(520px, calc(100% - 28px - var(--safe-l) - var(--safe-r)));
  max-height:calc(100dvh - 32px - var(--safe-t) - var(--safe-b));
  overflow:auto;box-shadow:var(--shadow-lg);
}
dialog[open]{animation:dlg .36s var(--spring) both}
dialog::backdrop{background:rgba(32,32,31,.3);backdrop-filter:blur(10px);-webkit-backdrop-filter:blur(10px)}
.dialog-head{display:flex;align-items:center;justify-content:space-between;gap:12px;margin-bottom:20px}
.dialog-head h2{font-size:20px;font-weight:700;letter-spacing:-.025em;overflow-wrap:anywhere}
.dialog-close{width:38px;height:38px;border-radius:50%;border:1px solid var(--line);background:var(--soft);color:var(--muted);font-size:20px;display:grid;place-items:center;flex-shrink:0;transition:background .2s, color .2s}
.form-section-title{display:block;font-size:13px;font-weight:700;color:var(--muted);margin:18px 0 12px}
form .field{display:grid;gap:6px;margin-bottom:14px}
form .field-row{display:grid;grid-template-columns:1fr 1fr;gap:12px}
form .field-label{font-size:13px;font-weight:600;color:var(--ink-soft)}
form input[type="text"],form select{width:100%;min-height:48px;border:1px solid var(--line);border-radius:var(--radius-sm);background:var(--soft);padding:10px 15px;font-size:14px;transition:border-color .2s, background .2s, box-shadow .2s}
form input:focus,form select:focus{background:var(--surface);border-color:var(--ink);box-shadow:0 0 0 4px rgba(32,32,31,.06);outline:none}
.weight-input-row{display:flex;align-items:center;gap:14px;padding:6px 4px}
.weight-input-row input[type="range"]{flex:1;accent-color:var(--ink);cursor:pointer;height:6px}
.weight-val-pill{min-width:52px;text-align:center;padding:5px 12px;border-radius:999px;background:var(--accent-soft);color:var(--accent-deep);font-weight:700;font-size:13.5px;font-variant-numeric:tabular-nums}
.upload-zone{position:relative;display:flex;flex-direction:column;align-items:center;justify-content:center;gap:6px;padding:26px 18px;border:1.5px dashed rgba(32,32,31,.16);border-radius:22px;background:var(--soft);text-align:center;cursor:pointer;transition:border-color .2s, background .2s}
.upload-zone.dragover{border-color:var(--ink);background:var(--accent-soft)}
.upload-zone input[type="file"]{position:absolute;inset:0;opacity:0;cursor:pointer}
.upload-icon{width:46px;height:46px;border-radius:16px;background:var(--surface);box-shadow:var(--shadow-xs);display:inline-flex;align-items:center;justify-content:center;margin-bottom:2px}
.upload-title{font-size:14px;font-weight:600;overflow-wrap:anywhere;max-width:100%}
.upload-sub{font-size:12px;color:var(--muted)}
.upload-preview{max-width:100%;display:none;margin-top:8px;max-height:140px;border-radius:14px;box-shadow:var(--shadow-xs)}
.upload-preview.show{display:block}
.error{color:var(--danger);font-size:13px;font-weight:600;min-height:20px;margin-bottom:10px}
.form-submit{width:100%;min-height:50px;font-size:14.5px}
/* Full-screen certificate detail */
#view-dialog{
  position:fixed;inset:0;width:100%;height:100%;max-width:none;max-height:none;margin:0;
  border:0;border-radius:0;background:transparent;box-shadow:none;
  padding:calc(68px + var(--safe-t)) max(24px,var(--safe-r)) calc(20px + var(--safe-b)) max(24px,var(--safe-l));
  overflow:auto;overscroll-behavior:contain;animation:none;
}
#view-dialog[open]{display:grid;grid-template-rows:1fr auto;gap:20px}
#view-dialog::backdrop{
  background:rgba(246,244,239,.92);backdrop-filter:blur(9px);-webkit-backdrop-filter:blur(9px);
  animation:view-backdrop-in .43s var(--ease) both;
}
#view-dialog.is-closing::backdrop{animation:view-backdrop-out .26s ease both}
@keyframes view-backdrop-in{from{opacity:0}}
@keyframes view-backdrop-out{to{opacity:0}}
body:has(#view-dialog[open]){overflow:hidden}
body:has(#view-dialog[open]) .marquee-track{animation-play-state:paused}
.view-stage{
  position:relative;align-self:center;justify-self:center;width:min(1200px,100%);
  display:grid;grid-template-columns:minmax(0,1.42fr) minmax(0,1fr);
  align-items:center;gap:clamp(30px,6vw,92px);perspective:1500px;
}
#view-art{
  aspect-ratio:var(--view-ratio,1.52);
  width:min(100%, calc(var(--view-ratio,1.52) * min(65dvh, 650px)));
  justify-self:center;
  display:grid;place-items:stretch;overflow:hidden;
  padding:clamp(5px,.8vw,12px);
  border:1px solid #bcb29c80;border-radius:12px;
  background:linear-gradient(135deg,#fffefc,#ede7da);
  box-shadow:0 28px 60px -34px #3f33288f,0 3px 0 #b9b09b91;
}
#view-art>*{min-width:0;min-height:0;border-radius:6px;overflow:hidden}
#view-art .picture{width:100%;height:100%;aspect-ratio:auto;object-fit:contain;background:#fffefa}
#view-art .cert{aspect-ratio:auto}
.view-panel{min-width:0}
.view-panel h2{
  font-size:clamp(29px,4.1vw,60px);letter-spacing:-.043em;line-height:1.14;
  margin:12px 0 22px;overflow-wrap:anywhere;text-wrap:balance;
}
.view-info{
  display:flex;gap:28px;border-block:1px solid #20201f24;
  margin:0 0 22px;padding:12px 0;
}
.view-info div{min-width:0}
.view-info dt{font-size:12px;color:#5b5b53}
.view-info dd{margin:4px 0 0;font-size:18px;font-weight:700}
.view-info .view-position{color:#55544d;font-variant-numeric:tabular-nums}
.view-actions{display:flex;gap:10px;flex-wrap:wrap;align-items:center}
.view-actions .btn-primary{min-height:42px}
#view-star[aria-pressed="true"]{background:#fff2cd;border-color:#d3ac59;color:#4e3410}
#view-status{font-size:12px;color:#64532b;margin-top:8px}
#view-status:empty{display:none}
#view-close{
  position:fixed;z-index:2;top:calc(16px + var(--safe-t));left:max(18px,var(--safe-l));
  width:44px;height:44px;border:0;background:var(--ink);color:#fff;font-size:23px;
}
#view-close:hover{background:var(--ink-soft);color:#fff}
.view-nav{justify-self:center;display:flex;align-items:center;gap:9px}
.view-nav[hidden]{display:none}
.view-nav button{background:#fffdfa;color:var(--ink);font-size:20px;width:42px;height:42px}
.view-nav button:hover:not(:disabled){background:var(--ink);color:white}
.view-nav button:disabled{cursor:default}
@media(max-width:700px){
  #view-dialog{
    padding:calc(65px + var(--safe-t)) max(16px,var(--safe-r)) calc(14px + var(--safe-b)) max(16px,var(--safe-l));
  }
  #view-dialog[open]{gap:12px}
  .view-stage{grid-template-columns:minmax(0,1fr);gap:clamp(24px,6dvh,54px);width:min(500px,100%);text-align:center}
  #view-art{width:min(100%,calc(var(--view-ratio,1.52) * 38dvh))}
  .view-panel h2{font-size:clamp(24px,7vw,40px);margin:10px 0 14px}
  .view-info{justify-content:center;margin-bottom:14px;padding:8px 0}
  .view-info dd{font-size:15px}
  .view-actions{justify-content:center}
  #view-close{width:38px;height:38px;left:max(13px,var(--safe-l));top:calc(12px + var(--safe-t))}
  .view-nav button{width:37px;height:37px}
}

#assistant-window{padding:0;overflow:hidden;margin:auto;width:min(760px, 96vw);height:min(840px, 92dvh);max-width:none;max-height:none;background:#fff;border-radius:28px;animation:none}
#assistant-window.large{width:100vw;height:100dvh;border-radius:0}
#assistant-window iframe{width:100%;height:100%;border:0;display:block}
.toast{
  position:fixed;z-index:80;bottom:calc(24px + var(--safe-b));left:50%;
  transform:translateX(-50%) translateY(20px);opacity:0;pointer-events:none;
  max-width:calc(100% - 32px);padding:12px 22px;border-radius:999px;
  background:var(--ink);color:#fff;font-size:13.5px;font-weight:500;
  box-shadow:var(--shadow-dock);transition:transform .35s var(--ease), opacity .25s;
}
.toast.show{transform:translateX(-50%);opacity:1}

/* ===== hover states (fine pointer only) ===== */
@media (hover:hover) and (pointer:fine){
  .btn-primary:hover{background:var(--ink-soft);transform:translateY(-2px)}
  .btn-ghost:hover{background:var(--soft);transform:translateY(-2px)}
  .btn-danger-ghost:hover{background:var(--danger);color:#fff;border-color:var(--danger)}
  .bento-card:hover{box-shadow:var(--shadow-hover)}
  .top10-card:hover,.card:hover{box-shadow:var(--shadow-hover)}
  .top10-card:hover .top10-thumb>*,.card:hover .thumb>*{transform:scale(1.05)}
  .chip:hover:not([aria-pressed="true"]){color:var(--ink)}
  .card .star:hover{color:var(--ink);background:#fff;transform:scale(1.08)}
  .card .star[aria-pressed="true"]:hover{background:var(--ink-soft);color:var(--accent)}
  .dialog-close:hover{background:var(--ink);color:#fff}
  .upload-zone:hover{border-color:var(--ink)}
}

/* ===== keyframes ===== */
@keyframes orbFloat1{0%{margin-left:0}100%{margin-left:55px}}
@keyframes orbFloat2{0%{margin-right:0}100%{margin-right:50px}}
@keyframes orbFloat3{0%{transform:translate3d(0,0,0) scale(1)}100%{transform:translate3d(45px,-40px,0) scale(1.1)}}
@keyframes marquee{to{transform:translateX(-50%)}}
@keyframes pop{40%{transform:scale(1.25)}100%{transform:scale(1)}}
@keyframes spark{0%{opacity:1;transform:translate(-50%,-50%)}100%{opacity:0;transform:translate(calc(-50% + var(--dx)),calc(-50% + var(--dy))) scale(.2)}}
@keyframes dlg{from{opacity:0;transform:translateY(16px) scale(.96)}to{opacity:1;transform:none}}
.reveal{
  opacity:calc(0.25 + var(--rp, 1) * 0.75);
  transform:translate3d(0, calc((1 - var(--rp, 1)) * 22px), 0);
  will-change:transform, opacity;
}

@media (prefers-reduced-motion:reduce){
  *,*::before,*::after{animation-duration:.01ms!important;animation-iteration-count:1!important;transition-duration:.01ms!important}
  .marquee-track,.orb{animation:none!important}
  :root{--hero-p:0;--top10-shift:0px}
  .bento-card,.card,.reveal{transform:none!important;opacity:1!important}
}

/* ===== responsive: compact laptop ===== */
@media (max-width:1180px){
  .hero-bento{grid-template-columns:1fr 1fr}
  .bento-intro,.bento-mix{grid-column:span 2}
}

/* ===== responsive: tablet & white floating dock ===== */
@media (max-width:960px){
  .bento-actions{display:none}
  footer{padding-bottom:calc(104px + var(--safe-b))}
  .toast{bottom:calc(92px + var(--safe-b))}
  .grid{grid-template-columns:repeat(6,minmax(0,1fr));grid-auto-rows:82px;gap:16px}
  .card[data-shape="landscape"]{grid-column:span 6;grid-row:span 3}
  .card[data-shape="portrait"]{grid-column:span 3;grid-row:span 5}
  .card[data-shape="square"]{grid-column:span 3;grid-row:span 3}
  .card[data-shape="ratio34"]{grid-column:span 3;grid-row:span 4}
}

/* ===== responsive: phones (polished header, no emptiness) ===== */
@media (max-width:680px){
  .shell{width:calc(100% - 28px - var(--safe-l) - var(--safe-r))}
  .hero-bento{grid-template-columns:1fr 1fr;gap:12px;margin-top:0}
  .bento-card{padding:16px 16px;border-radius:22px;gap:10px}
  .bento-intro{grid-column:span 2}
  .bento-intro h2{font-size:19px}
  .bento-intro p{font-size:13px}
  .bento-num{font-size:28px}
  .bento-mix{grid-column:span 2}
  .top10-section{padding-block:38px 28px}
  .top10-card{width:258px;border-radius:22px;padding:8px}
  .top10-thumb{border-radius:15px}
  .marquee-track{animation-duration:32s;gap:14px}
  .library{padding-block:28px 64px}
  .library-toolbar{flex-direction:column;align-items:stretch;gap:12px;margin-bottom:20px}
  .search-box{width:100%}
  .filters-wrap{width:100%}
  .grid{grid-template-columns:repeat(2,minmax(0,1fr));grid-auto-rows:52px;gap:12px}
  .card{border-radius:20px;padding:8px}
  .card .thumb{border-radius:14px}
  .card[data-shape="landscape"]{grid-column:span 2;grid-row:span 4}
  .card[data-shape="landscape"] .card-open{grid-template-columns:1fr;gap:0}
  .card[data-shape="landscape"] .meta{padding:10px 42px 4px 4px;gap:4px}
  .card[data-shape="landscape"] .meta h3{font-size:14px}
  .card[data-shape="portrait"]{grid-column:span 1;grid-row:span 6}
  .card[data-shape="square"]{grid-column:span 1;grid-row:span 4}
  .card[data-shape="ratio34"]{grid-column:span 1;grid-row:span 5}
  .card .meta{padding:10px 36px 4px 4px}
  .card .meta h3{font-size:13px;margin-bottom:6px}
  .cat-tag,.weight-tag{font-size:10.5px;padding:2px 8px}
  .card .star{width:32px;height:32px;right:10px;bottom:10px;font-size:14px}
  dialog{padding:22px 18px;border-radius:26px}
  form .field-row{grid-template-columns:1fr;gap:0}
}

/* ===== compact phones (<= 370px) ===== */
@media (max-width:370px){
  .bento-num{font-size:24px}
  .mix-legend{gap:4px}
}

/* ===== foldable / dual-screen ("iPhone Duo" & Viewport Segments API) ===== */
@media (horizontal-viewport-segments: 2){
  .featured-track{
    display:grid;
    grid-template-columns:calc(env(viewport-segment-right 0 0) - 16px) 1fr;
    column-gap:calc(env(viewport-segment-left 1 0) - env(viewport-segment-right 0 0) + 32px);
    align-items:center;padding-inline:16px;
  }
  .hero-bento{grid-template-columns:1fr 1fr;margin-top:0}
  .bento-intro,.bento-mix{grid-column:span 2}
  .grid{grid-template-columns:repeat(6, minmax(0, 1fr));column-gap:20px}
  .card[data-shape="landscape"]{grid-column:span 3;grid-row:span 3}
  .card[data-shape="landscape"] .card-open{grid-template-columns:1fr;gap:0}
  .card[data-shape="portrait"]{grid-column:span 3;grid-row:span 4}
  .card[data-shape="square"]{grid-column:span 3;grid-row:span 3}
  .card[data-shape="ratio34"]{grid-column:span 3;grid-row:span 4}
}

@media (vertical-viewport-segments: 2){
  .featured-track{padding-top:calc(74px + var(--safe-t))}
}
.certificate-shelf{padding-block:30px 72px;border-top:1px solid var(--line)}
.certificate-shelf .section-head{margin-bottom:10px}
.shelf-rail{
  --shelf-h:clamp(188px,24vw,336px);--shelf-step:clamp(40px,5.1vw,68px);
  --shelf-spine:calc(var(--shelf-step) - 5px);--shelf-cover:calc(var(--shelf-h) * .66);
  position:relative;overflow-x:auto;overflow-y:hidden;scrollbar-width:none;
  scroll-snap-type:x mandatory;overscroll-behavior-x:contain;
}
.shelf-rail::-webkit-scrollbar{display:none}
.shelf-rail.is-shelf-dragging{scroll-snap-type:none;cursor:grabbing}
.shelf-track{
  width:calc(var(--shelf-viewport,100%) + var(--shelf-step) * (var(--shelf-count,1) - 1));
  height:calc(var(--shelf-h) + 44px);display:flex;position:relative;align-items:center;
  perspective:1250px;transform-style:preserve-3d;
}
.shelf-track::before,.shelf-track::after{content:"";flex:0 0 calc((var(--shelf-viewport,100%) - var(--shelf-step)) / 2)}
.shelf-slot{
  position:relative;height:var(--shelf-h);flex:0 0 var(--shelf-step);
  scroll-snap-align:center;display:grid;place-items:center;transform-style:preserve-3d;
}
.shelf-book{
  position:relative;width:var(--shelf-spine);height:100%;padding:0;border:0;
  background:transparent;transform-style:preserve-3d;user-select:none;
}
.shelf-book:focus-visible{outline:0}
.shelf-face{
  display:flex;position:absolute;top:0;height:100%;left:50%;backface-visibility:hidden;
  border:1px solid #322c2926;border-radius:3px;
}
.shelf-book:focus-visible .shelf-face{outline:2px solid #825600;outline-offset:3px}
.shelf-spine{
  width:var(--shelf-spine);margin-left:calc(var(--shelf-spine) * -.5);
  align-items:center;justify-content:center;gap:12px;padding:13px 6px;
  flex-direction:column;
  color:var(--shelf-ink);background:linear-gradient(90deg,#0003,transparent 13%,#fff3 23%,transparent 85%,#0002),var(--shelf-color);
  transform:translateZ(calc(var(--shelf-cover) * .5));
}
.shelf-spine::before,.shelf-spine::after{content:"";width:56%;height:1px;background:currentColor;opacity:.43;flex:none}
.shelf-spine span{
  writing-mode:vertical-rl;display:block;max-height:72%;overflow:hidden;text-overflow:ellipsis;
  white-space:nowrap;font-size:clamp(11px,1.25vw,16px);font-weight:700;
}
.shelf-cover{
  width:var(--shelf-cover);margin-left:calc(var(--shelf-cover) * -.5);
  transform:rotateY(90deg) translateZ(calc(var(--shelf-spine) * .5));
  background:linear-gradient(90deg,#0002,transparent 9%),var(--shelf-color);color:var(--shelf-ink);
  box-shadow:0 18px 28px -16px #25211d6b;
  flex-direction:column;justify-content:center;align-items:stretch;text-align:left;
  gap:10px;padding:clamp(11px,1.3vw,19px);
}
.shelf-cover .picture{
  width:100%;height:auto;aspect-ratio:1.48;object-fit:contain;background:#fffefa;border-radius:2px;
}
.shelf-cover strong{font-size:clamp(13px,1.7vw,23px);line-height:1.18;overflow-wrap:anywhere}
.shelf-cover > strong,.shelf-cover > small{display:-webkit-box;-webkit-box-orient:vertical;-webkit-line-clamp:2;overflow:hidden}
.shelf-cover > small{font-size:11px}
.shelf-controls{
  display:grid;grid-template-columns:42px minmax(0,1fr) 42px;gap:10px;align-items:center;text-align:center;
  width:min(100%,560px);margin:0 auto;
}
.shelf-controls[hidden]{display:none}
.shelf-controls button{background:#fff;color:var(--ink);font-size:19px;width:42px;height:42px}
.shelf-controls button:disabled{cursor:default}
.shelf-caption{min-width:0;padding:0 6px;line-height:1.3}
.shelf-caption strong{display:block;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;font-size:clamp(13px,1.65vw,18px)}
.shelf-caption small{color:var(--muted);font-size:11px}
.shelf-empty{margin-block:18px 0}
#view-dialog[data-simple] .view-actions,#view-dialog[data-simple] #view-position-group{display:none}
@media(max-width:680px){
  .certificate-shelf{padding-block:20px 55px}
  .shelf-rail{--shelf-h:clamp(178px,53vw,242px);--shelf-step:42px}
  .shelf-cover{gap:7px}
}

</style>
<script src="/assets/suu-webp.js?v=2"></script><style>.home-announcements{margin-block:32px}.announcement-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(min(100%,280px),1fr));gap:16px}.announcement-card{overflow:hidden;border-radius:22px;background:#fff;border:1px solid #e7e5df}.announcement-card img{width:100%;max-height:330px;object-fit:contain}.announcement-card>div{padding:20px;overflow-wrap:anywhere}.announcement-card p{white-space:pre-wrap}.announcement-card h3{margin:6px 0}</style></head>
<body>
<div class="ambient-bg" aria-hidden="true">
  <span class="orb orb-1"></span>
  <span class="orb orb-2"></span>
  <span class="orb orb-3"></span>
</div>
<?php if (!empty($_SESSION['remember_warning'])): unset($_SESSION['remember_warning']); ?>
<p role="alert" style="position:fixed;bottom:16px;left:16px;right:16px;z-index:99;padding:12px 18px;border-radius:16px;background:var(--danger-soft);color:var(--danger);font-size:13px;font-weight:600;box-shadow:var(--shadow)">เข้าสู่ระบบแล้ว แต่ยังจำอุปกรณ์ไม่ได้ โปรดให้ผู้ดูแลนำเข้า remember.sql ในฐานข้อมูล</p>
<?php endif; ?>

<?php suu_render_header($currentUser, 'index'); ?>

<main id="top">
  <section class="featured-track" id="featured" aria-labelledby="featured-title">
    <div class="certificate-hero" id="certificate-hero">
      <div class="certificate-orbit" id="certificate-orbit" aria-label="เกียรติบัตรแนะนำ"></div>
      <div class="orbit-copy">
        <h1 id="featured-title"><span>ทุกความสำเร็จ</span><span class="orbit-highlight">อยู่ที่นี่</span></h1>
        <p id="featured-description">เปิดดูเกียรติบัตรเด่น หรือเลือกผลงานจากคลังเพื่อจัดพอร์ตของคุณ</p>
        <div class="orbit-actions">
          <a class="btn-primary" href="#library">ดูคลังผลงาน <span aria-hidden="true">↗</span></a>
          <button class="btn-ghost" id="featured-add" type="button">เพิ่มเกียรติบัตร</button>
        </div>
      </div>
    </div>

    <!-- Summary Bento Strip placed BELOW featured certificates -->
    <div class="hero-bento" id="hero-bento" aria-label="สรุปคลังผลงาน">
      <div class="bento-card bento-intro">
        <div>
          <h2>สวัสดี <?= htmlspecialchars((string)$currentUser['name'], ENT_QUOTES, 'UTF-8') ?></h2>
          <p>สรุปเกียรติบัตรที่สะสมและผลงานที่คุณคัดเข้าพอร์ต</p>
        </div>
        <div class="bento-actions">
          <button type="button" class="btn-primary" id="hero-add-btn">
            <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" aria-hidden="true"><path d="M12 5v14M5 12h14"/></svg>
            <span>เพิ่มเกียรติบัตร</span>
          </button>
          <a href="#library" class="btn-ghost">ดูคลังทั้งหมด</a>
        </div>
      </div>

      <div class="bento-card bento-kpi">
        <div class="bento-kpi-top">
          <span class="bento-icon" aria-hidden="true">
            <svg viewBox="0 0 24 24"><rect x="3" y="4" width="18" height="16" rx="4"/><path d="M7 9h10M7 13h6"/></svg>
          </span>
          <svg class="mini-ring" viewBox="0 0 40 40" aria-hidden="true">
            <circle class="ring-bg" cx="20" cy="20" r="16"/>
            <circle class="ring-fg" id="ring-total" cx="20" cy="20" r="16" stroke-dasharray="100.53" stroke-dashoffset="100.53"/>
          </svg>
        </div>
        <div>
          <div class="bento-num" id="stat-total" data-count="<?= $totalCount ?>">0</div>
          <div class="bento-label">ผลงานทั้งหมด</div>
        </div>
      </div>

      <div class="bento-card bento-kpi bento-star">
        <div class="bento-kpi-top">
          <span class="bento-icon" aria-hidden="true">
            <svg viewBox="0 0 24 24"><path d="M12 2l2.9 6.26L22 9.27l-5 4.87L18.18 22 12 18.56 5.82 22 7 14.14l-5-4.87 7.1-1.01L12 2z"/></svg>
          </span>
          <span class="bento-chip" id="stat-pct"><?= $starredPct ?>% ของทั้งหมด</span>
        </div>
        <div>
          <div class="bento-num" id="stat-starred" data-count="<?= $starredCount ?>">0</div>
          <div class="bento-label">คัดเข้าพอร์ตแล้ว</div>
        </div>
      </div>

      <div class="bento-card bento-mix">
        <div class="bento-mix-head">
          <strong>สัดส่วนตามหมวด</strong>
          <span id="stat-top">สูงสุด <?= $topWeight ?></span>
        </div>
        <div class="mix-bar" role="img" aria-label="สัดส่วนหมวดหมู่ผลงาน">
          <span class="mix-seg comp" id="bar-comp" style="width:0%"></span>
          <span class="mix-seg train" id="bar-train" style="width:0%"></span>
          <span class="mix-seg act" id="bar-act" style="width:0%"></span>
        </div>
        <div class="mix-legend">
          <div class="mix-item">
            <span class="mix-dot-row"><span class="mix-dot comp"></span>แข่งขัน</span>
            <strong id="cnt-comp"><?= $catCounts['การแข่งขัน'] ?></strong>
          </div>
          <div class="mix-item">
            <span class="mix-dot-row"><span class="mix-dot train"></span>อบรม</span>
            <strong id="cnt-train"><?= $catCounts['อบรม'] ?></strong>
          </div>
          <div class="mix-item">
            <span class="mix-dot-row"><span class="mix-dot act"></span>กิจกรรม</span>
            <strong id="cnt-act"><?= $catCounts['กิจกรรม'] ?></strong>
          </div>
        </div>
      </div>
    </div>
  </section>

  <!-- ===== TOP 10 MARQUEE ===== -->
  <section class="top10-section" id="top10" aria-label="เกียรติบัตร 10 อันดับแรกที่มีน้ำหนักมากที่สุด">
    <div class="shell top10-head">
      <div class="head-stack">
        <span class="head-kicker reveal">เรียงตามน้ำหนักความสำคัญ</span>
        <h2 class="reveal">10 อันดับสูงสุด</h2>
      </div>
    </div>
    <div class="marquee-viewport reveal">
      <div class="marquee-scroll-shift">
        <div class="marquee-track" id="top10-track"></div>
      </div>
    </div>
  </section>

  <!-- ===== FULL LIBRARY ===== -->
  <section class="shell home-announcements" data-suu-announcements hidden><h2>ประกาศจาก suu</h2></section><script src="/assets/public/announcements.js" defer></script>
<section id="library" class="library shell">
    <div class="section-head">
      <div class="head-stack">
        <span class="head-kicker reveal">จัดการและค้นหาผลงาน</span>
        <h2 class="reveal">คลังผลงานทั้งหมด</h2>
      </div>
      <label class="search-box reveal">
        <span class="sr">ค้นหาผลงาน</span>
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
          <circle cx="11" cy="11" r="8"></circle>
          <path d="m21 21-4.3-4.3"></path>
        </svg>
        <input class="search" id="search" type="search" placeholder="ค้นหาผลงาน…">
      </label>
    </div>
    <div class="library-toolbar reveal">
      <div class="filters-wrap">
        <div id="filters" class="filters" aria-label="ตัวกรองผลงาน"></div>
      </div>
    </div>
    <div id="grid" class="grid"></div>
  </section>
  <section id="certificate-shelf" class="certificate-shelf shell" aria-labelledby="shelf-title">
    <div class="section-head">
      <div class="head-stack"><h2 id="shelf-title" tabindex="-1">ชั้นเกียรติบัตร</h2></div>
    </div>
    <div class="shelf-rail" id="shelf-rail" aria-label="ชั้นเกียรติบัตรแบบเลื่อนแนวนอน">
      <div class="shelf-track" id="shelf-track"></div>
    </div>
    <div class="shelf-controls" id="shelf-controls" hidden>
      <button class="btn-icon" id="shelf-prev" type="button" aria-label="เลื่อนชั้นไปทางซ้าย">←</button>
      <div class="shelf-caption"><strong id="shelf-caption"></strong><small id="shelf-caption-category"></small></div>
      <button class="btn-icon" id="shelf-next" type="button" aria-label="เลื่อนชั้นไปทางขวา">→</button>
    </div>
    <p class="empty shelf-empty" id="shelf-empty" hidden>เกียรติบัตรที่เพิ่มในคลังจะแสดงที่นี่</p>
  </section>
</main>

<footer>
  <div class="shell brand-family">
    <h2 id="family-heading">ในเครือ suu</h2>
    <nav class="brand-family-links" aria-labelledby="family-heading">
      <a class="brand-family-link" href="#top" aria-label="suu"><svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 1220 604" aria-hidden="true">
  <path fill="#FFAF00" d="M 629.19 309.25 C 629.30 308.84 628.86 304.68 628.22 300.00 C 622.26 256.40 620.34 191.00 624.36 168.50 C 637.40 95.48 685.66 40.96 756.14 19.62 C 772.99 14.52 787.32 12.55 807.00 12.60 C 825.98 12.66 834.53 13.78 852.05 18.49 C 882.51 26.68 904.81 39.72 928.09 62.94 C 952.53 87.33 967.46 114.22 976.41 149.98 C 981.66 170.97 982.49 179.24 982.50 210.50 L 982.50 238.50 L 979.81 244.00 C 975.33 253.15 969.87 257.85 960.57 260.53 C 945.55 264.87 930.09 258.29 924.08 245.00 C 922.24 240.94 922.04 238.45 922.02 219.36 C 921.99 187.23 920.09 173.07 912.84 151.00 C 899.93 111.69 869.61 83.96 829.50 74.78 C 818.99 72.37 796.69 71.92 786.00 73.89 C 733.81 83.53 695.30 122.05 686.34 173.54 C 684.10 186.40 684.16 220.98 686.47 250.50 C 687.37 262.05 688.37 275.66 688.69 280.75 C 689.01 285.84 689.66 290.00 690.14 290.00 C 690.61 290.00 691.00 290.45 691.00 291.00 C 691.00 291.62 685.88 292.00 677.64 292.00 C 655.51 292.00 645.89 294.86 636.77 304.16 C 631.67 309.37 628.64 311.40 629.19 309.25 Z" />
  <path fill="#20201F" d="M 174.50 583.37 C 116.67 577.47 65.30 555.59 32.96 523.09 C 21.44 511.51 16.65 503.66 13.42 491.01 C 10.78 480.70 11.81 465.77 15.88 455.37 C 23.20 436.62 38.34 421.87 55.90 416.38 C 58.43 415.58 64.33 414.67 69.00 414.34 C 83.87 413.30 93.33 416.86 110.54 429.98 C 129.39 444.36 146.95 452.87 169.38 458.52 C 192.05 464.23 208.41 465.04 226.49 461.35 C 253.29 455.88 264.34 435.71 249.54 419.25 C 240.44 409.13 227.75 404.71 180.00 395.02 C 132.83 385.45 111.59 379.13 87.50 367.50 C 51.49 350.10 29.39 325.43 19.43 291.50 C 16.19 280.49 15.10 261.69 16.94 248.85 C 18.32 239.19 23.49 222.95 28.07 213.83 C 49.83 170.56 92.60 141.41 148.00 132.09 C 206.30 122.29 279.22 131.72 329.81 155.58 C 339.29 160.05 342.24 162.03 347.93 167.72 C 369.67 189.46 369.09 220.76 346.52 243.46 C 338.38 251.65 330.45 256.20 319.40 259.02 C 304.69 262.79 297.02 261.44 275.50 251.35 C 242.69 235.95 221.91 229.86 197.23 228.40 C 178.92 227.32 159.88 232.08 151.62 239.81 C 143.29 247.61 142.92 260.99 150.80 269.36 C 158.72 277.76 172.85 282.63 209.20 289.45 C 282.78 303.27 298.69 307.53 322.41 319.77 C 364.64 341.56 387.63 382.88 385.71 433.50 C 383.81 483.63 360.11 524.62 316.73 552.81 C 295.04 566.91 268.84 576.28 236.32 581.58 C 226.87 583.12 184.14 584.36 174.50 583.37 Z" />
  <path fill="#20201F" d="M 568.59 588.96 C 515.09 584.49 470.76 564.53 437.69 530.01 C 413.02 504.27 397.76 471.92 392.91 435.05 C 392.30 430.45 391.90 385.25 391.89 319.50 C 391.86 211.53 391.87 211.50 394.03 204.50 C 399.82 185.80 412.73 170.25 429.54 161.73 C 440.99 155.94 457.17 153.27 470.32 155.01 C 494.46 158.20 511.45 170.49 520.21 191.11 L 522.50 196.50 L 523.03 310.00 C 523.62 435.71 523.18 427.56 530.21 442.00 C 537.95 457.91 554.16 466.93 575.09 466.98 C 582.39 467.00 594.76 464.19 600.67 461.16 C 610.77 455.99 619.07 444.23 623.26 429.14 C 625.27 421.92 625.42 418.53 625.94 368.00 C 626.46 318.22 626.63 314.26 628.37 311.00 C 632.22 303.82 636.95 299.16 643.95 295.66 C 653.93 290.67 661.16 289.76 687.21 290.25 C 712.60 290.72 715.84 291.34 731.00 298.67 C 743.40 304.67 752.78 313.81 758.75 325.73 C 765.05 338.33 765.22 340.54 764.71 403.19 C 764.23 461.88 764.07 464.07 758.88 483.00 C 753.78 501.58 742.44 522.82 730.32 536.48 C 709.65 559.78 676.56 578.20 643.25 584.93 C 637.89 586.02 629.67 587.39 625.00 587.98 C 613.07 589.50 581.58 590.04 568.59 588.96 Z" />
  <path fill="#20201F" d="M 951.50 590.87 C 917.35 588.24 886.88 580.45 861.96 567.97 C 821.04 547.48 795.56 514.95 785.76 470.69 C 783.55 460.71 783.50 459.19 783.50 398.00 C 783.50 336.63 783.54 335.40 785.63 329.87 C 792.09 312.81 807.13 299.54 827.50 292.92 C 833.74 290.90 836.99 290.61 857.53 290.24 C 875.10 289.92 882.64 290.18 889.31 291.33 C 905.94 294.20 917.27 301.72 923.25 313.85 L 926.50 320.45 L 927.08 369.98 C 927.59 413.04 927.89 420.28 929.42 425.50 C 936.33 449.19 952.09 463.49 977.50 469.12 C 986.90 471.20 1008.82 470.71 1018.14 468.20 C 1030.40 464.89 1039.51 459.75 1047.50 451.62 C 1055.55 443.43 1059.72 436.17 1063.67 423.47 L 1066.46 414.50 L 1067.01 313.00 C 1067.51 218.01 1067.67 211.15 1069.39 206.00 C 1079.84 174.69 1107.78 154.90 1141.50 154.90 C 1168.29 154.90 1189.58 167.05 1200.66 188.68 C 1208.46 203.91 1208.13 197.69 1207.72 322.00 C 1207.32 442.22 1207.66 434.73 1201.56 458.17 C 1185.37 520.46 1133.49 567.21 1062.00 583.95 C 1031.89 591.00 988.47 593.72 951.50 590.87 Z" />
</svg></a>
      <a class="brand-family-link" href="/user/ai" data-mali-launch aria-haspopup="dialog" aria-label="Mali AI"><svg viewBox="0 0 65.76 26.97" aria-hidden="true" focusable="false"><use href="#brand-mali"/></svg></a>
      <a class="brand-family-link" href="/user/museum" aria-label="suu Museum"><svg class="family-museum" viewBox="0 0 162.95 26.68" aria-hidden="true" focusable="false"><use href="#brand-museum"/></svg></a>
    </nav>
    <div class="brand-footer-note">
      <span>Student Unlock to University</span>
      <span>คลังเกียรติบัตรและผลงานส่วนตัว</span>
    </div>
  </div>
</footer>

<dialog id="assistant-window" aria-label="Mali AI"><iframe id="assistant-frame" title="Mali AI" allow="clipboard-write"></iframe></dialog>
<dialog id="add-dialog">
  <div class="dialog-head">
    <h2>เพิ่มเกียรติบัตร</h2>
    <button class="dialog-close" type="button" aria-label="ปิด" data-close>×</button>
  </div>
  <form id="certificate-form" novalidate>
    <div class="field">
      <div class="upload-zone" id="upload-zone">
        <input id="file" name="file" type="file" accept="image/png,image/jpeg,image/webp">
        <span class="upload-icon" aria-hidden="true">
          <svg width="26" height="26" viewBox="0 0 24 24" fill="none" stroke="#20201f" stroke-width="1.6" stroke-linejoin="round" stroke-linecap="round"><rect x="3" y="3" width="18" height="18" rx="5"/><path d="m4 17 5-5 3 3 4-5 5 6"/><circle cx="9" cy="8" r="2" fill="#ffaf00" stroke="none"/></svg>
        </span>
        <span class="upload-title" id="upload-label">เลือกรูปเกียรติบัตร</span>
        <span class="upload-sub">JPG, PNG หรือ WebP · สูงสุด 12 MB (แปลงเป็น WebP ก่อนบันทึก)</span>
        <img id="upload-preview" class="upload-preview" alt="ตัวอย่างภาพที่เลือก">
      </div>
    </div>
    <strong class="form-section-title">ตรวจทานข้อมูลก่อนบันทึก</strong>
    <label class="field">
      <span class="field-label">ชื่อผลงาน</span>
      <input id="title" name="title" type="text" required maxlength="120" placeholder="เช่น แข่งขันพัฒนาเว็บไซต์ระดับภาค">
    </label>
    <div class="field-row">
      <label class="field">
        <span class="field-label">ประเภท</span>
        <select id="category" name="category">
          <option>การแข่งขัน</option>
          <option>อบรม</option>
          <option>กิจกรรม</option>
        </select>
      </label>
      <label class="field">
        <span class="field-label">สัดส่วนการ์ดในคลังผลงาน</span>
        <select id="shape" name="shape">
          <option value="landscape">แนวนอน</option>
          <option value="portrait">แนวตั้ง</option>
          <option value="square">1:1</option>
          <option value="ratio34">3:4</option>
        </select>
      </label>
    </div>
    <div class="field">
      <span class="field-label">น้ำหนักความสำคัญ (1–100)</span>
      <div class="weight-input-row">
        <input id="weight" name="weight" type="range" min="1" max="100" value="80">
        <span class="weight-val-pill" id="weight-display">80</span>
      </div>
    </div>
    <p id="add-error" class="error" role="alert"></p>
    <button id="save" type="submit" class="btn-primary form-submit">บันทึกผลงาน</button>
  </form>
</dialog>

<dialog id="view-dialog" aria-labelledby="view-title">
  <button id="view-close" class="dialog-close" type="button" aria-label="ปิดรายละเอียด" autofocus>×</button>
  <div class="view-stage">
    <div id="view-art"></div>
    <div class="view-panel" id="view-panel">
      <span class="cat-tag" id="view-meta"></span>
      <h2 id="view-title"></h2>
      <dl class="view-info">
        <div>
          <dt>น้ำหนักความสำคัญ</dt>
          <dd id="view-weight"></dd>
        </div>
        <div id="view-position-group">
          <dt>ลำดับในรายการ</dt>
          <dd class="view-position" id="view-position"></dd>
        </div>
      </dl>
      <div class="view-actions">
        <button id="view-star" class="btn-primary" type="button"></button>
        <button id="view-delete" class="btn-danger-ghost" type="button">ลบ</button>
      </div>
      <div id="view-status" role="status"></div>
    </div>
  </div>
  <nav class="view-nav" id="view-nav" aria-label="สลับเกียรติบัตร">
    <button id="view-prev" class="btn-icon" type="button" aria-label="เกียรติบัตรก่อนหน้า">←</button>
    <button id="view-next" class="btn-icon" type="button" aria-label="เกียรติบัตรถัดไป">→</button>
  </nav>
</dialog>

<div class="toast" id="toast" role="status" aria-live="polite"></div>

<script>
'use strict';

const $ = id => document.getElementById(id);
const CSRF_TOKEN = <?= json_encode($csrfToken, JSON_UNESCAPED_UNICODE) ?>;
const JIGSAW_PATTERN = [
  'landscape', 'ratio34', 'portrait',
  'portrait', 'ratio34', 'square', 'ratio34',
  'landscape', 'portrait', 'ratio34', 'square', 'square'
];

let entries = <?= json_encode($dbEntries, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG) ?>;

const categories = ['ทั้งหมด', 'การแข่งขัน', 'อบรม', 'กิจกรรม', 'คัดเข้าพอร์ต'];
const allowedTypes = ['image/jpeg', 'image/png', 'image/webp'];
const categoryTheme = {
  'การแข่งขัน': { accent: '#76ad86', soft: '#dfeee3', deep: '#063f3e' },
  'อบรม': { accent: '#fea66a', soft: '#fce9da', deep: '#a94f22' },
  'กิจกรรม': { accent: '#5f9ea6', soft: '#ddeced', deep: '#165258' }
};
let filter = 'ทั้งหมด', viewed = null, toastTimer;
const reducedMotion = window.matchMedia('(prefers-reduced-motion: reduce)');
const clamp01 = v => Math.max(0, Math.min(1, v));
const easeOutCubic = t => 1 - Math.pow(1 - t, 3);

function el(tag, className, text) {
  const node = document.createElement(tag);
  if (className) node.className = className;
  if (text !== undefined && text !== '') node.textContent = text;
  if (tag === 'button') node.type = 'button';
  return node;
}

function sparkleIcon() {
  const svg = document.createElementNS('http://www.w3.org/2000/svg', 'svg');
  svg.setAttribute('viewBox', '0 0 24 24');
  svg.setAttribute('aria-hidden', 'true');
  const path = document.createElementNS('http://www.w3.org/2000/svg', 'path');
  path.setAttribute('d', 'm12 3 1.8 5.2L19 10l-5.2 1.8L12 17l-1.8-5.2L5 10l5.2-1.8Z');
  svg.append(path);
  return svg;
}

function sortedByWeight(list = entries) { return [...list].sort((a, b) => (Number(b.weight) || 0) - (Number(a.weight) || 0)); }
function top10Entries() { return sortedByWeight().slice(0, 10); }

function animateValue(node, target, duration = 680) {
  if (!node) return;
  const from = Number(node.textContent.replace(/[^0-9]/g, '')) || 0;
  if (reducedMotion.matches || from === target) { node.textContent = String(target); return; }
  const start = performance.now();
  function tick(now) {
    const t = Math.min(1, (now - start) / duration);
    node.textContent = String(Math.round(from + (target - from) * easeOutCubic(t)));
    if (t < 1) requestAnimationFrame(tick);
  }
  requestAnimationFrame(tick);
}

function updateStats() {
  const total = entries.length;
  const starred = entries.filter(e => e.selected).length;
  const pct = total > 0 ? Math.round((starred / total) * 100) : 0;
  const topW = entries.reduce((max, e) => Math.max(max, Number(e.weight) || 0), 0);
  const comp = entries.filter(e => e.category === 'การแข่งขัน').length;
  const train = entries.filter(e => e.category === 'อบรม').length;
  const act = entries.filter(e => e.category === 'กิจกรรม').length;

  animateValue($('stat-total'), total);
  animateValue($('stat-starred'), starred);
  if ($('stat-pct')) $('stat-pct').textContent = `${pct}% ของทั้งหมด`;
  if ($('stat-top')) $('stat-top').textContent = `สูงสุด ${topW}`;
  if ($('cnt-comp')) $('cnt-comp').textContent = String(comp);
  if ($('cnt-train')) $('cnt-train').textContent = String(train);
  if ($('cnt-act')) $('cnt-act').textContent = String(act);


  const circ = 100.53;
  const ring = $('ring-total');
  if (ring) ring.style.strokeDashoffset = String(circ * (1 - (total > 0 ? Math.min(1, starred / total) : 0)));

  requestAnimationFrame(() => {
    const denom = Math.max(1, total);
    if ($('bar-comp')) $('bar-comp').style.width = `${(comp / denom) * 100}%`;
    if ($('bar-train')) $('bar-train').style.width = `${(train / denom) * 100}%`;
    if ($('bar-act')) $('bar-act').style.width = `${(act / denom) * 100}%`;
  });
}

function artwork(entry) {
  if (entry.image) {
    const img = el('img', 'picture');
    img.src = entry.image;
    img.alt = 'เกียรติบัตร ' + entry.title;
    img.loading = 'lazy';
    img.decoding = 'async';
    return img;
  }
  const theme = categoryTheme[entry.category] || categoryTheme['การแข่งขัน'];
  const paper = el('div', 'cert');
  paper.style.setProperty('--cert-accent', theme.accent);
  paper.style.setProperty('--cert-soft', theme.soft);
  paper.style.setProperty('--cert-deep', theme.deep);
  const seal = el('div', 'cert-seal');
  seal.append(sparkleIcon());
  paper.append(seal, el('strong', '', entry.title), el('small', '', entry.category));
  return paper;
}

function announce(message) {
  const toast = $('toast');
  toast.textContent = message;
  if ($('view-dialog').open) $('view-status').textContent = message;
  toast.classList.add('show');
  clearTimeout(toastTimer);
  toastTimer = setTimeout(() => toast.classList.remove('show'), 2600);
}

function spawnSparks(originEl) {
  if (!originEl || reducedMotion.matches) return;
  const rect = originEl.getBoundingClientRect();
  const cx = rect.left + rect.width / 2, cy = rect.top + rect.height / 2;
  const colors = ['#ffaf00', '#20201f', '#fea66a'];
  for (let i = 0; i < 10; i++) {
    const angle = (Math.PI * 2 * i) / 10 + (Math.random() * 0.3 - 0.15);
    const dist = 26 + Math.random() * 26;
    const spark = document.createElement('span');
    spark.className = 'spark';
    spark.style.left = cx + 'px';
    spark.style.top = cy + 'px';
    spark.style.background = colors[i % colors.length];
    spark.style.setProperty('--dx', Math.cos(angle) * dist + 'px');
    spark.style.setProperty('--dy', Math.sin(angle) * dist + 'px');
    document.body.appendChild(spark);
    setTimeout(() => spark.remove(), 680);
  }
}

const orbitScene = $('certificate-hero');
const orbitLayer = $('certificate-orbit');
const fullTurn = 2 * Math.PI;
let orbitCards = [];
let orbitPath = [];
let orbitLength = 0;
let orbitWidth = 0, orbitHeight = 0, orbitCardWidth = 0;
let orbitMobile = false, orbitVisible = true;
let orbitPhase = .018, orbitFrame = 0, orbitPreviousTime = 0, orbitStarted = 0;
let orbitHover = null, orbitPointer = null, orbitDrag = null;

const orbitSpinDuration = 1080;
const wheelGestureGap = 130;
let introSpinElapsed = null, introSpinPhase = 0;
let introAvailable = !reducedMotion.matches && window.scrollY <= 12 && !location.hash;
let lastIntroWheel = -Infinity;
let introTouch = null, introKey = null;

function canTurnOrbitIntro() {
  return introAvailable && !reducedMotion.matches && orbitVisible
    && window.scrollY <= 12 && !document.querySelector('dialog[open]');
}

function startOrbitTurn() {
  if (!introAvailable) return;
  introAvailable = false;
  introSpinElapsed = 0;
  introSpinPhase = orbitPhase;
  requestOrbitFrame();
}

function advanceOrbitIntro(dt) {
  if (introSpinElapsed === null) return false;
  introSpinElapsed += dt * 1000;
  const progress = clamp01(introSpinElapsed / orbitSpinDuration);
  orbitPhase = introSpinPhase + (1 - Math.cos(Math.PI * progress)) * .5;
  if (progress === 1) {
    orbitPhase %= 1;
    introSpinElapsed = null;
  }
  return true;
}

window.addEventListener('wheel', event => {
  if (!event.cancelable || event.ctrlKey || Math.abs(event.deltaY) <= Math.abs(event.deltaX) || event.deltaY <= 0
      || document.querySelector('dialog[open]') || window.scrollY > 12) return;
  const now = performance.now();
  // A discrete wheel notch starts a new gesture. Keep only a trackpad's immediate momentum with the first swipe.
  const isNotch = event.deltaMode !== 0 || (event.deltaY >= 80 && event.deltaY % 20 === 0);
  const followsTrackpad = !isNotch && now - lastIntroWheel < wheelGestureGap;
  if (!canTurnOrbitIntro() && !followsTrackpad) return;
  event.preventDefault();
  if (!isNotch) lastIntroWheel = now;
  startOrbitTurn();
}, { passive:false });

window.addEventListener('touchstart', event => {
  const touch = event.touches[0];
  introTouch = event.touches.length === 1 && canTurnOrbitIntro()
    ? { id:touch.identifier, x:touch.clientX, y:touch.clientY, claimed:false } : null;
}, { passive:true });

window.addEventListener('touchmove', event => {
  if (!introTouch || event.touches.length !== 1 || !event.cancelable
      || (!introTouch.claimed && !canTurnOrbitIntro()) || document.querySelector('dialog[open]')) return;
  const touch = event.touches[0];
  if (touch.identifier !== introTouch.id) return;
  const up = introTouch.y - touch.clientY;
  if (!introTouch.claimed && (up < 3 || up <= Math.abs(introTouch.x - touch.clientX))) return;
  event.preventDefault();
  introTouch.claimed = true;
  if (up >= 24) startOrbitTurn();
}, { passive:false });

for (const type of ['touchend','touchcancel']) {
  window.addEventListener(type, () => { introTouch = null; }, { passive:true });
}

window.addEventListener('keydown', event => {
  const pageKey = event.key === 'PageDown' || event.key === 'ArrowDown'
    || (event.key === ' ' && !event.target.closest('button, a'));
  if (!pageKey || event.shiftKey || event.ctrlKey || event.metaKey || event.altKey
      || event.target.closest('input, textarea, select, [contenteditable], dialog')) return;
  if (introKey !== event.code && !canTurnOrbitIntro()) return;
  event.preventDefault();
  if (!event.repeat) {
    introKey = event.code;
    startOrbitTurn();
  }
});
window.addEventListener('keyup', event => {
  if (event.code === introKey) introKey = null;
});
window.addEventListener('blur', () => { introKey = null; });
window.addEventListener('scroll', () => {
  if (window.scrollY > 12) introAvailable = false;
}, { passive:true });

function positionOrbit() {
  orbitWidth = orbitScene.clientWidth;
  orbitHeight = orbitScene.clientHeight;
  orbitCardWidth = orbitCards[0]?.node.offsetWidth || 0;
  orbitMobile = orbitWidth <= 660;
  const rx = orbitWidth / 2 - orbitCardWidth * (orbitMobile ? .52 : .65);
  const ry = orbitHeight / 2 - orbitCardWidth * (orbitMobile ? .53 : .54);
  orbitPath = [];
  orbitLength = 0;
  for (let i = 0; i <= 360; i++) {
    const angle = fullTurn * i / 360;
    const cos = Math.cos(angle), sin = Math.sin(angle);
    const x = Math.sign(cos) * Math.sqrt(Math.abs(cos)) * rx;
    const y = Math.sign(sin) * Math.sqrt(Math.abs(sin)) * ry;
    const prev = orbitPath.at(-1);
    if (prev) orbitLength += Math.hypot(x - prev.x, y - prev.y);
    orbitPath.push({ x, y, length: orbitLength });
  }
  requestOrbitFrame();
}

function orbitPoint(fraction) {
  const target = ((fraction % 1 + 1) % 1) * orbitLength;
  let low = 0, high = orbitPath.length - 1;
  while (low + 1 < high) {
    const mid = (high + low) >> 1;
    if (orbitPath[mid].length < target) low = mid;
    else high = mid;
  }
  const a = orbitPath[low], b = orbitPath[high];
  const mix = (target - a.length) / (b.length - a.length || 1);
  return [a.x + (b.x - a.x) * mix, a.y + (b.y - a.y) * mix];
}

function requestOrbitFrame() {
  if (!orbitFrame && orbitVisible) orbitFrame = requestAnimationFrame(animateOrbit);
}

function animateOrbit(now) {
  orbitFrame = 0;
  if (!orbitCards.length || !orbitVisible) return;
  const dt = Math.min(.033, (now - (orbitPreviousTime || now)) / 1000);
  orbitPreviousTime = now;
  const reduced = reducedMotion.matches;
  const fixed = reduced;
  const modal = $('view-dialog').open || $('add-dialog').open || $('assistant-window').open;
  const elapsed = (now - orbitStarted) / 1000;
  const spinning = !modal && !fixed && advanceOrbitIntro(dt);
  const rotating = !spinning && !fixed && !modal && !orbitHover && !orbitDrag && !orbitLayer.contains(document.activeElement);
  if (rotating) orbitPhase = (orbitPhase + dt * .007) % 1;
  let settling = false;
  for (const [i, card] of orbitCards.entries()) {
    const [dx, dy] = orbitPoint(orbitPhase + i / orbitCards.length);
    const point = orbitPointer;
    const hovering = !spinning && !fixed && orbitHover === card && !orbitDrag;
    const dragging = !spinning && !fixed && orbitDrag?.card === card && orbitDrag.moved;
    const px = point && !fixed ? (point.x / orbitWidth - .5) : 0;
    const py = point && !fixed ? (point.y / orbitHeight - .5) : 0;
    const edge = orbitMobile && Math.abs(dy) < orbitHeight * .24;
    const centerX = orbitWidth / 2;
    const centerY = orbitHeight / 2;
    const x = centerX + dx - px * 13;
    const y = centerY + dy - py * 9 + (fixed || modal ? 0 : Math.sin(now * .00125 + i * 1.53) * 4);
    const intro = !spinning && !fixed && elapsed < .12 + i * .055;
    const target = [
      intro ? centerX : x, intro ? centerY : y, hovering ? 42 : 0,
      hovering ? -py * 24 : -py * 11, hovering ? px * 30 : px * 15,
      card.tilt * (hovering ? .33 : 1),
      intro ? .36 : hovering ? 1.09 : edge ? .84 : 1,
      intro ? 0 : card.entry ? 1 : .84
    ];
    if (dragging) {
      const { x: dragX, y: dragY, offsetX, offsetY, vx, vy } = orbitDrag;
      card.values[0] = dragX - offsetX;
      card.values[1] = dragY - offsetY;
      card.velocity[0] = card.velocity[1] = 0;
      target[0] = card.values[0]; target[1] = card.values[1];
      target[2] = 76; target[3] = -vy * .027; target[4] = vx * .027;
      target[5] = card.tilt + vx * .022; target[6] = 1.1;
    }
    for (let j = 0; j < target.length; j++) {
      if (reduced || (spinning && j < 2)) {
        card.values[j] = target[j];
        card.velocity[j] = 0;
        continue;
      }
      for (let sub = 0; sub < 4; sub++) {
        card.velocity[j] += ((target[j] - card.values[j]) * 130 - card.velocity[j] * 20) * dt / 4;
        card.values[j] += card.velocity[j] * dt / 4;
      }
      if (Math.abs(card.values[j] - target[j]) > (j >= 6 ? .001 : .05) || Math.abs(card.velocity[j]) > .05) settling = true;
    }
    const [cx, cy, z, rx, ry, rz, scale, opacity] = card.values;
    card.node.style.transform = `translate3d(${cx - orbitCardWidth / 2}px,${cy - orbitCardWidth / 2.96}px,${z}px) rotateZ(${rz}deg) rotateX(${rx}deg) rotateY(${ry}deg) scale(${scale})`;
    card.node.style.opacity = String(clamp01(opacity));
    card.node.style.zIndex = String(10 + Math.round(z));
    card.node.style.setProperty('--orbit-reflection', `${ry * 3}px`);
    card.node.style.setProperty('--orbit-sheen', hovering ? '.6' : '0');
  }
  if ((!fixed && !modal) || settling) requestOrbitFrame();
  else orbitPreviousTime = 0;
}

function buildCertificateOrbit() {
  const featured = top10Entries();
  const colors = ['#fbf3da','#f8f7f3','#ede9dd','#fff7e3','#f2efea','#e4e1db'];
  const slots = Math.max(6, featured.length);
  const entriesBySlot = new Map(featured.map((entry, index) => [Math.floor(index * slots / featured.length), entry]));
  orbitHover = orbitDrag = null;
  orbitStarted = performance.now();
  orbitPreviousTime = 0;
  orbitCards = Array.from({ length: slots }, (_, i) => {
    const entry = entriesBySlot.get(i);
    const node = el(entry ? 'button' : 'div', 'orbit-card');
    const artworkFrame = el('figure');
    const card = {
      entry, node, tilt: [-12, 8, -7, 11, -10, 7, -8, 10, -5, 8][i],
      values: [orbitScene.clientWidth / 2, orbitScene.clientHeight / 2, 0, 0, 0, 0, .36, 0],
      velocity: Array(8).fill(0)
    };
    if (entry) {
      const image = artwork(entry);
      if (image instanceof HTMLImageElement) {
        image.alt = '';
        image.draggable = false;
      }
      artworkFrame.append(image);
      artworkFrame.setAttribute('aria-hidden','true');
      node.setAttribute('aria-label', 'เปิดเกียรติบัตร ' + entry.title);
      node.dataset.viewEntry = entry.id;
      node.addEventListener('pointerenter', event => {
        if (event.pointerType !== 'mouse') return;
        orbitHover = card;
        requestOrbitFrame();
      });
      node.addEventListener('pointerleave', () => {
        if (orbitHover === card) orbitHover = null;
        requestOrbitFrame();
      });
      node.addEventListener('pointerdown', event => {
        if (event.button !== 0 || orbitDrag || reducedMotion.matches) return;
        const [x, y] = localOrbitPointer(event);
        orbitDrag = { card, id:event.pointerId, x, y, startX:x, startY:y, offsetX:x - card.values[0],
          offsetY:y - card.values[1], time:performance.now(), vx:0, vy:0, moved:false };
        node.setPointerCapture(event.pointerId);
      });
      node.addEventListener('click', () => {
        if (card.suppressClick) {
          card.suppressClick = false;
          return;
        }
        openEntry(entry.id, node);
      });
    } else {
      node.setAttribute('aria-hidden','true');
      node.classList.add('is-placeholder');
      node.style.setProperty('--orbit-paper',colors[i % colors.length]);
    }
    node.append(artworkFrame);
    return card;
  });
  orbitLayer.replaceChildren(...orbitCards.map(card => card.node));
  $('featured-description').textContent = featured.length
    ? 'เปิดดูเกียรติบัตรเด่น หรือเลือกผลงานจากคลังเพื่อจัดพอร์ตของคุณ'
    : 'เพิ่มเกียรติบัตรใบแรกเพื่อเริ่มสะสมผลงานของคุณ';
  positionOrbit();
  updateStats();
}

function localOrbitPointer(event) {
  const rect = orbitScene.getBoundingClientRect();
  return [event.clientX - rect.left, event.clientY - rect.top];
}

orbitScene.addEventListener('pointermove', event => {
  const [x, y] = localOrbitPointer(event);
  if (event.pointerType === 'mouse') orbitPointer = { x, y };
  if (!orbitDrag || orbitDrag.id !== event.pointerId) return;
  const drag = orbitDrag;
  const now = performance.now();
  const speed = 1000 / Math.max(12, now - drag.time);
  drag.vx = Math.max(-1600, Math.min(1600, (x - drag.x) * speed));
  drag.vy = Math.max(-1600, Math.min(1600, (y - drag.y) * speed));
  drag.x = x; drag.y = y; drag.time = now;
  if (!drag.moved && Math.hypot(x - drag.startX, y - drag.startY) > 7) {
    drag.moved = true;
    drag.card.node.classList.add('is-dragged');
  }
  requestOrbitFrame();
});
orbitScene.addEventListener('pointerleave', () => { orbitHover = orbitPointer = null; });
function finishOrbitDrag(event) {
  if (!orbitDrag || event.pointerId !== orbitDrag.id) return;
  const { card, vx, vy, time, moved } = orbitDrag;
  orbitDrag = null;
  card.node.classList.remove('is-dragged');
  if (!moved) return;
  const decay = event.type === 'pointerup' ? clamp01(1 - (performance.now() - time) / 150) : 0;
  card.velocity[0] = vx * decay;
  card.velocity[1] = vy * decay;
  card.suppressClick = true;
  setTimeout(() => { card.suppressClick = false; }, 0);
  requestOrbitFrame();
}
for (const type of ['pointerup', 'pointercancel', 'lostpointercapture']) {
  orbitScene.addEventListener(type, finishOrbitDrag);
}
for (const id of ['view-dialog', 'add-dialog', 'assistant-window']) {
  $(id).addEventListener('close', requestOrbitFrame);
}
if ('ResizeObserver' in window) new ResizeObserver(positionOrbit).observe(orbitScene);
else window.addEventListener('resize', positionOrbit);
if ('IntersectionObserver' in window) {
  new IntersectionObserver(([item]) => {
    orbitVisible = item.isIntersecting;
    if (orbitVisible) requestOrbitFrame();
    else {
      cancelAnimationFrame(orbitFrame);
      orbitFrame = 0;
      orbitPreviousTime = 0;
    }
  }).observe(orbitScene);
}
reducedMotion.addEventListener('change', () => {
  if (reducedMotion.matches) {
    introAvailable = false;
    introSpinElapsed = null;
  }
  requestOrbitFrame();
});

function renderTop10() {
  const list = top10Entries();
  const track = $('top10-track');
  if (!list.length) {
    track.replaceChildren(el('p', 'empty', 'เพิ่มเกียรติบัตรเพื่อแสดง 10 อันดับสูงสุด'));
    track.style.animation = 'none';
    return;
  }
  track.style.animation = '';
  function makeCard(entry, rank) {
    const btn = el('button', 'top10-card');
    btn.dataset.cat = entry.category;
    const thumb = el('div', 'top10-thumb');
    const rankEl = el('span', rank === 1 ? 'top10-rank is-top1' : 'top10-rank', '#' + rank);
    thumb.append(rankEl, el('span', 'top10-weight', `${entry.weight}`), artwork(entry));
    const meta = el('div', 'top10-meta');
    meta.append(el('h3', '', entry.title), el('span', 'cat-tag', entry.category));
    btn.append(thumb, meta);
    btn.dataset.viewEntry = entry.id;
    btn.onclick = () => openEntry(entry.id, btn);
    return btn;
  }
  const firstSet = list.map((e, i) => makeCard(e, i + 1));
  const secondSet = list.map((e, i) => { const clone = makeCard(e, i + 1); clone.setAttribute('aria-hidden', 'true'); clone.tabIndex = -1; return clone; });
  track.replaceChildren(...firstSet, ...secondSet);
}

function moveFilterIndicator() {
  const container = $('filters');
  const indicator = container.querySelector('.filter-indicator');
  const activeChip = container.querySelector('.chip[aria-pressed="true"]');
  if (!indicator || !activeChip) return;
  indicator.style.width = activeChip.offsetWidth + 'px';
  indicator.style.transform = `translateX(${activeChip.offsetLeft}px)`;
}

function renderFilters() {
  const container = $('filters');
  const indicator = el('div', 'filter-indicator');
  indicator.setAttribute('aria-hidden', 'true');
  const chips = categories.map(name => {
    const btn = el('button', 'chip', name);
    btn.setAttribute('aria-pressed', String(name === filter));
    btn.onclick = () => {
      filter = name;
      container.querySelectorAll('.chip').forEach(c => c.setAttribute('aria-pressed', String(c === btn)));
      moveFilterIndicator();
      renderGrid();
      scheduleScrollSync();
    };
    return btn;
  });
  container.replaceChildren(indicator, ...chips);
  requestAnimationFrame(moveFilterIndicator);
}

function matches(entry, query) {
  const passCat = filter === 'ทั้งหมด' || (filter === 'คัดเข้าพอร์ต' ? entry.selected : entry.category === filter);
  return passCat && (entry.title + ' ' + entry.category).toLocaleLowerCase('th').includes(query);
}

function renderGrid() {
  const query = $('search').value.trim().toLocaleLowerCase('th');
  const visible = sortedByWeight().filter(entry => matches(entry, query));
  if (!visible.length) {
    $('grid').replaceChildren(el('p', 'empty', entries.length ? 'ไม่พบผลงาน ลองเปลี่ยนคำค้นหรือตัวกรอง' : 'ยังไม่มีเกียรติบัตรในคลัง กดปุ่ม "+ เพิ่มเกียรติบัตร" เพื่อเริ่มต้น'));
    return;
  }
  $('grid').replaceChildren(...visible.map((entry, index) => {
    const card = el('article', 'card');
    card.dataset.cat = entry.category;
    card.dataset.shape = entry.shape || JIGSAW_PATTERN[index % JIGSAW_PATTERN.length];

    const openBtn = el('button', 'card-open');
    const thumb = el('div', 'thumb');
    thumb.append(artwork(entry));
    const meta = el('div', 'meta');
    const tags = el('div', 'meta-tags');
    tags.append(el('span', 'cat-tag', entry.category), el('span', 'weight-tag', `น้ำหนัก ${entry.weight}`));
    meta.append(el('h3', '', entry.title), tags);
    openBtn.append(thumb, meta);
    openBtn.dataset.viewEntry = entry.id;
    openBtn.onclick = () => openEntry(entry.id, openBtn);

    const star = el('button', 'btn-icon star', entry.selected ? '★' : '☆');
    star.setAttribute('aria-label', 'คัดเข้าพอร์ต ' + entry.title);
    star.setAttribute('aria-pressed', String(entry.selected));
    star.dataset.star = entry.id;
    star.onclick = () => toggleStar(entry.id, true, star);

    card.append(openBtn, star);
    return card;
  }));
  scheduleScrollSync();
}

const shelfRail = $('shelf-rail');
const shelfTrack = $('shelf-track');
const shelfPalette = [
  ['#20201f','#f9f6ee'], ['#efbd42','#252019'], ['#ddd7c9','#292620'],
  ['#4f4d47','#fffaf0'], ['#fbf6e9','#2c2820'], ['#c1b29b','#241f17']
];
let shelfItems = [], shelfIndex = -1, shelfFrame = 0, shelfStep = 0, shelfCover = 0;
let shelfDrag = null, shelfSuppressClick = false;

function drawShelf() {
  shelfFrame = 0;
  if (!shelfItems.length || !shelfStep) return;
  const position = shelfRail.scrollLeft / shelfStep;
  shelfTrack.style.perspectiveOrigin = `${shelfRail.scrollLeft + shelfRail.clientWidth / 2}px 50%`;
  const activeIndex = Math.max(0, Math.min(shelfItems.length - 1, Math.round(position)));
  if (activeIndex !== shelfIndex) {
    shelfIndex = activeIndex;
    const entry = shelfItems[shelfIndex].entry;
    $('shelf-caption').textContent = entry.title;
    $('shelf-caption-category').textContent = entry.category;
    $('shelf-prev').disabled = shelfIndex === 0;
    $('shelf-next').disabled = shelfIndex === shelfItems.length - 1;
  }
  const radius = Math.ceil((shelfRail.clientWidth + shelfCover) / (2 * shelfStep)) + 2;
  for (let i = Math.max(0, activeIndex - radius); i <= Math.min(shelfItems.length - 1, activeIndex + radius); i++) {
    const { slot, button } = shelfItems[i];
    const offset = i - position;
    const near = Math.max(0, 1 - Math.abs(offset));
    const open = near * near * (3 - 2 * near);
    // Give the front-facing cover room without changing the native scroll snap positions.
    const spread = Math.sign(offset) * Math.min(1, Math.abs(offset)) * (shelfCover - shelfStep) / 2;
    const shown = reducedMotion.matches ? Number(i === activeIndex) : open;
    button.dataset.shelfFront = String(shown > .5);
    slot.style.zIndex = String(1000 - Math.min(999, Math.round(Math.abs(offset) * 10)));
    button.style.transform = `translate3d(${spread}px,${-shown * 6}px,${shown * 18}px) rotateY(${-shown * 90}deg)`;
  }
}

function syncShelf() {
  if (!shelfFrame) shelfFrame = requestAnimationFrame(drawShelf);
}

function measureShelf() {
  if (!shelfItems.length) return;
  const previous = shelfStep ? shelfRail.scrollLeft / shelfStep : 0;
  shelfTrack.style.setProperty('--shelf-count',shelfItems.length);
  shelfTrack.style.setProperty('--shelf-viewport',shelfRail.clientWidth + 'px');
  shelfStep = shelfItems[0].slot.offsetWidth;
  shelfCover = shelfItems[0].button.querySelector('.shelf-cover').offsetWidth;
  if (shelfStep) shelfRail.scrollLeft = previous * shelfStep;
  syncShelf();
}

function renderCertificateShelf() {
  const currentId = shelfItems[shelfIndex]?.entry.id;
  const sorted = sortedByWeight();
  const trackItems = document.createDocumentFragment();
  shelfItems = sorted.map((entry, index) => {
    const slot = el('div','shelf-slot');
    const button = el('button','shelf-book');
    const [color, ink] = shelfPalette[index % shelfPalette.length];
    button.style.setProperty('--shelf-color',color);
    button.style.setProperty('--shelf-ink',ink);
    button.dataset.viewEntry = entry.id;
    button.setAttribute('aria-label','เปิดเกียรติบัตร ' + entry.title);
    const spine = el('span','shelf-face shelf-spine');
    spine.append(el('span','',entry.title));
    const cover = el('span','shelf-face shelf-cover');
    if (entry.image) {
      const preview = artwork(entry);
      preview.alt = '';
      preview.draggable = false;
      preview.addEventListener('error',() => preview.remove(),{ once:true });
      cover.append(preview);
    }
    cover.append(el('strong','',entry.title),el('small','',entry.category));
    spine.setAttribute('aria-hidden','true');
    cover.setAttribute('aria-hidden','true');
    button.append(spine,cover);
    button.onclick = () => openEntry(entry.id,button);
    slot.append(button);
    trackItems.append(slot);
    return { entry, slot, button };
  });
  shelfTrack.replaceChildren(trackItems);
  shelfRail.hidden = $('shelf-controls').hidden = !shelfItems.length;
  $('shelf-empty').hidden = Boolean(shelfItems.length);
  shelfIndex = -1;
  if (!shelfItems.length) return;
  measureShelf();
  const preserved = sorted.findIndex(entry => entry.id === currentId);
  const start = preserved >= 0 ? preserved : Math.min(4,Math.floor((shelfItems.length - 1) / 2));
  shelfRail.scrollLeft = start * shelfStep;
  drawShelf();
}

function stepShelf(step) {
  const target = Math.max(0, Math.min(shelfItems.length - 1, shelfIndex + step));
  shelfRail.scrollTo({ left:target * shelfStep, behavior:reducedMotion.matches ? 'instant' : 'smooth' });
}

$('shelf-prev').onclick = () => stepShelf(-1);
$('shelf-next').onclick = () => stepShelf(1);
shelfRail.addEventListener('scroll',syncShelf,{ passive:true });
shelfRail.addEventListener('pointerdown',event => {
  if (event.pointerType !== 'mouse' || event.button !== 0) return;
  shelfDrag = { id:event.pointerId, start:event.clientX, offset:shelfRail.scrollLeft, moved:false };
});
shelfRail.addEventListener('pointermove',event => {
  if (!shelfDrag || shelfDrag.id !== event.pointerId) return;
  const dx = event.clientX - shelfDrag.start;
  if (!shelfDrag.moved && Math.abs(dx) > 7) {
    shelfDrag.moved = true;
    shelfRail.classList.add('is-shelf-dragging');
    shelfRail.setPointerCapture(event.pointerId);
  }
  if (shelfDrag.moved) shelfRail.scrollLeft = shelfDrag.offset - dx;
});
function stopShelfDrag(event) {
  if (!shelfDrag || shelfDrag.id !== event.pointerId) return;
  const moved = shelfDrag.moved;
  shelfDrag = null;
  if (!moved) return;
  shelfRail.classList.remove('is-shelf-dragging');
  shelfSuppressClick = true;
  setTimeout(() => { shelfSuppressClick = false; },0);
  drawShelf();
  stepShelf(0);
}
for (const event of ['pointerup','pointercancel','lostpointercapture']) {
  window.addEventListener(event,stopShelfDrag);
}
shelfRail.addEventListener('click',event => {
  if (!shelfSuppressClick) return;
  event.stopPropagation();
  event.preventDefault();
},true);
if ('ResizeObserver' in window) new ResizeObserver(measureShelf).observe(shelfRail);
else window.addEventListener('resize',measureShelf);
reducedMotion.addEventListener('change',syncShelf);

const viewDialog = $('view-dialog');
const viewArt = $('view-art');
const viewPanel = $('view-panel');
const viewNav = $('view-nav');
let viewOrigin = null;
let viewCollection = null;
let viewEntries = [];
let viewAnimations = [];
let closingView = false;

function findViewOrigin(id) {
  if (viewOrigin?.isConnected && viewOrigin.dataset.viewEntry === String(id)) return viewOrigin;
  if (!viewCollection) return null;
  return [...viewCollection.querySelectorAll('[data-view-entry]')]
    .filter(node => node.dataset.viewEntry === String(id))
    .find(node => {
      const rect = node.getBoundingClientRect();
      const bounds = viewCollection.getBoundingClientRect();
      return rect.right > Math.max(bounds.left, 0) && rect.left < Math.min(bounds.right, innerWidth)
        && rect.bottom > 0 && rect.top < innerHeight;
    }) || null;
}

function certificateTransition(origin, artRect = viewArt.getBoundingClientRect()) {
  if (!origin?.isConnected) return null;
  const selector = origin.classList.contains('shelf-book')
    ? origin.dataset.shelfFront === 'true' ? '.shelf-cover' : '.shelf-spine'
    : 'figure, .top10-thumb, .thumb';
  const card = origin.querySelector(selector) || origin;
  const from = card.getBoundingClientRect();
  if (from.width < 2 || from.height < 2 || from.right < 0 || from.left > innerWidth
      || from.bottom < 0 || from.top > innerHeight || artRect.width < 2 || artRect.height < 2) return null;
  const dx = from.left + from.width / 2 - artRect.left - artRect.width / 2;
  const dy = from.top + from.height / 2 - artRect.top - artRect.height / 2;
  const scale = Math.min(from.width / artRect.width, from.height / artRect.height);
  return `translate3d(${dx}px,${dy}px,0) rotateY(${dx < 0 ? -23 : 23}deg) rotateZ(${dx < 0 ? -8 : 8}deg) scale(${scale})`;
}

function playViewAnimation(node, keyframes, options) {
  const animation = node.animate(keyframes, options);
  viewAnimations.push(animation);
  return animation;
}

function clearViewAnimations() {
  for (const animation of viewAnimations) animation.cancel();
  viewAnimations = [];
}

function renderEntryDetail(entry, origin) {
  viewed = entry.id;
  $('view-title').textContent = entry.title;
  const image = artwork(entry);
  const sourceImage = origin?.querySelector('img');
  const ratio = sourceImage?.naturalWidth && sourceImage.naturalHeight
    ? sourceImage.naturalWidth / sourceImage.naturalHeight : 1.52;
  viewArt.style.setProperty('--view-ratio', Math.max(.46, Math.min(2.6, ratio)));
  if (image instanceof HTMLImageElement) {
    image.loading = 'eager';
    image.addEventListener('load', () => {
      const actual = Math.max(.46, Math.min(2.6, image.naturalWidth / image.naturalHeight));
      if (!viewArt.contains(image) || actual === ratio) return;
      // Wait for the shared-element movement before changing the frame's dimensions.
      const animation = viewAnimations.find(item => item.effect.target === viewArt);
      const update = () => { if (viewArt.contains(image)) viewArt.style.setProperty('--view-ratio', actual); };
      if (animation) animation.finished.then(update, update);
      else update();
    }, { once:true });
    image.addEventListener('error', () => {
      if (viewArt.contains(image)) {
        viewArt.style.setProperty('--view-ratio', 1.52);
        viewArt.replaceChildren(artwork({ ...entry, image:'' }));
      }
    }, { once:true });
  }
  viewArt.replaceChildren(image);
  const meta = $('view-meta');
  meta.textContent = entry.category;
  meta.dataset.cat = entry.category;
  $('view-weight').textContent = `${entry.weight} / 100`;
  const index = viewEntries.findIndex(item => item.id === viewed);
  const multiple = viewEntries.length > 1;
  viewNav.hidden = $('view-position-group').hidden = !multiple;
  $('view-position').textContent = `${index + 1} / ${viewEntries.length}`;
  $('view-status').textContent = '';
  updateDialogStar(entry);
}

function openEntry(id, origin) {
  if (viewDialog.open) return;
  const entry = entries.find(item => item.id === id);
  if (!entry) return;
  viewOrigin = origin;
  viewCollection = origin?.closest('#certificate-orbit, #top10-track, #grid, #shelf-rail');
  const shelfView = viewCollection === shelfRail;
  viewDialog.toggleAttribute('data-simple', shelfView);
  const query = $('search').value.trim().toLocaleLowerCase('th');
  viewEntries = viewCollection?.id === 'grid'
    ? sortedByWeight().filter(item => matches(item, query))
    : shelfView ? sortedByWeight() : top10Entries();
  if (!viewEntries.some(item => item.id === id)) viewEntries = [entry];
  renderEntryDetail(entry, origin);
  viewDialog.showModal();
  viewDialog.scrollTop = 0;
  if (reducedMotion.matches) return;
  const from = certificateTransition(origin) || 'translateY(36px) rotateX(12deg) scale(.92)';
  playViewAnimation(viewArt, [
    { transform:from, opacity:.45 },
    { transform:'translateZ(18px) rotateY(-3deg) scale(1.025)', opacity:1, offset:.78 },
    { transform:'none', opacity:1 }
  ], { duration:690, easing:'cubic-bezier(.16,1,.3,1)' });
  [...viewPanel.children, viewNav].forEach((node, i) => {
    playViewAnimation(node, [{ opacity:0, transform:'translateY(13px)' }, { opacity:1, transform:'none' }],
      { duration:460, delay:160+i*49, fill:'backwards', easing:'cubic-bezier(.16,1,.3,1)' });
  });
}

function navigateEntry(step) {
  if (closingView || viewEntries.length < 2) return;
  const index = viewEntries.findIndex(item => item.id === viewed);
  const next = viewEntries[(index + step + viewEntries.length) % viewEntries.length];
  const entry = entries.find(item => item.id === next.id);
  if (!entry) return;
  clearViewAnimations();
  renderEntryDetail(entry, findViewOrigin(entry.id));
  if (reducedMotion.matches) return;
  playViewAnimation(viewArt, [
    { transform:`translateX(${step * 55}px) rotateY(${step * 24}deg) scale(.93)`, opacity:0 },
    { transform:'none', opacity:1 }
  ], { duration:490, easing:'cubic-bezier(.16,1,.3,1)' });
  playViewAnimation(viewPanel, [{ opacity:0, transform:'translateY(9px)' }, { opacity:1, transform:'none' }],
    { duration:420, easing:'cubic-bezier(.16,1,.3,1)' });
}

function closeEntryDetail() {
  if (!viewDialog.open || closingView) return;
  if (reducedMotion.matches) {
    viewDialog.close();
    return;
  }
  closingView = true;
  const transform = getComputedStyle(viewArt).transform;
  const opacity = getComputedStyle(viewArt).opacity;
  clearViewAnimations();
  const destination = certificateTransition(findViewOrigin(viewed)) || 'translateY(24px) scale(.94)';
  viewDialog.classList.add('is-closing');
  playViewAnimation(viewPanel, [{ opacity:1 }, { opacity:0 }], { duration:180, fill:'forwards' });
  playViewAnimation(viewNav, [{ opacity:1 }, { opacity:0 }], { duration:180, fill:'forwards' });
  const end = playViewAnimation(viewArt, [
    { transform, opacity }, { transform:destination, opacity:0 }
  ], { duration:320, fill:'forwards', easing:'cubic-bezier(.32,0,.45,1)' });
  end.finished.then(() => { if (viewDialog.open && closingView) viewDialog.close(); }, () => {});
}

$('view-prev').onclick = () => navigateEntry(-1);
$('view-next').onclick = () => navigateEntry(1);
$('view-close').onclick = closeEntryDetail;
viewDialog.addEventListener('cancel', event => {
  event.preventDefault();
  closeEntryDetail();
});
viewDialog.addEventListener('click', event => {
  if (!event.target.closest('#view-art, #view-panel, #view-close, #view-nav')) closeEntryDetail();
});
viewDialog.addEventListener('keydown', event => {
  if (event.key !== 'ArrowLeft' && event.key !== 'ArrowRight') return;
  event.preventDefault();
  navigateEntry(event.key === 'ArrowLeft' ? -1 : 1);
});
viewDialog.addEventListener('close', () => {
  const target = findViewOrigin(viewed) || (viewOrigin?.isConnected ? viewOrigin : null);
  const collection = viewCollection;
  clearViewAnimations();
  viewDialog.classList.remove('is-closing');
  closingView = false;
  viewEntries = [];
  viewCollection = viewOrigin = viewed = null;
  const fallback = collection === shelfRail ? $('shelf-title') : collection?.id === 'grid' ? $('search') : $('featured-add');
  (target || fallback).focus({ preventScroll:true });
});

function updateDialogStar(entry) {
  $('view-star').textContent = entry.selected ? '★ อยู่ในพอร์ตแล้ว' : '☆ คัดเข้าพอร์ต';
  $('view-star').setAttribute('aria-pressed', String(entry.selected));
}

async function toggleStar(id, restoreFocus = false, triggerEl = null) {
  const body = new FormData();
  body.append('csrf_token', CSRF_TOKEN);
  body.append('id', id);
  try {
    const res = await fetch('/user/?action=star', { method: 'POST', body });
    const data = await res.json();
    if (!res.ok || !data.ok) throw new Error(data.error || 'Error');
    entries = entries.map(e => e.id === id ? { ...e, selected: data.selected } : e);
    const changed = entries.find(e => e.id === id);
    if (changed.selected) spawnSparks(triggerEl || $('view-star'));
    if (viewDialog.open && viewed === id) updateDialogStar(changed);
    updateStats();
    renderGrid();
    if (restoreFocus) {
      const rewritten = [...$('grid').querySelectorAll('button[data-star]')].find(b => b.dataset.star === id);
      if (rewritten) { rewritten.classList.add('pop'); rewritten.focus(); }
    }
    announce(changed.selected ? 'คัดผลงานเข้าพอร์ตแล้ว' : 'นำผลงานออกจากพอร์ตแล้ว');
  } catch { announce('บันทึกสถานะไม่สำเร็จ กรุณาลองใหม่'); }
}

$('view-delete').onclick = async () => {
  const id = viewed;
  if (closingView || !id || !confirm('ต้องการลบเกียรติบัตรนี้ใช่หรือไม่?')) return;
  const body = new FormData();
  body.append('csrf_token', CSRF_TOKEN);
  body.append('id', id);
  $('view-delete').disabled = true;
  try {
    const res = await fetch('/user/?action=delete', { method: 'POST', body });
    const data = await res.json();
    if (!res.ok || !data.ok) throw new Error();
    entries = entries.filter(e => e.id !== id);
    if (viewed === id && viewDialog.open) viewDialog.close();
    else viewEntries = viewEntries.filter(entry => entry.id !== id);
    buildCertificateOrbit();
    renderTop10();
    renderCertificateShelf();
    renderGrid();
    announce('ลบเกียรติบัตรแล้ว');
  } catch { announce('ลบข้อมูลไม่สำเร็จ กรุณาลองใหม่'); }
  finally { $('view-delete').disabled = false; }
};

const tool = $('assistant-window'), frame = $('assistant-frame');
window.addEventListener('message', event => {
  if (event.origin !== location.origin || event.source !== frame.contentWindow) return;
  const m = event.data || {};
  if (m.type === 'mali-close') tool.close();
  if (m.type === 'mali-size') {
    tool.classList.toggle('large', !!m.large);
    frame.contentWindow.postMessage({ type: 'mali-size', large: tool.classList.contains('large') }, location.origin);
  }
  if (m.type === 'mali-saved' && m.entry?.id) {
    entries = [m.entry, ...entries.filter(x => x.id !== m.entry.id)];
    buildCertificateOrbit(); renderTop10(); renderCertificateShelf(); renderFilters(); renderGrid();
  }
});

function resetUploadUI() {
  $('upload-preview').removeAttribute('src');
  $('upload-preview').classList.remove('show');
  $('upload-label').textContent = 'เลือกรูปเกียรติบัตร';
}
$('weight').oninput = () => $('weight-display').textContent = $('weight').value;
$('file').onchange = () => {
  const file = $('file').files[0];
  resetUploadUI();
  $('add-error').textContent = '';
  if (!file) return;
  if (!allowedTypes.includes(file.type) || file.size > 12582912) {
    $('file').value = '';
    $('add-error').textContent = 'เลือกรูป JPG, PNG หรือ WebP ไม่เกิน 12 MB';
    return;
  }
  const reader = new FileReader();
  reader.onload = () => {
    if ($('file').files[0] !== file) return;
    $('upload-label').textContent = file.name;
    $('upload-preview').src = reader.result;
    $('upload-preview').classList.add('show');
  };
  reader.readAsDataURL(file);
};
const uploadZone = $('upload-zone');
['dragenter', 'dragover'].forEach(ev => uploadZone.addEventListener(ev, () => uploadZone.classList.add('dragover')));
['dragleave', 'drop'].forEach(ev => uploadZone.addEventListener(ev, () => uploadZone.classList.remove('dragover')));

$('certificate-form').addEventListener('submit', async event => {
  event.preventDefault();
  const title = $('title').value.trim();
  const error = $('add-error');
  error.textContent = '';
  if (!title) { error.textContent = 'กรอกชื่อผลงานก่อนบันทึก'; $('title').focus(); return; }
  const formData = new FormData(event.target);
  formData.append('csrf_token', CSRF_TOKEN);
  $('save').disabled = true;
  try {
    const original = formData.get('file');if(original instanceof File && original.size) formData.set('file',await window.suuWebp(original));
    const res = await fetch('/user/?action=add', { method: 'POST', body: formData });
    const data = await res.json();
    if (!res.ok || !data.ok) { error.textContent = data.error || 'บันทึกไม่สำเร็จ'; return; }
    entries = [data.entry, ...entries];
    event.target.reset();
    $('weight').value = '80';
    $('weight-display').textContent = '80';
    resetUploadUI();
    $('add-dialog').close();
    filter = 'ทั้งหมด';
    $('search').value = '';
    buildCertificateOrbit();
    renderTop10();
    renderCertificateShelf();
    renderFilters();
    renderGrid();
    announce('บันทึกเกียรติบัตรลงฐานข้อมูลแล้ว');
  } catch { error.textContent = 'เกิดข้อผิดพลาดในการเชื่อมต่อเซิร์ฟเวอร์'; }
  finally { $('save').disabled = false; }
});

function openAddDialog() {
  $('add-error').textContent = '';
  $('add-dialog').showModal();
  $('add-dialog').scrollTop = 0;
  $('file').focus({ preventScroll: true });
}
$('add').onclick = openAddDialog;
$('hero-add-btn').onclick = openAddDialog;
$('featured-add').onclick = openAddDialog;
if ($('hdr-search-btn')) {
  $('hdr-search-btn').onclick = () => {
    $('library').scrollIntoView({ behavior: 'smooth', block: 'start' });
    setTimeout(() => $('search').focus({ preventScroll: true }), 420);
  };
}
$('search').oninput = renderGrid;
$('view-star').onclick = () => { if (!closingView) toggleStar(viewed, false, $('view-star')); };
for (const btn of document.querySelectorAll('[data-close]')) btn.onclick = () => btn.closest('dialog').close();
for (const dialog of document.querySelectorAll('dialog:not(#view-dialog)')) dialog.onclick = e => { if (e.target === dialog) dialog.close(); };

for (const link of document.querySelectorAll('.bento-actions a[href^="#"]')) {
  link.addEventListener('click', event => {
    const target = link.getAttribute('href');
    if (!target || !target.startsWith('#')) return;
    const section = document.querySelector(target);
    if (!section) return;
    event.preventDefault();
    if (target === '#featured') { window.scrollTo({ top: 0, behavior: 'smooth' }); return; }
    requestAnimationFrame(() => section.scrollIntoView({ behavior: 'smooth', block: 'start' }));
  });
}

// ===== scroll-linked animation engine (60fps rAF synced to user scroll) =====
let scrollTicking = false;
function syncScrollAnimations() {
  scrollTicking = false;
  const y = window.scrollY;
  const vh = window.innerHeight || 1;
  if (reducedMotion.matches) return;

  // Ambient background parallax
  const heroP = clamp01(y / (vh * 0.65));
  document.documentElement.style.setProperty('--hero-p', heroP.toFixed(4));

  // 2) Top10 horizontal scroll-linked parallax glide
  const top10Sec = $('top10');
  if (top10Sec) {
    const r = top10Sec.getBoundingClientRect();
    const prog = clamp01((vh - r.top) / (vh + r.height));
    const shift = (prog - 0.5) * -72;
    document.documentElement.style.setProperty('--top10-shift', `${shift.toFixed(1)}px`);
  }

  // 3) Bento summary cards smooth scroll-in progress
  document.querySelectorAll('.bento-card').forEach((card, idx) => {
    const r = card.getBoundingClientRect();
    const stagger = idx * 42;
    const sp = easeOutCubic(clamp01((vh - (r.top + stagger)) / (vh * 0.32)));
    card.style.setProperty('--sp', sp.toFixed(3));
  });

  // 4) Section heading reveals linked to scroll position
  document.querySelectorAll('.reveal').forEach(node => {
    const r = node.getBoundingClientRect();
    const rp = easeOutCubic(clamp01((vh - r.top) / (vh * 0.28)));
    node.style.setProperty('--rp', rp.toFixed(3));
  });

  // 5) Library cards smooth scroll-linked arrival
  document.querySelectorAll('#grid .card').forEach(card => {
    const r = card.getBoundingClientRect();
    const cp = easeOutCubic(clamp01((vh - r.top) / (vh * 0.30)));
    card.style.setProperty('--cp', cp.toFixed(3));
  });
}

function scheduleScrollSync() {
  if (!scrollTicking) {
    scrollTicking = true;
    requestAnimationFrame(syncScrollAnimations);
  }
}

window.addEventListener('scroll', scheduleScrollSync, { passive: true });
window.addEventListener('resize', () => { moveFilterIndicator(); scheduleScrollSync(); });

$('dock-add').onclick = openAddDialog;

const headerNavigation = new URL(window.location.href);
const headerAction = headerNavigation.searchParams.get('header');
if (headerAction === 'add' || headerAction === 'search') {
  headerNavigation.searchParams.delete('header');
  history.replaceState(history.state, '', headerNavigation);
  if (headerAction === 'add') openAddDialog();
  else $('hdr-search-btn').click();
}

buildCertificateOrbit();
renderTop10();
renderCertificateShelf();
renderFilters();
renderGrid();
syncScrollAnimations();
document.fonts?.ready?.then(() => { moveFilterIndicator(); scheduleScrollSync(); });
</script>
</body>
</html>