<?php
declare(strict_types=1);
if (!defined('SUU_APP') && !defined('SUU_ADMIN')) {http_response_code(404);exit;}
function suu_webp(string $bytes,int $limit=2097152,int $edge=2400): string {
    $info=@getimagesizefromstring($bytes);
    if (!$info || !in_array($info['mime']??'', ['image/jpeg','image/png','image/webp'],true) || $info[0]*$info[1]>16000000) throw new RuntimeException('Invalid image or too many pixels');
    if ($info['mime']==='image/webp' && strlen($bytes)<=$limit && max($info[0],$info[1])<=$edge) return $bytes;
    if (!function_exists('imagewebp') || !function_exists('imagecreatefromstring')) throw new RuntimeException('WebP encoding unavailable; use a browser with WebP support');
    $src=@imagecreatefromstring($bytes);
    if (!$src) throw new RuntimeException('Cannot decode image');
    try {
        $scale=min(1,$edge/max($info[0],$info[1]));
        for ($i=0;$i<3;$i++){
            $w=max(1,(int)round($info[0]*$scale));$h=max(1,(int)round($info[1]*$scale));
            $dst=imagecreatetruecolor($w,$h);imagealphablending($dst,false);imagesavealpha($dst,true);
            imagecopyresampled($dst,$src,0,0,0,0,$w,$h,$info[0],$info[1]);
            foreach([88,82,76] as $quality){
                ob_start();$ok=imagewebp($dst,null,$quality);$out=ob_get_clean();
                if($ok && is_string($out) && strlen($out)<=$limit && substr($out,8,4)==='WEBP'){imagedestroy($dst);return $out;}
            }
            imagedestroy($dst);$scale*=0.84;
        }
    } finally {imagedestroy($src);}
    throw new RuntimeException('Cannot compress image within size limit');
}
function suu_upload_webp(array $file,int $edge=2400): string {
    if (($file['error']??-1)!==UPLOAD_ERR_OK || !is_uploaded_file($file['tmp_name']??'') || ($file['size']??0)>12582912) throw new RuntimeException('Invalid upload or file exceeds 12 MB');
    return suu_webp((string)file_get_contents($file['tmp_name']),2097152,$edge);
}
function suu_ai_webp(string $url): string {
    if (!preg_match('~^data:image/(jpeg|png|webp);base64,([a-zA-Z0-9+/=]+)$~D',$url,$m)||strlen($m[2])>2796204) throw new RuntimeException('Invalid image');
    $raw=base64_decode($m[2],true);if($raw===false)throw new RuntimeException('Invalid image');
    return 'data:image/webp;base64,'.base64_encode(suu_webp($raw));
}
