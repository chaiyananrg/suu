<?php
declare(strict_types=1);

/**
 * ศูนย์กลางการเชื่อมต่อฐานข้อมูล MySQL และค่าตั้งระบบ (suu)
 *
 * การป้องกันหลายชั้น (Defense-in-Depth):
 * 1) ต้องเรียกผ่านไฟล์หลักที่ประกาศ SUU_APP = true เท่านั้น (ป้องกันการเข้าตรงผ่าน URL)
 * 2) ตรวจสอบชื่อสคริปต์ที่รันจริง ป้องกันการเรียกตรงแม้มีช่องโหว่การตั้งค่าเซิร์ฟเวอร์
 * 3) โฟลเดอร์ config/ ถูกล็อกด้วย .htaccess (Apache 2.2/2.4) และ index.php ส่ง 403
 * 4) รองรับการดึงค่าจาก Environment Variables (SUU_DB_*, SUU_GOOGLE_*) เพื่อย้ายออกจากโค้ดได้ทันที
 * 5) ปิด Emulated Prepares และไม่แสดงรายละเอียด Error/รหัสผ่านออกสู่หน้าเว็บ
 *
 * คำแนะนำด้านความปลอดภัย:
 * - หากเคยแชร์หรืออัปโหลดไฟล์นี้ในที่สาธารณะ/แชท ควรเปลี่ยนรหัสผ่านฐานข้อมูล MySQL
 *   และสร้าง Google OAuth Client Secret ใหม่ จากนั้นอัปเดตเฉพาะไฟล์นี้เพียงไฟล์เดียว
 */

if (
    !defined('SUU_APP')
    || SUU_APP !== true
    || (isset($_SERVER['SCRIPT_FILENAME']) && realpath((string)$_SERVER['SCRIPT_FILENAME']) === realpath(__FILE__))
) {
    http_response_code(403);
    header('Content-Type: text/plain; charset=utf-8');
    exit('403 Forbidden');
}

date_default_timezone_set('Asia/Bangkok');

// ปิดการแสดง Error ดิบใน Production (ให้บันทึกลง Error Log ของเซิร์ฟเวอร์แทน)
ini_set('display_errors', '0');
ini_set('log_errors', '1');

/**
 * ส่ง Security Headers มาตรฐานให้กับทุกหน้าที่เรียกใช้ไฟล์นี้
 */
function suu_send_security_headers(): void
{
    if (headers_sent()) {
        return;
    }
    header('X-Content-Type-Options: nosniff');
    header('X-Frame-Options: SAMEORIGIN');
    header('Referrer-Policy: strict-origin-when-cross-origin');
    header('Permissions-Policy: camera=(), microphone=(), geolocation=()');
}

/**
 * เริ่ม Session อย่างปลอดภัย (HttpOnly, SameSite=Lax, Secure เมื่อใช้ HTTPS)
 */
function suu_start_session(): void
{
    if (session_status() === PHP_SESSION_ACTIVE) {
        return;
    }
    $isHttps = (
        (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (isset($_SERVER['SERVER_PORT']) && (int)$_SERVER['SERVER_PORT'] === 443)
        || (isset($_SERVER['HTTP_X_FORWARDED_PROTO']) && strtolower((string)$_SERVER['HTTP_X_FORWARDED_PROTO']) === 'https')
    );

    ini_set('session.use_strict_mode', '1');
    ini_set('session.use_only_cookies', '1');
    ini_set('session.cookie_httponly', '1');

    session_set_cookie_params([
        'lifetime' => 0,
        'path'     => '/',
        'domain'   => '',
        'secure'   => $isHttps,
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    session_start();
}

/**
 * อ่านค่า Config จาก Environment Variable ก่อน ถ้าไม่มีค่อยใช้ค่าเริ่มต้น
 */
function suu_env(string $key, string $default = ''): string
{
    $val = getenv($key);
    if ($val !== false && $val !== '') {
        return (string)$val;
    }
    if (isset($_ENV[$key]) && $_ENV[$key] !== '') {
        return (string)$_ENV[$key];
    }
    return $default;
}

/**
 * ดึงการเชื่อมต่อ PDO แบบ Singleton (แก้การตั้งค่าฐานข้อมูลที่จุดนี้จุดเดียว)
 */
function suu_db(): PDO
{
    static $pdo = null;
    if ($pdo instanceof PDO) {
        return $pdo;
    }

    $dbHost = suu_env('SUU_DB_HOST', '127.0.0.1');
    $dbName = suu_env('SUU_DB_NAME', '');
    $dbUser = suu_env('SUU_DB_USER', '');
    $dbPass = suu_env('SUU_DB_PASS', '');
    $dbPort = suu_env('SUU_DB_PORT', '3306');

    $dsn = sprintf(
        'mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4',
        $dbHost,
        $dbPort,
        $dbName
    );

    try {
        $pdo = new PDO(
            $dsn,
            $dbUser,
            $dbPass,
            [
                PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES   => false,
                PDO::MYSQL_ATTR_INIT_COMMAND => "SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci, time_zone = '+07:00'",
            ]
        );
        $pdo->exec("SET time_zone = '+07:00'");
        return $pdo;
    } catch (PDOException $e) {
        error_log('[SUU DB Error] ' . $e->getMessage());
        http_response_code(500);
        header('Content-Type: text/plain; charset=utf-8');
        exit('ไม่สามารถเชื่อมต่อฐานข้อมูลได้ กรุณาลองใหม่อีกครั้งภายหลัง');
    }
}

/**
 * ดึงค่า Google OAuth 2.0 จากศูนย์กลาง
 *
 * @return array{client_id: string, client_secret: string, redirect_uri: string}
 */
function suu_oauth_config(): array
{
    return [
        'client_id'     => suu_env('SUU_GOOGLE_CLIENT_ID', ''),
        'client_secret' => suu_env('SUU_GOOGLE_CLIENT_SECRET', ''),
        'redirect_uri'  => suu_env('SUU_GOOGLE_REDIRECT_URI', ''),
    ];
}

/**
 * สร้างหรือดึง CSRF Token ประจำ Session
 */
function suu_csrf_token(): string
{
    suu_start_session();
    if (empty($_SESSION['csrf_token']) || !is_string($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf_token'];
}

/**
 * ตรวจสอบ CSRF Token แบบ timing-safe
 */
function suu_verify_csrf(?string $incomingToken): bool
{
    if (empty($incomingToken) || !is_string($incomingToken)) {
        return false;
    }
    return hash_equals(suu_csrf_token(), $incomingToken);
}

suu_send_security_headers();
