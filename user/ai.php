<?php
declare(strict_types=1);
define('SUU_APP', true);

// Provider credentials are loaded from server environment variables.
const MALI_OPENROUTER_MODEL = 'google/gemma-4-31b-it:free';
// Server-side only. See .env.example.

const MALI_TYPHOON_MODEL = 'typhoon-ocr';
// Server-side only. TYPHOON_API_KEY environment variable overrides this value.

const MALI_OMNI_MODEL = 'nvidia/nemotron-3-nano-omni-30b-a3b-reasoning';


try {
    foreach (['db.php', 'remember.php', 'mali-keys.php', 'nvidia.php'] as $configFile) {
        $configPath = dirname(__DIR__) . '/config/' . $configFile;
        if (!is_readable($configPath)) {
            throw new RuntimeException('ไม่พบ config/' . $configFile);
        }
        require_once $configPath;
    }
    if (MALI_NVIDIA_API_KEY !== '' && !getenv('NVIDIA_API_KEY')) {
        putenv('NVIDIA_API_KEY=' . trim(MALI_NVIDIA_API_KEY));
    }
    header('Cache-Control: private, no-store');
    suu_start_session();
    $pdo = suu_db();
    suu_restore_device($pdo);require_once dirname(__DIR__).'/config/legal.php';suu_legal_gate($pdo);
} catch (Throwable $error) {
    $reference = bin2hex(random_bytes(5));
    error_log('Mali startup [' . $reference . '] ' . get_class($error) . ' at ' . basename($error->getFile()) . ':' . $error->getLine());
    $message = isset($configPath) && !is_readable($configPath)
        ? 'ไม่พบ config/' . $configFile . ' กรุณาวาง user/ai.php ตามโครงสร้างใหม่'
        : 'เริ่มระบบ SUU ไม่สำเร็จ โปรดตรวจ PHP error log ด้วยรหัส ' . $reference;
    http_response_code(503);
    header('Cache-Control: no-store');
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['ok' => false, 'error' => $message], JSON_UNESCAPED_UNICODE);
    } else {
        header('Content-Type: text/plain; charset=utf-8');
        echo $message;
    }
    exit;
}

// บังคับเข้าสู่ระบบก่อนใช้งาน (API คืน 401 JSON / หน้าเว็บส่งไป /user/login)
if (empty($_SESSION['user']['id'])) {
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        http_response_code(401);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['ok' => false, 'error' => 'กรุณาเข้าสู่ระบบก่อนใช้งาน'], JSON_UNESCAPED_UNICODE);
        exit;
    }
    $_SESSION['user_next']='/user/ai';
    header('Location: /user/login');
    exit;
}

$currentUser = $_SESSION['user'];
$userId      = (int)$currentUser['id'];
$csrfToken   = suu_csrf_token();
suu_activity($pdo,$userId);

$allowedModels = [
    MALI_OMNI_MODEL,
    MALI_OPENROUTER_MODEL,
    'thinkingmachines/inkling-2-small',
];

function mali_api_key(): string {
    if (function_exists('nvKey')) {
        $k = (string)nvKey();
        if ($k !== '') return $k;
    }
    return trim(MALI_NVIDIA_API_KEY);
}

/** Shared, file-locked OpenRouter rate gate for all PHP workers.
 * 15 RPM is below 20 RPM public cap. Daily default is conservatively 45.
 * Returns wait in seconds; it reserves a slot only when wait=0.
 */
function mali_or_gate(): array {
    $dir = dirname(__DIR__) . '/config';
    $path = $dir . '/.mali-openrouter-rate.json';
    $fh = @fopen($path, 'c+');
    if (!$fh) return ['ok'=>false, 'wait'=>30, 'error'=>'ไม่สามารถเปิดไฟล์คิว OpenRouter ใน config ได้'];
    if (!flock($fh, LOCK_EX)) { fclose($fh); return ['ok'=>false,'wait'=>5]; }
    rewind($fh);
    $st = json_decode(stream_get_contents($fh) ?: '{}', true);
    if (!is_array($st)) $st = [];
    $now = time();
    $day = gmdate('Y-m-d', $now);
    if (($st['day'] ?? '') !== $day) $st = ['day'=>$day, 'used'=>0, 'last'=>0, 'pause_until'=>0];
    $daily = max(1, min(1000, (int)(getenv('MALI_OR_DAILY_LIMIT') ?: 45)));
    $wait = max(0, (int)($st['pause_until'] ?? 0)-$now, (int)($st['last'] ?? 0)+4-$now);
    if ((int)($st['used'] ?? 0) >= $daily) $wait = max($wait, (strtotime('tomorrow UTC') ?: ($now + 86400)) - $now);
    if ($wait <= 0) { $st['used'] = (int)($st['used'] ?? 0)+1; $st['last']=$now; }
    rewind($fh); ftruncate($fh,0); fwrite($fh,json_encode($st)); fflush($fh); flock($fh, LOCK_UN); fclose($fh);
    return ['ok'=>$wait<=0, 'wait'=>$wait, 'used'=>$st['used'], 'limit'=>$daily];
}
function mali_or_pause(int $seconds): void {
    $fh = @fopen(dirname(__DIR__) . '/config/.mali-openrouter-rate.json','c+');
    if (!$fh) return;
    if (flock($fh, LOCK_EX)) {
        rewind($fh); $st=json_decode(stream_get_contents($fh) ?: '{}',true); if (!is_array($st)) $st=[];
        $st['pause_until']=max((int)($st['pause_until']??0),time()+max(1,min(3600,$seconds)));
        rewind($fh); ftruncate($fh,0); fwrite($fh,json_encode($st)); fflush($fh); flock($fh,LOCK_UN);
    }
    fclose($fh);
}
/** OpenRouter upstream failure: pause new requests globally, without burning repeated slots. */
function mali_or_provider_failure(int $status, int $retryAfter, string $response): array {
    $temporary = in_array($status, [502, 503, 504, 529], true);
    $delay = max(30, min(300, $retryAfter > 0 ? $retryAfter : 90));
    if ($temporary) mali_or_pause($delay);
    $parsed = json_decode($response, true);
    $provider = $parsed['error']['metadata']['provider_name'] ?? $parsed['error']['metadata']['provider'] ?? null;
    $requestId = $parsed['id'] ?? null;
    error_log('Mali OpenRouter upstream HTTP ' . $status . ' provider=' . (is_string($provider) ? $provider : 'unknown') . ' id=' . (is_string($requestId) ? $requestId : '-'));
    $message = $temporary
        ? 'ผู้ให้บริการ Gemma 4 ไม่พร้อมให้บริการชั่วคราว (HTTP ' . $status . ') กรุณาลองใหม่หลังช่วงพักคิว หรือเปลี่ยนโมเดล'
        : 'OpenRouter ตอบกลับ HTTP ' . $status;
    return ['message'=>$message, 'retry_after'=>$temporary ? $delay : 0, 'upstream_status'=>$status, 'provider'=>$provider, 'request_id'=>$requestId];
}
function mali_or_reject(array $rate): never {
    http_response_code(429);
    header('Retry-After: ' . max(1,(int)($rate['wait']??4)));
    echo json_encode(['ok'=>false, 'error'=>['message'=>'OpenRouter กำลังจำกัดอัตราการใช้งาน','retry_after'=>(int)($rate['wait']??4)]],JSON_UNESCAPED_UNICODE);
    exit;
}
function mali_or_image_content(string $dataUrl, string $prompt): array {
    require_once dirname(__DIR__).'/config/webp.php';$dataUrl=suu_ai_webp($dataUrl);
    if (!preg_match('~^data:image/(jpeg|png|webp);base64,([a-zA-Z0-9+/=]+)$~D', $dataUrl, $m)) throw new RuntimeException('รองรับเฉพาะ JPEG, PNG, WebP แบบ base64');
    if (strlen($m[2]) > 2800000 || base64_decode($m[2],true) === false) throw new RuntimeException('ภาพเกิน 2 MB หรือรูปแบบไม่ถูกต้อง');
    return [['type'=>'text','text'=>$prompt],['type'=>'image_url','image_url'=>['url'=>$dataUrl]]];
}


