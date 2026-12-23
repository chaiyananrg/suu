<?php
declare(strict_types=1);
defined('SUU_APP') || exit;
require_once __DIR__.'/user-control.php';
const SUU_COOKIE = 'suu_remember_v13';

function suu_set_device(string $value, int $expiry): void {
    setcookie(SUU_COOKIE, $value, [
        'expires'=>$expiry, 'path'=>'/', 'secure'=>session_get_cookie_params()['secure'],
        'httponly'=>true, 'samesite'=>'Lax'
    ]);
}

function suu_forget_device(PDO $db): void {
    $token = $_COOKIE[SUU_COOKIE] ?? '';
    $hashes = [$_SESSION['device_hash'] ?? ''];
    if (is_string($token) && preg_match('/^[a-f0-9]{64}$/D', $token)) {
        $hashes[] = hash('sha256', $token);
    }
    foreach(array_unique(array_filter($hashes)) as $hash){
        $db->prepare('DELETE FROM suu_remember WHERE token_hash=?')->execute([$hash]);
    }
    suu_set_device('', time()-3600);
    unset($_SESSION['user_version'], $_COOKIE[SUU_COOKIE], $_SESSION['device_hash'], $_SESSION['device_until'], $_SESSION['user']);
}

function suu_remember_device(PDO $db, int $uid): void {
    $expiry = time()+30*86400;
    $_SESSION['device_until'] = $expiry;
    try {
        try {
            $db->exec('DELETE FROM suu_remember WHERE expires_at <= '.time());
        } catch (PDOException $e) {
            if ($e->getCode() !== '42S02') throw $e;
            throw $e;
        }
        $token = bin2hex(random_bytes(32));
        $hash = hash('sha256',$token);
        $db->prepare('INSERT INTO suu_remember (token_hash,user_id,expires_at) VALUES (?,?,?)')
           ->execute([$hash,$uid,$expiry]);
        $_SESSION['device_hash']=$hash;
        suu_set_device($token,$expiry);
    } catch (PDOException $e) {
        error_log('SUU remember setup failed. Import database/admin.sql. SQLSTATE '.$e->getCode());
        $_SESSION['remember_warning']=true;
    }
}

function suu_restore_device(PDO $db): void {
    if (isset($_SESSION['user'])) {
        if (!isset($_SESSION['device_until'])) {
            // Existing v12 sessions need a fresh Google sign-in before persistence.
            unset($_SESSION['user']);
        } elseif ($_SESSION['device_until'] <= time()) {
            suu_forget_device($db);
            return;
        } else { suu_user_session_valid($db); return; }
    }
    $token=$_COOKIE[SUU_COOKIE] ?? '';
    if (!is_string($token) || !preg_match('/^[a-f0-9]{64}$/D',$token)) return;
    $hash=hash('sha256',$token);
    $db->beginTransaction();
    try {
        $lookup=$db->prepare('SELECT user_id FROM suu_remember WHERE token_hash=? AND expires_at>?');
        $lookup->execute([$hash,time()]);$uid=(int)$lookup->fetchColumn();
        if (!$uid) {$db->rollBack();suu_set_device('',time()-3600);return;}
        $state=suu_lock_user($db,$uid);
        $stmt=$db->prepare('SELECT u.id,u.google_sub,u.name,u.email,u.picture,r.expires_at
            FROM suu_remember r JOIN users u ON u.id=r.user_id WHERE r.token_hash=? AND r.user_id=? AND r.expires_at>? FOR UPDATE');
        $stmt->execute([$hash,$uid,time()]);$user=$stmt->fetch(PDO::FETCH_ASSOC);
        if (!$user || (int)$state['disabled']) {$db->rollBack();suu_set_device('',time()-3600);return;}
        $db->commit();
        session_regenerate_id(true);
        $_SESSION=['user'=>['id'=>(int)$user['id'],'sub'=>$user['google_sub'],'name'=>$user['name'],
            'email'=>$user['email'],'picture'=>$user['picture']],
            'user_version'=>(int)$state['version'],'device_hash'=>$hash,'device_until'=>(int)$user['expires_at']];
    } catch (Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        throw $e;
    }
}
