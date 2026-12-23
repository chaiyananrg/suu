<?php
declare(strict_types=1);
if (!defined('SUU_ADMIN')) {http_response_code(404);exit;}
define('SUU_APP',true);
require_once dirname(__DIR__).'/config/db.php';
require_once dirname(__DIR__).'/config/user-control.php';
header('Cache-Control: no-store, private');
header('X-Frame-Options: DENY');
header("Content-Security-Policy: default-src 'self'; style-src 'self'; img-src 'self'; form-action 'self'; frame-ancestors 'none'; base-uri 'none'; object-src 'none'; script-src 'none'");
header('Referrer-Policy: no-referrer');
if (empty($_SERVER['HTTPS']) || $_SERVER['HTTPS']==='off') {
    if ((int)($_SERVER['SERVER_PORT']??0)!==443) {http_response_code(403);exit('Admin requires HTTPS');}
}
session_name('SUUADMIN');
ini_set('session.use_strict_mode','1');ini_set('session.use_only_cookies','1');
session_set_cookie_params(['lifetime'=>0,'path'=>'/admin/','secure'=>true,'httponly'=>true,'samesite'=>'Strict']);
session_start();
$db=suu_db();
function h($s): string {return htmlspecialchars((string)$s,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');}
function q(PDO $db,string $sql,array $args=[]): PDOStatement {$s=$db->prepare($sql);$s->execute($args);return $s;}
function csrf(): string {return $_SESSION['admin_csrf']??=bin2hex(random_bytes(32));}
function csrf_field(): void {echo '<input type="hidden" name="csrf" value="'.h(csrf()).'">';}
function post_guard(): void {if ($_SERVER['REQUEST_METHOD']!=='POST'||!is_string($_POST['csrf']??null)||!hash_equals(csrf(),$_POST['csrf'])){http_response_code(403);exit('Invalid request');}}
function audit(PDO $db,?int $aid,string $action,?int $target=null,string $detail=''): void {
    q($db,'INSERT INTO suu_admin_audit(admin_id,action,target_id,details) VALUES(?,?,?,?)',[$aid,$action,$target,$detail]);
}
function redirect_admin(string $path): void {
    $parts=explode('?', $path, 2);
    $route=preg_replace('/\.php$/D','',$parts[0]);
    if ($route==='index') $route='';
    header('Location: /admin/'.$route.(isset($parts[1])?'?'.$parts[1]:''),true,303);exit;
}
function admin_token(): string {return hash('sha256',(string)($_SESSION['admin_token']??''));}
function clear_admin(): void {$_SESSION=[];setcookie(session_name(),'', ['expires'=>time()-3600,'path'=>'/admin/','secure'=>true,'httponly'=>true,'samesite'=>'Strict']);session_destroy();}
function require_admin(PDO $db,bool $change=false): array {
    $a=null;
    if (!empty($_SESSION['admin_token'])) {
        $a=q($db,'SELECT a.* FROM suu_admins a JOIN suu_admin_sessions s ON s.admin_id=a.id WHERE s.token_hash=? AND a.enabled=1 AND s.created_at>NOW()-INTERVAL 8 HOUR AND s.last_seen>NOW()-INTERVAL 15 MINUTE',[admin_token()])->fetch();
    }
    if (!$a) {if (!empty($_SESSION['admin_token'])) {q($db,'DELETE FROM suu_admin_sessions WHERE token_hash=?',[admin_token()]);clear_admin();}redirect_admin('login.php');}
    q($db,'UPDATE suu_admin_sessions SET last_seen=NOW() WHERE token_hash=?',[admin_token()]);
    if ((int)$a['must_change'] && !$change) redirect_admin('security.php');
    return $a;
}
function rate(PDO $db,string $name,int $limit): bool {
    $scope=hash('sha256',$name);$bucket=intdiv(time(),900);
    q($db,'DELETE FROM suu_admin_rate WHERE bucket<?',[$bucket-4]);
    q($db,'INSERT INTO suu_admin_rate(scope,bucket,attempts) VALUES(?,?,1) ON DUPLICATE KEY UPDATE attempts=attempts+1',[$scope,$bucket]);
    return (int)q($db,'SELECT attempts FROM suu_admin_rate WHERE scope=? AND bucket=?',[$scope,$bucket])->fetchColumn()<=$limit;
}
function reauth(PDO $db,array $a): bool {
    return rate($db,'reauth:'.$a['id'],8) && password_verify((string)($_POST['password']??''),$a['password_hash']);
}
function flash(string $m): void {$_SESSION['flash']=$m;}
function render_flash(): void {if(isset($_SESSION['flash'])){echo '<div class="notice">'.h($_SESSION['flash']).'</div>';unset($_SESSION['flash']);}}
function count_value(PDO $db,string $sql,array $args=[]): int {return (int)q($db,$sql,$args)->fetchColumn();}
function revoke_user(PDO $db,int $uid): void {
    q($db,'INSERT INTO suu_user_control(user_id,version) VALUES(?,1) ON DUPLICATE KEY UPDATE version=version+1',[$uid]);
    q($db,'DELETE FROM suu_remember WHERE user_id=?',[$uid]);
}
