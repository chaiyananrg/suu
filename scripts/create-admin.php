<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') {http_response_code(404);exit;}
define('SUU_APP', true);
require dirname(__DIR__).'/config/db.php';
$username = trim((string)getenv('SUU_ADMIN_USERNAME'));
$password = (string)getenv('SUU_ADMIN_PASSWORD');
if (!preg_match('/^[a-zA-Z0-9_.-]{3,64}$/', $username) || strlen($password)<16) {
 fwrite(STDERR, "Set SUU_ADMIN_USERNAME and a unique SUU_ADMIN_PASSWORD (16+ characters).\n");
 exit(1);
}
$hash = password_hash($password, PASSWORD_DEFAULT);
try {
 suu_db()->prepare('INSERT INTO suu_admins (username,password_hash,must_change) VALUES (?,?,1)')->execute([$username,$hash]);
 echo "Admin created. Change the password at first sign-in.\n";
} catch (Throwable $e) {fwrite(STDERR,"Admin not created. Check database setup or duplicate username.\n");exit(1);}