/** Typhoon OCR: shared request pacing, 15 RPM maximum; no local daily quota. */
function mali_typhoon_key(): string {
    return trim((string)(getenv('TYPHOON_API_KEY') ?: MALI_TYPHOON_KEY));
}
function mali_typhoon_gate(int $pauseSeconds = 0): array {
    $path = dirname(__DIR__) . '/config/.mali-typhoon-rate.json';
    $fh = @fopen($path, 'c+');
    if (!$fh) return ['ok'=>false, 'wait'=>0, 'error'=>'ไม่สามารถเปิดไฟล์คิว Typhoon ใน config ได้'];
    try {
        if (!flock($fh, LOCK_EX)) return ['ok'=>false,'wait'=>0,'error'=>'ไม่สามารถล็อกคิว Typhoon ได้'];
        rewind($fh);
        $raw = stream_get_contents($fh);
        $st = $raw === '' ? [] : json_decode((string)$raw, true);
        if (!is_array($st)) return ['ok'=>false,'wait'=>0,'error'=>'ไฟล์คิว Typhoon ไม่ถูกต้อง'];
        $now = microtime(true);
        if ($pauseSeconds > 0) {
            $st['pause_until'] = max((float)($st['pause_until'] ?? 0), $now + $pauseSeconds);
        }
        $wait = (int)ceil(max(0, (float)($st['pause_until'] ?? 0) - $now, (float)($st['last'] ?? 0) + 4.05 - $now));
        if ($pauseSeconds === 0 && $wait === 0) $st['last'] = $now;
        $serialized = json_encode($st);
        rewind($fh);
        if (!ftruncate($fh, 0) || fwrite($fh, $serialized) !== strlen($serialized) || !fflush($fh)) {
            return ['ok'=>false,'wait'=>0,'error'=>'ไม่สามารถบันทึกคิว Typhoon ได้'];
        }
        return ['ok'=>$pauseSeconds === 0 && $wait === 0, 'wait'=>$wait];
    } finally {
        flock($fh, LOCK_UN);
        fclose($fh);
    }
}
function mali_typhoon_error(int $status, string $message, int $retry = 0, bool $retryable = false): void {
    http_response_code($status);
    if ($retry > 0) header('Retry-After: ' . $retry);
    echo json_encode(['ok'=>false,'error'=>$message,'retry_after'=>$retry,'retryable'=>$retryable], JSON_UNESCAPED_UNICODE);
    exit;
}
function mali_typhoon_read(): void {
    session_write_close();
    header('Cache-Control: no-store');
    $key = mali_typhoon_key();
    if ($key === '' || !function_exists('curl_init')) mali_typhoon_error(503, 'กรุณาตั้งค่า TYPHOON_API_KEY และเปิด PHP cURL');
    if ((int)($_SERVER['CONTENT_LENGTH'] ?? 0) > 3000000) mali_typhoon_error(413, 'รูปภาพใหญ่เกิน 2 MB');
    $input = json_decode((string)file_get_contents('php://input', false, null, 0, 3000001), true);
    $image = $input['image'] ?? null;
    if (!is_string($image) || !preg_match('~^data:image/(jpeg|png|webp);base64,([a-zA-Z0-9+/=]+)$~D', $image, $m) || strlen($m[2]) > 2796204) mali_typhoon_error(400, 'รองรับ JPG, PNG หรือ WebP ขนาดไม่เกิน 12 MB');
    $bytes = base64_decode($m[2], true);
    if ($bytes === false || strlen($bytes) > 2097152) mali_typhoon_error(400, 'รูปภาพไม่ถูกต้องหรือใหญ่เกิน 2 MB');
    $info = @getimagesizefromstring($bytes);
    if (!$info || ($info['mime'] ?? '') !== 'image/' . $m[1]) mali_typhoon_error(400, 'ไฟล์ไม่ใช่รูปภาพที่รองรับ');
    if ($info[0] * $info[1] > 24000000) mali_typhoon_error(400, 'ภาพเกิน 24 ล้านพิกเซล');
    unset($bytes, $m);
    try{require_once dirname(__DIR__).'/config/webp.php';$image=suu_ai_webp($image);}catch(Throwable $e){mali_typhoon_error(400,'Cannot convert image to WebP');}
    $gate = mali_typhoon_gate();
    if (!$gate['ok']) {
        if (isset($gate['error'])) mali_typhoon_error(503, $gate['error']);
        mali_typhoon_error(429, 'กำลังรอคิว Typhoon OCR', max(1, $gate['wait']), true);
    }
    $prompt = "Extract all text from the image.\n\nInstructions:\n- Only return the clean Markdown.\n- Do not include any explanation or extra text.\n- You must include all information on the page.\n\nFormatting Rules:\n- Tables: Render tables using <table>...</table> in clean HTML format.\n- Equations: Render equations using LaTeX syntax with inline ($...$) and block ($$...$$).\n- Preserve the original text and reading order.";
    $payload = [
        'model'=>MALI_TYPHOON_MODEL,
        'messages'=>[['role'=>'user','content'=>[
            ['type'=>'image_url','image_url'=>['url'=>$image]],
            ['type'=>'text','text'=>$prompt],
        ]]],
        'temperature'=>0.1, 'max_tokens'=>2500, 'stream'=>false,
    ];
    if (function_exists('set_time_limit')) @set_time_limit(120);
    $retry = 0;
    $ch = curl_init('https://api.opentyphoon.ai/v1/chat/completions');
    curl_setopt_array($ch, [
        CURLOPT_POST=>true, CURLOPT_RETURNTRANSFER=>true,
        CURLOPT_POSTFIELDS=>json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
        CURLOPT_HTTPHEADER=>['Authorization: Bearer ' . $key, 'Content-Type: application/json', 'Accept: application/json'],
        CURLOPT_CONNECTTIMEOUT=>15, CURLOPT_TIMEOUT=>90,
        CURLOPT_HEADERFUNCTION=>static function ($ch, $line) use (&$retry) {
            if (stripos($line, 'Retry-After:') === 0) {
                $v = trim(substr($line, 12));
                $retry = ctype_digit($v) ? (int)$v : max(0, (strtotime($v) ?: time()) - time());
            }
            return strlen($line);
        },
    ]);
    $body = curl_exec($ch);
    $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    if ($body === false) mali_typhoon_error(502, 'เชื่อมต่อ Typhoon OCR ไม่สำเร็จ กรุณาลองใหม่');
    $json = json_decode((string)$body, true);
    if ($code === 429) {
        $message = $json['error']['message'] ?? '';
        if (is_string($message) && preg_match('/retry after\s+(\d{4}-\d{2}-\d{2}T[^\s.,]+(?:\.\d+)?Z?)/i', $message, $match)) {
            $retry = max($retry, (strtotime($match[1]) ?: time()) - time());
        }
        $retry = max(5, $retry ?: 60);
        mali_typhoon_gate($retry);
        mali_typhoon_error(429, 'Typhoon OCR จำกัดอัตราการใช้งาน', $retry, true);
    }
    if (in_array($code, [500,502,503,504,529], true)) {
        $retry = max(30, $retry);
        mali_typhoon_gate($retry);
        mali_typhoon_error(503, 'Typhoon OCR ไม่พร้อมชั่วคราว กรุณารอแล้วลองใหม่', $retry);
    }
    if ($code !== 200) mali_typhoon_error(502, 'Typhoon OCR ตอบกลับ HTTP ' . $code . ($code === 401 || $code === 403 ? ' • ตรวจสอบ API Key' : ''));
    $text = trim((string)($json['choices'][0]['message']['content'] ?? ''));
    if ($text === '') mali_typhoon_error(422, 'ไม่พบข้อความในภาพ กรุณาตรวจสอบความชัดหรือกรอกเอง');
    echo json_encode(['ok'=>true,'model'=>MALI_TYPHOON_MODEL,'text'=>$text,'truncated'=>($json['choices'][0]['finish_reason'] ?? '') === 'length'], JSON_UNESCAPED_UNICODE);
    exit;
}

/**
 * ดึงข้อมูลจากรูปแบบแท็ก <<<KEY>>> ค่า (เสถียรกว่า JSON ไม่พังจากเครื่องหมายคำพูด)
 */
function mali_parse_cert_tags(string $text): ?array {
    $text = trim($text);
    // Ignore a reasoning preamble only when its closing marker is present.
    $text = preg_replace('~<think>.*?</think>~is', '', $text);
    if (stripos($text, '<think>') !== false) return null;
    $keys = [
        'title'         => 'TITLE',
        'category'      => 'CATEGORY',
        'weight'        => 'WEIGHT',
        'weight_reason' => 'REASON',
        'issuer'        => 'ISSUER',
        'recipient'     => 'RECIPIENT',
        'date'          => 'DATE',
        'summary'       => 'SUMMARY',
    ];

    $result = [];
    $found  = 0;

    foreach ($keys as $field => $tag) {
        $pattern = '/<<<\s*' . $tag . '\s*>>>\s*(.*?)(?=\s*<<<\s*[A-Z_]+\s*>>>|$)/su';
        if (preg_match($pattern, $text, $m)) {
            $val = trim(str_replace(["\r\n", "\r"], "\n", $m[1]));
            $val = trim($val, " \t\n\r\0\x0B`*");
            $result[$field] = $val;
            $found++;
        } else {
            $result[$field] = '';
        }
    }

    if ($found === 0 || ($result['title'] === '' || !in_array($result['category'], ['การแข่งขัน', 'อบรม', 'กิจกรรม'], true))) {
        return null;
    }

    return $result;
}

