<?php
declare(strict_types=1);
define('SUU_APP', true);
require_once dirname(__DIR__) . '/config/db.php';

header('Cache-Control: private, no-store');
suu_start_session();
$pdo = suu_db();
require_once dirname(__DIR__).'/config/remember.php';
if ($_SERVER['REQUEST_METHOD']!=='POST' || isset($_POST['accept_terms'])) suu_restore_device($pdo);

$oauth        = suu_oauth_config();
$clientID     = $oauth['client_id'];
$clientSecret = $oauth['client_secret'];
$redirectUri  = $oauth['redirect_uri'];

$en=($_GET['lang']??'')==='en';
$error = '';

// ออกจากระบบ
if ($_SERVER['REQUEST_METHOD']==='POST' && isset($_POST['logout'])) {
    if (!suu_verify_csrf((string)($_POST['csrf_token']??''))) {http_response_code(403);exit;} 
    suu_forget_device($pdo);
    $_SESSION = [];
    if (ini_get('session.use_cookies')) {
        $params = session_get_cookie_params();
        setcookie(session_name(), '', time() - 42000, $params['path'], $params['domain'], $params['secure'], $params['httponly']);
    }
    session_destroy();
    header('Location: /user/login');
    exit;
}

// ถ้าล็อกอินอยู่แล้ว ให้ไปหน้าหลักทันที
require_once dirname(__DIR__).'/config/legal.php';
if (isset($_SESSION['user']['id'])) {
    try {
        if (!suu_legal_ok($pdo,(int)$_SESSION['user']['id'])) {
            if ($_SERVER['REQUEST_METHOD']==='POST' && isset($_POST['accept_terms']) && ($_POST['terms']??'')==='1' && ($_POST['privacy']??'')==='1' && suu_verify_csrf((string)($_POST['csrf_token']??''))) {
                suu_legal_record($pdo,(int)$_SESSION['user']['id']);
            } else {
                header('Content-Type: text/html; charset=UTF-8');
                echo '<!doctype html><html lang="th"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><link rel="stylesheet" href="/assets/public/site.css"><main class="wrap page-intro"><h1>ยืนยันข้อกำหนด / Accept terms</h1><form method="post"><input type="hidden" name="csrf_token" value="'.htmlspecialchars(suu_csrf_token(),ENT_QUOTES).'"><p><label><input type="checkbox" name="terms" value="1" required> ยอมรับ / I accept <a href="/terms/" target="_blank" rel="noopener">เงื่อนไขการใช้งาน / Terms</a></label></p><p><label><input type="checkbox" name="privacy" value="1" required> รับทราบ / I acknowledge <a href="/privacy/" target="_blank" rel="noopener">นโยบายความเป็นส่วนตัว / Privacy policy</a></label></p><button class="button" name="accept_terms" value="1">ดำเนินการต่อ / Continue</button></form><form action="/user/login" method="post"><input type="hidden" name="csrf_token" value="'.htmlspecialchars(suu_csrf_token(),ENT_QUOTES).'"><button name="logout" value="1">ออกจากระบบ / Sign out</button></form></main></html>';exit;
            }
        }
    } catch(Throwable $e){http_response_code(503);exit('Service unavailable: legal migration required');}

    $next=$_SESSION['user_next']??'/user/';unset($_SESSION['user_next']);
    header('Location: '.(in_array($next,['/user/','/user/museum','/user/ai','/user/recovery'],true)?$next:'/user/'));
    exit;
}

// ==========================================
// 3. รับค่า Callback จาก Google
// ==========================================
if (isset($_GET['code'])) {
    if (($_SESSION['oauth_legal']??'')!==SUU_TERMS_VERSION.'|'.SUU_PRIVACY_VERSION || empty($_GET['state']) || empty($_SESSION['oauth_state']) || !hash_equals((string)$_SESSION['oauth_state'], (string)$_GET['state'])) {
        $error = 'เซสชันการยืนยันตัวตนไม่ถูกต้อง กรุณาลองเข้าสู่ระบบใหม่อีกครั้ง';
    } else {
        unset($_SESSION['oauth_state'],$_SESSION['oauth_legal']);
        $tokenUrl = 'https://oauth2.googleapis.com/token';
        $postData = [
            'code'          => $_GET['code'],
            'client_id'     => $clientID,
            'client_secret' => $clientSecret,
            'redirect_uri'  => $redirectUri,
            'grant_type'    => 'authorization_code',
        ];

        $ch = curl_init($tokenUrl);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch,CURLOPT_TIMEOUT,20);
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($postData));
        $response = curl_exec($ch);
        $curlErr  = curl_error($ch);
        curl_close($ch);

        if ($curlErr) {
            $error = 'ไม่สามารถเชื่อมต่อ Google ได้';
        } else {
            $tokenData = json_decode((string)$response, true);

            if (!empty($tokenData['access_token'])) {
                $ch = curl_init('https://www.googleapis.com/oauth2/v3/userinfo');
                curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch,CURLOPT_TIMEOUT,20);
                curl_setopt($ch, CURLOPT_HTTPHEADER, [
                    'Authorization: Bearer ' . $tokenData['access_token'],
                ]);
                $userResponse = curl_exec($ch);
                curl_close($ch);

                $userInfo = json_decode((string)$userResponse, true);

                if (!empty($userInfo['sub']) && ($userInfo['email_verified']??false) === true && filter_var($userInfo['email']??'',FILTER_VALIDATE_EMAIL)) {
                    $sub     = (string)$userInfo['sub'];
                    $name    = (string)($userInfo['name'] ?? 'ผู้ใช้งาน');
                    $email   = (string)($userInfo['email'] ?? '');
                    $picture = (string)($userInfo['picture'] ?? '');

                    $pdo->beginTransaction();
                    $lookup=$pdo->prepare('SELECT id FROM users WHERE google_sub=? FOR UPDATE');
                    $lookup->execute([$sub]); $existing=$lookup->fetchColumn();
                    if ($existing) {
                        $control=suu_lock_user($pdo,(int)$existing);
                        if ((int)$control['disabled']) {
                            $pdo->rollBack();
                            http_response_code(403);
                            exit('บัญชีนี้ถูกระงับหรือย้ายแล้ว กรุณาติดต่อผู้ดูแลระบบ');
                        }
                        $pdo->prepare('UPDATE users SET name=?,email=?,picture=?,last_login=NOW() WHERE id=?')->execute([$name,$email,$picture,$existing]);
                    } else {
                        $pdo->prepare('INSERT INTO users(google_sub,name,email,picture,last_login) VALUES(?,?,?,?,NOW())')->execute([$sub,$name,$email,$picture]);
                        suu_event($pdo,(int)$pdo->lastInsertId(),'account_created');
                    }
                    // ดึงรหัสผู้ใช้ในระบบ
                    $userStmt = $pdo->prepare('SELECT id, google_sub, name, email, picture FROM users WHERE google_sub = :sub LIMIT 1');
                    $userStmt->execute([':sub' => $sub]);
                    $dbUser = $userStmt->fetch();

                    if ($dbUser) {
                        suu_legal_record($pdo,(int)$dbUser['id']);
                        session_regenerate_id(true);
                        $_SESSION['user'] = [
                            'id'      => (int)$dbUser['id'],
                            'sub'     => $dbUser['google_sub'],
                            'name'    => $dbUser['name'],
                            'email'   => $dbUser['email'],
                            'picture' => $dbUser['picture'],
                        ];
                        unset($_SESSION['oauth_state']);
                        $_SESSION['user_version']=(int)suu_control($pdo,(int)$dbUser['id'])['version'];
                        suu_activity($pdo,(int)$dbUser['id']);
                        suu_remember_device($pdo, (int)$dbUser['id']);
                        $pdo->commit();
                        $next=$_SESSION['user_next']??'/user/'; unset($_SESSION['user_next']);
                        header('Location: '.(in_array($next,['/user/','/user/museum','/user/ai','/user/recovery'],true)?$next:'/user/'));
                        exit;
                    }
                    $pdo->rollBack();
                    $error = 'ไม่สามารถสร้างเซสชันผู้ใช้ได้';
                } else {
                    $error = 'ไม่สามารถดึงข้อมูลโปรไฟล์จาก Google ได้';
                }
            } else {
                $error = 'แลก Token ไม่สำเร็จ กรุณาลองใหม่';
            }
        }
    }
}

// สร้างลิงก์สำหรับปุ่มเข้าสู่ระบบด้วย Google
if ($_SERVER['REQUEST_METHOD']==='POST' && isset($_POST['oauth_start'])) {
if (!suu_verify_csrf((string)($_POST['csrf_token']??'')) || ($_POST['terms']??'')!=='1' || ($_POST['privacy']??'')!=='1') {http_response_code(403);exit('Please accept the terms and acknowledge the privacy policy');}
$_SESSION['oauth_state'] = bin2hex(random_bytes(32));
$_SESSION['oauth_legal']=SUU_TERMS_VERSION.'|'.SUU_PRIVACY_VERSION;
$authUrl = 'https://accounts.google.com/o/oauth2/v2/auth?' . http_build_query([
    'client_id'     => $clientID,
    'redirect_uri'  => $redirectUri,
    'response_type' => 'code',
    'scope'         => 'openid email profile',
    'state'         => $_SESSION['oauth_state'],
    'prompt'        => 'select_account',
]);
header('Location: '.$authUrl);exit;
}
?>
<!doctype html>
<html lang="<?=$en?'en':'th'?>">
<head>
<meta charset="utf-8">
<meta name="robots" content="noindex, nofollow, noarchive">
<meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
<meta name="theme-color" content="#f5f5f2">
<title>เข้าสู่ระบบ — suu</title>

