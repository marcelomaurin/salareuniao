<?php
/*
 * Número de teste (API v1, autenticação Bearer).
 *
 *   GET  /api/v1/test_call.php              -> dados do número de teste
 *   POST /api/v1/test_call.php {"number":"*0000"}
 *                                           -> "disca" o número; devolve a chamada simulada
 *   POST /api/v1/test_call.php {"message":"olá"}
 *                                           -> chat eco com o usuário de teste: {"reply":"Eco: olá"}
 *
 * A mídia não passa pelo servidor: o cliente toca call.video_url (ou gera sinal
 * sintético quando source = "synthetic") como se fosse um participante remoto.
 */
require __DIR__.'/_bootstrap.php';
require __DIR__.'/../../lib/test_call.php';
api_require_method('GET','POST');
$u=api_user($pdo);

$settings=test_call_settings($config);
if(!$settings['enabled'])api_json(['ok'=>false,'error'=>'test_call_disabled'],404);
$desc=test_call_descriptor($config,test_call_public_base($config));

if($_SERVER['REQUEST_METHOD']==='GET'){
    api_json(['ok'=>true,'test_number'=>$desc]);
}

$in=api_input();

// Chat eco direto (sem sala): {"message":"olá"} -> {"reply":"Eco: olá"}
if(array_key_exists('message',$in)){
    $msg=trim((string)$in['message']);
    if($msg==='')api_json(['ok'=>false,'error'=>'empty_message'],422);
    if(mb_strlen($msg)>2000)api_json(['ok'=>false,'error'=>'message_too_long'],422);
    $prefix=$settings['echo_prefixes'][0]??'@teste';
    $reply=test_call_echo_reply($config,$prefix.' '.$msg);
    if($reply===null)api_json(['ok'=>false,'error'=>'chat_echo_disabled'],404);
    api_json(['ok'=>true,'from'=>['participant_key'=>$desc['participant_key'],'display_name'=>$desc['display_name'],'number'=>$desc['number']],
        'message'=>$msg,'reply'=>$reply,'created_at'=>gmdate('c')]);
}

$number=test_call_normalize_number((string)($in['number']??''));
if($number==='')api_json(['ok'=>false,'error'=>'number_required'],422);
if($number!==test_call_normalize_number($desc['number']))api_json(['ok'=>false,'error'=>'number_not_found'],404);

$callId=bin2hex(random_bytes(8));
api_audit($pdo,$u,'test_call.dial','test_call',$callId,['number'=>$number,'source'=>'api']);
api_json(['ok'=>true,'call'=>$desc+[
    'call_id'=>$callId,
    'state'=>'ringing',
    'started_at'=>gmdate('c'),
]]);