// ==========================================
// คำขอ POST API
// ==========================================
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    header('Content-Type: application/json; charset=utf-8');

    $incomingToken = $_POST['csrf_token'] ?? ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
    if (!suu_verify_csrf((string)$incomingToken)) {
        http_response_code(403);
        echo json_encode(['ok' => false, 'error' => 'Invalid CSRF token'], JSON_UNESCAPED_UNICODE);
        exit;
    }

    $action = (string)($_GET['action'] ?? '');
    if ($action === 'cert-ocr') mali_typhoon_read();

    // ------------------------------------------
    // 1. สรุปข้อความ OCR เกียรติบัตรด้วย AI (ส่งเฉพาะข้อความ ไม่ส่งรูป)
    // ------------------------------------------
    if ($action === 'cert-summary') {
        session_write_close();
        header('Cache-Control: no-store');

        $key = mali_api_key();
        if (($key === '' && MALI_OPENROUTER_KEY === '') || !function_exists('curl_init')) {
            http_response_code(503);
            echo json_encode(['ok' => false, 'error' => 'กรุณาตั้งค่า NVIDIA_API_KEY และเปิด PHP cURL'], JSON_UNESCAPED_UNICODE);
            exit;
        }

        $ticket = $_SERVER['HTTP_X_QUEUE_TICKET'] ?? '';
        // OpenRouter requests do not use the legacy NVIDIA ticket.
        $requestedModel = '';
        if (isset($_SERVER['CONTENT_LENGTH']) && (int)$_SERVER['CONTENT_LENGTH'] > 3500000) {
            http_response_code(413); echo json_encode(['ok'=>false,'error'=>'รูปภาพใหญ่เกินไป'],JSON_UNESCAPED_UNICODE); exit;
        }
        $raw = file_get_contents('php://input', false, null, 0, 3500000);
        $input = json_decode((string)$raw, true);
        $requestedModel = (string)($input['model'] ?? MALI_OMNI_MODEL);
        if ($requestedModel !== MALI_OPENROUTER_MODEL && !preg_match('/^[a-f0-9]{32}$/D', $ticket)) {
            http_response_code(400);
            echo json_encode(['ok' => false, 'error' => 'กรุณาต่อคิวก่อนส่งข้อความให้ AI สรุป'], JSON_UNESCAPED_UNICODE);
            exit;
        }

        $ocrText = trim((string)($input['text'] ?? ''));
        $model = (string)($input['model'] ?? MALI_OMNI_MODEL);

        if (!in_array($model, $allowedModels, true)) {
            $model = MALI_OMNI_MODEL;
        }
        if (!function_exists('mb_strlen') || !function_exists('mb_substr') || !function_exists('mb_strpos')) {
            http_response_code(503);
            echo json_encode(['ok' => false, 'error' => 'กรุณาเปิด PHP mbstring เพื่อสรุปข้อความเกียรติบัตร'], JSON_UNESCAPED_UNICODE);
            exit;
        }
        $isOpenRouter = $model === MALI_OPENROUTER_MODEL;
        if ($ocrText === '' || mb_strlen($ocrText, 'UTF-8') < 4) {
            http_response_code(400);
            echo json_encode(['ok' => false, 'error' => 'ไม่พบข้อความ OCR สำหรับส่งให้ AI สรุป'], JSON_UNESCAPED_UNICODE);
            exit;
        }
        if (mb_strlen($ocrText, 'UTF-8') > 12000) {
            $ocrText = mb_substr($ocrText, 0, 12000, 'UTF-8');
        }

        if (!$isOpenRouter) try {
            $qReply = nvQueue($pdo, 'run', hash('sha256', $userId . ':' . $ticket));
        } catch (Throwable $e) {
            http_response_code(409);
            echo json_encode(['ok' => false, 'error' => 'คิวหมดอายุ กรุณากดสรุปใหม่อีกครั้ง'], JSON_UNESCAPED_UNICODE);
            exit;
        }
        if (!$isOpenRouter && ($qReply['status'] ?? '') !== 'send') {
            header('X-Mali-Queue: pending');
            echo json_encode($qReply, JSON_UNESCAPED_UNICODE);
            exit;
        }

        $systemPrompt = implode("\n", [
            'คุณคือผู้ช่วยวิเคราะห์ข้อมูลเกียรติบัตรภาษาไทยและอังกฤษ',
            'ให้อ่านข้อความ OCR แล้วตอบกลับตามรูปแบบแท็กด้านล่างเท่านั้น ห้ามใช้ JSON และไม่ต้องอธิบายเพิ่มนอกรูปแบบ',
            '<<<TITLE>>> ชื่อผลงานหรือกิจกรรมแบบกระชับ ชัดเจน ไม่เกิน 120 ตัวอักษร',
            '<<<CATEGORY>>> เลือกได้แค่ 1 คำ คือ การแข่งขัน หรือ อบรม หรือ กิจกรรม',
            '<<<WEIGHT>>> ตัวเลขจำนวนเต็ม 1-100 เท่านั้น',
            '<<<REASON>>> เหตุผลสั้น ๆ ที่ให้คะแนนนี้',
            '<<<ISSUER>>> หน่วยงานที่ออกเกียรติบัตร (ถ้าไม่พบให้เว้นว่าง)',
            '<<<RECIPIENT>>> ชื่อผู้ได้รับเกียรติบัตร (ถ้าไม่พบให้เว้นว่าง)',
            '<<<DATE>>> วันที่ได้รับ (ถ้าไม่พบให้เว้นว่าง)',
            '<<<SUMMARY>>> สรุปเกียรติบัตรสั้น ๆ 1-2 ประโยค',
            'เกณฑ์คะแนน WEIGHT: ระดับชาติ/นานาชาติหรือชนะเลิศ 92-100, ระดับภูมิภาค/รองชนะเลิศ 82-91, ระดับจังหวัด/เขตพื้นที่ 70-81, ระดับโรงเรียน/อบรม/เข้าร่วมทั่วไป 50-69',
            'ห้ามแต่งข้อมูลที่ไม่มีอยู่ในข้อความ OCR',
        ]);

        $payload = [
            'model' => $model,
            'messages' => [
                ['role' => 'system', 'content' => $systemPrompt],
                ['role' => 'user', 'content' => "ข้อความ OCR จากเกียรติบัตร:\n" . $ocrText],
            ],
            'stream' => false,
            'temperature' => 0.5,
            'top_p' => 1,
            'frequency_penalty' => 0,
            'presence_penalty' => 0,
            'seed' => 0,
            'max_tokens' => 4096,
        ];

        if ($model === MALI_OMNI_MODEL) $payload['reasoning_budget'] = 1024;
        if ($isOpenRouter) {
            $gate=mali_or_gate(); if (!$gate['ok']) mali_or_reject($gate);
            $key=MALI_OPENROUTER_KEY;
            unset($payload['seed'], $payload['frequency_penalty'], $payload['presence_penalty']);
            $payload['max_tokens']=4096;
            $payload['reasoning'] = ['enabled'=>true];
        }

        if (function_exists('set_time_limit')) @set_time_limit(120);
        $pause = 0;
        $ch = curl_init($isOpenRouter ? 'https://openrouter.ai/api/v1/chat/completions' : 'https://integrate.api.nvidia.com/v1/chat/completions');
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POSTFIELDS => json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            CURLOPT_HTTPHEADER => [
                'Authorization: Bearer ' . $key,
                'Content-Type: application/json',
                'Accept: application/json',
            ],
            CURLOPT_HEADERFUNCTION => static function ($ch, $line) use (&$pause) {
                if (stripos($line, 'Retry-After:') === 0) {
                    $pause = nvRetryAfter(substr($line, 12), time());
                }
                return strlen($line);
            },
            CURLOPT_CONNECTTIMEOUT => 20,
            CURLOPT_TIMEOUT => 90,
        ]);
        $respBody = curl_exec($ch);
        $curlErr  = curl_errno($ch);
        $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($respBody === false || $httpCode !== 200) {
            $msg = 'เชื่อมต่อ ' . ($isOpenRouter ? 'OpenRouter' : 'NVIDIA') . ' ไม่สำเร็จ (cURL ' . $curlErr . ')';
            if ($respBody !== false) {
                $errJson = json_decode((string)$respBody, true);
                $rawMsg = (string)($errJson['error']['message'] ?? $errJson['detail'] ?? $errJson['message'] ?? mb_substr((string)$respBody, 0, 300, 'UTF-8'));
                $msg = str_replace($key, '[HIDDEN]', $rawMsg);
            }
            if ($isOpenRouter && $httpCode === 429) { mali_or_pause(max(60,$pause)); }
            if ($isOpenRouter && in_array($httpCode, [502,503,504,529], true)) {
                $detail = mali_or_provider_failure($httpCode, $pause, (string)$respBody);
                header('Retry-After: ' . $detail['retry_after']);
                http_response_code(503);
                echo json_encode(['ok'=>false,'error'=>$detail], JSON_UNESCAPED_UNICODE);
                exit;
            }
            if (!$isOpenRouter && $httpCode === 429) {
                nvQueue($pdo, 'pause', '', max($pause, 60) * 1000);
            } elseif (!$isOpenRouter && $httpCode === 503 && function_exists('nvUnavailable')) {
                if (nvUnavailable((string)$respBody, $pause, $msg)['screening']) {
                    nvQueue($pdo, 'screening-down', '', $pause * 1000);
                } elseif ($pause > 0) {
                    nvQueue($pdo, 'pause', '', $pause * 1000);
                }
            }
            http_response_code($httpCode >= 400 ? $httpCode : 502);
            echo json_encode(['ok' => false, 'error' => 'HTTP ' . $httpCode . ' • ' . $msg], JSON_UNESCAPED_UNICODE);
            exit;
        }

        $apiJson   = json_decode((string)$respBody, true);
        $message   = $apiJson['choices'][0]['message'] ?? [];
        $content   = trim((string)($message['content'] ?? ''));
        $parsed = mali_parse_cert_tags($content);
        if (!$parsed) {
            $finish = $apiJson['choices'][0]['finish_reason'] ?? '';
            $error = $finish === 'length' || $content === ''
                ? 'โมเดลยังส่งคำตอบสุดท้ายไม่ครบ ข้อความ OCR ยังอยู่และตรวจกรอกเองได้'
                : 'คำตอบสุดท้ายขาดชื่อผลงานหรือประเภทที่ถูกต้อง ข้อความ OCR ยังอยู่และตรวจกรอกเองได้';
            http_response_code(502);
            echo json_encode(['ok' => false, 'error' => $error], JSON_UNESCAPED_UNICODE);
            exit;
        }

        $allowedCats = ['การแข่งขัน', 'อบรม', 'กิจกรรม'];
        $catText = $parsed['category'];
        $cat = 'การแข่งขัน';
        foreach ($allowedCats as $c) {
            if (mb_strpos($catText, $c, 0, 'UTF-8') !== false) {
                $cat = $c;
                break;
            }
        }

        $title = $parsed['title'];
        if (mb_strlen($title, 'UTF-8') > 120) {
            $title = mb_substr($title, 0, 120, 'UTF-8');
        }

        $weightNum = 75;
        if (preg_match('/\d+/', $parsed['weight'], $wm)) {
            $weightNum = (int)$wm[0];
        }
        $weight = max(1, min(100, $weightNum));

        echo json_encode([
            'ok' => true,
            'model' => $model,
            'data' => [
                'title' => $title,
                'category' => $cat,
                'weight' => $weight,
                'weight_reason' => $parsed['weight_reason'],
                'issuer' => $parsed['issuer'],
                'recipient' => $parsed['recipient'],
                'date' => $parsed['date'],
                'summary' => $parsed['summary'],
            ],
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }

    // ------------------------------------------
    // 2. คิวเดิมสำหรับหน้าแชต (nvidia)
    // ------------------------------------------
    if ($action === 'nvidia') {
        session_write_close();
        header('Cache-Control: no-store');
        try {
            $reply = nvHandle($pdo, $userId);
        } catch (PDOException $e) {
            http_response_code(503);
            $reply = ['error' => 'คิวไม่พร้อม โปรดตรวจสอบการนำเข้า nvidia.sql'];
        } catch (RuntimeException $e) {
            http_response_code(400);
            $reply = ['error' => $e->getMessage()];
        } catch (Throwable $e) {
            http_response_code(502);
            $reply = ['error' => 'ระบบสรุปไม่พร้อมใช้งาน'];
        }
        echo json_encode($reply, JSON_UNESCAPED_UNICODE);
        exit;
    }

    // ------------------------------------------
    // 3. แชต NVIDIA (chat)
    // ------------------------------------------
    session_write_close();
    if ($action !== 'chat') {
        http_response_code(404);
        echo json_encode(['ok' => false, 'error' => 'Not found'], JSON_UNESCAPED_UNICODE);
        exit;
    }

    $key = mali_api_key();
    $ticket = $_SERVER['HTTP_X_QUEUE_TICKET'] ?? '';
    $rawBody = file_get_contents('php://input', false, null, 0, 12582913);
    $data = json_decode((string)$rawBody, true);

    $isVision = ($data['model'] ?? '') === MALI_OPENROUTER_MODEL;
    if ((!$key && !$isVision) || !function_exists('curl_init')) {
        http_response_code(503);
        echo json_encode(['message' => 'กรุณาตั้งค่า NVIDIA_API_KEY และเปิด PHP cURL'], JSON_UNESCAPED_UNICODE);
        exit;
    }
    if (strlen((string)$rawBody) > 12582912) {
        http_response_code(413);
        echo json_encode(['message' => 'ข้อความมีขนาดใหญ่เกินไป'], JSON_UNESCAPED_UNICODE);
        exit;
    }
    if ((!$isVision && !preg_match('/^[a-f0-9]{32}$/D', $ticket))
        || !in_array($data['model'] ?? '', $allowedModels, true)
        || empty($data['messages']) || !is_array($data['messages']) || count($data['messages']) > 120) {
        http_response_code(400);
        echo json_encode(['message' => 'ตรวจสอบโมเดลหรือเริ่มแชตใหม่'], JSON_UNESCAPED_UNICODE);
        exit;
    }

    $clean = [];
    foreach ($data['messages'] as $message) {
        $role = $message['role'] ?? '';
        $content = $message['content'] ?? null;
        if (!in_array($role, ['user', 'assistant'], true)) { http_response_code(400); exit; }
        if (is_array($content)) {
            if (!$isVision || $role !== 'user' || count($content) !== 2) { http_response_code(400); echo json_encode(['message'=>'ภาพใช้ได้เฉพาะโมเดล Gemma 4'],JSON_UNESCAPED_UNICODE); exit; }
            try { $content = mali_or_image_content((string)($content[1]['image_url']['url']??''), (string)($content[0]['text']??'')); }
            catch (Throwable $e) { http_response_code(400); echo json_encode(['message'=>$e->getMessage()],JSON_UNESCAPED_UNICODE); exit; }
        }
        if (!is_string($content) && !is_array($content)) {
            http_response_code(400);
            exit;
        }
        $clean[] = ['role' => $role, 'content' => $content];
    }

    $isStream = ($data['stream'] ?? false) === true;
    $payload = [
        'model' => $data['model'],
        'messages' => $clean,
        'stream' => $isStream,
        'max_tokens' => max(1, min(32768, (int)($data['max_tokens'] ?? 1024))),
        'temperature' => max(0, min(2, (float)($data['temperature'] ?? 0.5))),
        'top_p' => max(0, min(1, (float)($data['top_p'] ?? 1))),
    ];
    if ($isVision) { $payload['reasoning'] = ['enabled'=>true]; $payload['max_tokens'] = max(3072, $payload['max_tokens']); }
    if (!$isVision && in_array($data['reasoning_effort'] ?? '', ['low', 'medium', 'high'], true)) {
        $payload['reasoning_effort'] = $data['reasoning_effort'];
    }

    $rawBody = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if ($isVision) { $gate=mali_or_gate(); if (!$gate['ok']) mali_or_reject($gate); $key=MALI_OPENROUTER_KEY; }
    if (!$isVision) try {
        $reply = nvQueue($pdo, 'run', hash('sha256', $userId . ':' . $ticket));
    } catch (Throwable $e) {
        http_response_code(409);
        echo json_encode(['message' => 'คิวหมดอายุ กรุณาส่งใหม่'], JSON_UNESCAPED_UNICODE);
        exit;
    }
    if (!$isVision && $reply['status'] !== 'send') {
        header('X-Mali-Queue: pending');
        echo json_encode($reply);
        exit;
    }

    if (function_exists('set_time_limit')) @set_time_limit(240);
    $curlHeaders = [
        'Authorization: Bearer ' . $key,
        'Content-Type: application/json',
        'Accept: ' . ($isStream ? 'text/event-stream' : 'application/json'),
    ];
    $ch = curl_init($isVision ? 'https://openrouter.ai/api/v1/chat/completions' : 'https://integrate.api.nvidia.com/v1/chat/completions');
    $code = 0; $pause = 0; $body = '';
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => $rawBody,
        CURLOPT_HTTPHEADER => $curlHeaders,
        CURLOPT_CONNECTTIMEOUT => 30,
        CURLOPT_TIMEOUT => 180,
        CURLOPT_HEADERFUNCTION => static function ($ch, $line) use (&$code, &$pause) {
            if (preg_match('~^HTTP/[^ ]+ ([0-9]{3})~i', $line, $m)) $code = (int)$m[1];
            if (stripos($line, 'Retry-After:') === 0) $pause = nvRetryAfter(substr($line, 12), time());
            return strlen($line);
        },
        CURLOPT_WRITEFUNCTION => static function ($ch, $chunk) use (&$body, &$code, $isStream) {
            if ($isStream && $code === 200) {
                if (!headers_sent()) {
                    header('Content-Type: text/event-stream; charset=utf-8');
                    header('X-Accel-Buffering: no');
                    while (ob_get_level() > 0) { if (!ob_end_flush()) break; }
                }
                echo $chunk;
                flush();
            } else {
                $body .= $chunk;
            }
            return strlen($chunk);
        },
    ]);
    $ok = curl_exec($ch);
    $errno = curl_errno($ch);
    curl_close($ch);

    if (!$ok || $code !== 200) {
        $msg = $ok ? nvDiagnostic($body, $key, '') : 'เชื่อมต่อ NVIDIA ไม่สำเร็จ (cURL ' . $errno . ')';
        if ($isVision && $code === 429) mali_or_pause(max($pause,60));
        if ($isVision && in_array($code,[502,503,504,529],true)) {
            $detail = mali_or_provider_failure($code,$pause,$body);
            header('Retry-After: ' . $detail['retry_after']);
            http_response_code(503);
            echo json_encode(['error'=>$detail],JSON_UNESCAPED_UNICODE);
            exit;
        }
        if (!$isVision && $code === 429) nvQueue($pdo, 'pause', '', max($pause, 60) * 1000);
        if (!$isVision && $code === 503) {
            if (nvUnavailable($body, $pause, $msg)['screening']) nvQueue($pdo, 'screening-down', '', $pause * 1000);
            elseif ($pause > 0) nvQueue($pdo, 'pause', '', $pause * 1000);
        }
        $err = json_encode(['error' => ['message' => $msg]], JSON_UNESCAPED_UNICODE);
        if (headers_sent()) echo "data: " . $err . "\n\n";
        else { http_response_code($code >= 400 ? $code : 502); echo $err; }
    } elseif (!$isStream) {
        echo $body;
    }
    exit;
}