<style>
:root{
  color-scheme:light;
  --paper:#f5f5f2;
  --surface:#ffffff;
  --surface-soft:#faf9f5;
  --ink:#20201f;
  --muted:#69665e;
  --line:rgba(32,32,31,.09);
  --line-strong:rgba(32,32,31,.15);
  --yellow:#ffaf00;
  --yellow-soft:#ffcf57;
  --yellow-pale:#fff5d6;
  --ease:cubic-bezier(.16,1,.3,1);
  --spring:cubic-bezier(.24,1.28,.48,1);
  --font:"Suu Rounded","Leelawadee UI",Tahoma,system-ui,sans-serif;
}
*,*::before,*::after{box-sizing:border-box}
html,body{margin:0;min-height:100%}
body{
  min-height:100svh;
  display:flex;
  flex-direction:column;
  color:var(--ink);
  background:
    radial-gradient(600px circle at 12% 10%, rgba(255,214,102,.18), transparent 65%),
    var(--paper);
  font-family:var(--font);
  line-height:1.6;
  -webkit-font-smoothing:antialiased;
  padding-inline:env(safe-area-inset-left) env(safe-area-inset-right);
}
h1,h2,p{margin:0}
.logo-defs{position:absolute;width:0;height:0;overflow:hidden;pointer-events:none}
.site-head,.login-layout,.site-foot{width:min(1160px,calc(100% - 64px));margin-inline:auto}
.site-head{display:flex;align-items:center;min-height:84px;border-bottom:1px solid var(--line)}
.main-logo{display:block;width:62px;height:auto;color:var(--ink);animation:logo-arrival .68s var(--spring) both}
.login-layout{
  flex:1;
  display:grid;
  grid-template-columns:minmax(0,1.22fr) minmax(0,.96fr);
  gap:clamp(36px,6vw,88px);
  align-items:center;
  padding-block:34px;
}

/* =========================================================
   LEFT PANEL — Modern Minimal Gallery + Sunflower + Mali AI
   ========================================================= */
.intro{
  --mx:0px;
  --my:0px;
  --rx:0deg;
  --ry:0deg;
  --flower-turn:0deg;
  --accent-tint:#fff4d1;
  --accent-dot:#ffaf00;
  --art-stroke:#20201f;
  position:relative;
  overflow:hidden;
  isolation:isolate;
  min-height:clamp(490px,68vh,640px);
  display:flex;
  flex-direction:column;
  justify-content:space-between;
  padding:clamp(22px,3.2vw,36px);
  border:1px solid var(--line);
  border-radius:30px;
  background:var(--surface);
  box-shadow:
    0 28px 64px -34px rgba(32,32,31,.16),
    0 8px 20px -12px rgba(32,32,31,.06),
    inset 0 1px 0 rgba(255,255,255,.9);
  cursor:pointer;
  -webkit-tap-highlight-color:transparent;
  animation:panel-arrival .9s var(--ease) both;
  transition:box-shadow .45s var(--ease), border-color .35s var(--ease);
}
.intro:hover{
  border-color:rgba(32,32,31,.14);
  box-shadow:
    0 34px 72px -34px rgba(32,32,31,.2),
    0 10px 24px -12px rgba(32,32,31,.08);
}

