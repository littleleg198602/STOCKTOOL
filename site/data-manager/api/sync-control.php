<?php
declare(strict_types=1);
/**
 * Authenticated StockTool Equity MT5 sync request queue (single job).
 * FORPSI CANNOT read local MT5: a Windows agent polls this queue and uploads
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
// The experimental MQL5-only protocol was retired. A leftover EA from that
// version must not claim a browser job which only the Windows Python agent can
// complete. The Python bridge does not send client=mt5.
if (($_GET['client'] ?? '') === 'mt5' || ($_GET['format'] ?? '') === 'mt5') {
    respond(410, ['ok'=>false,'error'=>'native_mt5_bridge_retired_use_python_agent']);
}
$key=(string)($_SERVER['HTTP_X_STOCKTOOL_KEY']??'');
$worker=($key!==''&&hash_equals(private_key(),$key));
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
if(!in_array($action,['status','request','poll','heartbeat','finish','cycle-start','cycle-heartbeat','cycle-finish'],true))
    respond(422,['ok'=>false,'error'=>'invalid_action']);
if(in_array($action,['poll','heartbeat','finish','cycle-start','cycle-heartbeat','cycle-finish'],true)&&!$worker)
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
    'last_request_at'=>0,'cycle'=>null
];
$now=time();
$job=$state['job']??null;
if(is_array($job)){
    $age=$now-(int)($job['created_at']??$now);
    if(($job['state']??'')==='queued'&&$age>7200){
        $job['state']='expired';$job['finished_at']=$now;
        $job['message']='Požadavek vypršel: synchronizátor nebyl dostupný.';
        $state['job']=$job;
    }
    if(($job['state']??'')==='running'&&$now-(int)($job['last_progress_at']??$job['started_at']??$now)>7200){
        $job['state']='failed';$job['finished_at']=$now;
        $job['message']='Synchronizátor přestal odpovídat. Zkontroluj PC.';
        $state['job']=$job;
    }
}
// An active cycle is a verified PC worker run, not merely an API login.
// If its progress heartbeat disappears, mark it failed before accepting new work.
$cycle=$state['cycle']??null;
if(is_array($cycle)&&($cycle['state']??'')==='running'&&
   $now-(int)($cycle['last_progress_at']??$cycle['started_at']??$now)>600){
    $cycle['state']='failed';
    $cycle['finished_at']=$now;
    $cycle['message']='Automatická synchronizace přestala odpovídat.';
    $state['cycle']=$cycle;
    $job=$state['job']??null;
    if(is_array($job)&&($job['state']??'')==='running'&&
       ($job['linked_cycle']??'')===($cycle['id']??'')){
        $job['state']='failed';$job['finished_at']=$now;
        $job['message']='Automatický přenos přestal odpovídat. Zkontroluj PC.';
        $state['job']=$job;
        $state['last_result']='failed';$state['last_finished_at']=$now;
    }
}
$cycle=$state['cycle']??null;
$cycleActive=is_array($cycle)&&($cycle['state']??'')==='running';
$attachToCycle=static function(array &$job,array $cycle,int $when): void {
    $job['state']='running';
    $job['linked_cycle']=$cycle['id'];
    $job['started_at']=(int)$cycle['started_at'];
    $job['last_progress_at']=$when;
    $job['progress']=(int)($cycle['progress']??0);
    $job['total']=(int)($cycle['total']??0);
    $job['message']='Připojeno k již běžící automatické synchronizaci MT5.';
};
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
        'message'=>'Čekám na zapnutý synchronizátor na PC.'
    ];
    if($cycleActive){
        $joined=$state['job'];
        $attachToCycle($joined,$cycle,$now);
        $state['job']=$joined;
    }
    $http=202;break;
case 'poll':
    $state['last_seen']=$now;
    $previous=$state['job']??null;
    if(is_array($previous)&&($previous['state']??'')==='queued'){
        if($cycleActive){
            $attachToCycle($previous,$cycle,$now);
            $state['job']=$previous;
        }else{
            $claimed=true;
            $previous['state']='running';$previous['started_at']=$now;
            $previous['last_progress_at']=$now;
            $previous['message']='MT5 synchronizátor převzal požadavek.';
            $state['job']=$previous;
        }
    }
    break;
case 'cycle-start':
    $state['last_seen']=$now;
    if($cycleActive){
        $http=409;$error='cycle_already_running';break;
    }
    $cycle=[
        'id'=>bin2hex(random_bytes(16)),'state'=>'running',
        'started_at'=>$now,'last_progress_at'=>$now,'finished_at'=>null,
        'progress'=>0,'total'=>0,
        'message'=>'Probíhá pravidelná synchronizace akcií z MT5.'
    ];
    $state['cycle']=$cycle;
    $cycleActive=true;
    $queued=$state['job']??null;
    if(is_array($queued)&&($queued['state']??'')==='queued'){
        $attachToCycle($queued,$cycle,$now);
        $state['job']=$queued;
    }
    break;
case 'cycle-heartbeat':
    $state['last_seen']=$now;
    $id=(string)($data['id']??'');
    if(!$cycleActive||!preg_match('/^[a-f0-9]{32}$/D',$id)||
       !hash_equals((string)$cycle['id'],$id)){
        $http=409;$error='cycle_not_running';break;
    }
    $cycle['last_progress_at']=$now;
    $cycle['progress']=max(0,min(100000,(int)($data['progress']??0)));
    $cycle['total']=max(0,min(100000,(int)($data['total']??0)));
    $state['cycle']=$cycle;
    $linked=$state['job']??null;
    if(is_array($linked)&&($linked['state']??'')==='running'&&
       ($linked['linked_cycle']??'')===$cycle['id']){
        $linked['last_progress_at']=$now;
        $linked['progress']=$cycle['progress'];
        $linked['total']=$cycle['total'];
        $state['job']=$linked;
    }
    break;
case 'cycle-finish':
    $state['last_seen']=$now;
    $id=(string)($data['id']??'');
    if(!$cycleActive||!preg_match('/^[a-f0-9]{32}$/D',$id)||
       !hash_equals((string)$cycle['id'],$id)){
        $http=409;$error='cycle_not_running';break;
    }
    $success=($data['success']??null)===true;
    $cycle['state']=$success?'completed':'failed';
    $cycle['finished_at']=$now;
    $cycle['last_progress_at']=$now;
    $cycle['message']=$success?'Automatická synchronizace byla dokončena.':
       'Automatická synchronizace skončila chybou.';
    $state['cycle']=$cycle;
    $linked=$state['job']??null;
    if(is_array($linked)&&($linked['state']??'')==='running'&&
       ($linked['linked_cycle']??'')===$cycle['id']){
        $linked['state']=$cycle['state'];
        $linked['finished_at']=$now;
        $linked['last_progress_at']=$now;
        $linked['progress']=$cycle['progress'];
        $linked['total']=$cycle['total'];
        $linked['message']=$success?
          'Aktuální přenos MT5 dokončen. Nebylo nutné spouštět druhý cyklus.':
          'Automatická synchronizace selhala. Zkontroluj log PC.';
        $state['job']=$linked;
        $state['last_result']=$linked['state'];
        $state['last_finished_at']=$now;
    }
    break;
case 'heartbeat':
    $state['last_seen']=$now;
    $id=(string)($data['id']??'');
    $previous=$state['job']??null;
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
       ($previous['state']??'')!=='running'||isset($previous['linked_cycle'])){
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
    'job'=>$job,'cycle'=>$state['cycle']??null,
    'worker_online'=>$now-(int)($state['last_seen']??0)<=120,
    'worker_last_seen'=>(int)($state['last_seen']??0),
    'claimed'=>$claimed,
    'server_time'=>$now
];
respond($http,$response);
