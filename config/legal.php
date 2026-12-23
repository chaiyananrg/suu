<?php
declare(strict_types=1);
defined('SUU_APP')||exit;
const SUU_TERMS_VERSION='2026-12-22';
const SUU_PRIVACY_VERSION='2026-12-22';
function suu_legal_ok(PDO $db,int $id):bool{
    $s=$db->prepare('SELECT 1 FROM suu_legal_acceptances WHERE user_id=? AND terms_version=? AND privacy_version=?');
    $s->execute([$id,SUU_TERMS_VERSION,SUU_PRIVACY_VERSION]);return (bool)$s->fetchColumn();
}
function suu_legal_record(PDO $db,int $id):void{
    $db->prepare('INSERT INTO suu_legal_acceptances(user_id,terms_version,privacy_version) VALUES(?,?,?) ON DUPLICATE KEY UPDATE accepted_at=accepted_at')->execute([$id,SUU_TERMS_VERSION,SUU_PRIVACY_VERSION]);
}
function suu_legal_gate(PDO $db):void{
    if (empty($_SESSION['user']['id']))return;
    try{if(suu_legal_ok($db,(int)$_SESSION['user']['id']))return;}catch(Throwable $e){http_response_code(503);exit('Service unavailable: legal migration required');}
    if($_SERVER['REQUEST_METHOD']==='POST'){http_response_code(403);header('Content-Type: application/json');echo json_encode(['ok'=>false,'error'=>'Please accept the terms at /user/login']);exit;}
    header('Location: /user/login');exit;
}