session_write_close();
header('Cache-Control: private, no-store');
$nvReady = mali_api_key() !== '' && function_exists('curl_init');

// ==========================================
// หน้าย่อย: วิเคราะห์เกียรติบัตร (Modern Minimal UI)
// ==========================================
if (($_GET['pane'] ?? '') === 'certificate'):
?>
<!doctype html>
<html lang="th">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Mali • เพิ่มและวิเคราะห์เกียรติบัตร</title>
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=Anuphan:wght@400;500;600;700&display=swap" rel="stylesheet">
<style>
  :root {
    --bg: #eef1f6;
    --surface: #ffffff;
    --soft: #f6f8fb;
    --soft-hover: #eff2f7;
    --ink: #1d2026;
    --ink-soft: #434956;
    --muted: #7b8290;
    --accent: #f29f24;
    --accent-soft: rgba(242, 159, 36, .12);
    --danger: #d93838;
    --ok: #127457;
    --line: rgba(29, 32, 38, .07);
    --shadow-card: 0 24px 60px rgba(24, 34, 58, .07), 0 4px 14px rgba(24, 34, 58, .03);
    --shadow-chip: 0 8px 22px rgba(24, 34, 58, .05), 0 1px 3px rgba(24, 34, 58, .03);
    --shadow-btn: 0 12px 26px rgba(29, 32, 38, .16);
  }
  * { box-sizing: border-box; }
  html, body { height: 100%; }
  body {
    margin: 0;
    padding: clamp(16px, 3vw, 28px) 16px 40px;
    background: var(--bg);
    color: var(--ink);
    font: 14.5px/1.6 "Anuphan", "Leelawadee UI", system-ui, -apple-system, sans-serif;
    -webkit-font-smoothing: antialiased;
  }
  main {
    max-width: 560px;
    margin: 0 auto;
    background: var(--surface);
    border-radius: 32px;
    padding: clamp(22px, 4.5vw, 34px);
    box-shadow: var(--shadow-card);
    border: 1px solid rgba(255, 255, 255, .9);
  }

  /* Header */
  .hero { margin-bottom: 22px; }
  .eyebrow {
    display: inline-flex; align-items: center; gap: 7px;
    padding: 5px 12px; border-radius: 999px;
    background: var(--soft); color: var(--muted);
    font-size: 11.5px; font-weight: 600; letter-spacing: .04em;
    margin-bottom: 10px;
  }
  .eyebrow::before {
    content: ""; width: 7px; height: 7px; border-radius: 50%;
    background: var(--accent); box-shadow: 0 0 0 4px var(--accent-soft);
  }
  h2 {
    margin: 0 0 6px; font-size: clamp(22px, 4vw, 26px);
    font-weight: 700; letter-spacing: -.035em; line-height: 1.25;
  }
  h2 i { color: var(--accent); font-style: normal; }
  .sub { margin: 0; font-size: 13.5px; color: var(--muted); line-height: 1.55; }

  /* Upload Zone */
  .upload-zone {
    position: relative;
    display: flex; flex-direction: column; align-items: center; justify-content: center;
    gap: 8px; padding: 28px 18px;
    border-radius: 24px;
    background: var(--soft);
    border: 1.5px dashed rgba(29, 32, 38, .12);
    text-align: center; cursor: pointer;
    transition: background .2s ease, border-color .2s ease, transform .2s ease, box-shadow .2s ease;
  }
  .upload-zone:hover, .upload-zone.dragover {
    background: #ffffff;
    border-color: var(--ink);
    box-shadow: var(--shadow-chip);
    transform: translateY(-1px);
  }
  .upload-zone input[type="file"] {
    position: absolute; inset: 0; opacity: 0; cursor: pointer; width: 100%; height: 100%;
  }
  .upload-icon {
    width: 48px; height: 48px; border-radius: 50%;
    background: var(--surface); box-shadow: var(--shadow-chip);
    display: grid; place-items: center; color: var(--ink);
    margin-bottom: 2px;
  }
  .upload-icon svg { width: 20px; height: 20px; stroke: currentColor; fill: none; stroke-width: 1.8; stroke-linecap: round; stroke-linejoin: round; }
  .upload-title { font-size: 14px; font-weight: 600; color: var(--ink); overflow-wrap: anywhere; }
  .upload-sub { font-size: 12px; color: var(--muted); }
  .upload-preview {
    display: none; max-width: 100%; max-height: 210px;
    border-radius: 18px; margin-top: 8px;
    box-shadow: 0 12px 28px rgba(24, 34, 58, .10);
    object-fit: contain;
  }
  .upload-preview.show { display: block; }

  /* Step Box */
  .step-box {
    margin-top: 18px;
    padding: 18px;
    border-radius: 24px;
    background: var(--soft);
    display: grid; gap: 14px;
  }
  .section-label {
    font-size: 12px; font-weight: 600; color: var(--muted);
    letter-spacing: .02em; display: flex; justify-content: space-between; align-items: center;
  }

  .mode-info { font-size: 12px; color: var(--muted); margin-top: -6px; padding-left: 2px; }

  /* Controls */
  .step-row { display: flex; align-items: center; gap: 8px; flex-wrap: wrap; }
  .step-row select {
    flex: 1; min-width: 170px; min-height: 44px;
    border: 1px solid transparent; border-radius: 16px;
    background: var(--surface); color: var(--ink);
    padding: 8px 14px; font: inherit; font-size: 13.5px; font-weight: 500;
    box-shadow: var(--shadow-chip); cursor: pointer;
    transition: border-color .18s ease;
  }
  .step-row select:focus { outline: none; border-color: rgba(29, 32, 38, .22); }

  button {
    border: 0; font: inherit; font-weight: 600;
    cursor: pointer; transition: transform .16s ease, opacity .18s ease, box-shadow .18s ease, background .18s ease;
  }
  button:active:not(:disabled) { transform: scale(.985); }
  button:disabled { opacity: .42; cursor: not-allowed; box-shadow: none; }

  .btn-ai {
    width: 100%; min-height: 50px; border-radius: 999px;
    background: var(--ink); color: #ffffff; font-size: 14.5px;
    display: inline-flex; align-items: center; justify-content: center; gap: 8px;
    box-shadow: var(--shadow-btn);
  }
  .btn-ai:hover:not(:disabled) { transform: translateY(-1px); background: #131519; }

  .btn-sub {
    min-height: 38px; padding: 8px 16px; border-radius: 999px;
    background: var(--surface); color: var(--ink); font-size: 12.5px;
    box-shadow: var(--shadow-chip); justify-self: start;
  }
  .btn-sub:hover:not(:disabled) { background: var(--ink); color: #fff; }

  /* Progress & Status */
  .progress-wrap { display: none; align-items: center; gap: 10px; }
  .progress-wrap.show { display: flex; }
  .progress-track { flex: 1; height: 5px; border-radius: 999px; background: rgba(29, 32, 38, .08); overflow: hidden; }
  .progress-fill { height: 100%; width: 0%; background: var(--ink); border-radius: 999px; transition: width .22s ease; }
  .pct { font-size: 12px; font-weight: 700; color: var(--ink); min-width: 34px; text-align: right; }

  .status { font-size: 12.5px; color: var(--muted); overflow-wrap: anywhere; line-height: 1.5; }
  .status.ok { color: var(--ok); font-weight: 600; }
  .status.err { color: var(--danger); font-weight: 600; }

  /* OCR Details */
  details#ocr-box {
    background: var(--surface); border-radius: 18px;
    padding: 12px 14px; box-shadow: var(--shadow-chip);
  }
  details#ocr-box > summary {
    cursor: pointer; font-size: 13px; font-weight: 600; color: var(--ink-soft);
    list-style: none; display: flex; align-items: center; justify-content: space-between;
  }
  details#ocr-box > summary::-webkit-details-marker { display: none; }
  details#ocr-box > summary::after {
    content: "+"; font-size: 16px; font-weight: 500; color: var(--muted);
  }
  details#ocr-box[open] > summary::after { content: "−"; }
  textarea {
    width: 100%; min-height: 96px; resize: vertical; font: inherit; font-size: 13px;
    padding: 12px 14px; border-radius: 14px;
    border: 1px solid var(--line); background: var(--soft); color: var(--ink);
    transition: background .18s ease, border-color .18s ease;
  }
  textarea:focus { outline: none; background: #fff; border-color: rgba(29, 32, 38, .22); }

  /* AI Summary Card */
  .ai-card {
    display: none; padding: 14px 16px; border-radius: 18px;
    background: var(--surface); box-shadow: var(--shadow-chip);
    border: 1px solid rgba(242, 159, 36, .25);
    font-size: 13px; gap: 6px;
  }
  .ai-card.show { display: grid; }
  .ai-card strong {
    display: inline-flex; align-items: center; gap: 7px;
    font-size: 13px; color: var(--ink);
  }
  .ai-card strong::before {
    content: ""; width: 7px; height: 7px; border-radius: 50%; background: var(--accent);
  }
  #ai-summary-text { color: var(--ink-soft); line-height: 1.55; }
  .ai-meta { display: flex; flex-wrap: wrap; gap: 6px 12px; color: var(--muted); font-size: 12px; }

  /* Form Section */
  .divider {
    margin: 26px 0 16px; padding-top: 20px;
    border-top: 1px solid var(--line);
    display: flex; align-items: center; gap: 8px;
    font-weight: 700; font-size: 15.5px; letter-spacing: -.02em;
  }
  .divider span {
    display: inline-grid; place-items: center;
    width: 24px; height: 24px; border-radius: 50%;
    background: var(--soft); color: var(--ink); font-size: 12px; font-weight: 700;
  }

  .field { display: grid; gap: 6px; margin-bottom: 14px; }
  .field > span { font-size: 12.5px; font-weight: 600; color: var(--ink-soft); padding-left: 2px; }
  .field input[type="text"], .field select {
    width: 100%; min-height: 46px; padding: 10px 14px; border-radius: 16px;
    border: 1.5px solid transparent; background: var(--soft); color: var(--ink);
    font: inherit; font-size: 14px;
    transition: background .18s ease, border-color .18s ease, box-shadow .18s ease;
  }
  .field input[type="text"]::placeholder { color: #a0a7b4; }
  .field input[type="text"]:focus, .field select:focus {
    outline: none; background: var(--surface);
    border-color: rgba(29, 32, 38, .18);
    box-shadow: var(--shadow-chip);
  }

  .field-grid { display: grid; grid-template-columns: 1fr 1fr; gap: 12px; }
  @media (max-width: 480px) { .field-grid { grid-template-columns: 1fr; } }

  .weight-row {
    display: flex; align-items: center; gap: 14px;
    padding: 10px 14px; border-radius: 16px; background: var(--soft);
  }
  .weight-row input[type="range"] { flex: 1; accent-color: var(--ink); cursor: pointer; }
  .weight-pill {
    min-width: 46px; text-align: center; padding: 4px 10px;
    border-radius: 999px; background: var(--surface); color: var(--ink);
    box-shadow: var(--shadow-chip); font-weight: 700; font-size: 13px;
  }

  .error { color: var(--danger); font-size: 12.5px; font-weight: 600; min-height: 18px; margin: 6px 0 12px; }

  .btn-save {
    width: 100%; min-height: 52px; border-radius: 999px;
    background: var(--ink); color: #ffffff; font-size: 15px;
    box-shadow: 0 12px 26px rgba(29, 32, 38, .16);
  }
  .btn-save:disabled { background: #e9ebef; color: #565c67; box-shadow: none; }
  .btn-save:active:not(:disabled) { background: #101114; transform: none; }
  .btn-save:hover:not(:disabled):not(:active) { transform: translateY(-1px); background: #131519; }

  #toast {
    position: fixed; bottom: 18px; left: 50%; transform: translateX(-50%);
    background: var(--ink); color: #ffffff; padding: 10px 20px; border-radius: 999px;
    font-size: 13px; font-weight: 600; display: none; z-index: 50;
    box-shadow: 0 14px 32px rgba(24, 34, 58, .22);
  }
  #toast.show { display: block; }

  @media (max-width: 520px) {
    body { padding: 0; background: var(--surface); }
    main { box-shadow: none; border-radius: 0; border: 0; padding: 20px 18px 36px; }
  }

  /* Fit certificate pane to narrow iframe / mobile viewport. */
  html { overflow-x: hidden; }
  main, .step-box, .step-row, .field-grid, .field { min-width: 0; }
  .step-box > *, .field-grid > *, .field input, .field select, #ocr-text { min-width: 0; max-width: 100%; }
  .step-row select { width: 100%; min-width: 0; }
  #toast { max-width: calc(100% - 24px); text-align: center; overflow-wrap: anywhere; }
  [hidden] { display: none !important; }
  @media(max-width: 360px) {
    main { padding-inline: 12px; }
    .step-box { padding: 12px; }
  }
</style>
<script src="/assets/suu/session.js" defer></script><script src="/assets/suu-webp.js?v=2"></script></head>
<body>
<main>
  <header class="hero">
    <div class="eyebrow">MALI • OCR &amp; AI</div>
    <h2>เพิ่มเกียรติบัตร<i>.</i></h2>
    <p class="sub">อ่านตัวอักษรไทยและอังกฤษด้วย Typhoon OCR 1.5 แล้วตรวจทานข้อความก่อนส่งให้ AI สรุป</p>
  </header>

  <form id="cert-form" novalidate>
    <div id="upload-zone" class="upload-zone">
      <input id="file" name="file" type="file" accept="image/png,image/jpeg,image/webp">
      <div class="upload-icon" aria-hidden="true">
        <svg viewBox="0 0 24 24"><path d="M12 16V4m0 0-4 4m4-4 4 4M4 17v1a3 3 0 0 0 3 3h10a3 3 0 0 0 3-3v-1"/></svg>
      </div>
      <span class="upload-title" id="upload-label">คลิกหรือลากรูปเกียรติบัตรมาวางที่นี่</span>
      <span class="upload-sub">รองรับ JPG, PNG หรือ WebP • ขนาดไม่เกิน 12 MB</span>
      <img id="upload-preview" class="upload-preview" alt="ตัวอย่างเกียรติบัตร">
    </div>

    <div class="step-box">
      <div class="section-label"><span>ระบบอ่านข้อความ</span></div>
      <div class="mode-info" id="mode-info">Typhoon OCR 1.5 • 2B</div>
      <div class="section-label"><span>โมเดล AI สำหรับสรุปข้อความ</span></div>
      <div class="step-row">
        <select id="ai-model" aria-label="เลือกโมเดล AI">
          <option value="nvidia/nemotron-3-nano-omni-30b-a3b-reasoning" selected>NVIDIA • Nemotron Omni</option>
          <option value="thinkingmachines/inkling-2-small">Thinking • Inkling 2 Small</option>
          <option value="google/gemma-4-31b-it:free">OpenRouter • Gemma 4 31B (ฟรี)</option>
        </select>
      </div>

      <button type="button" id="btn-ocr-ai" class="btn-ai" disabled>
        อ่านข้อความด้วย Typhoon OCR
      </button>

      <div class="progress-wrap" id="progress-wrap">
        <div class="progress-track"><div class="progress-fill" id="progress-fill"></div></div>
        <span class="pct" id="progress-pct">0%</span>
      </div>
      <div class="status" id="status">เลือกรูปเกียรติบัตรเพื่อเริ่มทำงาน</div>

      <details id="ocr-box">
        <summary>ดู / แก้ไขข้อความ OCR ก่อนส่งสรุป</summary>
        <div style="display:grid;gap:10px;margin-top:10px;">
          <textarea id="ocr-text" placeholder="ข้อความที่อ่านได้จากรูปภาพจะแสดงที่นี่ (สามารถแก้ไขหรือวางข้อความเองได้)"></textarea>
          <button type="button" id="btn-summary-only" class="btn-sub" disabled>
            ส่งข้อความนี้ให้ AI สรุปใหม่อีกครั้ง
          </button>
        </div>
      </details>

      <div class="ai-card" id="ai-card">
        <strong id="ai-summary-title">ผลสรุปจาก AI</strong>
        <div id="ai-summary-text"></div>
        <div class="ai-meta" id="ai-summary-meta"></div>
      </div>
    </div>

    <div class="divider"><span>2</span> ตรวจทานข้อมูลก่อนบันทึก</div>

    <label class="field">
      <span>ชื่อผลงาน</span>
      <input id="title" name="title" type="text" required maxlength="120" placeholder="เช่น ชนะเลิศการแข่งขันพัฒนาเว็บไซต์ระดับภาค">
    </label>

    <div class="field-grid">
      <label class="field">
        <span>ประเภท</span>
        <select id="category" name="category">
          <option value="การแข่งขัน">การแข่งขัน</option>
          <option value="อบรม">อบรม</option>
          <option value="กิจกรรม">กิจกรรม</option>
        </select>
      </label>
      <label class="field">
        <span>สัดส่วนการ์ด (อัตโนมัติ)</span>
        <select id="shape" name="shape">
          <option value="landscape">แนวนอน</option>
          <option value="portrait">แนวตั้ง</option>
          <option value="square">1:1</option>
          <option value="ratio34">3:4</option>
        </select>
      </label>
    </div>

    <div class="field">
      <span>น้ำหนักความสำคัญ (1–100)</span>
      <div class="weight-row">
        <input id="weight" name="weight" type="range" min="1" max="100" value="80">
        <span class="weight-pill" id="weight-display">80</span>
      </div>
    </div>

    <div class="error" id="form-error" role="alert"></div>
    <button type="submit" id="btn-save" class="btn-save">บันทึกเกียรติบัตรเข้าระบบ</button>
  </form>
</main>
<div id="toast" role="status" aria-live="polite"></div>

<script>
'use strict';
const $ = id => document.getElementById(id);
const CSRF_TOKEN = <?= json_encode($csrfToken, JSON_UNESCAPED_UNICODE) ?>;
const NV_READY = <?= $nvReady ? 'true' : 'false' ?>;
const OR_READY = <?= MALI_OPENROUTER_KEY !== '' ? 'true' : 'false' ?>;
const ALLOWED_TYPES = ['image/jpeg', 'image/png', 'image/webp'];

let selectedFile = null;
let toastTimer = null;

function toast(msg) {
  const t = $('toast');
  t.textContent = msg;
  t.classList.add('show');
  clearTimeout(toastTimer);
  toastTimer = setTimeout(() => t.classList.remove('show'), 2600);
}

function setStatus(msg, pct, cls = '') {
  const st = $('status');
  st.textContent = msg;
  st.className = 'status' + (cls ? ' ' + cls : '');
  if (typeof pct === 'number') {
    const p = Math.max(0, Math.min(100, Math.round(pct)));
    $('progress-wrap').classList.add('show');
    $('progress-fill').style.width = p + '%';
    $('progress-pct').textContent = p + '%';
  }
}

function detectShape(w, h) {
  const ratio = w / Math.max(1, h);
  if (ratio >= 1.2) return 'landscape';
  if (ratio >= 0.88) return 'square';
  if (ratio >= 0.68) return 'ratio34';
  return 'portrait';
}

$('weight').addEventListener('input', () => {
  $('weight-display').textContent = $('weight').value;
});

function handleFile(file) {
  $('form-error').textContent = '';
  $('ai-card').classList.remove('show');
  if (!file) {
    selectedFile = null;
    $('upload-label').textContent = 'คลิกหรือลากรูปเกียรติบัตรมาวางที่นี่';
    $('upload-preview').classList.remove('show');
    $('btn-ocr-ai').disabled = true;
    $('ocr-text').value = '';
    refreshSummaryButton();
    return;
  }
  if (!ALLOWED_TYPES.includes(file.type) || file.size > 12 * 1024 * 1024) {
    $('file').value = '';
    handleFile(null);
    $('form-error').textContent = 'เลือกรูป JPG, PNG หรือ WebP ขนาดไม่เกิน 12 MB';
    return;
  }
  selectedFile = file;
  $('ocr-text').value = '';
  refreshSummaryButton();
  $('upload-label').textContent = file.name;
  $('btn-ocr-ai').disabled = false;

  const reader = new FileReader();
  reader.onload = () => {
    const prev = $('upload-preview');
    prev.src = reader.result;
    prev.classList.add('show');
    const img = new Image();
    img.onload = () => {
      $('shape').value = detectShape(img.naturalWidth, img.naturalHeight);
    };
    img.src = reader.result;
  };
  reader.readAsDataURL(file);
  setStatus('พร้อมดึงข้อความจากภาพแล้ว กดปุ่มด้านบนได้เลย', 0);
}

$('file').addEventListener('change', () => handleFile($('file').files[0]));
const zone = $('upload-zone');
['dragenter', 'dragover'].forEach(ev => zone.addEventListener(ev, () => zone.classList.add('dragover')));
['dragleave', 'drop'].forEach(ev => zone.addEventListener(ev, () => zone.classList.remove('dragover')));

async function summarizeText(ocrText) {
  if (!NV_READY && $('ai-model').value !== 'google/gemma-4-31b-it:free') {
    setStatus('ดึงข้อความเสร็จแล้ว (ยังไม่ได้ตั้งค่า NVIDIA_API_KEY จึงข้ามขั้นสรุป AI)', 100);
    return;
  }
  const model = $('ai-model').value;
  const headers = { 'Content-Type': 'application/json', 'X-CSRF-Token': CSRF_TOKEN };
  if (model === 'google/gemma-4-31b-it:free') {
    for(let tries=0;tries<8;tries++){
      const res = await fetch('/user/ai?action=cert-summary', { method:'POST', headers, body:JSON.stringify({ model, text:ocrText }) });
      const j = await res.json().catch(()=>null);
      const wait=Number(j?.error?.retry_after || res.headers.get('Retry-After') || 0);
      if(res.status===429 && wait>0 && wait<=20){
        setStatus('คิว OpenRouter • รอ '+wait+' วินาทีก่อนส่ง…',40);
        await new Promise(resolve=>setTimeout(resolve,wait*1000+200));continue;
      }
      if (!res.ok || !j?.ok) throw Error((j?.error?.message || (typeof j?.error === 'string' ? j.error : '') || 'OpenRouter ไม่พร้อม (HTTP '+res.status+')')+(res.status===503 ? ' • พักคิว '+(j?.error?.retry_after || 90)+' วินาที' : ''));
      applySummary(j); return;
    }
    throw Error('คิว OpenRouter หนาแน่นเกินไป กรุณาลองอีกครั้ง');
  }
  let ticket = null;

  async function queueOp(op) {
    const r = await fetch('/user/ai?action=nvidia', {
      method: 'POST',
      headers,
      body: JSON.stringify({ op, ticket }),
      keepalive: op === 'cancel',
    });
    const state = await r.json().catch(() => null);
    if (!r.ok || !state || !state.status) {
      throw new Error((state && state.error) ? state.error : 'ไม่สามารถเข้าคิว AI ได้');
    }
    return state;
  }

  let json = null;
  try {
    setStatus('กำลังเข้าคิว AI…', 80);
    let state = await queueOp('join');
    ticket = state.ticket;

    while (true) {
      if (state.status === 'local') {
        throw new Error('NVIDIA ยังไม่พร้อม ลองใหม่ใน ' + Math.ceil((state.wait || 1000) / 1000) + ' วินาที');
      }
      if (state.status === 'ready') {
        setStatus('ถึงคิวแล้ว • กำลังส่งเฉพาะข้อความให้ AI สรุป…', 90);
        const res = await fetch('/user/ai?action=cert-summary', {
          method: 'POST',
          headers: { ...headers, 'X-Queue-Ticket': ticket },
          body: JSON.stringify({ text: ocrText, model }),
        });
        if (res.headers.get('X-Mali-Queue') === 'pending') {
          state = await res.json();
          continue;
        }
        json = await res.json().catch(() => null);
        if (res.ok) ticket = null;
        if (!res.ok || !json || !json.ok) {
          throw new Error((json && json.error) ? json.error : 'AI สรุปไม่สำเร็จ (HTTP ' + res.status + ')');
        }
        break;
      }
      if (state.status !== 'wait') {
        throw new Error('คิวหมดอายุ กรุณากดสรุปใหม่อีกครั้ง');
      }
      setStatus('คิวที่ ' + state.position + ' • กำลังรอคิว AI…', 82);
      await new Promise(resolve => setTimeout(resolve, 1000));
      state = await queueOp('poll');
    }
  } finally {
    if (ticket) queueOp('cancel').catch(() => {});
  }
  applySummary(json);
}
function applySummary(json) {
  const d = json.data || {};
  if (d.title) $('title').value = d.title;
  if (d.category) $('category').value = d.category;
  if (Number.isFinite(d.weight)) {
    $('weight').value = String(d.weight);
    $('weight-display').textContent = String(d.weight);
  }

  $('ai-summary-text').textContent = d.summary || 'AI วิเคราะห์และกรอกข้อมูลลงฟอร์มให้แล้ว';
  const metaParts = [];
  if (d.issuer) metaParts.push('หน่วยงาน: ' + d.issuer);
  if (d.recipient) metaParts.push('ผู้ได้รับ: ' + d.recipient);
  if (d.date) metaParts.push('วันที่: ' + d.date);
  if (d.weight_reason) metaParts.push('เหตุผลน้ำหนัก: ' + d.weight_reason);
  $('ai-summary-meta').textContent = metaParts.join(' • ');
  $('ai-card').classList.add('show');
  setStatus('เสร็จแล้ว! กรุณาตรวจทานข้อมูลด้านล่างแล้วกดบันทึก', 100, 'ok');
  toast('AI กรอกข้อมูลให้เรียบร้อยแล้ว');
}

async function fileAsDataURL(file) { file=await window.suuWebp(file);return new Promise((resolve,reject)=>{ if (!file) return reject(Error('กรุณาเลือกรูป')); const r=new FileReader(); r.onload=()=>resolve(r.result); r.onerror=()=>reject(Error('อ่านรูปไม่สำเร็จ')); r.readAsDataURL(file); }); }
let certBusy = false;
function refreshSummaryButton() {
  const ready = $('ai-model').value === 'google/gemma-4-31b-it:free' ? OR_READY : NV_READY;
  $('btn-summary-only').disabled = certBusy || !ready || !$('ocr-text').value.trim();
}
$('ai-model').addEventListener('change', refreshSummaryButton);
$('ocr-text').addEventListener('input', refreshSummaryButton);
function setCertBusy(busy) {
  certBusy = busy;
  $('file').disabled = busy;
  $('ai-model').disabled = busy;
  $('ocr-text').readOnly = busy;
  $('btn-save').disabled = busy;
  $('btn-ocr-ai').disabled = busy || !selectedFile;
  refreshSummaryButton();
}
$('btn-ocr-ai').addEventListener('click', async () => {
  if (!selectedFile || certBusy) return;
  setCertBusy(true);
  $('ai-card').classList.remove('show');
  $('form-error').textContent = '';
  try {
    const image = await fileAsDataURL(selectedFile);
    const headers = { 'Content-Type': 'application/json', 'X-CSRF-Token': CSRF_TOKEN };
    const deadline = Date.now() + 90000;
    let result = null;
    for (let attempt = 0; attempt < 20; attempt++) {
      setStatus('กำลังอ่านภาพด้วย Typhoon OCR…', 35);
      const res = await fetch('/user/ai?action=cert-ocr', {
        method:'POST', headers, body: JSON.stringify({image})
      });
      const data = await res.json().catch(() => null);
      const wait = Number(data?.retry_after || res.headers.get('Retry-After') || 0);
      if (res.status === 429 && data?.retryable && wait > 0 && Date.now() + wait * 1000 < deadline && attempt < 19) {
        setStatus('คิว Typhoon OCR • รอ ' + wait + ' วินาที', 15);
        await new Promise(resolve => setTimeout(resolve, wait * 1000 + 150));
        continue;
      }
      if (!res.ok || !data?.ok) throw Error((data?.error || 'Typhoon OCR ไม่พร้อม (HTTP ' + res.status + ')') + (wait > 0 ? ' • ลองใหม่ใน ' + wait + ' วินาที' : ''));
      result = data;
      break;
    }
    if (!result) throw Error('คิว OCR หนาแน่น กรุณาลองใหม่');
    const text = String(result.text || '').trim();
    if (!text) throw Error('ไม่พบข้อความในภาพ');
    $('ocr-text').value = text;
    $('ocr-box').open = true;
    setStatus(result.truncated ? 'อ่านข้อความได้บางส่วน • กรุณาตรวจทานก่อนสรุป' : 'อ่านข้อความเรียบร้อย • ตรวจข้อความก่อนส่งสรุป', 100, result.truncated ? 'err' : 'ok');
  } catch (err) {
    setStatus('เกิดข้อผิดพลาด: ' + (err?.message || err), 100, 'err');
  } finally {
    setCertBusy(false);
  }
});

$('btn-summary-only').addEventListener('click', async () => {
  const text = $('ocr-text').value.trim();
  if (!text) {
    setStatus('กรุณากรอกหรือดึงข้อความ OCR ก่อนกดสรุป', 0, 'err');
    return;
  }
  if (certBusy) return;
  setCertBusy(true);
  try {
    await summarizeText(text);
  } catch (err) {
    setStatus('เกิดข้อผิดพลาด: ' + (err && err.message ? err.message : err), 100, 'err');
  } finally {
    setCertBusy(false);
  }
});

$('cert-form').addEventListener('submit', async e => {
  e.preventDefault();
  if (certBusy) return;
  const title = $('title').value.trim();
  $('form-error').textContent = '';
  if (!title) {
    $('form-error').textContent = 'กรุณากรอกชื่อผลงานก่อนบันทึก';
    $('title').focus();
    return;
  }
  const fd = new FormData($('cert-form'));
  fd.append('csrf_token', CSRF_TOKEN);
  $('btn-save').disabled = true;
  try {
    const original = fd.get('file');if(original instanceof File && original.size) fd.set('file',await window.suuWebp(original));
    const res = await fetch('/user/?action=add', { method: 'POST', body: fd });
    const data = await res.json().catch(() => null);
    if (!res.ok || !data || !data.ok) {
      $('form-error').textContent = (data && data.error) ? data.error : 'บันทึกไม่สำเร็จ';
      return;
    }
    $('cert-form').reset();
    $('weight').value = '80';
    $('weight-display').textContent = '80';
    $('ocr-text').value = '';
    $('ai-card').classList.remove('show');
    $('progress-wrap').classList.remove('show');
    handleFile(null);
    setStatus('บันทึกเกียรติบัตรเข้าระบบเรียบร้อยแล้ว!', undefined, 'ok');
    if (parent !== window) {
      parent.postMessage({ type: 'mali-saved', entry: data.entry }, location.origin);
    }
    toast('บันทึกเกียรติบัตรเข้าระบบแล้ว');
    window.scrollTo({ top: 0, behavior: 'smooth' });
  } catch {
    $('form-error').textContent = 'เกิดข้อผิดพลาดในการเชื่อมต่อเซิร์ฟเวอร์';
  } finally {
    $('btn-save').disabled = false;
  }
});
</script>
</body>
</html>
<?php exit; endif; ?>
<!doctype html>
<html lang="th">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1,viewport-fit=cover">
<title>Mali • NVIDIA Chat</title>
<style>
*{box-sizing:border-box}body{margin:0;color:#222327;background:radial-gradient(ellipse at 50% 42%,#fff 15%,#f5f6f8 70%,#e8ebf0);font:16px/1.6 "Noto Sans Thai","Leelawadee UI",system-ui,sans-serif;height:100dvh;display:flex;flex-direction:column;--shadow:0 12px 36px #38446213,0 2px 6px #30344808,inset 0 1px white}
button,input,select,textarea{font:inherit;color:inherit;accent-color:#28292c}button,summary{cursor:pointer}button{display:inline-flex;align-items:center;justify-content:center;gap:8px;border:none;border-radius:30px;background:white;box-shadow:var(--shadow);padding:0 16px;min-height:44px;font-size:14px;font-weight:600;transition:transform .2s}button:hover{transform:translateY(-2px)}button:active{transform:scale(.96)}:focus-visible{outline:3px solid #eb9d30;outline-offset:3px}button:disabled{opacity:.5;cursor:default}svg{width:21px;height:21px;stroke:currentColor;fill:none;stroke-width:1.7;stroke-linecap:round;stroke-linejoin:round}header,.tools,.row,nav{display:flex;align-items:center;gap:10px}header{padding:18px 22px 12px;justify-content:space-between;flex-wrap:wrap}strong{font:800 26px/1 Arial;letter-spacing:-1.4px}strong i,h1 i{color:#ed9b24;font-style:normal}.brand{display:flex;align-items:center;gap:12px}.brand span{font:600 11px Arial;letter-spacing:1.5px;border-left:1px solid #ccd0d5;padding:4px 0 4px 12px;color:#74767e}
main{flex:1;min-height:0;overflow:auto;scrollbar-width:thin}#feed,section{margin:auto;width:min(720px,92%)}#intro{text-align:center;display:grid;justify-items:center;align-content:center;min-height:100%;padding:24px 12px}
#bloom{width:78px;height:78px;border-radius:50%;background:white;box-shadow:inset -3px -6px 12px #d3d7dfab,inset 3px 5px 7px white,0 18px 28px #3d45512b;display:grid;place-items:center;margin-bottom:24px}#bloom svg{width:58px;height:58px;stroke:none}
h1{font-size:clamp(30px,4.2vw,47px);margin:0;line-height:1.35;letter-spacing:-.045em}p{margin:6px 0;color:#656973}
nav{justify-content:center;margin-top:22px;flex-wrap:wrap}nav button{border-radius:16px;min-height:46px}nav svg{width:18px}
section{padding:12px 0 max(20px,env(safe-area-inset-bottom))}form{background:#fff;border-radius:28px;padding:14px 16px;box-shadow:0 18px 44px #30395415,0 3px 6px #30395409,inset 0 -2px 5px #30395407;border:1px solid #fff}textarea{display:block;resize:none;width:100%;padding:4px 6px 10px;border:0;background:none;max-height:160px}textarea:focus{outline:none}.tools{margin-top:8px;gap:6px}.tools button,button.icon{width:44px;padding:0;flex:none}.tools button{background:#f3f4f6;box-shadow:none}#attach-preview{display:flex;align-items:center;gap:8px;font-size:12px;color:#656973;margin:4px 0}#attach-preview img{width:62px;height:48px;object-fit:cover;border-radius:9px}#attach-preview button{min-height:30px;padding:0 10px}article.me img{display:block;max-width:180px;max-height:150px;border-radius:12px;margin-top:7px} .tools #model{width:auto;max-width:65%;overflow:hidden;background:none;color:#595c65;font-size:13px;padding:6px;font-weight:600}.tools #model span{white-space:nowrap;text-overflow:ellipsis;overflow:hidden}.tools #send,.dark,.tools #stop{background:#202125;color:white;margin-left:auto}.tools #stop{background:#a33e30}
small{display:block;text-align:center;font-size:12px;color:#6d707a;margin-top:10px}
dialog{margin:auto;width:min(416px,92%);border:0;border-radius:26px;box-shadow:var(--shadow);color:inherit;padding:24px}dialog::backdrop{background:#20233042;backdrop-filter:blur(9px)}h2{margin:0;font-size:21px}dialog label,details{display:block;margin:14px 0;font-size:14px;font-weight:600}input:not([type=checkbox]),select{width:100%;padding:10px;border-radius:13px;border:1px solid #e8eaef;background:#f6f7f9;min-width:0}dialog .row{justify-content:space-between}dialog .dark{width:100%}
#feed{overflow-wrap:anywhere}article{margin:16px 0;white-space:pre-wrap}article.me{width:fit-content;max-width:86%;margin-left:auto;background:white;box-shadow:var(--shadow);padding:12px 18px;border-radius:22px 22px 5px 22px}.answer{padding:10px 3px 24px}.answer:before{content:'Mali';font-weight:750;display:block;font-size:14px;margin-bottom:7px}.answer details{white-space:normal;color:#6d707a}.answer details div{white-space:pre-wrap;font-weight:400}.answer pre{overflow:auto;padding:15px;border-radius:16px;background:#eceef2;font-size:14px}.error{color:#9b351b}
[hidden]{display:none!important}#note{font-size:13px;color:#9b351b;margin:6px 0;text-align:center}
#switch{display:flex;background:#e9ebef;border-radius:40px;padding:4px;margin:0 auto}#switch button{border-radius:32px;min-height:37px;background:none;box-shadow:none;color:#666c76;min-width:92px}#switch [aria-pressed=true]{background:white;color:#202227;box-shadow:0 2px 8px #27334614}
#cert-frame{border:none;width:100%;min-height:0;flex:1}#chat-actions,.window-actions{gap:6px}#chat-actions button,.window-actions button{width:39px;min-height:39px;padding:0}#zoom:not(.small) .contract,#zoom.small .expand{display:none}
@media(max-width:600px){header{padding:13px 15px 9px;gap:9px}.brand{margin-right:auto}.brand span{display:none}#switch{order:4;flex:0 0 100%}#switch button{flex:1}}

/* Responsive constraints for the same design in a popup or full page. */
html{height:100%;overflow:hidden}
body{height:100%;height:100dvh;min-width:0;overflow:hidden}
header{flex-shrink:0;min-width:0}
#scroll{min-width:0;overscroll-behavior:contain}
#cert-frame{display:block;flex:1 1 0;min-width:0;min-height:0}
#composer{flex:0 0 auto;min-width:0;max-height:56%;overflow:auto;overscroll-behavior:contain}
#compose,.tools,#feed,#intro{min-width:0}
.tools #model{flex:0 1 auto;min-width:0;max-width:calc(100% - 100px)}
.tools #model span{min-width:0;text-align:left}
.tools #model svg{flex-shrink:0}
#attach svg{width:20px;height:20px}
#attach-preview{min-width:0;flex-wrap:wrap}
article.me img{max-width:min(180px,100%);height:auto;object-fit:contain}
dialog{max-height:calc(100% - 24px);overflow:auto;overscroll-behavior:contain}
#status,#note{overflow-wrap:anywhere}
@media(max-width:360px){
  header{padding-inline:10px;gap:6px}
  #chat-actions,.window-actions{gap:4px}
  #chat-actions button,.window-actions button{width:34px;min-height:34px}
  #switch button{min-width:0}
  #composer{width:94%;padding-bottom:8px}
  #compose{padding:10px}
}
@media(max-height:460px){
  header{padding-top:7px;padding-bottom:6px}
  #intro{padding:12px 8px;align-content:start}
  #composer{padding-top:5px;padding-bottom:5px}
  #composer small{margin-top:4px}
  #msg{max-height:75px}
}
</style>
<script src="/assets/suu/session.js" defer></script></head>
<body>
<header>
  <div class="brand"><strong>Mali<i>.</i></strong><span>NVIDIA AI</span></div>
  <div id="switch" role="group" aria-label="เครื่องมือ AI">
    <button id="chatTab" aria-pressed="true">แชต</button>
    <button id="certTab" aria-pressed="false">เกียรติบัตร</button>
  </div>
  <div class="row" id="chat-actions">
    <button id="fresh" title="แชตใหม่" aria-label="แชตใหม่"><svg viewBox="0 0 24 24"><path d="M12 5v14M5 12h14"/></svg></button>
    <button class="icon" id="setup" aria-label="ตั้งค่า"><svg viewBox="0 0 24 24"><path d="M3 7h4m4 0h10M3 17h10m4 0h4"/><circle cx="9" cy="7" r="2"/><circle cx="15" cy="17" r="2"/></svg></button>
  </div>
  <div class="row window-actions">
    <button class="icon" id="zoom" title="เต็มหน้า" aria-label="เต็มหน้า"><svg viewBox="0 0 24 24"><path class="expand" d="M4 10V4h6m4 0h6v6m0 4v6h-6M4 14v6h6"/><path class="contract" d="M4 9h5V4m6 0v5h5M4 15h5v5m6 0v-5h5"/></svg></button>
    <button class="icon" id="closePane" title="กลับหน้าหลัก" aria-label="กลับหน้าหลัก"><svg viewBox="0 0 24 24"><path d="M6 6l12 12M18 6 6 18"/></svg></button>
  </div>
</header>

<iframe id="cert-frame" hidden title="วิเคราะห์และเพิ่มเกียรติบัตร"></iframe>

<main id="scroll">
  <div id="intro">
    <div id="bloom"><svg viewBox="-32 -32 64 64" aria-hidden="true"><g fill="#26282b">
      <?php for ($i = 0; $i < 10; $i++): ?><ellipse cx="0" cy="-16" rx="4.6" ry="11" transform="rotate(<?= $i * 36 ?>)"/><?php endfor ?>
    </g><circle r="6.6" fill="#f3a327"/></svg></div>
    <h1>วันนี้ให้ช่วยอะไรดี<i>?</i></h1>
    <p>ถามได้เลย หรือสลับไปแท็บ “เกียรติบัตร” เพื่อให้ AI ช่วยดึงข้อความและกรอกข้อมูล</p>
    <nav>
      <button id="openCertBtn" type="button"><svg viewBox="0 0 24 24"><rect x="3" y="3" width="18" height="18" rx="4"/><path d="M7 9h10M7 13h10M7 17h6"/></svg>เพิ่มเกียรติบัตรด้วย AI</button>
      <button data-prompt="ช่วยสรุปใจความสำคัญของข้อความนี้เป็นข้อสั้น ๆ"><svg viewBox="0 0 24 24"><path d="M4 6h16M4 12h16M4 18h10"/></svg>สรุปข้อความ</button>
      <button data-prompt="ช่วยแปลข้อความนี้เป็นภาษาไทย"><svg viewBox="0 0 24 24"><path d="M3 6h12M9 3v3m3 0Q10 14 3 17M6 10l5 5m2 6 4-11 4 11m-6-4h4"/></svg>แปลภาษา</button>
    </nav>
  </div>
  <div id="feed" role="log"></div>
</main>

<section id="composer">
  <div id="note" role="status"></div>
  <form id="compose">
    <textarea id="msg" aria-label="ข้อความ" placeholder="พิมพ์ข้อความถึง Mali…" rows="1"></textarea>
    <div id="attach-preview" hidden><img id="attach-thumb" alt="รูปที่แนบ"><span>รูปพร้อมส่ง</span><button type="button" id="clear-attach">ลบรูป</button></div>
    <input id="attach-file" type="file" accept="image/png,image/jpeg,image/webp" hidden>
    <div class="tools">
      <button type="button" id="attach" title="แนบรูปภาพ" aria-label="แนบรูปภาพ"><svg viewBox="0 0 24 24" aria-hidden="true"><rect x="3" y="3" width="18" height="18" rx="4"/><circle cx="8.5" cy="8.5" r="1.5"/><path d="m3 17 5-5 4 4 3-3 6 6"/></svg></button>
      <button type="button" id="model"><span>NVIDIA • Nemotron Omni</span><svg viewBox="0 0 24 24"><path d="m7 10 5 5 5-5"/></svg></button>
      <button id="send" aria-label="ส่งข้อความ"><svg viewBox="0 0 24 24"><path d="M12 20V4m-7 7 7-7 7 7"/></svg></button>
      <button type="button" hidden id="stop" aria-label="หยุด"><svg viewBox="0 0 24 24"><rect x="6" y="6" width="12" height="12" fill="currentColor" rx="2"/></svg></button>
    </div>
  </form>
  <small id="status"><?= $nvReady ? 'ข้อความในแชตจะส่งไปยัง NVIDIA' : 'แชตยังไม่พร้อม • ตรวจสอบ NVIDIA_API_KEY' ?></small>
</section>

<dialog id="prefs" aria-labelledby="settings">
  <div class="row"><h2 id="settings">ตั้งค่าแชต</h2><button class="icon" id="dismiss" aria-label="ปิด">✕</button></div>
  <label>โมเดล<select id="name">
    <option value="nvidia/nemotron-3-nano-omni-30b-a3b-reasoning" selected>NVIDIA • Nemotron Omni</option>
    <option value="thinkingmachines/inkling-2-small">Thinking • Inkling 2 Small</option>
          <option value="google/gemma-4-31b-it:free">OpenRouter • Gemma 4 31B (รูปภาพ / ฟรี)</option>
  </select></label>
  <label><input type="checkbox" id="stream" checked> แสดงคำตอบระหว่างพิมพ์</label>
  <details><summary>ตั้งค่าขั้นสูง</summary>
    <label>Reasoning effort<select id="effort"><option>high</option><option>medium</option><option>low</option><option value="none" selected>ไม่ระบุ</option></select></label>
    <label>Temperature <output id="tv">0.5</output><input id="temp" type="range" min="0" max="2" value=".5" step=".1"></label>
    <label>Top P <output id="pv">1</output><input id="top" type="range" min="0" max="1" value="1" step=".05"></label>
    <label>Max tokens<input id="tokens" type="number" min="1" max="32768" value="1024"></label>
  </details>
  <button id="done" class="dark">เสร็จแล้ว</button>
</dialog>

<script>
const $ = id => document.getElementById(id);
const node = (tag, text = '', cls = '') => { const e = document.createElement(tag); e.textContent = text; e.className = cls; return e; };
const csrf = <?= json_encode($csrfToken) ?>;
const ready = <?= ($nvReady || MALI_OPENROUTER_KEY !== '') ? 'true' : 'false' ?>;
const embedded = parent !== window;
const sendParent = (type, props = {}) => { if (embedded) parent.postMessage({ type, ...props }, location.origin); };
const cert = $('cert-frame');

function choosePane(analyze) {
  $('chatTab').setAttribute('aria-pressed', String(!analyze));
  $('certTab').setAttribute('aria-pressed', String(analyze));
  if (analyze && !cert.hasAttribute('src')) cert.src = '/user/ai?pane=certificate';
  cert.hidden = !analyze;
  $('scroll').hidden = $('composer').hidden = $('chat-actions').hidden = analyze;
}
$('chatTab').onclick = () => choosePane(false);
$('certTab').onclick = () => choosePane(true);
$('openCertBtn').onclick = () => choosePane(true);
$('closePane').onclick = () => embedded ? sendParent('mali-close') : location.assign('/user/');
$('zoom').hidden = !embedded;
let large = false;
$('zoom').onclick = () => sendParent('mali-size', { large: !large });

window.addEventListener('message', e => {
  if (e.origin !== location.origin) return;
  if (e.source === parent && e.data?.type === 'mali-size') {
    large = !!e.data.large;
    $('zoom').title = large ? 'ย่อหน้าต่าง' : 'เต็มหน้า';
    $('zoom').setAttribute('aria-label', $('zoom').title);
    $('zoom').classList.toggle('small', large);
  }
  if (e.source === cert.contentWindow && e.data?.type === 'mali-saved') {
    sendParent('mali-saved', { entry: e.data.entry });
  }
});

async function chatRequest(payload, signal, body) {
  if (payload.model === 'google/gemma-4-31b-it:free') {
    body.textContent='กำลังประมวลผล OpenRouter…';
    for(let tries=0;tries<8;tries++){
      const r=await fetch('/user/ai?action=chat', {method:'POST',headers:{'Content-Type':'application/json','X-CSRF-Token':csrf},body:JSON.stringify(payload),signal});
      if(r.status!==429)return r;
      const data=await r.json().catch(()=>null); const wait=Number(data?.error?.retry_after || r.headers.get('Retry-After') || 0);
      if(!wait || wait>20) throw Error('โควตา OpenRouter เต็มหรือถูกจำกัด กรุณาลองใหม่ภายหลัง ('+wait+' วินาที)');
      body.textContent='คิว OpenRouter • รอ '+wait+' วินาที';
      await new Promise((resolve,reject)=>{const t=setTimeout(resolve,wait*1000+200);signal.addEventListener('abort',()=>{clearTimeout(t);reject(new DOMException('Aborted','AbortError'));},{once:true});});
    }
    throw Error('คิว OpenRouter หนาแน่นเกินไป');
  }
  const headers = { 'Content-Type': 'application/json', 'X-CSRF-Token': csrf };
  let ticket;
  async function queue(op) {
    const r = await fetch('/user/ai?action=nvidia', { method: 'POST', headers, body: JSON.stringify({ op, ticket }), signal: op === 'cancel' ? undefined : signal, keepalive: op === 'cancel' });
    const state = await r.json().catch(() => null);
    if (!r.ok || !state?.status) throw Error(state?.error || 'ไม่สามารถเข้าคิว กรุณาตรวจสอบการเข้าสู่ระบบ');
    return state;
  }
  try {
    let state = await queue('join'); ticket = state.ticket;
    while (!signal.aborted) {
      if (state.status === 'local') throw Error('NVIDIA ยังไม่พร้อม ลองใหม่ใน ' + Math.ceil(state.wait / 1000) + ' วินาที หรือสลับไปแท็บเกียรติบัตร');
      if (state.status === 'ready') {
        body.textContent = 'กำลังตอบ…';
        const r = await fetch('/user/ai?action=chat', { method: 'POST', headers: { ...headers, 'X-Queue-Ticket': ticket }, body: JSON.stringify(payload), signal });
        if (r.headers.get('X-Mali-Queue') !== 'pending') { if (r.ok) ticket = null; return r; }
        state = await r.json(); continue;
      }
      if (state.status !== 'wait') throw Error('คิวหมดอายุ กรุณาส่งใหม่');
      body.textContent = 'คิวที่ ' + state.position + ' • กำลังรอ NVIDIA';
      await new Promise(resolve => setTimeout(resolve, 1000));
      state = await queue('poll');
    }
    throw new DOMException('Aborted', 'AbortError');
  } finally { if (ticket) queue('cancel').catch(() => {}); }
}

let historyList = [], controller = null, attachedImage = null;
$('attach').onclick=()=>{if($('name').value!=='google/gemma-4-31b-it:free'){ $('note').textContent='เลือก OpenRouter • Gemma 4 31B ก่อนแนบรูป'; return;} $('attach-file').click();};
$('attach-file').onchange=async()=>{const f=$('attach-file').files[0]; if(!f)return; attachedImage=null;$('attach-preview').hidden=true; if(!['image/png','image/jpeg','image/webp'].includes(f.type)||f.size>12*1024*1024){$('note').textContent='รองรับ PNG, JPEG, WebP ไม่เกิน 12 MB';return;} try{attachedImage=await fileAsDataURLChat(f);}catch(e){$('note').textContent=e.message;return;} $('attach-thumb').src=attachedImage; $('attach-preview').hidden=false;};
async function fileAsDataURLChat(f){f=await window.suuWebp(f);return new Promise((resolve,reject)=>{const r=new FileReader();r.onload=()=>resolve(r.result);r.onerror=()=>reject(Error('อ่านไฟล์ไม่ได้'));r.readAsDataURL(f);});}
$('clear-attach').onclick=()=>{attachedImage=null;$('attach-file').value='';$('attach-preview').hidden=true;};
const msg = $('msg'), dlg = $('prefs'), scrollDown = () => $('scroll').scrollTop = $('scroll').scrollHeight;
$('setup').onclick = $('model').onclick = () => dlg.showModal();
$('dismiss').onclick = $('done').onclick = () => dlg.close();
function updateChatModel() {
  const v=$('name').value==='google/gemma-4-31b-it:free';
  $('model').querySelector('span').textContent=$('name').selectedOptions[0].textContent || 'เลือกโมเดล';
  $('status').textContent=v?'ข้อความและรูปภาพจะส่งไปยัง OpenRouter':'ข้อความในแชตจะส่งไปยัง NVIDIA';
  if(!v) $('clear-attach').click();
}
$('name').addEventListener('change', updateChatModel);
dlg.onclose = () => { updateChatModel(); msg.focus(); };
$('temp').oninput = e => $('tv').value = e.target.value;
$('top').oninput = e => $('pv').value = e.target.value;
msg.oninput = () => { msg.style.height = 'auto'; msg.style.height = Math.min(160, msg.scrollHeight) + 'px'; };
msg.onkeydown = e => { if (e.key === 'Enter' && !e.shiftKey && !e.isComposing) { e.preventDefault(); if (!controller) $('compose').requestSubmit(); } };
document.querySelectorAll('[data-prompt]').forEach(btn => btn.onclick = () => { msg.value = btn.dataset.prompt + '\n'; msg.oninput(); msg.focus(); });
$('fresh').onclick = () => {
  if ((historyList.length || msg.value) && !confirm('เริ่มแชตใหม่และล้างข้อความเดิม?')) return;
  controller?.abort(); historyList = []; $('clear-attach').click(); msg.value = ''; msg.oninput();
  $('feed').replaceChildren(); $('intro').hidden = false; $('note').textContent = ''; msg.focus();
};
$('stop').onclick = () => controller?.abort();
function display(el, text) {
  el.replaceChildren();
  text.split('\x60\x60\x60').forEach((part, index) => {
    if (index % 2) { el.append(node('pre', part.replace(/^[a-z0-9+#-]*\n/i, ''))); return; }
    part.split(/(\*\*[^*]+\*\*|\x60[^\x60]+\x60)/g).forEach(t => {
      if (t.startsWith('**') && t.endsWith('**')) el.append(node('b', t.slice(2, -2)));
      else if (t.startsWith('\x60') && t.endsWith('\x60')) el.append(node('code', t.slice(1, -1)));
      else el.append(document.createTextNode(t));
    });
  });
}
$('compose').onsubmit = async e => {
  e.preventDefault(); if (controller) return;
  const text = msg.value.trim(), model = $('name').value.trim(), stream = $('stream').checked;
  if (!ready) { $('note').textContent = 'โปรดตั้งค่า NVIDIA_API_KEY และ cURL บนเซิร์ฟเวอร์'; return; }
  if (!text && !attachedImage) return;
  if (attachedImage && model !== 'google/gemma-4-31b-it:free') { $('note').textContent='โมเดลนี้ไม่รองรับภาพ โปรดเลือก Gemma 4'; return; }
  const imageToSend=attachedImage;
  const item = { role:'user', content: imageToSend ? [{type:'text',text:text||'ช่วยวิเคราะห์ภาพนี้อย่างละเอียด'},{type:'image_url',image_url:{url:imageToSend}}] : text };
  const isGemma = model === 'google/gemma-4-31b-it:free';
  const lastImage = historyList.reduce((i,m,n)=>Array.isArray(m.content)?n:i,-1);
  const context = historyList.map((m,i)=>Array.isArray(m.content) && (!isGemma || imageToSend || i!==lastImage)
    ? {role:m.role,content:'[รูปภาพก่อนหน้า] '+(m.content[0]?.text||'')} : m);
  const payload = { model, messages: [...context, item], stream, temperature: +$('temp').value, top_p: +$('top').value, max_tokens: +$('tokens').value || 1024 };
  if ($('effort').value !== 'none') payload.reasoning_effort = $('effort').value;
  const me = node('article', '', 'me'), reply = node('article', '', 'answer'), body = node('div', 'กำลังเข้าคิว…'), more = node('details'), reason = node('div');
  more.hidden = true; more.append(node('summary', 'รายละเอียดจากโมเดล'), reason); reply.append(more, body);
  me.append(document.createTextNode(text || 'วิเคราะห์รูปภาพ')); if(imageToSend){const preview=document.createElement('img');preview.src=imageToSend;preview.alt='รูปที่แนบ';me.append(preview);}
  $('feed').append(me, reply); $('intro').hidden = true; $('note').textContent = '';
  msg.value = ''; msg.oninput(); $('clear-attach').click(); scrollDown();
  controller = new AbortController(); $('send').hidden = true; $('stop').hidden = false;
  let answer = '';
  function add(data) {
    if (data.error) throw Error(data.error.message || String(data.error));
    const delta = data.choices?.[0]?.delta || data.choices?.[0]?.message;
    if (delta?.reasoning_content) { more.hidden = false; reason.textContent += delta.reasoning_content; }
    if (delta?.content) { answer += delta.content; body.textContent = answer; }
    scrollDown();
  }
  try {
    const r = await chatRequest(payload, controller.signal, body);
    if (!r.ok) {
      const raw = await r.text(); let problem; try { problem = JSON.parse(raw); } catch {}
      throw Error('HTTP ' + r.status + ' • ' + (problem?.error?.message || problem?.detail || problem?.message || raw).toString().slice(0, 450));
    }
    if (stream && r.headers.get('content-type')?.includes('text/event-stream')) {
      const reader = r.body.getReader(), decoder = new TextDecoder(); let buffer = '';
      loop: while (true) {
        const { value, done } = await reader.read(); buffer += decoder.decode(value, { stream: !done });
        const lines = buffer.split('\n'); buffer = done ? '' : lines.pop();
        for (const line of lines) {
          if (!line.startsWith('data:')) continue;
          const data = line.slice(5).trim(); if (data === '[DONE]') break loop; if (data) add(JSON.parse(data));
        }
        if (done) break;
      }
    } else add(await r.json());
    if (!answer) throw Error('ไม่ได้รับคำตอบ กรุณาตรวจสอบโมเดลและจำนวนโทเคน');
    historyList = [...context, item, { role: 'assistant', content: answer }]; display(body, answer);
  } catch (err) {
    body.classList.add('error'); body.textContent = (answer ? answer + '\n' : '') + (err.name === 'AbortError' ? 'หยุดแล้ว' : err.message);
  } finally { controller = null; $('send').hidden = false; $('stop').hidden = true; scrollDown(); }
};
</script>
</body>
</html>