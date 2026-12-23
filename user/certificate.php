<?php
declare(strict_types=1);
define('SUU_APP',true);
require dirname(__DIR__).'/config/db.php';
require dirname(__DIR__).'/config/remember.php';
suu_start_session();$db=suu_db();suu_restore_device($db);require_once dirname(__DIR__).'/config/legal.php';suu_legal_gate($db);
if (empty($_SESSION['user']['id'])) {http_response_code(401);exit;}
$q=$db->prepare('SELECT image_path FROM certificates WHERE id=? AND user_id=?');
$q->execute([(int)($_GET['id']??0),(int)$_SESSION['user']['id']]);
suu_send_certificate($q->fetch()?:[]);
