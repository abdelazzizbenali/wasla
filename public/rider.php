<?php
declare(strict_types=1);
header('Content-Type: application/json');
header('Cache-Control: no-store');
function reject(string $error,int $code=400):never {
    http_response_code($code);
    exit(json_encode(compact('error')));
}
if (($_SERVER['HTTP_X_RIDER']??'')!=='1'||$_SERVER['REQUEST_METHOD']!=='POST') reject('Invalid request');
session_name('rider');
session_start(['cookie_httponly'=>true,'cookie_samesite'=>'Lax','cookie_secure'=>isset($_SERVER['HTTPS']),'use_strict_mode'=>true]);
$input=json_decode(file_get_contents('php://input'),true);
function field(string $key,int $max=255):string {
    global $input;
    $v=$input[$key]??'';
    if(!is_string($v)||trim($v)===''||strlen($v)>$max) reject("Check $key");
    return $v;
}
function query(string $sql,array $params=[]):PDOStatement {
    global $db;
    $q=$db->prepare($sql);
    $q->execute($params);
    return $q;
}
function rows(string $sql,array $params=[]):array {return query($sql,$params)->fetchAll(PDO::FETCH_ASSOC);}
try {
    $db=new PDO('mysql:host='.(getenv('DB_HOST')?:'localhost').';dbname=transit_db;charset=utf8mb4',getenv('DB_USER'),getenv('DB_PASSWORD'),[PDO::ATTR_EMULATE_PREPARES=>false]);
    $action=field('action');
    $id=$_SESSION['id']??null;
    $user=$id?(rows("SELECT first_name,email FROM customers WHERE customer_id=? AND status='active'",[$id])[0]??null):null;
    if(!$user) $id=null;
    $result=[];
    if(in_array($action,['register','login','reserve','help'],true)){
        $email=$user && in_array($action,['reserve','help'])?$user['email']:trim(field('email',190));
        if(!filter_var($email,FILTER_VALIDATE_EMAIL)) reject('Invalid email');
    }
    switch($action){
        case 'register':
        case 'login':
            $password=field('password',72);
            if($action==='register'){
                if(strlen($password)<8)reject('Use at least eight characters');
                query("INSERT INTO customers(first_name,last_name,email,password_hash,status) VALUES (?,?,?,?,'active')",[field('first_name',80),field('last_name',80),$email,password_hash($password,PASSWORD_DEFAULT)]);
                $id=$db->lastInsertId();
            }else{
                $r=rows("SELECT customer_id,password_hash FROM customers WHERE email=? AND status='active'",[$email])[0]??null;
                if(!$r||!password_verify($password,$r['password_hash']))reject('Invalid credentials',401);
                $id=$r['customer_id'];
            }
            session_regenerate_id(true);
            $_SESSION['id']=$id;
            query('UPDATE customers SET last_login_at=NOW() WHERE customer_id=?',[$id]);
            break;
        case 'logout':session_destroy();break;
        case 'favorite':
            if(!$id)reject('Sign in first',401);
            $params=[$id,field('route')];
            if(!query('DELETE FROM favorites WHERE customer_id=? AND route_id=?',$params)->rowCount()) query('INSERT INTO favorites(customer_id,route_id) VALUES (?,?)',$params);
            break;
        case 'reserve':
            $db->beginTransaction();
            $product=field('product');
            $price=query('SELECT base_price FROM fare_products WHERE product_id=? AND is_active=1 FOR UPDATE',[$product])->fetchColumn();
            if($price===false||$price!==field('price'))reject('Fare changed. Refresh first.');
            $ref=strtoupper(bin2hex(random_bytes(12)));
            query('INSERT INTO orders(order_number,customer_id,guest_email,currency_code,subtotal,total) VALUES(?,?,?,?,?,?)',[$ref,$id,$id?null:$email,getenv('FARE_CURRENCY')?:'DZD',$price,$price]);
            query('INSERT INTO web_reservations VALUES (?,?)',[$db->lastInsertId(),$product]);
            $db->commit();
            if(!$id)$_SESSION['guest'][]=$ref;
            $result=['ref'=>$ref];break;
        case 'help':
            $db->beginTransaction();
            query('INSERT INTO support_tickets(customer_id,contact_email,category,subject) VALUES(?,?,?,?)',[$id,$email,field('category'),field('subject',200)]);
            $ref=$db->lastInsertId();
            query("INSERT INTO support_messages(support_id,sender_type,body) VALUES(?,'customer',?)",[$ref,field('message',4000)]);
            $db->commit();$result=['ref'=>$ref];break;
        case 'load':
            $date=field('date',10);
            if(!preg_match('/^\d{4}-\d{2}-\d{2}$/D',$date))reject('Invalid date');
            $day=strtolower(date('l',strtotime($date)?:0));
            $result['stops']=rows('SELECT stop_id id,name,latitude lat,longitude lng FROM stops WHERE is_active=1 ORDER BY name');
            $result['routes']=rows('SELECT r.route_id id,r.short_name code,r.long_name name,m.name mode FROM routes r JOIN transport_modes m USING(mode_id) WHERE r.is_active AND m.is_active');
            $result['times']=rows("SELECT t.trip_id trip,t.route_id route,s.stop_id stop,s.departure_time dep,s.arrival_time arr FROM trips t JOIN stop_times s USING(trip_id) JOIN service_calendars c USING(service_id) LEFT JOIN service_exceptions e ON e.service_id=c.service_id AND e.exception_date=? WHERE COALESCE(e.exception_type='added', c.`$day` AND ? BETWEEN c.start_date AND c.end_date) ORDER BY t.trip_id,s.stop_sequence",[$date,$date]);
            $result['alerts']=rows('SELECT title,description FROM service_alerts WHERE starts_at<=NOW() AND (ends_at IS NULL OR ends_at>NOW())');
            $result['fares']=rows('SELECT product_id id,name,base_price price,validity_days days,validity_minutes minutes,max_rides rides FROM fare_products WHERE is_active ORDER BY base_price');
            $result['currency']=getenv('FARE_CURRENCY')?:'DZD';
            $result['user']=$user;
            $result['saved']=query('SELECT route_id FROM favorites WHERE customer_id=?',[$id])->fetchAll(PDO::FETCH_COLUMN);

            $result['support']=rows('SELECT subject,status FROM support_tickets WHERE customer_id=?',[$id]);
            $refs=$id?[]:($_SESSION['guest']??[]);
            $where=$id?'o.customer_id=?':($refs?'o.customer_id IS NULL AND o.order_number IN ('.implode(',',array_fill(0,count($refs),'?')).')':'FALSE');
            $result['tickets']=rows("SELECT p.name,t.status,t.valid_until,t.qr_code FROM tickets t JOIN fare_products p USING(product_id) JOIN orders o ON o.order_id=t.order_id WHERE $where AND o.status='paid' AND (t.customer_id=o.customer_id OR (t.customer_id IS NULL AND o.customer_id IS NULL))",$id?[$id]:$refs);
            $result['orders']=rows("SELECT p.name,o.order_number ref,o.status FROM orders o JOIN web_reservations w USING(order_id) JOIN fare_products p USING(product_id) WHERE $where ORDER BY o.order_id DESC",$id?[$id]:$refs);
            break;
        default:reject('Unknown action');
    }
    echo json_encode($result,JSON_THROW_ON_ERROR);
}catch(Throwable $e){
    if(isset($db)&&$db->inTransaction())$db->rollBack();
    reject($e instanceof PDOException && ($e->errorInfo[1]??0)===1062?'Account already exists':'Unable to complete request. Check database setup.',422);
}
