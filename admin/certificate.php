<?php
declare(strict_types=1);define('SUU_ADMIN',true);require __DIR__.'/bootstrap.php';$a=require_admin($db);
$id=(int)($_GET['id']??0);$row=q($db,'SELECT image_path,user_id FROM certificates WHERE id=?',[$id])->fetch();
if(!$row){http_response_code(404);exit;}audit($db,(int)$a['id'],'view_certificate',$id);session_write_close();suu_send_certificate($row);
