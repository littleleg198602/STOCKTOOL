<?php
declare(strict_types=1);
/**
 * Authenticated StockTool Equity MT5 sync request queue (single job).
 * FORPSI CANNOT read local MT5: the native MT5 bridge or Windows agent polls this queue and uploads
 * real completed candles through the pre-existing authenticated ingest API.
 * No shell commands, API keys, personal data or paths enter the queue.
 */
require __DIR__.'/common.php';
$method=(string)($_SERVER['REQUEST_METHOD']??'GET');
if(!in_array($method,['GET','POST'],true)){
    header('Allow: GET, POST');
    respond(405,['ok'=>false,'error'=>'method_not_allowed']);
}
$cfg=setup(true);
$key=(string)($_SERVER['HTTP_X_STOCKTOOL_KEY']??'');
$worker=($key!==''&&hash_equals(private_key(),$key));
$native=($_GET['client']??'')==='mt5';
$textProtocol=($_GET['format']??'')==='mt5';
if($textProtocol&&!$worker)respond(403,['ok'=>false,'error'=>'worker_key_required']);
$data=null;
if($method==='POST'){
    if((int)($_SERVER['CONTENT_LENGTH']??0)>2048)
        respond(413,['ok'=>false,'error'=>'body_too_large']);
    $raw=file_get_contents('php://input');
    $data=json_decode(is_string($raw)?$raw:'',true);
    if(!is_array($data)||!is_string($data['action']??null))
        respond(422,['ok'=>false,'error'=>'invalid_request']);
}
$action=$method==='POST'?(string)$data['action']:(
    (($_GET['worker']??'')==='poll')?'poll':'status'
);
if(!in_array($action,['status','request','poll','heartbeat','finish'],true))
    respond(422,['ok'=>false,'error'=>'invalid_action']);
if(in_array($action,['poll','heartbeat','finish'],true)&&!$worker)
    respond(403,['ok'=>false,'error'=>'worker_key_required']);
