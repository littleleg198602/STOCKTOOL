<?php
declare(strict_types=1);
// STONIO private studio; deployed under /test/. No secrets in webroot.
header('Cache-Control: no-store, private');
header('X-Robots-Tag: noindex, nofollow, noarchive');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');
header('X-Frame-Options: DENY');
header("Content-Security-Policy: default-src 'self'; script-src 'none'; style-src 'self'; img-src 'self'; form-action 'self'; frame-ancestors 'none'; base-uri 'none'");
function reply(int $status,array $body): never { http_response_code($status);header('Content-Type: application/json; charset=utf-8');echo json_encode($body,JSON_UNESCAPED_UNICODE|JSON_INVALID_UTF8_SUBSTITUTE);exit; }
function esc(mixed $v): string {return htmlspecialchars((string)$v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');}
function utc(): string {return gmdate('c');}
if (($_SERVER['HTTPS']??'') !== 'on' && ($_SERVER['HTTPS']??'') !== '1') {http_response_code(403);exit('Vyžadováno HTTPS.');}
$private=dirname(__DIR__,3).'/stocktool-private/stonio';
$configPath=$private.'/config.php';
if (!is_file($configPath)) {http_response_code(503);exit('Studio zatím není nakonfigurováno.');}
$c=require $configPath;
if (!is_array($c)||empty($c['password_hash'])||!is_string($c['worker_token']??null)||strlen($c['worker_token'])<48) {http_response_code(503);exit('Neplatná konfigurace.');}
$dir=$private.'/sessions';
if (!is_dir($dir)&&!mkdir($dir,0700,true)&&!is_dir($dir)) {http_response_code(503);exit;}
$pilot=json_decode(file_get_contents(__DIR__.'/pilot.json'),true,512,JSON_THROW_ON_ERROR);
$items=array_column($pilot,null,'id');
function state(callable $fn): mixed {
 global $private,$items;
 $f=fopen($private.'/state.lock','c+');if(!$f||!flock($f,LOCK_EX))reply(503,['error'=>'storage']);
 try {
  $p=$private.'/state.json';
  $s=is_file($p)?json_decode(file_get_contents($p),true,512,JSON_THROW_ON_ERROR):['jobs'=>[],'worker_seen'=>null,'attempts'=>[]];
  $out=$fn($s);
  $tmp=tempnam($private,'state-');if($tmp===false)throw new RuntimeException('storage');
  if(file_put_contents($tmp,json_encode($s,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR))===false||!rename($tmp,$p)){@unlink($tmp);throw new RuntimeException('storage');}
  return $out;
 }finally{flock($f,LOCK_UN);fclose($f);}
}
function csrf(): void {if(!hash_equals($_SESSION['csrf']??'invalid', (string)($_POST['csrf']??'')))reply(403,['error'=>'csrf']);}
function input_json(): array {
 if((int)($_SERVER['CONTENT_LENGTH']??0)>12000000)reply(413,['error'=>'too_large']);
 $raw=file_get_contents('php://input',false,null,0,12000001);if(strlen($raw)>12000000)reply(413,['error'=>'too_large']);
 $v=json_decode($raw,true);if(!is_array($v))reply(400,['error'=>'json']);return $v;
}
if(isset($_GET['worker'])){
 if(($_SERVER['REQUEST_METHOD']??'')!=='POST')reply(405,['error'=>'method']);
 if(!hash_equals($c['worker_token'],(string)($_SERVER['HTTP_X_STONIO_TOKEN']??'')))reply(401,['error'=>'auth']);
 $in=input_json();$action=$in['action']??'';
 if($action==='claim'){
  $result=state(function(&$s)use($items){$s['worker_seen']=utc();foreach($s['jobs'] as $id=>&$j){if($j['status']==='queued'){$j['status']='running';$j['started']=utc();$j['lease']=bin2hex(random_bytes(24));return ['job'=>['id'=>$id,'item'=>$items[$j['castle']],'images'=>$j['images'],'lease'=>$j['lease']]];}}return ['job'=>null];});
  reply(200,$result);
 }
 if($action==='finish'){
  $id=(string)($in['id']??'');$lease=(string)($in['lease']??'');
  $ok=state(function(&$s)use($id,$lease,$in,$private){$s['worker_seen']=utc();$j=&$s['jobs'][$id];if(!is_array($j)||($j['status']??'')!=='running'||!hash_equals($j['lease'],$lease))return false;
   $record=$in['record']??null;$error=$in['error']??null;
   if(is_array($record)&&($record['id']??'')===$j['castle']){
    $j['record']=$record;$j['status']=($record['status']??'')==='ai_reviewed'?'review':'needs_review';
    foreach(['stone','engraving'] as $asset){if(!isset($in[$asset]))continue;$bytes=base64_decode((string)$in[$asset],true);if($bytes===false||strlen($bytes)>4000000||!str_starts_with($bytes,"\x89PNG\r\n\x1a\n"))continue;$file=$private.'/'.$id.'-'.$asset.'.png';if(file_put_contents($file,$bytes)!==false)$j['assets'][$asset]=true;}
   }else{$j['status']='error';$j['error']=substr((string)($error??'Invalid result'),0,200);}
   $j['finished']=utc();unset($j['lease']);return true;});
  reply($ok?200:409,['ok'=>$ok]);
 }
 reply(400,['error'=>'action']);
}
ini_set('session.use_strict_mode','1');ini_set('session.use_only_cookies','1');ini_set('session.gc_maxlifetime','28800');
session_save_path($dir);session_name('STONIO_STUDIO');
session_set_cookie_params(['lifetime'=>0,'path'=>rtrim(dirname($_SERVER['SCRIPT_NAME']),'/').'/','secure'=>true,'httponly'=>true,'samesite'=>'Strict']);
session_start();
$_SESSION['csrf']??=bin2hex(random_bytes(32));
$authorized=($_SESSION['authorized']??false)===true&&($_SESSION['until']??0)>time()&&hash_equals(hash('sha256',$c['password_hash']),$_SESSION['config_hash']??'');
$action=$_POST['action']??'';$message='';
if(($_SERVER['REQUEST_METHOD']??'')==='POST'){
 csrf();
 if($action==='login'){
  $ip=hash('sha256',($_SERVER['REMOTE_ADDR']??'unknown'));
  $allowed=state(function(&$s)use($ip){$now=time();foreach($s['attempts'] as $k=>$a){if($a['until']<$now)unset($s['attempts'][$k]);}$a=$s['attempts'][$ip]??['count'=>0,'until'=>$now+900];if($a['count']>=5)return false;$a['count']++;$s['attempts'][$ip]=$a;return true;});
  if($allowed&&password_verify((string)($_POST['password']??''),$c['password_hash'])){
   session_regenerate_id(true);$_SESSION=['authorized'=>true,'until'=>time()+28800,'config_hash'=>hash('sha256',$c['password_hash']),'csrf'=>bin2hex(random_bytes(32))];header('Location: ./',true,303);exit;
  }
  $message='Přihlášení se nezdařilo. Po pěti pokusech vyčkej 15 minut.';
 }elseif($authorized){
  if($action==='logout'){$_SESSION=[];session_destroy();header('Location: ./',true,303);exit;}
  if($action==='queue'){
   $id=(string)($_POST['castle']??'');if(!isset($items[$id]))reply(422,['error'=>'castle']);
   state(function(&$s)use($id){foreach($s['jobs'] as $j){if($j['castle']===$id&&in_array($j['status'],['queued','running'],true))return;}$s['jobs'][bin2hex(random_bytes(12))]=['castle'=>$id,'status'=>'queued','images'=>isset($_POST['images']),'created'=>utc()];});
  }elseif(in_array($action,['approve','reject','abandon'],true)){
   $id=(string)($_POST['job']??'');state(function(&$s)use($id,$action){if(!isset($s['jobs'][$id]))return;$j=&$s['jobs'][$id];if($action==='approve'&&$j['status']==='review'){$j['status']='approved';$j['record']['human_reviewed']=true;}elseif($action==='reject'&&in_array($j['status'],['review','needs_review'],true)){$j['status']='rejected';}elseif($action==='abandon'&&in_array($j['status'],['queued','running'],true)){$j['status']='cancelled';unset($j['lease']);}});
  }
  header('Location: ./',true,303);exit;
 }else reply(401,['error'=>'auth']);
}
if(isset($_GET['asset'])){
 if(!$authorized)reply(401,['error'=>'auth']);
 $id=(string)($_GET['job']??'');$asset=(string)$_GET['asset'];
 if(!preg_match('/^[a-f0-9]{24}$/D',$id)||!in_array($asset,['stone','engraving'],true))reply(404,['error'=>'asset']);
 $p=$private.'/'.$id.'-'.$asset.'.png';if(!is_file($p))reply(404,['error'=>'asset']);header('Content-Type: image/png');readfile($p);exit;
}
if($authorized&&isset($_GET['export'])){
 $records=state(function(&$s){$r=[];foreach($s['jobs'] as $j)if($j['status']==='approved')$r[$j['castle']]=$j['record'];return array_values($r);});
 header('Content-Type: application/json; charset=utf-8');header('Content-Disposition: attachment; filename="stonio-approved.json"');echo json_encode($records,JSON_UNESCAPED_UNICODE|JSON_PRETTY_PRINT);exit;
}
require_once __DIR__.'/card-preview.php';
$csrf=esc($_SESSION['csrf']);
function formstart(string $action): string {global $csrf;return '<form method="post"><input type="hidden" name="csrf" value="'.$csrf.'"><input type="hidden" name="action" value="'.esc($action).'">';}
?>
<!doctype html><html lang="cs"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><meta name="robots" content="noindex,nofollow"><title>STONIO | Agent Studio</title><link rel="stylesheet" href="studio.css"><link rel="stylesheet" href="cards.css?v=2"></head><body>
<main><header><span>STONIO / PRIVATE WORKSPACE</span><h1>Agent Studio</h1><p>Hrady České republiky · tvorba sběratelských kamenů</p></header>
<?php if(!$authorized): ?><section class="login"><h2>Přihlášení</h2><p><?=esc($message)?></p><?=formstart('login')?><label>Heslo STONIO<input type="password" name="password" autocomplete="current-password" required></label><button>Přihlásit se</button></form></section>
<?php else:
$s=state(fn(&$s)=>$s);$jobs=array_reverse($s['jobs'],true);$counts=array_count_values(array_column($jobs,'status'));$online=$s['worker_seen']&&strtotime($s['worker_seen'])>time()-120;
?>
<nav><a href="./">Obnovit stav</a><a href="?export=1">Export schválených dat</a><?=formstart('logout')?><button>Odhlásit</button></form></nav>
<div class="metrics"><?php foreach(['Kandidáti'=>count($pilot),'Ve frontě'=>$counts['queued']??0,'Běží'=>$counts['running']??0,'Ke kontrole'=>($counts['review']??0)+($counts['needs_review']??0),'Schváleno'=>$counts['approved']??0] as $k=>$v):?><div><small><?=esc($k)?></small><strong><?=$v?></strong></div><?php endforeach;?></div>
<section><h2>Server agentů</h2><p><?= $online?'● Server se nedávno ozval':'○ Bez nedávného kontaktu'?> · poslední kontakt: <?=esc($s['worker_seen']??'nikdy')?></p><p>Research → Historian → Quality → Art Director → Cards → Database. Jednotlivé kroky a ceny API zatím nejsou sledovány živě.</p></section>
<section><h2>Nová úloha</h2><?=formstart('queue')?><label>Hrad<select name="castle"><?php foreach($pilot as $i):?><option value="<?=esc($i['id'])?>"><?=esc($i['name'])?></option><?php endforeach;?></select></label><label class="check"><input type="checkbox" name="images" value="1"> Včetně grafiky (placené API)</label><button>Zařadit do fronty</button></form><small>Spuštění proběhne po připojení workeru. Zrušení běžící úlohy neukončuje již zahájené volání API.</small></section>
<section><h2>Úlohy a kontrola</h2><?php if(!$jobs):?><p>Zatím žádná úloha.</p><?php endif; foreach($jobs as $id=>$j):?><article><h3><?=esc($items[$j['castle']]['name']??$j['castle'])?> <small><?=esc($j['status'])?></small></h3><p><?=esc($j['created'])?> · <?= $j['images']?'text + grafika':'pouze text'?></p>
<?php if(isset($j['record'])):$r=$j['record'];stonio_preview($r,$j,(string)$id);?><div class="gallery"><?php foreach(['stone','engraving'] as $asset):if(!empty($j['assets'][$asset])):?><figure><img alt="<?=esc($asset)?>" src="?job=<?=esc($id)?>&amp;asset=<?=esc($asset)?>"><figcaption><?= $asset==='stone'?'Kámen':'Koncept gravírování'?></figcaption></figure><?php endif;endforeach;?></div><h4><?=esc($r['subtitle']??'')?></h4><?php foreach(['history','story','highlights'] as $field):?><p><b><?=esc($r[$field]['heading']??'')?></b> <?=esc($r[$field]['text']??'')?></p><?php endforeach;?><p><?=esc($r['trivia']??'')?></p><p><?=esc($r['latitude']??'')?>, <?=esc($r['longitude']??'')?></p><details><summary>Úplný záznam a zdroje</summary><pre><?=esc(json_encode($r,JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE))?></pre></details><?php endif;?>
<?php if(isset($j['error'])):?><p><?=esc($j['error'])?></p><?php endif;?>
<div class="actions"><?php foreach(['approve'=>'Schválit data','reject'=>'Vrátit k opravě','abandon'=>'Zrušit úlohu'] as $a=>$label):if(($a==='approve'&&$j['status']==='review')||($a==='reject'&&in_array($j['status'],['review','needs_review'],true))||($a==='abandon'&&in_array($j['status'],['queued','running'],true))):?><?=formstart($a)?><input type="hidden" name="job" value="<?=esc($id)?>"><button><?=esc($label)?></button></form><?php endif;endforeach;?></div></article><?php endforeach;?></section>
<?php endif;?></main></body></html>