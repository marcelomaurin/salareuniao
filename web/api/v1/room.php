<?php
require __DIR__.'/_bootstrap.php';
api_require_method('GET','PATCH','POST');
$u=api_user($pdo);
$id=(int)($_GET['id']??0);
if($id<=0)api_json(['ok'=>false,'error'=>'invalid_room_id'],400);

if($u['role']==='admin'){
    $q=$pdo->prepare('SELECT r.*,x.name owner_name,x.email owner_email FROM rooms r JOIN users x ON x.id=r.owner_user_id WHERE r.id=? LIMIT 1');
    $q->execute([$id]);
}else{
    $q=$pdo->prepare('SELECT r.*,x.name owner_name,x.email owner_email FROM rooms r JOIN users x ON x.id=r.owner_user_id WHERE r.id=? AND r.owner_user_id=? LIMIT 1');
    $q->execute([$id,$u['id']]);
}
$room=$q->fetch();
if(!$room)api_json(['ok'=>false,'error'=>'room_not_found'],404);

if($_SERVER['REQUEST_METHOD']==='GET'){
    $i=$pdo->prepare('SELECT id,email,status,display_name,requested_at,approved_at,created_at FROM room_invites WHERE room_id=? ORDER BY created_at');
    $i->execute([$id]);
    $host=$pdo->prepare("SELECT token FROM room_invites WHERE room_id=? AND email=? AND status='approved' ORDER BY id LIMIT 1");
    $host->execute([$id,strtolower($room['owner_email'])]);
    $hostToken=$host->fetchColumn()?:null;
    // Convite do próprio usuário: quem não é o dono (ex.: administrador) entra com o seu,
    // nunca com o do dono.
    $mine=$pdo->prepare("SELECT token FROM room_invites WHERE room_id=? AND LOWER(email)=LOWER(?) AND status='approved' ORDER BY id LIMIT 1");
    $mine->execute([$id,(string)$u['email']]);
    $joinToken=$mine->fetchColumn()?:((int)$room['owner_user_id']===(int)$u['id']?$hostToken:null);
    // Programa de mesa: endereço do bcastd para falar o protocolo direto (TAIBroadcastClient).
    require_once __DIR__.'/../../lib/broadcast.php';
    $bc=broadcast_config($config);
    $baseUrl=(string)($config['app']['base_url']??'');
    $origin=preg_match('#^(https?://[^/]+)#i',$baseUrl,$mm)?strtolower($mm[1]):'';
    $broadcast=['enabled'=>broadcast_active($config),'url'=>$bc['public_url'],'origin'=>$origin];
    api_json(['ok'=>true,'room'=>$room,'participants'=>$i->fetchAll(),'host_join_token'=>$hostToken,'join_token'=>$joinToken,'broadcast'=>$broadcast]);
}

$in=api_input();
$action=(string)($in['action']??'update');

if($action==='open'){
    if($room['status']==='cancelled')api_json(['ok'=>false,'error'=>'room_cancelled'],409);
    $pdo->prepare("UPDATE rooms SET status='open' WHERE id=?")->execute([$id]);
    api_audit($pdo,$u,'room.open','room',$id,['source'=>'api']);
}elseif($action==='close'){
    $pdo->prepare("UPDATE rooms SET status='closed',ends_at=NOW() WHERE id=?")->execute([$id]);
    $pdo->prepare('DELETE FROM room_presence WHERE room_id=?')->execute([$id]);
    api_audit($pdo,$u,'room.close','room',$id,['source'=>'api']);
}elseif($action==='cancel'){
    $pdo->prepare("UPDATE rooms SET status='cancelled',ends_at=NOW() WHERE id=?")->execute([$id]);
    $pdo->prepare('DELETE FROM room_presence WHERE room_id=?')->execute([$id]);
    api_audit($pdo,$u,'room.cancel','room',$id,['source'=>'api']);
}elseif($action==='delete'){
    $pdo->prepare('DELETE FROM rooms WHERE id=?')->execute([$id]);
    api_audit($pdo,$u,'room.delete','room',$id,['source'=>'api']);
}elseif($action==='update'){
    $name=trim((string)($in['name']??$room['name']));
    $description=(string)($in['description']??$room['description']);
    $starts=array_key_exists('starts_at',$in)?($in['starts_at']?:null):$room['starts_at'];
    if($name==='')api_json(['ok'=>false,'error'=>'name_required'],422);
    $pdo->prepare('UPDATE rooms SET name=?,description=?,starts_at=? WHERE id=?')->execute([$name,$description,$starts,$id]);
    api_audit($pdo,$u,'room.edit','room',$id,['name'=>$name,'starts_at'=>$starts,'source'=>'api']);
}else{
    api_json(['ok'=>false,'error'=>'unknown_action'],400);
}
api_json(['ok'=>true]);
