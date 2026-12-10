<?php
declare(strict_types=1);
$configFile = dirname(__DIR__) . '/config.php';
if (is_file($configFile)) {
    $config = require $configFile;
    if (!empty($config['server_key'])) putenv('MIDTRANS_SERVER_KEY=' . $config['server_key']);
}
header('Content-Type: application/json');
ini_set('log_errors', '1');
ini_set('error_log', dirname(__DIR__) . '/payment-error.log');
$origin = $_SERVER['HTTP_ORIGIN'] ?? '';
if ($origin === 'http://localhost:8080') { header('Access-Control-Allow-Origin: '.$origin); header('Vary: Origin'); }
header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type');
function out(array $data, int $code=200): never { http_response_code($code); echo json_encode($data); exit; }
if ($_SERVER['REQUEST_METHOD']==='OPTIONS') { http_response_code(204); exit; }
function mid(string $url, ?array $payload=null): array {
    $key=getenv('MIDTRANS_SERVER_KEY'); if (!$key) throw new RuntimeException('Server key belum disetel');
    $ch=curl_init($url); curl_setopt_array($ch,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_USERPWD=>$key.':',CURLOPT_HTTPAUTH=>CURLAUTH_BASIC,CURLOPT_HTTPHEADER=>['Accept: application/json','Content-Type: application/json'],CURLOPT_TIMEOUT=>20]);
    if ($payload!==null) curl_setopt_array($ch,[CURLOPT_POST=>true,CURLOPT_POSTFIELDS=>json_encode($payload)]);
    $raw=curl_exec($ch); $code=curl_getinfo($ch,CURLINFO_HTTP_CODE); $curlError=curl_error($ch); curl_close($ch);
    if ($raw===false) throw new RuntimeException('Midtrans tidak dapat dihubungi: '.$curlError);
    $data=json_decode($raw,true); if (!is_array($data)) throw new RuntimeException('Respons Midtrans tidak valid'); return [$code,$data];
}
function syncStatus(PDO $db,array $order): array {
    [$code,$s]=mid('https://api.sandbox.midtrans.com/v2/'.rawurlencode($order['order_id']).'/status');
    if ($code===404 || (string)($s['status_code']??'')==='404') return $order;
    error_log('Status check: '.json_encode(['http_code'=>$code,'status_code'=>$s['status_code']??null,'transaction_status'=>$s['transaction_status']??null,'payment_type'=>$s['payment_type']??null,'order_id_matches'=>($s['order_id']??null)===$order['order_id'],'gross_amount'=>$s['gross_amount']??null,'expected_amount'=>$order['amount']]));
    if ($code!==200) throw new RuntimeException('Get Status Midtrans HTTP '.$code);
    if (!isset($s['transaction_status'],$s['gross_amount']) || !is_string($s['transaction_status']) || !is_numeric($s['gross_amount'])) throw new RuntimeException('Respons Get Status tidak lengkap atau tidak valid; status_code='.($s['status_code']??'unknown'));
    if (($s['order_id']??'')!==$order['order_id']) throw new RuntimeException('Order ID Midtrans tidak cocok');
    if ((float)$s['gross_amount']!==(float)$order['amount']) throw new RuntimeException('Nominal pembayaran tidak cocok');
    $status=$s['transaction_status']; $fraud=$s['fraud_status']??'';
    $state=match($status){'settlement'=>'paid','capture'=>$fraud==='accept'?'paid':($fraud==='deny'?'failed':'review'),'pending'=>'pending','deny','cancel','expire','failure'=>'failed','refund','partial_refund','chargeback','partial_chargeback'=>$status,default=>'review'};
    $db->prepare('UPDATE orders SET status=?, payment_type=?, updated_at=CURRENT_TIMESTAMP WHERE order_id=?')->execute([$state,$s['payment_type']??null,$order['order_id']]);
    return array_merge($order,['status'=>$state,'payment_type'=>$s['payment_type']??null]);
}
try {
    $db=new PDO('sqlite:'.dirname(__DIR__).'/payments.sqlite',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
    $db->exec('PRAGMA busy_timeout=5000; CREATE TABLE IF NOT EXISTS orders(order_id TEXT PRIMARY KEY, access_token TEXT NOT NULL, name TEXT NOT NULL,email TEXT NOT NULL,amount INTEGER NOT NULL,status TEXT NOT NULL,payment_type TEXT,updated_at TEXT DEFAULT CURRENT_TIMESTAMP)');
    $route=$_GET['action']??''; $method=$_SERVER['REQUEST_METHOD'];
    $body=json_decode(file_get_contents('php://input'),true); if (!is_array($body)) $body=[];
    if ($route==='create' && $method==='POST') {
        $name=trim((string)($body['name']??'')); $email=trim((string)($body['email']??'')); $amount=filter_var($body['amount']??null,FILTER_VALIDATE_INT);
        if (!$name || strlen($name)>100 || !filter_var($email,FILTER_VALIDATE_EMAIL) || $amount===false || $amount<1000 || $amount>10000000) out(['error'=>'Nama, email atau nominal tidak valid (Rp1.000–10.000.000)'],422);
        $id='DEMO-'.bin2hex(random_bytes(12)); $token=bin2hex(random_bytes(24));
        $db->prepare('INSERT INTO orders(order_id,access_token,name,email,amount,status) VALUES(?,?,?,?,?,?)')->execute([$id,$token,$name,$email,$amount,'created']);
        [$code,$snap]=mid('https://app.sandbox.midtrans.com/snap/v1/transactions',['transaction_details'=>['order_id'=>$id,'gross_amount'=>$amount],'customer_details'=>['first_name'=>$name,'email'=>$email]]);
        if ($code!==201 || empty($snap['redirect_url'])) { error_log('Snap create HTTP '.$code); out(['error'=>'Gagal membuat transaksi Midtrans; periksa konfigurasi sandbox'],502); }
        out(['order_id'=>$id,'access_token'=>$token,'redirect_url'=>$snap['redirect_url'],'status'=>'created'],201);
    }
    if ($route==='status' && $method==='POST') {
        $q=$db->prepare('SELECT * FROM orders WHERE order_id=? AND access_token=?'); $q->execute([(string)($body['order_id']??''),(string)($body['access_token']??'')]); $order=$q->fetch(); if (!$order) out(['error'=>'Transaksi tidak ditemukan'],404);
        $order=syncStatus($db,$order); out(['order_id'=>$order['order_id'],'amount'=>$order['amount'],'status'=>$order['status'],'payment_type'=>$order['payment_type']]);
    }
    if ($route==='webhook' && $method==='POST') {
        foreach (['order_id','status_code','gross_amount','signature_key'] as $f) if (!isset($body[$f]) || !is_scalar($body[$f])) out(['error'=>'Invalid payload'],400);
        $key=getenv('MIDTRANS_SERVER_KEY'); if (!$key) throw new RuntimeException('Missing key');
        $sig=hash('sha512',$body['order_id'].$body['status_code'].$body['gross_amount'].$key);
        if (!hash_equals($sig,(string)$body['signature_key'])) out(['error'=>'Invalid signature'],403);
        $q=$db->prepare('SELECT * FROM orders WHERE order_id=?'); $q->execute([$body['order_id']]); $order=$q->fetch(); if (!$order) out(['message'=>'Unknown order ignored']);
        if ((float)$body['gross_amount']!==(float)$order['amount']) out(['error'=>'Amount mismatch'],422);
        syncStatus($db,$order); out(['message'=>'OK']);
    }
    out(['error'=>'Endpoint tidak ditemukan'],404);
} catch(Throwable $e) { error_log(get_class($e).': '.$e->getMessage().' at line '.$e->getLine()); out(['error'=>'Kesalahan backend; periksa backend/payment-error.log'],500); }