/* Ultra-clean dot grid + soft breathing aurora glow */
.intro::before{
  content:"";
  position:absolute;
  inset:0;
  z-index:-2;
  pointer-events:none;
  background-image:radial-gradient(rgba(32,32,31,.075) 1px, transparent 1px);
  background-size:22px 22px;
  mask-image:radial-gradient(ellipse 82% 76% at 50% 42%, #000 18%, transparent 86%);
  opacity:.75;
}
.ambient-glow{
  position:absolute;
  inset:-20%;
  z-index:-3;
  pointer-events:none;
  background:
    radial-gradient(circle at 72% 28%, var(--accent-tint) 0%, transparent 44%),
    radial-gradient(circle at 24% 68%, rgba(244,242,235,.95) 0%, transparent 48%);
  transition:background .8s var(--ease);
  animation:glow-drift 11s ease-in-out infinite alternate;
}

/* Top minimal pill bar */
.intro-top{
  position:relative;
  z-index:4;
  display:flex;
  align-items:center;
  justify-content:space-between;
  gap:10px;
  animation:rise .72s var(--ease) .16s both;
}
.pill-badge{
  display:inline-flex;
  align-items:center;
  gap:8px;
  padding:7px 13px;
  border-radius:999px;
  background:rgba(255,255,255,.88);
  border:1px solid var(--line);
  backdrop-filter:blur(10px);
  -webkit-backdrop-filter:blur(10px);
  font-size:12px;
  font-weight:600;
  color:var(--ink);
  box-shadow:0 8px 18px -12px rgba(32,32,31,.22);
}
.status-dot{
  width:7px;
  height:7px;
  border-radius:50%;
  background:var(--accent-dot);
  box-shadow:0 0 0 0 rgba(255,175,0,.55);
  animation:pulse-ring 2.4s ease-out infinite;
  transition:background .4s var(--ease);
}
.pill-icon-btn{
  display:grid;
  place-items:center;
  width:34px;
  height:34px;
  border-radius:50%;
  background:rgba(255,255,255,.9);
  border:1px solid var(--line);
  box-shadow:0 8px 18px -12px rgba(32,32,31,.22);
  transition:transform .45s var(--spring), border-color .25s;
}
.pill-icon-btn svg{width:17px;height:17px;animation:slow-spin 18s linear infinite}
.intro:hover .pill-icon-btn{transform:scale(1.08);border-color:rgba(255,175,0,.45)}

/* Interactive 3D gallery stage */
.stage{
  position:relative;
  flex:1;
  display:grid;
  place-items:center;
  min-height:clamp(250px,34vh,340px);
  margin-block:6px;
  perspective:1100px;
  user-select:none;
}
.stage-tilt{
  position:relative;
  width:min(100%,410px);
  height:100%;
  min-height:inherit;
  transform-style:preserve-3d;
  transform:rotateX(var(--rx)) rotateY(var(--ry));
  transition:transform .55s var(--ease);
}

/* Concentric minimal orbit rings */
.orbit-ring{
  position:absolute;
  left:50%;
  top:50%;
  border-radius:50%;
  border:1px dashed rgba(32,32,31,.09);
  transform:translate(-50%,-50%);
  pointer-events:none;
}
.ring-outer{
  width:clamp(250px,34vw,356px);
  aspect-ratio:1;
  animation:ring-in .95s var(--ease) .1s both, slow-spin 42s linear infinite;
}
.ring-inner{
  width:clamp(196px,26vw,270px);
  aspect-ratio:1;
  border-style:solid;
  border-color:rgba(32,32,31,.055);
  animation:ring-in .95s var(--ease) .18s both;
}
.orbit-node{
  position:absolute;
  top:-4px;
  left:50%;
  width:8px;
  height:8px;
  border-radius:50%;
  background:var(--yellow);
  transform:translateX(-50%);
  box-shadow:0 0 0 4px rgba(255,175,0,.18);
}
.orbit-node-dark{
  top:auto;
  bottom:-3px;
  width:6px;
  height:6px;
  background:var(--ink);
  box-shadow:0 0 0 3px rgba(32,32,31,.08);
}

/* Heliotropic Minimal Sunflower (tracks pointer & blooms!) */
.sunflower-wrap{
  position:absolute;
  right:clamp(2px,3vw,26px);
  top:clamp(0px,1.5vw,16px);
  width:clamp(112px,14.5vw,156px);
  aspect-ratio:1;
  z-index:2;
  transform:
    translate3d(calc(var(--mx) * -.38), calc(var(--my) * -.38), 26px)
    rotate(var(--flower-turn));
  transition:transform .48s var(--ease);
  animation:flower-bloom 1.05s var(--spring) .22s both;
  filter:drop-shadow(0 16px 24px rgba(209,138,0,.22));
}
.sunflower-svg{
  display:block;
  width:100%;
  height:100%;
  overflow:visible;
  animation:flower-sway 6.5s ease-in-out infinite;
}
.sf-petals-outer{transform-origin:100px 100px;animation:slow-spin 36s linear infinite}
.sf-petals-inner{transform-origin:100px 100px;animation:slow-spin-rev 28s linear infinite}
.sf-core{transform-origin:100px 100px;animation:core-breathe 4.4s ease-in-out infinite}
.intro.is-pulsing .sunflower-svg{
  animation:flower-pop .72s var(--spring);
}

/* Subtle stem arc connecting sunflower into the gallery composition */
.sunflower-stem{
  position:absolute;
  right:clamp(54px,7.6vw,88px);
  top:clamp(68px,9vw,106px);
  width:56px;
  height:110px;
  z-index:1;
  pointer-events:none;
  opacity:.72;
  animation:rise .9s var(--ease) .32s both;
}

/* Stacked Museum Gallery Frame */
.museum-stack{
  position:absolute;
  left:50%;
  top:52%;
  width:clamp(210px,28vw,278px);
  aspect-ratio:1.18/1;
  transform:translate(-56%,-50%) translate3d(calc(var(--mx) * .28), calc(var(--my) * .28), 32px);
  transform-style:preserve-3d;
  transition:transform .5s var(--ease);
  z-index:3;
}
.frame-back{
  position:absolute;
  inset:0;
  border-radius:22px;
  background:#f8f5ec;
  border:1px solid rgba(32,32,31,.09);
  box-shadow:0 20px 36px -22px rgba(32,32,31,.18);
  transform:rotate(-8.5deg) translate(-16px, 8px) translateZ(-16px);
  transform-origin:center bottom;
  transition:transform .58s var(--spring);
  animation:back-frame-in .92s var(--spring) .16s both;
}
.frame-back::after{
  content:"";
  position:absolute;
  inset:14px;
  border-radius:12px;
  border:1px dashed rgba(32,32,31,.12);
}
.intro:hover .frame-back{
  transform:rotate(-13deg) translate(-28px, 12px) translateZ(-16px);
}

.frame-front{
  position:relative;
  width:100%;
  height:100%;
  padding:13px 13px 12px;
  border-radius:22px;
  background:#ffffff;
  border:1px solid rgba(32,32,31,.1);
  box-shadow:
    0 26px 46px -24px rgba(32,32,31,.24),
    0 4px 12px -6px rgba(32,32,31,.08);
  display:flex;
  flex-direction:column;
  gap:10px;
  transform:rotate(1.5deg);
  transition:transform .55s var(--spring), box-shadow .4s var(--ease);
  animation:front-frame-in .96s var(--spring) .22s both;
}
.intro:hover .frame-front{
  transform:rotate(0deg) translateY(-4px);
  box-shadow:
    0 32px 54px -24px rgba(32,32,31,.28),
    0 8px 18px -8px rgba(32,32,31,.1);
}

/* Gallery window / Passe-partout mat */
.art-window{
  position:relative;
  flex:1;
  border-radius:14px;
  background:linear-gradient(155deg,#fcfbf8 0%, #f5f2ea 100%);
  border:1px solid rgba(32,32,31,.07);
  box-shadow:inset 0 2px 6px rgba(32,32,31,.04);
  overflow:hidden;
  padding:14px 15px;
  display:flex;
  flex-direction:column;
  justify-content:space-between;
}
/* Diagonal gallery glass sheen */
.art-window::after{
  content:"";
  position:absolute;
  inset:-40% -20%;
  background:linear-gradient(112deg, transparent 38%, rgba(255,255,255,.68) 49%, transparent 60%);
  transform:translateX(-110%);
  animation:glass-sheen 6.8s ease-in-out 1.4s infinite;
  pointer-events:none;
}

/* Certificate minimalist artwork inside the museum frame */
.cert-header{
  display:flex;
  align-items:center;
  justify-content:space-between;
  gap:8px;
}
.cert-tag{
  display:inline-flex;
  align-items:center;
  gap:5px;
  padding:3px 8px;
  border-radius:999px;
  background:#fff;
  border:1px solid rgba(32,32,31,.08);
  font-size:10px;
  font-weight:700;
  color:var(--ink);
  letter-spacing:.01em;
  transition:transform .35s var(--spring), opacity .28s var(--ease);
}
.cert-tag i{
  width:5px;height:5px;border-radius:50%;background:var(--accent-dot);display:block;
}
.cert-corner-seal{
  width:24px;
  height:24px;
  border-radius:50%;
  background:var(--yellow-pale);
  border:1px solid rgba(255,175,0,.35);
  display:grid;
  place-items:center;
  color:#c98200;
  animation:seal-glow 3.6s ease-in-out infinite;
}
.cert-corner-seal svg{width:13px;height:13px}

.cert-body{
  position:relative;
  display:grid;
  gap:6px;
  transition:opacity .26s var(--ease), transform .34s var(--ease);
}
.cert-body.is-swapping{
  opacity:0;
  transform:translateY(6px);
}
.cert-title-bar{
  height:8px;
  width:72%;
  border-radius:99px;
  background:var(--art-stroke);
  transition:width .55s var(--ease), background .4s var(--ease);
}
.cert-line{
  height:4px;
  border-radius:99px;
  background:rgba(32,32,31,.16);
  transition:width .55s var(--ease);
}
.cert-line.w-90{width:90%}
.cert-line.w-58{width:58%}
.cert-footer-row{
  display:flex;
  align-items:center;
  justify-content:space-between;
  margin-top:4px;
}
.cert-stamp{
  display:inline-flex;
  align-items:center;
  gap:4px;
  font-size:9.5px;
  font-weight:700;
  color:#8f6000;
  background:rgba(255,199,71,.25);
  padding:2px 7px;
  border-radius:6px;
}
.cert-mini-bars{display:flex;gap:3px;align-items:flex-end}
.cert-mini-bars span{
  width:4px;border-radius:2px;background:rgba(32,32,31,.2);
  animation:mini-bar 2.2s ease-in-out infinite;
}
.cert-mini-bars span:nth-child(1){height:7px;animation-delay:0s}
.cert-mini-bars span:nth-child(2){height:12px;background:var(--yellow);animation-delay:.25s}
.cert-mini-bars span:nth-child(3){height:9px;animation-delay:.5s}

/* AI Scanline & Corner Reticle inside museum frame */
.ai-scan{
  position:absolute;
  left:0;
  right:0;
  top:0;
  height:2px;
  background:linear-gradient(90deg, transparent 0%, #ffb719 25%, #ffdf7e 50%, #ffb719 75%, transparent 100%);
  box-shadow:0 0 12px 2px rgba(255,175,0,.48);
  opacity:0;
  pointer-events:none;
  animation:scan-sweep 4.6s cubic-bezier(.45,0,.55,1) .9s infinite;
}
.ai-bracket{
  position:absolute;
  width:10px;
  height:10px;
  border-color:rgba(255,175,0,.78);
  border-style:solid;
  pointer-events:none;
  opacity:.55;
  animation:bracket-pulse 4.6s ease-in-out .9s infinite;
}
.ai-bracket.tl{top:6px;left:6px;border-width:2px 0 0 2px;border-top-left-radius:4px}
.ai-bracket.tr{top:6px;right:6px;border-width:2px 2px 0 0;border-top-right-radius:4px}
.ai-bracket.bl{bottom:6px;left:6px;border-width:0 0 2px 2px;border-bottom-left-radius:4px}
.ai-bracket.br{bottom:6px;right:6px;border-width:0 2px 2px 0;border-bottom-right-radius:4px}

/* Museum plaque row beneath the framed artwork */
.frame-plaque{
  display:flex;
  align-items:center;
  justify-content:space-between;
  gap:8px;
  padding-inline:3px;
}
.plaque-left{display:flex;align-items:center;gap:8px;min-width:0}
.plaque-icon{width:22px;height:22px;flex:none}
.plaque-meta{display:grid;line-height:1.15;min-width:0}
.plaque-title{font-size:11.5px;font-weight:800;color:var(--ink);letter-spacing:-.02em}
.plaque-sub{font-size:9.5px;color:var(--muted);white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
.plaque-check{
  width:22px;
  height:22px;
  border-radius:50%;
  background:#20201f;
  color:#ffcf57;
  display:grid;
  place-items:center;
  flex:none;
  box-shadow:0 6px 14px -8px rgba(32,32,31,.55);
}
.plaque-check svg{width:12px;height:12px}

/* Floating Dark AI Suggestion Pill (echoes attached Modern Minimal UI refs) */
.chip-ai{
  position:absolute;
  right:clamp(0px,1.4vw,14px);
  bottom:clamp(14px,3vw,30px);
  z-index:5;
  display:inline-flex;
  align-items:center;
  gap:9px;
  padding:10px 15px 10px 12px;
  border-radius:999px;
  background:var(--ink);
  color:#fff;
  box-shadow:0 18px 34px -14px rgba(32,32,31,.52);
  transform:translate3d(calc(var(--mx) * .55), calc(var(--my) * .45), 54px);
  transition:transform .42s var(--ease), background .25s;
  animation:chip-in .88s var(--spring) .44s both, float-bob 4.8s ease-in-out 1.3s infinite;
}
.intro:hover .chip-ai{background:#2d2b26}
.chip-ai-spark{
  width:22px;
  height:22px;
  border-radius:50%;
  background:rgba(255,175,0,.18);
  color:var(--yellow-soft);
  display:grid;
  place-items:center;
  flex:none;
}
.chip-ai-spark svg{width:12px;height:12px;animation:spark-twinkle 2.8s ease-in-out infinite}
.chip-ai-text{
  font-size:11.5px;
  font-weight:700;
  white-space:nowrap;
  letter-spacing:-.01em;
  min-width:118px;
  transition:opacity .26s var(--ease), transform .28s var(--ease);
}
.chip-ai-text.is-fading{opacity:0;transform:translateY(4px)}

/* Floating Mini Frosted Sunflower Chip (upper-left) */
.chip-sun{
  position:absolute;
  left:clamp(4px,1.5vw,16px);
  top:clamp(22px,4vw,42px);
  z-index:5;
  display:inline-flex;
  align-items:center;
  gap:7px;
  padding:8px 12px 8px 8px;
  border-radius:999px;
  background:rgba(255,255,255,.94);
  border:1px solid var(--line);
  backdrop-filter:blur(10px);
  -webkit-backdrop-filter:blur(10px);
  box-shadow:0 14px 26px -14px rgba(32,32,31,.24);
  transform:translate3d(calc(var(--mx) * -.22), calc(var(--my) * -.22), 48px);
  transition:transform .44s var(--ease);
  animation:chip-in .88s var(--spring) .36s both, float-bob 5.6s ease-in-out .9s infinite reverse;
}
.chip-sun-dot{
  width:24px;
  height:24px;
  border-radius:50%;
  background:var(--yellow-pale);
  display:grid;
  place-items:center;
}
.chip-sun-dot svg{width:15px;height:15px;animation:slow-spin 16s linear infinite}
.chip-sun span{font-size:11px;font-weight:700;color:var(--ink)}

/* Floating tiny geometric sparkles */
.spark-float{
  position:absolute;
  pointer-events:none;
  color:var(--yellow);
  z-index:4;
  animation:glint-loop 3.6s ease-in-out infinite;
}
.sf-1{left:14%;bottom:24%;width:15px;height:15px;animation-delay:.3s}
.sf-2{right:14%;top:42%;width:11px;height:11px;color:var(--ink);opacity:.45;animation-delay:1.4s}
.sf-3{left:54%;top:12%;width:12px;height:12px;animation-delay:2.1s}

/* Bottom copy + interactive category switcher dots */
.intro-bottom{
  position:relative;
  z-index:4;
  display:flex;
  align-items:flex-end;
  justify-content:space-between;
  gap:16px;
}
.intro-copy{text-wrap:balance}
.intro-copy h2{
  font-size:clamp(34px,4.5vw,58px);
  line-height:1.05;
  letter-spacing:-.055em;
  font-weight:800;
  color:var(--ink);
  animation:rise .78s var(--ease) .28s both;
}
.hl-underline{
  position:relative;
  display:inline-block;
  z-index:0;
}
.hl-underline::after{
  content:"";
  position:absolute;
  left:-2px;
  right:-2px;
  bottom:3px;
  height:10px;
  border-radius:99px;
  background:rgba(255,191,48,.52);
  z-index:-1;
  transform-origin:left center;
  animation:highlight-draw .85s var(--ease) .62s both;
}
.intro-copy p{
  color:var(--muted);
  font-size:clamp(12.5px,1.15vw,15px);
  margin-top:10px;
  max-width:34ch;
  animation:rise .78s var(--ease) .38s both;
}

.gallery-dots{
  display:flex;
  align-items:center;
  gap:6px;
  padding:6px 8px;
  border-radius:999px;
  background:rgba(255,255,255,.9);
  border:1px solid var(--line);
  box-shadow:0 8px 18px -12px rgba(32,32,31,.2);
  flex:none;
  animation:rise .78s var(--ease) .46s both;
}
.g-dot{
  width:7px;
  height:7px;
  padding:0;
  border:0;
  border-radius:999px;
  background:rgba(32,32,31,.18);
  cursor:pointer;
  transition:width .38s var(--spring), background .28s var(--ease);
}
.g-dot.is-active{
  width:22px;
  background:var(--ink);
}
.g-dot:focus-visible{outline:2px solid #b57700;outline-offset:3px}

/* =========================================================
   RIGHT PANEL — Clean Google Login Pane (harmonized)
   ========================================================= */
.login-pane{width:min(100%,410px);justify-self:center}
.login-pane>*{animation:rise .8s var(--ease) var(--delay,.1s) both}
.login-pane h1{font-size:clamp(32px,4.65vw,62px);line-height:1.06;font-weight:800;letter-spacing:-.055em}
.login-intro{--delay:.17s;color:var(--muted);margin-top:14px;font-size:clamp(14px,1.34vw,17px)}
.error-box{
  --delay:.2s;overflow-wrap:anywhere;margin-top:18px;padding:11px 13px;
  border:1px solid #a32f3238;border-radius:12px;background:#fff2ef;color:#8a2027;font-size:13px;text-align:left;
}
.btn-google{
  --delay:.25s;display:grid;grid-template-columns:30px 1fr 19px;align-items:center;gap:12px;
  position:relative;isolation:isolate;overflow:hidden;width:100%;min-height:58px;
  margin-top:25px;padding:10px 15px;background:var(--ink);color:#fff;border-radius:14px;
  font-size:clamp(13px,1.3vw,16px);font-weight:700;text-decoration:none;
  box-shadow:0 16px 26px -12px rgba(32,32,31,.42);
  transition:scale .24s var(--spring),background-color .22s,box-shadow .25s;
}
.btn-google::before{
  content:"";position:absolute;inset:0;z-index:-1;
  background:linear-gradient(109deg,transparent 30%,#fff3 50%,transparent 70%);
  transform:translateX(-110%);transition:transform .58s var(--ease);
}
.btn-google:is(:hover,:focus-visible){background:#34322b;scale:1.02;box-shadow:0 20px 30px -13px rgba(32,32,31,.52)}
.btn-google:is(:hover,:focus-visible)::before{transform:translateX(110%)}
.btn-google:focus-visible{outline:2px solid #9d6500;outline-offset:4px}
.btn-google:active{scale:.985}
.google-icon{display:grid;place-items:center;width:30px;height:30px;background:#fff;border-radius:9px}
.google-arrow{width:19px;height:19px;color:#ffcf57;transition:transform .34s var(--spring)}
.btn-google:is(:hover,:focus-visible) .google-arrow{transform:translate(3px,-3px)}
.session-note{--delay:.34s;margin-top:18px;font-size:12px;line-height:1.7;color:var(--muted);max-width:44ch}

.site-foot{
  display:flex;align-items:center;justify-content:space-between;gap:18px;
  padding-block:15px max(20px, env(safe-area-inset-bottom));
  border-top:1px solid var(--line);animation:rise .75s var(--ease) .48s both;
}
.site-foot p{font-size:12px;color:var(--muted)}
.ecosystem{display:flex;align-items:center;gap:clamp(9px,1.7vw,21px)}
.ecosystem span{display:flex;align-items:center;justify-content:center;gap:4px}
.ecosystem span+span{border-left:1px solid var(--line);padding-left:clamp(9px,1.7vw,21px)}
.ecosystem svg{display:block;width:auto;height:17px}
.ecosystem .museum-wordmark{height:13px}
.ecosystem .ecosystem-icon{height:17px;width:17px;transition:transform .42s var(--spring)}
.ecosystem span:hover .ecosystem-icon{transform:rotate(-12deg) scale(1.12)}

/* Keyframes */
@keyframes logo-arrival{from{opacity:0;transform:scale(.78) rotate(-6deg)}to{opacity:1;transform:none}}
@keyframes panel-arrival{from{opacity:0;transform:translateY(20px) scale(.975)}to{opacity:1;transform:none}}
@keyframes ring-in{from{opacity:0;scale:.78}to{opacity:1;scale:1}}
@keyframes rise{from{opacity:0;transform:translateY(14px)}to{opacity:1;transform:none}}
@keyframes flower-bloom{from{opacity:0;scale:.35;rotate:-48deg}to{opacity:1;scale:1;rotate:0deg}}
@keyframes flower-sway{0%,100%{transform:translateY(0) rotate(0deg)}50%{transform:translateY(-6px) rotate(4deg)}}
@keyframes flower-pop{0%{scale:1;rotate:0deg}45%{scale:1.14;rotate:22deg}100%{scale:1;rotate:0deg}}
@keyframes core-breathe{0%,100%{scale:1}50%{scale:1.06}}
@keyframes slow-spin{to{rotate:360deg}}
@keyframes slow-spin-rev{to{rotate:-360deg}}
@keyframes back-frame-in{from{opacity:0;transform:rotate(0deg) translate(0,18px) scale(.86) translateZ(-16px)}}
@keyframes front-frame-in{from{opacity:0;transform:rotate(-3deg) translateY(22px) scale(.88)}}
@keyframes chip-in{from{opacity:0;scale:.72}to{opacity:1;scale:1}}
@keyframes float-bob{0%,100%{translate:0 0}50%{translate:0 -7px}}
@keyframes glass-sheen{0%,58%{transform:translateX(-110%)}88%,100%{transform:translateX(120%)}}
@keyframes scan-sweep{
  0%{top:-2%;opacity:0}
  10%{opacity:1}
  58%{top:102%;opacity:1}
  66%,100%{top:102%;opacity:0}
}
@keyframes bracket-pulse{
  0%,68%,100%{opacity:.32;scale:1}
  20%,42%{opacity:.95;scale:1.04}
}
@keyframes pulse-ring{
  0%{box-shadow:0 0 0 0 rgba(255,175,0,.55)}
  75%,100%{box-shadow:0 0 0 8px rgba(255,175,0,0)}
}
@keyframes spark-twinkle{0%,100%{scale:1;rotate:0deg}50%{scale:1.22;rotate:18deg}}
@keyframes glint-loop{0%,100%{opacity:.45;scale:.82;rotate:0deg}50%{opacity:1;scale:1.18;rotate:28deg}}
@keyframes seal-glow{0%,100%{transform:scale(1)}50%{transform:scale(1.09)}}
@keyframes mini-bar{0%,100%{transform:scaleY(1);transform-origin:bottom}50%{transform:scaleY(.55);transform-origin:bottom}}
@keyframes highlight-draw{from{transform:scaleX(0)}to{transform:scaleX(1)}}
@keyframes glow-drift{0%{transform:translate(-2%,-2%) scale(1)}100%{transform:translate(3%,2%) scale(1.06)}}

/* Responsive */
@media(max-width:860px){
  .login-layout{grid-template-columns:1fr;gap:26px;padding-block:26px}
  .login-pane{grid-row:1;justify-self:start;width:100%}
  .intro{min-height:430px;padding:20px 22px;border-radius:26px}
  .stage{min-height:245px}
  .museum-stack{width:clamp(192px,56vw,252px);transform:translate(-52%,-50%) translate3d(calc(var(--mx) * .2), calc(var(--my) * .2), 32px)}
  .sunflower-wrap{width:clamp(92px,24vw,122px);right:2px;top:0}
  .sunflower-stem{display:none}
  .chip-ai{right:2px;bottom:8px;padding:8px 12px 8px 9px}
  .chip-sun{left:0;top:14px}
  .intro-copy h2{font-size:clamp(30px,8vw,44px)}
}
@media(max-width:760px){
  .site-head,.login-layout,.site-foot{width:min(540px,calc(100% - 34px))}
  .site-head{min-height:66px}
  .main-logo{width:48px}
  .site-foot{padding-block:12px max(15px,env(safe-area-inset-bottom));flex-wrap:wrap;gap:7px}
}
@media(max-width:390px){
  .intro-bottom{flex-direction:column;align-items:flex-start}
  .chip-sun span{display:none}
  .chip-sun{padding:6px}
  .chip-ai-text{min-width:0;font-size:10.5px}
  .museum-stack{width:196px}
}
@media(min-width:861px){
  .login-pane{grid-column:2;grid-row:1}
  .intro{grid-column:1;grid-row:1}
}
@media(prefers-reduced-motion:reduce){
  *,*::before,*::after{animation:none!important;transition:none!important}
  .stage-tilt,.sunflower-wrap,.museum-stack,.chip-ai,.chip-sun{transform:none}
  .btn-google:is(:hover,:focus-visible),.btn-google:active{scale:1}
}
</style>
</head>
<body>
<svg class="logo-defs" width="0" height="0" aria-hidden="true"><defs>
<symbol id="login-brand-suu" viewBox="0 0 1220 604">
<path fill="#FFAF00" d="M 629.19 309.25 C 629.30 308.84 628.86 304.68 628.22 300.00 C 622.26 256.40 620.34 191.00 624.36 168.50 C 637.40 95.48 685.66 40.96 756.14 19.62 C 772.99 14.52 787.32 12.55 807.00 12.60 C 825.98 12.66 834.53 13.78 852.05 18.49 C 882.51 26.68 904.81 39.72 928.09 62.94 C 952.53 87.33 967.46 114.22 976.41 149.98 C 981.66 170.97 982.49 179.24 982.50 210.50 L 982.50 238.50 L 979.81 244.00 C 975.33 253.15 969.87 257.85 960.57 260.53 C 945.55 264.87 930.09 258.29 924.08 245.00 C 922.24 240.94 922.04 238.45 922.02 219.36 C 921.99 187.23 920.09 173.07 912.84 151.00 C 899.93 111.69 869.61 83.96 829.50 74.78 C 818.99 72.37 796.69 71.92 786.00 73.89 C 733.81 83.53 695.30 122.05 686.34 173.54 C 684.10 186.40 684.16 220.98 686.47 250.50 C 687.37 262.05 688.37 275.66 688.69 280.75 C 689.01 285.84 689.66 290.00 690.14 290.00 C 690.61 290.00 691.00 290.45 691.00 291.00 C 691.00 291.62 685.88 292.00 677.64 292.00 C 655.51 292.00 645.89 294.86 636.77 304.16 C 631.67 309.37 628.64 311.40 629.19 309.25 Z" />
  <path fill="#20201F" d="M 174.50 583.37 C 116.67 577.47 65.30 555.59 32.96 523.09 C 21.44 511.51 16.65 503.66 13.42 491.01 C 10.78 480.70 11.81 465.77 15.88 455.37 C 23.20 436.62 38.34 421.87 55.90 416.38 C 58.43 415.58 64.33 414.67 69.00 414.34 C 83.87 413.30 93.33 416.86 110.54 429.98 C 129.39 444.36 146.95 452.87 169.38 458.52 C 192.05 464.23 208.41 465.04 226.49 461.35 C 253.29 455.88 264.34 435.71 249.54 419.25 C 240.44 409.13 227.75 404.71 180.00 395.02 C 132.83 385.45 111.59 379.13 87.50 367.50 C 51.49 350.10 29.39 325.43 19.43 291.50 C 16.19 280.49 15.10 261.69 16.94 248.85 C 18.32 239.19 23.49 222.95 28.07 213.83 C 49.83 170.56 92.60 141.41 148.00 132.09 C 206.30 122.29 279.22 131.72 329.81 155.58 C 339.29 160.05 342.24 162.03 347.93 167.72 C 369.67 189.46 369.09 220.76 346.52 243.46 C 338.38 251.65 330.45 256.20 319.40 259.02 C 304.69 262.79 297.02 261.44 275.50 251.35 C 242.69 235.95 221.91 229.86 197.23 228.40 C 178.92 227.32 159.88 232.08 151.62 239.81 C 143.29 247.61 142.92 260.99 150.80 269.36 C 158.72 277.76 172.85 282.63 209.20 289.45 C 282.78 303.27 298.69 307.53 322.41 319.77 C 364.64 341.56 387.63 382.88 385.71 433.50 C 383.81 483.63 360.11 524.62 316.73 552.81 C 295.04 566.91 268.84 576.28 236.32 581.58 C 226.87 583.12 184.14 584.36 174.50 583.37 Z" />
  <path fill="#20201F" d="M 568.59 588.96 C 515.09 584.49 470.76 564.53 437.69 530.01 C 413.02 504.27 397.76 471.92 392.91 435.05 C 392.30 430.45 391.90 385.25 391.89 319.50 C 391.86 211.53 391.87 211.50 394.03 204.50 C 399.82 185.80 412.73 170.25 429.54 161.73 C 440.99 155.94 457.17 153.27 470.32 155.01 C 494.46 158.20 511.45 170.49 520.21 191.11 L 522.50 196.50 L 523.03 310.00 C 523.62 435.71 523.18 427.56 530.21 442.00 C 537.95 457.91 554.16 466.93 575.09 466.98 C 582.39 467.00 594.76 464.19 600.67 461.16 C 610.77 455.99 619.07 444.23 623.26 429.14 C 625.27 421.92 625.42 418.53 625.94 368.00 C 626.46 318.22 626.63 314.26 628.37 311.00 C 632.22 303.82 636.95 299.16 643.95 295.66 C 653.93 290.67 661.16 289.76 687.21 290.25 C 712.60 290.72 715.84 291.34 731.00 298.67 C 743.40 304.67 752.78 313.81 758.75 325.73 C 765.05 338.33 765.22 340.54 764.71 403.19 C 764.23 461.88 764.07 464.07 758.88 483.00 C 753.78 501.58 742.44 522.82 730.32 536.48 C 709.65 559.78 676.56 578.20 643.25 584.93 C 637.89 586.02 629.67 587.39 625.00 587.98 C 613.07 589.50 581.58 590.04 568.59 588.96 Z" />
  <path fill="#20201F" d="M 951.50 590.87 C 917.35 588.24 886.88 580.45 861.96 567.97 C 821.04 547.48 795.56 514.95 785.76 470.69 C 783.55 460.71 783.50 459.19 783.50 398.00 C 783.50 336.63 783.54 335.40 785.63 329.87 C 792.09 312.81 807.13 299.54 827.50 292.92 C 833.74 290.90 836.99 290.61 857.53 290.24 C 875.10 289.92 882.64 290.18 889.31 291.33 C 905.94 294.20 917.27 301.72 923.25 313.85 L 926.50 320.45 L 927.08 369.98 C 927.59 413.04 927.89 420.28 929.42 425.50 C 936.33 449.19 952.09 463.49 977.50 469.12 C 986.90 471.20 1008.82 470.71 1018.14 468.20 C 1030.40 464.89 1039.51 459.75 1047.50 451.62 C 1055.55 443.43 1059.72 436.17 1063.67 423.47 L 1066.46 414.50 L 1067.01 313.00 C 1067.51 218.01 1067.67 211.15 1069.39 206.00 C 1079.84 174.69 1107.78 154.90 1141.50 154.90 C 1168.29 154.90 1189.58 167.05 1200.66 188.68 C 1208.46 203.91 1208.13 197.69 1207.72 322.00 C 1207.32 442.22 1207.66 434.73 1201.56 458.17 C 1185.37 520.46 1133.49 567.21 1062.00 583.95 C 1031.89 591.00 988.47 593.72 951.50 590.87 Z" />
</symbol>
<symbol id="brand-mali" viewBox="7.27 4.36 65.76 26.97">
<defs />
  <g style="font-weight:800;font-size:34px;font-family:Arial, 'Helvetica Neue', Helvetica, sans-serif;letter-spacing:-1.8px;fill:#222327" aria-label="Mali.">
    <path d="M 27.698242,30 V 15.822266 q 0,-0.481446 0,-0.962891 0.0166,-0.481445 0.166016,-4.133789 -1.178711,4.46582 -1.743164,6.225586 L 21.904297,30 H 18.417969 L 14.201172,16.951172 12.424805,10.725586 q 0.199218,3.851562 0.199218,5.09668 V 30 H 8.2744141 V 6.6083984 h 6.5576169 l 4.183594,13.0820316 0.365234,1.261718 0.796875,3.137696 1.045899,-3.751953 4.299804,-13.7294926 h 6.524415 V 30 Z m 11.348438,0.332031 q -2.606445,0 -4.067382,-1.411133 -1.460938,-1.427734 -1.460938,-4.000976 0,-2.789063 1.80957,-4.25 1.826172,-1.460938 5.279297,-1.494141 l 3.868164,-0.06641 v -0.913086 q 0,-1.759766 -0.614257,-2.606445 -0.614258,-0.863281 -2.008789,-0.863281 -1.294922,0 -1.90918,0.597656 -0.597656,0.581054 -0.74707,1.942383 L 34.331837,17.03418 q 0.448242,-2.623047 2.390625,-3.967774 1.958984,-1.361328 5.329101,-1.361328 3.403321,0 5.246094,1.676758 1.842773,1.676758 1.842773,4.764648 V 24.6875 q 0,1.510742 0.332032,2.091797 0.348633,0.564453 1.145508,0.564453 0.53125,0 1.029296,-0.09961 v 2.523437 q -0.415039,0.09961 -0.74707,0.182617 -0.332031,0.08301 -0.664062,0.132813 -0.332032,0.0498 -0.713868,0.08301 -0.365234,0.0332 -0.863281,0.0332 -1.759765,0 -2.606445,-0.863282 -0.830078,-0.863281 -0.996094,-2.540039 h -0.09961 q -1.958985,3.536133 -5.910157,3.536133 z m 5.428711,-8.649414 -2.390625,0.0332 q -1.626953,0.06641 -2.307617,0.365235 -0.680664,0.282226 -1.045898,0.879882 -0.348633,0.597657 -0.348633,1.59375 0,1.278321 0.581055,1.90918 0.597656,0.614258 1.577148,0.614258 1.095703,0 1.992188,-0.597656 0.913086,-0.597657 1.427734,-1.643555 0.514648,-1.0625 0.514648,-2.241211 z M 52.00547,30 V 5.3632812 h 4.665039 V 30 Z M 59.651756,8.7998047 V 5.3632812 h 4.665039 V 8.7998047 Z M 59.651756,30 V 12.037109 h 4.665039 V 30 Z" />
    <path style="fill:#ed9b24" d="m 67.23164,30 v -5.063477 h 4.797851 V 30 Z" />
  </g>
</symbol>
<symbol id="brand-museum" viewBox="8.58 16.76 162.95 26.68">
<defs />
  <path d="m 31.181152,35.056641 q 0,3.449707 -2.834472,5.427246 -2.8125,1.955566 -7.800293,1.955566 -4.899903,0 -7.514649,-1.538086 -2.592773,-1.560058 -3.4497067,-4.833984 l 5.4272457,-0.812988 q 0.461426,1.691894 1.582032,2.395019 1.142578,0.703125 3.955078,0.703125 2.592773,0 3.779297,-0.65918 1.186523,-0.659179 1.186523,-2.065429 0,-1.142578 -0.966797,-1.801758 -0.944824,-0.681152 -3.22998,-1.142578 -5.229493,-1.032715 -7.053223,-1.911621 -1.82373,-0.900879 -2.790527,-2.307129 -0.944825,-1.428223 -0.944825,-3.493653 0,-3.405761 2.614747,-5.29541 2.636718,-1.911621 7.44873,-1.911621 4.240723,0 6.811523,1.647949 2.592774,1.64795 3.229981,4.768067 l -5.471191,0.571289 q -0.263672,-1.450195 -1.296387,-2.15332 -1.032715,-0.725098 -3.273926,-0.725098 -2.197266,0 -3.295898,0.571289 -1.098633,0.549316 -1.098633,1.867676 0,1.032715 0.834961,1.647949 0.856933,0.593262 2.856445,0.988769 2.790527,0.57129 4.943848,1.186524 2.175293,0.593262 3.471679,1.428223 1.31836,0.83496 2.087403,2.15332 0.791015,1.296387 0.791015,3.339844 z m 7.810547,-16.831055 v 13.337402 q 0,6.262207 4.21875,6.262207 2.241211,0 3.603516,-1.911621 1.384277,-1.933594 1.384277,-4.943847 V 18.225586 h 6.174317 v 18.457031 q 0,3.032227 0.175781,5.317383 h -5.888672 q -0.263672,-3.164063 -0.263672,-4.724121 h -0.109863 q -1.230469,2.702637 -3.14209,3.933105 -1.889648,1.230469 -4.504395,1.230469 -3.779296,0 -5.800781,-2.307129 -2.021484,-2.329101 -2.021484,-6.811523 V 18.225586 Z m 24.487793,0 v 13.337402 q 0,6.262207 4.21875,6.262207 2.241211,0 3.603516,-1.911621 1.384277,-1.933594 1.384277,-4.943847 V 18.225586 h 6.174317 v 18.457031 q 0,3.032227 0.175781,5.317383 h -5.888672 q -0.263672,-3.164063 -0.263672,-4.724121 h -0.109863 q -1.230469,2.702637 -3.14209,3.933105 -1.889649,1.230469 -4.504395,1.230469 -3.779296,0 -5.800781,-2.307129 -2.021484,-2.329101 -2.021484,-6.811523 V 18.225586 Z" style="font-weight:900;font-size:45px;font-family:Arial, 'Helvetica Neue', Helvetica, sans-serif;letter-spacing:-3px;fill:#20201f" aria-label="suu" />
  <circle cx="88" cy="37" r="5" fill="#ffb300" />
  <path d="m 110.6582,42 v -5.003906 q 0,-0.169922 0,-0.339844 0.006,-0.169922 0.0586,-1.458984 -0.41602,1.576171 -0.61524,2.197265 L 108.61328,42 h -1.23047 l -1.48828,-4.605469 -0.62695,-2.197265 q 0.0703,1.359375 0.0703,1.798828 V 42 h -1.53516 v -8.255859 h 2.31446 l 1.47656,4.617187 0.12891,0.445313 0.28125,1.107421 0.36914,-1.324218 1.51758,-4.845703 h 2.30273 V 42 Z m 9.57422,0.117187 q -1.70508,0 -2.61328,-0.832031 -0.90234,-0.832031 -0.90234,-2.378906 v -5.162109 h 1.72851 v 5.027343 q 0,0.978516 0.46289,1.488282 0.46875,0.503906 1.3711,0.503906 0.92578,0 1.42383,-0.527344 0.49804,-0.533203 0.49804,-1.523437 v -4.96875 h 1.72852 v 5.074218 q 0,1.570313 -0.97266,2.4375 -0.9668,0.861328 -2.72461,0.861328 z m 14.96485,-2.496093 q 0,1.21289 -0.90235,1.857422 -0.89648,0.638671 -2.63672,0.638671 -1.58789,0 -2.49023,-0.5625 -0.90235,-0.5625 -1.16016,-1.705078 l 1.66992,-0.27539 q 0.16993,0.65625 0.66211,0.955078 0.49219,0.292969 1.36524,0.292969 1.81054,0 1.81054,-1.101563 0,-0.351562 -0.21093,-0.580078 -0.20508,-0.228516 -0.58594,-0.380859 -0.375,-0.152344 -1.44727,-0.369141 -0.92578,-0.216797 -1.28906,-0.345703 -0.36328,-0.134766 -0.65625,-0.310547 -0.29297,-0.181641 -0.49805,-0.433594 -0.20507,-0.251953 -0.32226,-0.591797 -0.11133,-0.339843 -0.11133,-0.779297 0,-1.11914 0.83789,-1.710937 0.84375,-0.597656 2.44922,-0.597656 1.53516,0 2.30273,0.480468 0.77344,0.480469 0.9961,1.587891 l -1.67578,0.228516 q -0.12891,-0.533203 -0.52735,-0.802735 -0.39257,-0.269531 -1.13086,-0.269531 -1.57031,0 -1.57031,0.984375 0,0.322266 0.16406,0.527344 0.16993,0.205078 0.49805,0.351562 0.32813,0.140625 1.33008,0.357422 1.18945,0.251953 1.69922,0.46875 0.51562,0.210938 0.81445,0.498047 0.29883,0.28125 0.45703,0.679688 0.15821,0.392578 0.15821,0.908203 z M 139.46875,42 v -8.255859 h 6.49219 v 1.335937 h -4.76367 v 2.074219 h 4.40625 v 1.335937 h -4.40625 v 2.173828 h 5.0039 V 42 Z m 14.4375,0.117187 q -1.70508,0 -2.61328,-0.832031 -0.90235,-0.832031 -0.90235,-2.378906 v -5.162109 h 1.72852 v 5.027343 q 0,0.978516 0.46289,1.488282 0.46875,0.503906 1.37109,0.503906 0.92579,0 1.42383,-0.527344 0.49805,-0.533203 0.49805,-1.523437 v -4.96875 h 1.72852 v 5.074218 q 0,1.570313 -0.97266,2.4375 -0.9668,0.861328 -2.72461,0.861328 z M 168.99414,42 v -5.003906 q 0,-0.169922 0,-0.339844 0.006,-0.169922 0.0586,-1.458984 -0.41601,1.576171 -0.61523,2.197265 L 166.94922,42 h -1.23047 l -1.48828,-4.605469 -0.62695,-2.197265 q 0.0703,1.359375 0.0703,1.798828 V 42 h -1.53516 v -8.255859 h 2.31445 l 1.47657,4.617187 0.1289,0.445313 0.28125,1.107421 0.36914,-1.324218 1.51758,-4.845703 h 2.30274 V 42 Z" style="font-weight:600;font-size:12px;font-family:Arial, 'Helvetica Neue', Helvetica, sans-serif;letter-spacing:3px;fill:#20201f" aria-label="MUSEUM" />
</symbol>
<symbol id="brand-mali-flower" viewBox="-32 -32 64 64">
<g fill="#26282b">
    <ellipse cx="0" cy="-16" rx="4.6" ry="11" transform="rotate(0)" />
    <ellipse cx="0" cy="-16" rx="4.6" ry="11" transform="rotate(36)" />
    <ellipse cx="0" cy="-16" rx="4.6" ry="11" transform="rotate(72)" />
    <ellipse cx="0" cy="-16" rx="4.6" ry="11" transform="rotate(108)" />
    <ellipse cx="0" cy="-16" rx="4.6" ry="11" transform="rotate(144)" />
    <ellipse cx="0" cy="-16" rx="4.6" ry="11" transform="rotate(180)" />
    <ellipse cx="0" cy="-16" rx="4.6" ry="11" transform="rotate(216)" />
    <ellipse cx="0" cy="-16" rx="4.6" ry="11" transform="rotate(252)" />
    <ellipse cx="0" cy="-16" rx="4.6" ry="11" transform="rotate(288)" />
    <ellipse cx="0" cy="-16" rx="4.6" ry="11" transform="rotate(324)" />
  </g>
  <circle cx="0" cy="0" r="6.6" fill="#f3a327" />
</symbol>
<symbol id="brand-museum-icon" viewBox="0 0 64 64">
<g transform="rotate(-9 30 34)" stroke="#20201f" stroke-linecap="round" stroke-linejoin="round">
    <path d="M20 49v6m21-6v6" fill="none" stroke-width="4.6"/>
    <path d="M11 33 6.5 30m43 7 5-4" fill="none" stroke-width="3.6"/>
    <rect x="10" y="15" width="43" height="37" rx="10" fill="#ffbf32" stroke-width="3.3"/>
    <rect x="16.5" y="21.5" width="30" height="24" rx="6" fill="#fff9e9" stroke-width="2.2"/>
    <ellipse cx="24.5" cy="31.5" rx="1.9" ry="2.3" fill="#20201f" stroke="none"/>
    <path d="M34.5 32q2.3-3.4 4.6-.6m-11.4 6.2q3 3.5 6.5-.5" fill="none" stroke-width="1.9"/>
  </g>
  <path d="M51 5.5c.7 5 2.4 6.7 7.4 7.4-5 .7-6.7 2.4-7.4 7.4-.7-5-2.4-6.7-7.4-7.4 5-.7 6.7-2.4 7.4-7.4Z"
    fill="#ffaf00" stroke="#20201f" stroke-width="2.5" stroke-linejoin="round"/>
</symbol>
<symbol id="login-spark" viewBox="0 0 24 24">
  <path d="M12 1c1.2 7.3 3.7 9.8 11 11-7.3 1.2-9.8 3.7-11 11C10.8 15.7 8.3 13.2 1 12 8.3 10.8 10.8 8.3 12 1Z" fill="currentColor"/>
</symbol>
</defs></svg>

<header class="site-head">
  <svg class="main-logo" viewBox="0 0 1220 604" role="img" aria-label="suu"><use href="#login-brand-suu"/></svg>
</header>

<main class="login-layout">
  <section class="login-pane" aria-labelledby="login-title">
    <a href="/user/login<?=$en?'':'?lang=en'?>" style="display:inline-block;margin-bottom:12px"><?=$en?'ไทย':'English'?></a><h1 id="login-title"><?=$en?'Sign in':'เข้าสู่ระบบ'?></h1>
    <p class="login-intro"><?=$en?'Use your Google account to access your portfolio.':'ใช้บัญชี Google เพื่อเข้าสู่คลังผลงานของคุณ'?></p>
    <?php if ($error): ?>
      <p class="error-box" role="alert"><?= htmlspecialchars($error, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></p>
    <?php endif; ?>
    <form method="post" action="/user/login"><input type="hidden" name="csrf_token" value="<?=htmlspecialchars(suu_csrf_token(),ENT_QUOTES)?>">
    <div style="display:grid;gap:12px;margin:16px 0;font-size:14px"><label><input type="checkbox" name="terms" value="1" required> <?=$en?'I accept the':'ยอมรับ'?> <a href="/terms/" target="_blank" rel="noopener"><?=$en?'Terms of use (Thai)':'เงื่อนไขการใช้งาน'?></a></label><label><input type="checkbox" name="privacy" value="1" required> <?=$en?'I acknowledge the':'รับทราบ'?> <a href="/privacy/" target="_blank" rel="noopener"><?=$en?'Privacy policy (Thai)':'นโยบายความเป็นส่วนตัว'?></a></label></div>
    <button type="submit" name="oauth_start" value="1" class="btn-google" style="width:100%;cursor:pointer">
      <span class="google-icon" aria-hidden="true">
        <svg width="16" height="16" viewBox="0 0 48 48" aria-hidden="true">
          <path fill="#EA4335" d="M24 9.5c3.54 0 6.71 1.22 9.21 3.6l6.85-6.85C35.9 2.38 30.47 0 24 0 14.62 0 6.51 5.38 2.56 13.22l7.98 6.19C12.43 13.72 17.74 9.5 24 9.5z"/>
          <path fill="#4285F4" d="M46.98 24.55c0-1.57-.15-3.09-.38-4.55H24v9.02h12.94c-.58 2.96-2.26 5.48-4.78 7.18l7.73 6c4.51-4.18 7.09-10.36 7.09-17.65z"/>
          <path fill="#FBBC05" d="M10.53 28.59c-.48-1.45-.76-2.99-.76-4.59s.27-3.14.76-4.59l-7.98-6.19C.92 16.46 0 20.12 0 24c0 3.88.92 7.54 2.56 10.78l7.97-6.19z"/>
          <path fill="#34A853" d="M24 48c6.48 0 11.93-2.13 15.89-5.81l-7.73-6c-2.15 1.45-4.92 2.3-8.16 2.3-6.26 0-11.57-4.22-13.47-9.91l-7.98 6.19C6.51 42.62 14.62 48 24 48z"/>
        </svg>
      </span>
      <span><?=$en?'Continue with Google':'ดำเนินการต่อด้วย Google'?></span>
      <svg class="google-arrow" viewBox="0 0 24 24" fill="none" aria-hidden="true">
        <path d="M6 18 18 6M8 6h10v10" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round"/>
      </svg>
    </button></form>
    <p class="session-note">ก่อนใช้บริการ โปรดอ่าน <a href="/privacy/" style="color:inherit;text-decoration:underline">นโยบายความเป็นส่วนตัว</a> และ <a href="/terms/" style="color:inherit;text-decoration:underline">เงื่อนไขการใช้งาน</a></p>
    <p class="session-note">ระบบจำการเข้าสู่ระบบบนเบราว์เซอร์นี้ 30 วัน หากใช้เครื่องร่วมกัน โปรดออกจากระบบเมื่อใช้งานเสร็จ</p>
  </section>

  <section class="intro" id="login-intro" aria-labelledby="intro-title">
    <div class="ambient-glow" aria-hidden="true"></div>

    <div class="intro-top">
      <div class="pill-badge">
        <span class="status-dot" aria-hidden="true"></span>
        <span>suu · Museum &amp; AI</span>
      </div>
      <div class="pill-icon-btn" aria-hidden="true">
        <svg viewBox="0 0 64 64"><use href="#brand-mali-flower"/></svg>
      </div>
    </div>

    <div class="stage" aria-hidden="true">
      <div class="stage-tilt">
        <!-- Ambient Orbit Rings -->
        <div class="orbit-ring ring-outer">
          <span class="orbit-node"></span>
          <span class="orbit-node orbit-node-dark"></span>
        </div>
        <div class="orbit-ring ring-inner"></div>

        <!-- Minimal Sunflower Stem Arc -->
        <svg class="sunflower-stem" viewBox="0 0 60 120" fill="none">
          <path d="M44 6C42 48 28 74 8 112" stroke="#20201f" stroke-opacity=".16" stroke-width="2" stroke-linecap="round" stroke-dasharray="3 6"/>
        </svg>

        <!-- Heliotropic Minimal Sunflower -->
        <div class="sunflower-wrap">
          <svg class="sunflower-svg" viewBox="0 0 200 200">
            <!-- Outer golden petal ring -->
            <g class="sf-petals-outer" fill="#ffaf00">
              <ellipse cx="100" cy="38" rx="13" ry="30" transform="rotate(0 100 100)"/>
              <ellipse cx="100" cy="38" rx="13" ry="30" transform="rotate(30 100 100)"/>
              <ellipse cx="100" cy="38" rx="13" ry="30" transform="rotate(60 100 100)"/>
              <ellipse cx="100" cy="38" rx="13" ry="30" transform="rotate(90 100 100)"/>
              <ellipse cx="100" cy="38" rx="13" ry="30" transform="rotate(120 100 100)"/>
              <ellipse cx="100" cy="38" rx="13" ry="30" transform="rotate(150 100 100)"/>
              <ellipse cx="100" cy="38" rx="13" ry="30" transform="rotate(180 100 100)"/>
              <ellipse cx="100" cy="38" rx="13" ry="30" transform="rotate(210 100 100)"/>
              <ellipse cx="100" cy="38" rx="13" ry="30" transform="rotate(240 100 100)"/>
              <ellipse cx="100" cy="38" rx="13" ry="30" transform="rotate(270 100 100)"/>
              <ellipse cx="100" cy="38" rx="13" ry="30" transform="rotate(300 100 100)"/>
              <ellipse cx="100" cy="38" rx="13" ry="30" transform="rotate(330 100 100)"/>
            </g>
            <!-- Inner light-amber petal ring -->
            <g class="sf-petals-inner" fill="#ffd25a">
              <ellipse cx="100" cy="48" rx="10" ry="22" transform="rotate(15 100 100)"/>
              <ellipse cx="100" cy="48" rx="10" ry="22" transform="rotate(45 100 100)"/>
              <ellipse cx="100" cy="48" rx="10" ry="22" transform="rotate(75 100 100)"/>
              <ellipse cx="100" cy="48" rx="10" ry="22" transform="rotate(105 100 100)"/>
              <ellipse cx="100" cy="48" rx="10" ry="22" transform="rotate(135 100 100)"/>
              <ellipse cx="100" cy="48" rx="10" ry="22" transform="rotate(165 100 100)"/>
              <ellipse cx="100" cy="48" rx="10" ry="22" transform="rotate(195 100 100)"/>
              <ellipse cx="100" cy="48" rx="10" ry="22" transform="rotate(225 100 100)"/>
              <ellipse cx="100" cy="48" rx="10" ry="22" transform="rotate(255 100 100)"/>
              <ellipse cx="100" cy="48" rx="10" ry="22" transform="rotate(285 100 100)"/>
              <ellipse cx="100" cy="48" rx="10" ry="22" transform="rotate(315 100 100)"/>
              <ellipse cx="100" cy="48" rx="10" ry="22" transform="rotate(345 100 100)"/>
            </g>
            <!-- Minimalist dark core + geometric seeds -->
            <g class="sf-core">
              <circle cx="100" cy="100" r="34" fill="#20201f"/>
              <circle cx="100" cy="100" r="28" fill="none" stroke="rgba(255,207,87,.26)" stroke-width="1.2" stroke-dasharray="2 5"/>
              <circle cx="100" cy="100" r="14" fill="none" stroke="rgba(255,207,87,.42)" stroke-width="1.2" stroke-dasharray="1.5 4"/>
              <circle cx="92" cy="92" r="2.2" fill="#ffcf57"/>
              <circle cx="108" cy="93" r="1.8" fill="#ffaf00"/>
              <circle cx="100" cy="100" r="2.6" fill="#ffdf82"/>
              <circle cx="94" cy="109" r="1.8" fill="#ffaf00"/>
              <circle cx="109" cy="107" r="2.1" fill="#ffcf57"/>
            </g>
          </svg>
        </div>

        <!-- Stacked Museum Gallery Frame -->
        <div class="museum-stack">
          <div class="frame-back"></div>
          <div class="frame-front">
            <div class="art-window">
              <div class="cert-header">
                <span class="cert-tag"><i></i><span id="cert-category">Gallery</span></span>
                <span class="cert-corner-seal">
                  <svg viewBox="0 0 24 24" fill="none">
                    <path d="M12 3l2.6 5.3 5.9.8-4.3 4.2 1 5.9L12 16.4l-5.2 2.8 1-5.9-4.3-4.2 5.9-.8L12 3z" fill="currentColor"/>
                  </svg>
                </span>
              </div>

              <div class="cert-body" id="cert-body">
                <div class="cert-title-bar" id="cert-bar-1"></div>
                <div class="cert-line w-90" id="cert-bar-2"></div>
                <div class="cert-line w-58" id="cert-bar-3"></div>
                <div class="cert-footer-row">
                  <span class="cert-stamp" id="cert-stamp">คัดเข้าพอร์ต</span>
                  <div class="cert-mini-bars"><span></span><span></span><span></span></div>
                </div>
              </div>

              <!-- AI Scan Reticle & Beam -->
              <span class="ai-bracket tl"></span>
              <span class="ai-bracket tr"></span>
              <span class="ai-bracket bl"></span>
              <span class="ai-bracket br"></span>
              <span class="ai-scan"></span>
            </div>

            <div class="frame-plaque">
              <div class="plaque-left">
                <svg class="plaque-icon" viewBox="0 0 64 64"><use href="#brand-museum-icon"/></svg>
                <div class="plaque-meta">
                  <span class="plaque-title">suu Museum</span>
                  <span class="plaque-sub" id="plaque-sub">จัดแสดงผลงานในกรอบเดียว</span>
                </div>
              </div>
              <span class="plaque-check">
                <svg viewBox="0 0 24 24" fill="none">
                  <path d="m6 12.5 4 4 8-9" stroke="currentColor" stroke-width="2.6" stroke-linecap="round" stroke-linejoin="round"/>
                </svg>
              </span>
            </div>
          </div>
        </div>

        <!-- Floating Mini Frosted Sunflower Chip -->
        <div class="chip-sun">
          <span class="chip-sun-dot">
            <svg viewBox="0 0 64 64"><use href="#brand-mali-flower"/></svg>
          </span>
          <span>Mali AI</span>
        </div>

        <!-- Floating Dark AI Status Pill -->
        <div class="chip-ai">
          <span class="chip-ai-spark">
            <svg viewBox="0 0 24 24"><use href="#login-spark"/></svg>
          </span>
          <span class="chip-ai-text" id="ai-chip-text">พร้อมจัดเรียงเกียรติบัตร</span>
        </div>

        <!-- Delicate floating sparkles -->
        <svg class="spark-float sf-1" viewBox="0 0 24 24"><use href="#login-spark"/></svg>
        <svg class="spark-float sf-2" viewBox="0 0 24 24"><use href="#login-spark"/></svg>
        <svg class="spark-float sf-3" viewBox="0 0 24 24"><use href="#login-spark"/></svg>
      </div>
    </div>

    <div class="intro-bottom">
      <div class="intro-copy">
        <h2 id="intro-title">ทุกความสำเร็จ<br><span class="hl-underline">อยู่ที่นี่</span></h2>
        <p>จัดเก็บเกียรติบัตร เรียงตามความสำคัญ และคัดผลงานเข้าพอร์ต</p>
      </div>
      <div class="gallery-dots" role="tablist" aria-label="สลับมุมมองการ์ดมิวเซียม">
        <button type="button" class="g-dot is-active" data-slide="0" aria-label="มุมมองที่ 1" aria-selected="true"></button>
        <button type="button" class="g-dot" data-slide="1" aria-label="มุมมองที่ 2" aria-selected="false"></button>
        <button type="button" class="g-dot" data-slide="2" aria-label="มุมมองที่ 3" aria-selected="false"></button>
      </div>
    </div>
  </section>
</main>

<footer class="site-foot">
  <p>Student Unlock to University</p>
  <div class="ecosystem" aria-label="แบรนด์ในเครือ suu" role="group">
    <span><svg viewBox="0 0 1220 604" role="img" aria-label="suu"><use href="#login-brand-suu"/></svg></span>
    <span><svg class="ecosystem-icon" viewBox="0 0 64 64" aria-hidden="true"><use href="#brand-mali-flower"/></svg><svg viewBox="0 0 65.76 26.97" role="img" aria-label="Mali AI"><use href="#brand-mali"/></svg></span>
    <span><svg class="ecosystem-icon" viewBox="0 0 64 64" aria-hidden="true"><use href="#brand-museum-icon"/></svg><svg class="museum-wordmark" viewBox="0 0 162.95 26.68" role="img" aria-label="suu Museum"><use href="#brand-museum"/></svg></span>
  </div>
</footer>

<script>
(() => {
  const intro = document.getElementById('login-intro');
  const certBody = document.getElementById('cert-body');
  const certCategory = document.getElementById('cert-category');
  const certBar1 = document.getElementById('cert-bar-1');
  const certBar2 = document.getElementById('cert-bar-2');
  const certBar3 = document.getElementById('cert-bar-3');
  const certStamp = document.getElementById('cert-stamp');
  const plaqueSub = document.getElementById('plaque-sub');
  const aiChipText = document.getElementById('ai-chip-text');
  const dots = Array.from(document.querySelectorAll('.g-dot'));

  const allowMotion = matchMedia('(prefers-reduced-motion: no-preference)');
  const allowHover = matchMedia('(any-hover: hover) and (prefers-reduced-motion: no-preference)');

  // 1) Interactive 3D parallax + heliotropic sunflower tracking
  let raf = 0;
  let mx = 0, my = 0, rx = 0, ry = 0, fTurn = 0;

  function renderParallax() {
    raf = 0;
    intro.style.setProperty('--mx', mx.toFixed(2) + 'px');
    intro.style.setProperty('--my', my.toFixed(2) + 'px');
    intro.style.setProperty('--rx', rx.toFixed(2) + 'deg');
    intro.style.setProperty('--ry', ry.toFixed(2) + 'deg');
    intro.style.setProperty('--flower-turn', fTurn.toFixed(2) + 'deg');
  }
  function scheduleParallax() {
    if (!raf) raf = requestAnimationFrame(renderParallax);
  }

  intro.addEventListener('pointermove', event => {
    if (!allowHover.matches || event.pointerType !== 'mouse') return;
    const box = intro.getBoundingClientRect();
    const nx = (event.clientX - box.left) / box.width - 0.5;
    const ny = (event.clientY - box.top) / box.height - 0.5;
    mx = nx * 24;
    my = ny * 18;
    rx = -ny * 7.5;
    ry = nx * 9.5;
    fTurn = nx * 26;
    scheduleParallax();
  }, { passive: true });

  intro.addEventListener('pointerleave', () => {
    mx = my = rx = ry = fTurn = 0;
    scheduleParallax();
  });

  // 2) Gallery Museum Frame Theme Switcher (auto + click)
  const slides = [
    {
      cat: 'Gallery',
      stamp: 'คัดเข้าพอร์ต',
      sub: 'จัดแสดงผลงานในกรอบเดียว',
      ai: 'พร้อมจัดเรียงเกียรติบัตร',
      tint: '#fff4d1',
      dot: '#ffaf00',
      stroke: '#20201f',
      w1: '72%', w2: '90%', w3: '58%'
    },
    {
      cat: 'Mali AI',
      stamp: 'อ่านข้อมูลแล้ว',
      sub: 'แยกหมวดหมู่อัตโนมัติด้วย AI',
      ai: 'สแกนเกียรติบัตรอัตโนมัติ',
      tint: '#fff0c2',
      dot: '#f39b00',
      stroke: '#352e20',
      w1: '62%', w2: '84%', w3: '68%'
    },
    {
      cat: 'Portfolio',
      stamp: 'พร้อมยื่นมหาลัย',
      sub: 'เรียงลำดับความสำคัญได้ทันที',
      ai: 'คัดผลงานเข้าพอร์ต',
      tint: '#f3f1e8',
      dot: '#20201f',
      stroke: '#2b2b29',
      w1: '80%', w2: '76%', w3: '52%'
    }
  ];

  let activeIndex = 0;
  let swapTimer = 0;

  function applySlide(index, pulseFlower = false) {
    activeIndex = (index + slides.length) % slides.length;
    const item = slides[activeIndex];

    dots.forEach((btn, i) => {
      const on = i === activeIndex;
      btn.classList.toggle('is-active', on);
      btn.setAttribute('aria-selected', String(on));
    });

    intro.style.setProperty('--accent-tint', item.tint);
    intro.style.setProperty('--accent-dot', item.dot);
    intro.style.setProperty('--art-stroke', item.stroke);

    certBody.classList.add('is-swapping');
    aiChipText.classList.add('is-fading');

    clearTimeout(swapTimer);
    swapTimer = setTimeout(() => {
      certCategory.textContent = item.cat;
      certStamp.textContent = item.stamp;
      plaqueSub.textContent = item.sub;
      aiChipText.textContent = item.ai;
      certBar1.style.width = item.w1;
      certBar2.style.width = item.w2;
      certBar3.style.width = item.w3;
      certBody.classList.remove('is-swapping');
      aiChipText.classList.remove('is-fading');
    }, allowMotion.matches ? 210 : 0);

    if (pulseFlower && allowMotion.matches) {
      intro.classList.remove('is-pulsing');
      void intro.offsetWidth;
      intro.classList.add('is-pulsing');
    }
  }

  let autoTimer = 0;
  function restartAuto() {
    clearInterval(autoTimer);
    if (!allowMotion.matches) return;
    autoTimer = setInterval(() => applySlide(activeIndex + 1, false), 4600);
  }

  dots.forEach(btn => {
    btn.addEventListener('click', event => {
      event.stopPropagation();
      applySlide(Number(btn.dataset.slide), true);
      restartAuto();
    });
  });

  // Tap/click anywhere on the gallery card to pop the sunflower & cycle view
  intro.addEventListener('click', () => {
    applySlide(activeIndex + 1, true);
    restartAuto();
  });

  restartAuto();
})();
</script>
</body>
</html>