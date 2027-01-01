<?php
/**
 * Surest Plug - Xclusive Tools and Pictures catalogue proxy.
 * Read-only: never creates supplier orders or touches customer wallets.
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
    $ch = curl_init('https://api.xclusiveplugs.com/api/v1/tools?per_page=100&page=' . $page);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER=>true,
        CURLOPT_HTTPHEADER=>['Accept: application/json','Authorization: Bearer '.$key],
        CURLOPT_CONNECTTIMEOUT=>10, CURLOPT_TIMEOUT=>30,
        CURLOPT_SSL_VERIFYPEER=>true, CURLOPT_SSL_VERIFYHOST=>2
    ]);
    $raw=curl_exec($ch); $error=curl_error($ch); $status=(int)curl_getinfo($ch,CURLINFO_HTTP_CODE); curl_close($ch);
    if ($raw===false) { error_log('Xclusive tools transport error: '.$error); throw new RuntimeException('Could not reach the tools catalogue.'); }
    $body=json_decode($raw,true);
    if (!is_array($body)) { error_log('Xclusive tools returned non-JSON; HTTP '.$status); throw new RuntimeException('The tools catalogue returned an unreadable response.'); }
    if ($status<200 || $status>=300 || ($body['success']??true)===false || ($body['ok']??true)===false) {
        $message=(string)($body['message']??$body['error']??'Supplier unavailable');
        error_log('Xclusive tools HTTP '.$status.': '.$message);
        throw new RuntimeException('The tools catalogue is temporarily unavailable.');
    }
    return $body;
}

/** Locate the actual product list even if the supplier adds another data envelope. */
function xtFindProducts($node, int $depth=0): array {
    if ($depth>6 || !is_array($node)) return [];
    if (isset($node[0]) && is_array($node[0])) {
        $first=$node[0]??null;
        if (is_array($first) && (isset($first['id']) || isset($first['product_id'])) && (isset($first['name']) || isset($first['title'])) && (isset($first['price']) || isset($first['amount']))) return $node;
    }
    foreach ($node as $value) {
        if (is_array($value)) {
            $found=xtFindProducts($value,$depth+1);
            if ($found) return $found;
        }
    }
    return [];
}
function xtFindLastPage($node, int $depth=0): int {
    if ($depth>6 || !is_array($node)) return 1;
    if (isset($node['last_page']) && is_numeric($node['last_page'])) return max(1,(int)$node['last_page']);
    foreach ($node as $value) if (is_array($value)) {
        $found=xtFindLastPage($value,$depth+1);
        if ($found>1) return $found;
    }
    return 1;
}
try {
    $first=xtFetchPage($key,1);
    $items=xtFindProducts($first);
    $lastPage=min(100,xtFindLastPage($first));
    for ($page=2;$page<=$lastPage;$page++) {
        $next=xtFetchPage($key,$page);
        $nextItems=xtFindProducts($next);
        if (!$nextItems) throw new RuntimeException('The supplier returned an unexpected catalogue page format.');
        $items=array_merge($items,$nextItems);
    }
    $tools=[]; $pictures=[]; $giftPackages=[]; $typeCounts=[];
    foreach ($items as $item) {
        if (!is_array($item)) continue;
        $type=strtolower(trim((string)($item['type']??$item['product_type']??$item['category']??'')));
        $typeKey=str_replace([' ','-'], '_', $type);
        $typeCounts[$type]=($typeCounts[$type]??0)+1;
        $supplierPrice=(float)($item['price']??$item['amount']??0);
        // Surest Plug retail markup tiers, based on the supplier's original NGN price.
        $markup = $supplierPrice <= 9999 ? 2000 : ($supplierPrice <= 49999 ? 5000 : ($supplierPrice <= 99999 ? 15000 : 20000));
        $sellingPrice = round($supplierPrice + $markup, 2);
        $image=(string)($item['image']??$item['thumbnail']??'');
        if (preg_match('/\]\((https?:\/\/[^)]+)\)/',$image,$match)) $image=$match[1];
        $clean=[
            'id'=>(int)($item['id']??$item['product_id']??0),
            'type'=>$type,
            'name'=>(string)($item['name']??$item['title']??''),
            'description'=>(string)($item['description']??''),
            'image'=>$image,
            'price'=>$sellingPrice,
            'currency'=>(string)($item['currency']??'NGN'),
            'number_of_pictures'=>(int)($item['number_of_pictures']??0),
            'number_of_videos'=>(int)($item['number_of_videos']??0),
            'available'=>filter_var($item['available']??$item['is_available']??true,FILTER_VALIDATE_BOOLEAN)
        ];
        if ($typeKey==='tool' || $typeKey==='tools' || $typeKey==='working_tools') $tools[]=$clean;
        elseif ($typeKey==='picture' || $typeKey==='pictures' || $typeKey==='working_pictures') $pictures[]=$clean;
        elseif (in_array($typeKey,['gift','gift_package','gift_packages','giftpackage','giftpackages','gift_pack','gift_packs'],true)) $giftPackages[]=$clean;
    }
    usort($tools,fn($a,$b)=>$a['price']<=>$b['price']);
    usort($pictures,fn($a,$b)=>$a['price']<=>$b['price']);
    usort($giftPackages,fn($a,$b)=>$a['price']<=>$b['price']);
    if (!$items) {
        $topKeys=array_slice(array_keys($first),0,20);
        error_log('Xclusive tools empty catalogue parse; top-level keys: '.implode(',', $topKeys));
        xtJson(['success'=>false,'code'=>'XCLUSIVE_CATALOGUE_FORMAT','error'=>'The supplier catalogue format could not be read.','diagnostic'=>['top_level_keys'=>$topKeys,'pages_detected'=>$lastPage]],502);
    }
    xtJson(['success'=>true,'data'=>['tools'=>$tools,'pictures'=>$pictures,'gift_packages'=>$giftPackages,'total'=>count($tools)+count($pictures)+count($giftPackages),'pages_fetched'=>$lastPage,'type_counts'=>$typeCounts]]);
} catch (Throwable $e) {
    error_log('Xclusive tools catalogue error: '.$e->getMessage());
    xtJson(['success'=>false,'error'=>$e->getMessage()],503);
}