if($action==='request'){
    // Browser must be authenticated via Secure/HttpOnly session cookie,
    // not merely be a third-party page able to submit a cross-site POST.
    $origin=(string)($_SERVER['HTTP_ORIGIN']??'');
    $host=strtolower((string)preg_replace('/:\d+$/','',(string)($_SERVER['HTTP_HOST']??'')));
    $originHost=strtolower((string)(parse_url($origin,PHP_URL_HOST)??''));
    $fetchSite=strtolower((string)($_SERVER['HTTP_SEC_FETCH_SITE']??''));
    $contentType=strtolower((string)($_SERVER['CONTENT_TYPE']??''));
    if($origin===''||!str_starts_with($origin,'https://')||
       $originHost!==$host||!in_array($fetchSite,['','same-origin'],true)||
       !str_starts_with($contentType,'application/json')||
       !valid_stocktool_session())
        respond(403,['ok'=>false,'error'=>'browser_origin_or_session_required']);
}
$path=private_dir().DIRECTORY_SEPARATOR.'equity-sync-control.json';
$fp=@fopen($path,'c+');
if(!$fp||!@flock($fp,LOCK_EX))respond(503,['ok'=>false,'error'=>'sync_control_unavailable']);
rewind($fp);
$raw=stream_get_contents($fp);
$state=($raw&&is_string($raw))?json_decode($raw,true):null;
if(!is_array($state))$state=[
    'job'=>null,'last_seen'=>0,'last_result'=>'','last_finished_at'=>0,
    'last_request_at'=>0
];
$now=time();
$job=$state['job']??null;
if(is_array($job)){
    $age=$now-(int)($job['created_at']??$now);
    if(($job['state']??'')==='queued'&&$age>7200){
        $job['state']='expired';$job['finished_at']=$now;
        $job['message']='Požadavek vypršel: propojení s MT5 nebylo dostupné.';
        $state['job']=$job;
    }
    if(($job['state']??'')==='running'&&$now-(int)($job['last_progress_at']??$job['started_at']??$now)>7200){
        $job['state']='failed';$job['finished_at']=$now;
        $job['message']='Synchronizátor přestal odpovídat. Zkontroluj PC.';
        $state['job']=$job;
    }
}
$error=null;$http=200;$claimed=false;
switch($action){
case 'request':
    $previous=$state['job']??null;
    if(is_array($previous)&&in_array(($previous['state']??''),['queued','running'],true)){
        $http=202;break; // idempotent while a job is pending
    }
    if($now-(int)($state['last_request_at']??0)<30){
        $http=429;$error='rate_limited';break;
    }
    $state['last_request_at']=$now;
    $state['job']=[
        'id'=>bin2hex(random_bytes(16)),'state'=>'queued',
        'created_at'=>$now,'started_at'=>null,'finished_at'=>null,
        'last_progress_at'=>null,'progress'=>0,'total'=>0,
        'message'=>'Čekám na připojení běžícího MT5.'
    ];
    $http=202;break;
case 'poll':
    $state['last_seen']=$now;
    $state['worker_kind']=$native?'mt5':'python';
    $previous=$state['job']??null;
    if(is_array($previous)&&($previous['state']??'')==='queued'){
        $claimed=true;
        $previous['state']='running';$previous['started_at']=$now;
        $previous['last_progress_at']=$now;
        $previous['message']=$native?'MT5 převzal požadavek z webu.':'Přenos dat převzal požadavek.';
        $state['job']=$previous;
    }elseif($native&&is_array($previous)&&($previous['state']??'')==='running'){
        // Only resume the job ID saved by this native bridge before its restart.
        $resume=(string)($_GET['resume']??'');
        if(preg_match('/^[a-f0-9]{32}$/D',$resume)&&hash_equals((string)$previous['id'],$resume)){
            $claimed=true;
            $previous['last_progress_at']=$now;
            $state['job']=$previous;
        }
    }
    break;
case 'heartbeat':
    $state['last_seen']=$now;
    if($native)$state['worker_kind']='mt5';
    $id=(string)($data['id']??'');
    $previous=$state['job']??null;
    if($native&&(!preg_match('/^[a-f0-9]{32}$/D',$id)||!is_array($previous)||
       !hash_equals((string)($previous['id']??''),$id)||($previous['state']??'')!=='running')){
        $http=409;$error='job_not_running';break;
    }
    if($id!==''&&is_array($previous)&&hash_equals((string)$previous['id'],$id)&&
       ($previous['state']??'')==='running'){
        $previous['last_progress_at']=$now;
        $previous['progress']=max(0,min(100000,(int)($data['progress']??0)));
        $previous['total']=max(0,min(100000,(int)($data['total']??0)));
        $state['job']=$previous;
    }
    break;
case 'finish':
    $state['last_seen']=$now;
    $id=(string)($data['id']??'');
    $previous=$state['job']??null;
    if(!preg_match('/^[a-f0-9]{32}$/D',$id)||
       !is_array($previous)||!hash_equals((string)$previous['id'],$id)||
       ($previous['state']??'')!=='running'){
        $http=409;$error='job_not_running';break;
    }
    $success=($data['success']??null)===true;
    $previous['state']=$success?'completed':'failed';
    $previous['finished_at']=$now;
    $message=trim((string)($data['message']??''));
    $previous['message']=substr($message!==''?$message:($success?'Synchronizováno.':'Přenos skončil chybou.'),0,180);
    $state['job']=$previous;
    $state['last_result']=$previous['state'];
    $state['last_finished_at']=$now;
    break;
}
rewind($fp);
$serialized=json_encode($state,JSON_UNESCAPED_UNICODE|JSON_INVALID_UTF8_SUBSTITUTE);
if(!is_string($serialized)||!ftruncate($fp,0)||
   fwrite($fp,$serialized)!==strlen($serialized)||!fflush($fp)){
    flock($fp,LOCK_UN);fclose($fp);
    respond(503,['ok'=>false,'error'=>'sync_state_write_failed']);
}
flock($fp,LOCK_UN);fclose($fp);
if($error!==null)respond($http,['ok'=>false,'error'=>$error]);
$job=$state['job']??null;
$response=[
    'ok'=>true,'status'=>$job['state']??'idle',
    'job'=>$job,'worker_online'=>$now-(int)($state['last_seen']??0)<=120,
    'worker_last_seen'=>(int)($state['last_seen']??0),
    'worker_kind'=>$state['worker_kind']??'unknown',
    'claimed'=>$claimed,
    'server_time'=>$now
];
if($textProtocol){
    header('Content-Type: text/plain; charset=utf-8');
    http_response_code($http);
    echo "STOCKTOOL_CONTROL_V1\nJOB=".($claimed?(string)$job['id']:'')."\n";
    exit;
}
respond($http,$response);
