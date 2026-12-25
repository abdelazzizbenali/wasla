<?php
header('Content-Type: application/json');
header('Cache-Control: no-store');
function fail($message, $status=400){
    http_response_code($status);
    exit(json_encode(['error'=>$message]));
}
if (!getenv('ADMIN_PASSWORD') || ($_SERVER['PHP_AUTH_USER']??'') !== 'admin' || !hash_equals(getenv('ADMIN_PASSWORD'), $_SERVER['PHP_AUTH_PW']??'')) {
    header('WWW-Authenticate: Basic realm="Transit"');
    fail('Administrator login required',401);
}
$schema=json_decode(file_get_contents(__DIR__.'/schema.json'),true);
try {
    $db=new PDO('mysql:host='.(getenv('DB_HOST')?:'localhost').';dbname=transit_db;charset=utf8mb4',getenv('DB_USER'),getenv('DB_PASSWORD'),[PDO::ATTR_EMULATE_PREPARES=>false,PDO::ATTR_STRINGIFY_FETCHES=>true]);
    if ($_SERVER['REQUEST_METHOD']==='POST') {
        if (($_SERVER['HTTP_X_TRANSIT']??'')!=='1') fail('Invalid request');
        $body=json_decode(file_get_contents('php://input'),true);
        if (($body['action']??'')==='collect') {
            $db->beginTransaction();
            $find=$db->prepare("SELECT o.*,w.product_id,p.validity_minutes,p.validity_days,p.max_rides
                FROM orders o JOIN web_reservations w USING(order_id) JOIN fare_products p USING(product_id)
                WHERE o.order_id=? AND o.status='pending' AND o.total=? AND p.is_active=1 FOR UPDATE");
            $find->execute([$body['id'],$body['amount']]);
            $order=$find->fetch(PDO::FETCH_ASSOC);
            if (!$order) fail('Pending reservation not found or price changed');
            $id=$order['order_id'];
            $db->prepare("INSERT INTO payments(order_id,payment_type,amount,currency_code,status,paid_at)
                VALUES(?,'cash',?,?,'succeeded',NOW())")->execute([$id,$order['total'],$order['currency_code']]);
            $duration=$order['validity_minutes']?:1440*(int)$order['validity_days'];
            $db->prepare("INSERT INTO tickets(order_id,product_id,customer_id,qr_code,valid_from,valid_until,rides_remaining,price_paid)
                VALUES(?,?,?,?,NOW(),DATE_ADD(NOW(), INTERVAL ? MINUTE),?,?)")
                ->execute([$id,$order['product_id'],$order['customer_id'],bin2hex(random_bytes(18)),$duration?:null,$order['max_rides'],$order['total']]);
            $db->prepare("UPDATE orders SET status='paid' WHERE order_id=?")->execute([$id]);
            $db->commit();
            exit('{}');
        }
        $table=$body['table']??'';
        $meta=$schema[$table]??null;
        if (!$meta || !$meta['pk'] || $table==='audit_log') fail('Read only');
        $action=$body['action'];
        $values=$where=$args=[];
        foreach ($meta['fields'] as $key=>$field) {
            if ($field['auto'] || !array_key_exists($key,$body['data'])) continue;
            $value=$body['data'][$key];
            if ($key==='password_hash') {
                if (!$value) continue;
                $value=password_hash($value,PASSWORD_DEFAULT);
            }
            $values[]="`$key`=?";
            $args[]=$value;
        }
        if ($action==='insert') $sql="INSERT INTO `$table` SET ".implode(',',$values);
        else {
            foreach ($meta['pk'] as $key) {
                $where[]="`$key`=?";
                $args[]=$body['old'][$key]??null;
            }
            if ($action==='delete' && !$values) $sql="DELETE FROM `$table`";
            elseif ($action==='update') $sql="UPDATE `$table` SET ".implode(',',$values);
            else fail('Invalid action');
            $sql.=' WHERE '.implode(' AND ',$where);
        }
        $db->prepare($sql)->execute($args);
        exit('{}');
    }
    foreach ($schema as $table=>$meta) {
        $columns=array_diff(array_keys($meta['fields']),['password_hash']);
        $select=$columns?'`'.implode('`,`',$columns).'`':'*';
        $result[$table]=$db->query("SELECT $select FROM `$table`")->fetchAll(PDO::FETCH_ASSOC);
    }
    echo json_encode($result,JSON_INVALID_UTF8_SUBSTITUTE);
} catch(PDOException $e){
    fail(match($e->errorInfo[1]??0){
        1062=>'Duplicate record',1451=>'Other records depend on this entry',1452=>'Referenced record not found',
        default=>'Database request failed. Check fields, constraints and connection.'
    },422);
}
