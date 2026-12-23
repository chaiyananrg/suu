<?php
declare(strict_types=1);
defined('SUU_APP') || exit;
function suu_control(PDO $db,int $uid,bool $lock=false): array {
    $q=$db->prepare('SELECT version,disabled,moved_to FROM suu_user_control WHERE user_id=?'.($lock?' FOR UPDATE':''));
    $q->execute([$uid]); return $q->fetch() ?: ['version'=>0,'disabled'=>0,'moved_to'=>null];
}
function suu_lock_user(PDO $db,int $uid): array {
    $q=$db->prepare('SELECT id FROM users WHERE id=? FOR UPDATE'); $q->execute([$uid]);
    if (!$q->fetchColumn()) throw new RuntimeException('Account not found');
    return suu_control($db,$uid,true);
}
function suu_user_session_valid(PDO $db): bool {
    $uid=(int)($_SESSION['user']['id']??0);
    if (!$uid) return false;
    $q=$db->prepare('SELECT id FROM users WHERE id=?');$q->execute([$uid]);
    $exists=(bool)$q->fetchColumn();$s=suu_control($db,$uid);
    if (!$exists) { suu_forget_device($db); return false; }
    if ((int)$s['disabled'] || !isset($_SESSION['user_version']) || (int)$_SESSION['user_version'] !== (int)$s['version']) {
        suu_forget_device($db); unset($_SESSION['user_version']); return false;
    }
    return true;
}
function suu_activity(PDO $db,int $uid): void {
    $db->prepare('INSERT IGNORE INTO suu_activity(day,user_id) VALUES(CURDATE(),?)')->execute([$uid]);
}
function suu_event(PDO $db,int $uid,string $kind): void {
    $db->prepare('INSERT INTO suu_events(event_type,user_id) VALUES(?,?)')->execute([$kind,$uid]);
}
function suu_cert_url(int $id,string $stored): string {
    return $stored === '' ? '' : '/user/certificate?id='.$id;
}
function suu_send_certificate(array $row): void {
    $path=(string)($row['image_path']??'');
    if (!preg_match('~^uploads/(cert_[0-9]+_[a-f0-9]+\.(jpg|jpeg|png|webp))$~D',$path,$m)) {http_response_code(404);exit;}
    $base=realpath(dirname(__DIR__).'/uploads');
    $file=realpath(dirname(__DIR__).'/'.$path);
    if (!$base || !$file || dirname($file)!==$base || !is_file($file)) {http_response_code(404);exit;}
    $types=['jpg'=>'image/jpeg','jpeg'=>'image/jpeg','png'=>'image/png','webp'=>'image/webp'];
    header('Content-Type: '.$types[$m[2]]);
    header('Cache-Control: private, no-store');
    header('X-Content-Type-Options: nosniff');
    header('Content-Length: '.filesize($file));
    readfile($file);exit;
}
