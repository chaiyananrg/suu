<?php
declare(strict_types=1);define('SUU_ADMIN',true);require __DIR__.'/bootstrap.php';post_guard();$a=require_admin($db,true);q($db,'DELETE FROM suu_admin_sessions WHERE token_hash=?',[admin_token()]);audit($db,(int)$a['id'],'admin_logout');clear_admin();redirect_admin('login.php');
