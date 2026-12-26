<?php
/**
 * Surest Plug - Xclusive Tools and Pictures catalogue proxy.
 * Read-only: this endpoint never creates supplier orders or touches wallets.
 */
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, X-Requested-With');

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'OPTIONS') { http_response_code(204); exit; }
function xtJson(array $body, int $status = 200): void {
    http_response_code($status);
    echo json_encode($body, JSON_UNESCAPED_SLASHES);
    exit;
}
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') xtJson(['success'=>false,'error'=>'This endpoint is read-only.'],405);
$config = require __DIR__ . '/../config/suppliers.php';
$key = trim((string)($config['XCLUSIVEPLUGS_API_KEY'] ?? ''));
if ($key === '') xtJson(['success'=>false,'code'=>'XCLUSIVE_NOT_CONFIGURED','error'=>'The tools catalogue is temporarily unavailable.'],503);
if (!function_exists('curl_init')) xtJson(['success'=>false,'error'=>'Server HTTP client is unavailable.'],503);

function xtFetchPage(string $key, int $page): array {
    $url = 'https://api.xclusiveplugs.com/api/v1/tools?page=' . $page;
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER=>true,
        CURLOPT_HTTPHEADER=>['Accept: application/json','Authorization: Bearer '.$key],
        CURLOPT_CONNECTTIMEOUT=>10, CURLOPT_TIMEOUT=>30,
        CURLOPT_SSL_VERIFYPEER=>true, CURLOPT_SSL_VERIFYHOST=>2
    ]);
    $raw=curl_exec($ch); $error=curl_error($ch); $status=(int)curl_getinfo($ch,CURLINFO_HTTP_CODE); curl_close($ch);
    if ($raw===false) { error_log('Xclusive tools catalogue transport error: '.$error); throw new RuntimeException('Could not reach the tools catalogue.'); }
    $body=json_decode($raw,true);
    if (!is_array($body)) { error_log('Xclusive tools catalogue returned non-JSON response; HTTP '.$status); throw new RuntimeException('The tools catalogue returned an unreadable response.'); }
    if ($status<200 || $status>=300 || ($body['success']??true)===false || ($body['ok']??true)===false) {
        $message=(string)($body['message']??$body['error']??'The tools catalogue is temporarily unavailable.');
        error_log('Xclusive tools catalogue HTTP '.$status.': '.$message);
        throw new RuntimeException('The tools catalogue is temporarily unavailable.');
    }
    return $body;
}
try {
    $first=xtFetchPage($key,1);
    $payload=$first['data']??[];
    $items=is_array($payload['data']??null)?$payload['data']:[];
    $meta=is_array($payload['meta']??null)?$payload['meta']:[];
    $lastPage=max(1,min(20,(int)($meta['last_page']??1)));
    for ($page=2;$page<=$lastPage;$page++) {
        $next=xtFetchPage($key,$page);
        $nextItems=$next['data']['data']??[];
        if (!is_array($nextItems)) throw new RuntimeException('The tools catalogue returned an unexpected page format.');
        $items=array_merge($items,$nextItems);
    }
    $tools=[]; $pictures=[];
    foreach ($items as $item) {
        if (!is_array($item) || !isset($item['id'],$item['name'],$item['price'])) continue;
        $type=(string)($item['type']??'');
        $image=(string)($item['image']??'');
        if (preg_match('/\]\((https?:\/\/[^)]+)\)/',$image,$match)) $image=$match[1];
        $clean=[
            'id'=>(int)$item['id'], 'type'=>$type, 'name'=>(string)$item['name'],
            'description'=>isset($item['description'])?(string)$item['description']:'',
            'image'=>$image, 'price'=>(float)$item['price'],
            'currency'=>(string)($item['currency']??'NGN'),
            'number_of_pictures'=>(int)($item['number_of_pictures']??0),
            'number_of_videos'=>(int)($item['number_of_videos']??0),
            'available'=>(bool)($item['available']??false)
        ];
        if ($type==='tool') $tools[]=$clean;
        elseif ($type==='picture') $pictures[]=$clean;
    }
    usort($tools,fn($a,$b)=>$a['price']<=>$b['price']);
    usort($pictures,fn($a,$b)=>$a['price']<=>$b['price']);
    xtJson(['success'=>true,'data'=>['tools'=>$tools,'pictures'=>$pictures,'total'=>count($tools)+count($pictures),'pages_fetched'=>$lastPage]]);
} catch (Throwable $e) {
    error_log('Xclusive tools catalogue error: '.$e->getMessage());
    xtJson(['success'=>false,'error'=>$e->getMessage()],503);
}
