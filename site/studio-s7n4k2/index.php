<?php
declare(strict_types=1);
// STONIO private studio; deployed under /test/. No secrets in webroot.
header('Cache-Control: no-store, private');
header('X-Robots-Tag: noindex, nofollow, noarchive');
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');
header('X-Frame-Options: DENY');
$scriptNonce = base64_encode(random_bytes(18));
header("Content-Security-Policy: default-src 'self'; script-src 'nonce-{$scriptNonce}'; connect-src 'self'; style-src 'self'; img-src 'self'; form-action 'self'; frame-ancestors 'none'; base-uri 'none'");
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
require_once __DIR__.'/studio-state.php';

function state(callable $fn, bool $write = true): mixed {
    global $private;
    $lock = fopen($private.'/state.lock', 'c+');
    if (!$lock || !flock($lock, $write ? LOCK_EX : LOCK_SH)) {
        reply(503, ['error' => 'storage']);
    }
    try {
        $path = $private.'/state.json';
        $s = is_file($path) ? json_decode(file_get_contents($path), true, 512, JSON_THROW_ON_ERROR)
            : ['jobs' => [], 'worker_seen' => null, 'attempts' => []];
        $out = $fn($s);
        if ($write) {
            studio_atomic($path, json_encode($s, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
        }
        return $out;
    } catch (RuntimeException | JsonException $error) {
        reply(503, ['error' => 'storage']);
    } finally {
        flock($lock, LOCK_UN);
        fclose($lock);
    }
}
function csrf(): void {if(!hash_equals($_SESSION['csrf']??'invalid', (string)($_POST['csrf']??'')))reply(403,['error'=>'csrf']);}
function input_json(): array {
 if((int)($_SERVER['CONTENT_LENGTH']??0)>12000000)reply(413,['error'=>'too_large']);
 $raw=file_get_contents('php://input',false,null,0,12000001);if(strlen($raw)>12000000)reply(413,['error'=>'too_large']);
 $v=json_decode($raw,true);if(!is_array($v))reply(400,['error'=>'json']);return $v;
}
if (isset($_GET['worker'])) {
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') reply(405, ['error' => 'method']);
    if (!hash_equals($c['worker_token'], (string)($_SERVER['HTTP_X_STONIO_TOKEN'] ?? ''))) {
        reply(401, ['error' => 'auth']);
    }
    $in = input_json();
    [$code, $body] = state(fn(array &$s) => studio_worker($s, $in, $items, $private, time()));
    reply($code, $body);
}
ini_set('session.use_strict_mode','1');ini_set('session.use_only_cookies','1');ini_set('session.gc_maxlifetime','28800');
session_save_path($dir);session_name('STONIO_STUDIO');
session_set_cookie_params(['lifetime'=>0,'path'=>rtrim(dirname($_SERVER['SCRIPT_NAME']),'/').'/','secure'=>true,'httponly'=>true,'samesite'=>'Strict']);
session_start();
$_SESSION['csrf']??=bin2hex(random_bytes(32));
$authorized=($_SESSION['authorized']??false)===true&&($_SESSION['until']??0)>time()&&hash_equals(hash('sha256',$c['password_hash']),$_SESSION['config_hash']??'');
$page = max(1, min(100000, (int)($_GET['page'] ?? 1)));
$pageSize = 24;
$action=$_POST['action']??'';$message=$_SESSION['flash']??'';
unset($_SESSION['flash']);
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
  if ($action === 'queue' || $action === 'retry') {
      $mode = (string)($_POST['mode'] ?? 'resume');
      $parent = (string)($_POST['job'] ?? '');
      if (!in_array($mode, STONIO_MODES, true)) reply(422, ['error' => 'mode']);
      $queued = state(function (array &$s) use ($action, $mode, $parent, $items) {
          $old = $action === 'retry' ? ($s['jobs'][$parent] ?? null) : null;
          if ($action === 'retry' && !$old) return false;
          $castle = $old['castle'] ?? (string)($_POST['castle'] ?? '');
          if (!isset($items[$castle])) return false;
          $images = in_array($mode, ['resume', 'repair'], true) && isset($_POST['images']);
          return studio_queue($s, $castle, $mode, $images, $old ? $parent : null, time());
      });
      $_SESSION['flash'] = $queued ? 'Úloha byla zařazena.' : 'Pro tento hrad už běží nebo čeká úloha.';
  } elseif (in_array($action, ['approve', 'approve_art', 'approve_production', 'reject', 'abandon'], true)) {
      $id = (string)($_POST['job'] ?? '');
      $changed = state(function (array &$s) use ($id, $action, $private) {
          if (!isset($s['jobs'][$id])) return false;
          $job = &$s['jobs'][$id];
          if (in_array($action, ['approve', 'approve_art', 'approve_production'], true)) {
              return studio_apply_approval($job, $action, time(), $private, $id);
          }
          if ($action === 'reject') {
              return studio_return_for_repair($s, $id, time());
          }
          if ($action === 'abandon' && in_array($job['status'], ['queued', 'running'], true)) {
              $job['status'] = 'cancelled';
              $job['finished'] = utc();
              if (isset($job['lease'])) $job['cancelled_lease'] = hash('sha256', $job['lease']);
              unset($job['lease'], $job['lease_until']);
              return true;
          }
          return false;
      });
      $_SESSION['flash'] = $changed
          ? ($action === 'reject' ? 'Text byl vrácen. Navazující úloha byla zařazena do fronty.' : 'Změna byla uložena.')
          : ($action === 'reject' ? 'Pro tento hrad už běží nebo čeká úloha, nebo stav vrácení nepovoluje.' : 'Stav úlohy tuto akci nepovoluje.');
  }
  header('Location: ./',true,303);exit;
 }else reply(401,['error'=>'auth']);
}
if (isset($_GET['live'])) {
    if (!$authorized) reply(401, ['error' => 'auth']);
    session_write_close();
    reply(200, state(function (array &$s) use ($page, $pageSize) {
        $jobs = [];
        $visible = array_slice(array_reverse($s['jobs'], true), ($page - 1) * $pageSize, $pageSize, true);
        foreach ($visible as $id => $j) {
            $jobs[$id] = [
                'status' => $j['status'], 'heartbeat' => $j['heartbeat'] ?? null,
                'stale' => $j['status'] === 'running' && ($j['lease_until'] ?? 0) < time(),
                'progress' => $j['progress'] ?? [], 'usage' => $j['usage'] ?? [],
            ];
        }
        return ['jobs' => $jobs, 'worker_seen' => $s['worker_seen'], 'project_budget' => $s['project_budget'] ?? null];
    }, false));
}
if (isset($_GET['asset'])) {
    if (!$authorized) reply(401, ['error' => 'auth']);
    $id = (string)($_GET['job'] ?? '');
    $asset = (string)$_GET['asset'];
    if (!studio_key($id, 24) || !in_array($asset, STONIO_ASSETS, true)
        || !state(fn(array &$s) => !empty($s['jobs'][$id]['assets'][$asset]), false)) {
        reply(404, ['error' => 'asset']);
    }
    $path = $private.'/'.$id.'-'.$asset.'.png';
    if (!is_file($path)) reply(404, ['error' => 'asset']);
    header('Content-Type: image/png');
    readfile($path);
    exit;
}
if (isset($_GET['export'])) {
    if (!$authorized) reply(401, ['error' => 'auth']);
    $kind = $_GET['export'] === 'release' ? 'release' : 'human';
    $records = state(fn(array &$s) => studio_export($s, $kind, $private), false);
    $filename = $kind === 'release' ? 'stonio-release-ready.json' : 'stonio-approved.json';
    header('Content-Type: application/json; charset=utf-8');
    header('Content-Disposition: attachment; filename="'.$filename.'"');
    echo json_encode($records, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
    exit;
}
require_once __DIR__.'/card-preview.php';
$csrf=esc($_SESSION['csrf']);
function formstart(string $action): string {global $csrf;return '<form method="post"><input type="hidden" name="csrf" value="'.$csrf.'"><input type="hidden" name="action" value="'.esc($action).'">';}
?>
<!doctype html><html lang="cs"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><meta name="robots" content="noindex,nofollow"><title>STONIO | Agent Studio</title><link rel="stylesheet" href="studio.css"><link rel="stylesheet" href="cards.css?v=4-review-warnings"></head><body>
<main><header><span>STONIO / PRIVATE WORKSPACE</span><h1>Agent Studio</h1><p>Hrady České republiky · tvorba sběratelských kamenů</p></header>
<?php if(!$authorized): ?><section class="login"><h2>Přihlášení</h2><p><?=esc($message)?></p><?=formstart('login')?><label>Heslo STONIO<input type="password" name="password" autocomplete="current-password" required></label><button>Přihlásit se</button></form></section>
<?php else:
$s = state(fn(array &$s) => $s, false);
$jobs = array_slice(array_reverse($s['jobs'], true), ($page - 1) * $pageSize, $pageSize, true);
$pageCount = (int)ceil(count($s['jobs']) / $pageSize);
$counts = array_count_values(array_column($s['jobs'], 'status'));
$labels = ['resume'=>'Automatický průchod', 'repair'=>'Znovu ověřit výtky a vynechané údaje', 'research'=>'Rešerše', 'gps'=>'GPS agent', 'draft'=>'Historik',
           'review'=>'AI kontrola', 'art'=>'Grafické zadání', 'motif'=>'Motiv a náhledy', 'render'=>'Vykreslení z motivu'];
$states = ['queued'=>'Ve frontě', 'running'=>'Běží', 'review'=>'Po AI kontrole', 'needs_review'=>'K opravě',
           'approved'=>'Text schválen', 'error'=>'Chyba', 'rejected'=>'Vráceno', 'cancelled'=>'Zrušeno'];
?>
<script src="studio.js?v=5-codex-billing" nonce="<?=esc($scriptNonce)?>" defer></script>
<nav><a href="./">Obnovit výsledky</a><a href="?export=1">Export schváleného textu</a>
<a href="?export=release">Výrobní export</a><?=formstart('logout')?><button>Odhlásit</button></form></nav>
<?php if($message):?><p role="status"><?=esc($message)?></p><?php endif;?>
<div class="metrics"><?php foreach(['Kandidáti'=>count($pilot),'Ve frontě'=>$counts['queued']??0,
    'Běží'=>$counts['running']??0,'Ke kontrole'=>($counts['review']??0)+($counts['needs_review']??0),
    'Výrobně schváleno'=>count(studio_export($s, 'release', $private))] as $k=>$v):?>
    <div><small><?=esc($k)?></small><strong><?=$v?></strong></div><?php endforeach;?></div>
<section><h2>Server agentů</h2><p id="worker-state">Poslední kontakt: <?=esc($s['worker_seen']??'nikdy')?></p>
<p id="project-budget" role="status"></p>
<p id="poll-status" role="status"></p></section>
<section><h2>Nová úloha</h2><?=formstart('queue')?>
<label>Hrad<select name="castle"><?php foreach($pilot as $i):?>
<option value="<?=esc($i['id'])?>"><?=esc($i['name'])?></option><?php endforeach;?></select></label>
<label class="check"><input type="checkbox" name="images" value="1"> Včetně grafiky</label>
<button>Vytvořit kartu automaticky</button></form>
<p>Rešerše, GPS, sestavení textu a kontrola navazují samy. Chybějící údaje systém cíleně dohledá. Pokud je neověří, vynechá je a uvede důvod.</p>
<small>Nové placené kroky podléhají rozpočtu workeru. Zrušení zastaví další kroky po právě probíhajícím volání.</small>
</section>
<section><h2>Úlohy a kontrola</h2>
<?php if($pageCount>1):?><nav aria-label="Strany úloh">
<?php if($page>1):?><a href="?page=<?=$page-1?>">Předchozí</a><?php endif;?>
<span>Strana <?=$page?> z <?=$pageCount?></span>
<?php if($page<$pageCount):?><a href="?page=<?=$page+1?>">Další</a><?php endif;?>
</nav><?php endif;?>
<?php if(!$jobs):?><p>Zatím žádná úloha.</p><?php endif; foreach($jobs as $id=>$j):
    $r = $j['record'] ?? null;
    $active = in_array($j['status'], ['queued', 'running'], true);
    $fresh = ($r['schema_version'] ?? '') === '0.3.0';
    $hasArt = studio_art_valid($j, $private, $id);
    $human = ($r['human_reviewed'] ?? false) === true;
    $art = ($r['art_reviewed'] ?? false) === true;
    $production = ($r['engraving_production_ready'] ?? false) === true;
?>
<article id="job-<?=esc($id)?>" data-job="<?=esc($id)?>" data-status="<?=esc($j['status'])?>">
<h3><?=esc($items[$j['castle']]['name']??$j['castle'])?> <small data-job-state><?=esc($states[$j['status']]??$j['status'])?></small></h3>
<p><?=esc($j['created'])?> · <?=esc($labels[$j['mode']??'resume'])?><?=!empty($j['images'])?' · s grafikou':''?></p>
<p data-heartbeat></p><div data-progress></div><div data-usage></div>
<a data-result hidden href="?page=<?=$page?>#job-<?=esc($id)?>">Načíst dokončený výsledek</a>
<?php if(is_array($r)):?>
<div class="gates"><span>AI <?=($r['status']??'')==='ai_reviewed'?'✓':'čeká'?></span>
<span>Text <?= $human?'✓':'čeká'?></span><span>Grafika <?= $art?'✓':'čeká'?></span>
<span>Výroba <?= $production?'✓':'čeká'?></span><?php if(!$fresh):?><span>Archiv v0.2</span><?php endif;?></div>
<?php if(!empty($r['omissions'])||!empty($r['preview_issues'])):?><p>Údaje označené ⚠ vyžadují ruční kontrolu. U každého je uveden důvod.</p><?php endif;?>
<?php $work=studio_author_work($j,$private,(string)$id);
$previewRecord=$work?array_merge($r,['author_work'=>$work]):$r;
stonio_preview($previewRecord,$j,(string)$id,stonio_previous_preview($s['jobs'],$j,(string)$id,$private));?>
<div class="gallery"><?php foreach(STONIO_ASSETS as $asset):if(!empty($j['assets'][$asset])):?>
<figure><img alt="<?=esc($asset)?>" src="?job=<?=esc($id)?>&amp;asset=<?=esc($asset)?>">
<figcaption><?=$asset==='stone'?'Kámen':'Koncept gravírování'?></figcaption></figure>
<?php endif;endforeach;?></div>
<?php $ref=$r['art_brief']['reference']??null;if(is_array($ref) && str_starts_with((string)($ref['source']??''),'https://')):?>
<p>Referenční snímek: <?=esc($ref['author']??'')?> · <?=esc($ref['license']??'')?> ·
<a href="<?=esc($ref['source'])?>">Fotografie a podmínky použití</a></p><?php endif;?>
<?php if(!empty($r['review_issues'])):?><ul><?php foreach($r['review_issues'] as $issue):?>
<li><?=esc(is_array($issue)?(($issue['field']??'').' · '.($issue['reason']??'')):$issue)?></li><?php endforeach;?></ul><?php endif;?>
<?php if(is_array($work)&&!empty($work['roles'])):?>
<details><summary>Návrh a rozhovor AI · <?=esc($work['workflow_version']??'')?></summary>
<?php if(is_string($work['article']??null)&&$work['article']!==''):?>
<h4>Pracovní návrh autora</h4>
<p><?=nl2br(esc($work['article']))?></p>
<p>Stav ověření textu je uveden u výsledné karty.</p>
<?php endif;foreach($work['roles'] as $role):if(!is_array($role))continue;?>
<h4><?=($role['role']??'')==='author'?'Autor':'Kontrolor'?> · <?=esc($role['model']??'')?></h4>
<?php foreach(($role['turns']??[]) as $turn):if(!is_array($turn))continue;?>
<details><summary><?=esc($turn['at']??'')?> · <?=esc(($turn['question']??'')?:'Posouzení nebo úprava návrhu')?></summary>
<?php if(($turn['status']??'completed')!=='completed'):?><p>Odpověď zůstala nedokončená.</p><?php endif;?>
<?php if(!empty($turn['findings'])):?><p>Zadání opravy</p>
<pre><?=esc(json_encode($turn['findings'],JSON_UNESCAPED_UNICODE|JSON_PRETTY_PRINT|JSON_INVALID_UTF8_SUBSTITUTE))?></pre><?php endif;?>
<pre><?=esc($turn['answer']??'')?></pre>
<?php if(!empty($turn['sources'])):?><ul><?php foreach($turn['sources'] as $source):
if(!is_string($source)||!str_starts_with($source,'https://'))continue;?>
<li><a href="<?=esc($source)?>"><?=esc($source)?></a></li>
<?php endforeach;?></ul><?php endif;?></details>
<?php endforeach;endforeach;?></details>
<?php endif;?>
<?php if(!empty($r['source_diagnostics'])):?><details><summary>Diagnostika ověřování zdrojů</summary>
<pre><?=esc(json_encode($r['source_diagnostics'],JSON_UNESCAPED_UNICODE|JSON_PRETTY_PRINT|JSON_INVALID_UTF8_SUBSTITUTE))?></pre></details><?php endif;?>
<?php if(!empty($r['gps_diagnostics'])):?><details><summary>Zdroj a kontrola GPS · mapový prohlížeč</summary>
<pre><?=esc(json_encode($r['gps_diagnostics'],JSON_UNESCAPED_UNICODE|JSON_PRETTY_PRINT|JSON_INVALID_UTF8_SUBSTITUTE))?></pre></details><?php endif;?>
<?php if(!empty($r['evidence'])):?><details><summary>Důkazy podle polí (<?=count($r['evidence'])?>)</summary>
<ul><?php foreach($r['evidence'] as $item):?><li><strong><?=esc($item['field']??'')?> · <?=esc($item['evidence_id']??'')?></strong>
<?=esc($item['excerpt']??'')?> <?php if(str_starts_with((string)($item['url']??''),'https://')):?>
<a href="<?=esc($item['url'])?>"><?=esc($item['publisher']??'Zdroj')?></a><?php endif;?></li><?php endforeach;?></ul></details><?php endif;?>
<details><summary>Úplný záznam a zdroje</summary><pre><?=esc(json_encode($work?array_merge($r,['author_work'=>$work]):$r,JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE))?></pre></details>
<?php endif;?>
<?php if(isset($j['error'])):$err=$j['error'];?><p class="job-error"><?=esc(is_array($err)
    ?(($labels[$err['stage']??'']??'Worker').' · '.studio_error_text($err['code']??null)):$err)?></p><?php endif;?>
<?php if(!empty($j['asset_manifest'])):?><p>Grafika <?php foreach($j['asset_manifest'] as $key=>$asset):?>
<span class="asset-state"><?=esc($key)?> · <?=esc($asset['status']??'')?></span><?php endforeach;?></p><?php endif;?>
<div class="actions">
<?php $buttons = [
    'approve'=>[$j['status']==='review'&&!$human,!empty($r['omissions'])?'Schválit text s uvedenými vynechanými údaji':'Schválit text'],
    'approve_art'=>[$hasArt&&!$art&&in_array($j['status'],['review','approved'],true),'Schválit grafiku'],
    'approve_production'=>[$hasArt&&$art&&$human&&!$production&&$j['status']==='approved','Schválit rytinu pro výrobu'],
    'reject'=>[in_array($j['status'],['review','needs_review','approved','rejected'],true)&&empty($j['repair_job']),
        !empty($r['omissions'])||!empty($r['review_issues'])?'Vrátit text k automatické opravě':'Znovu prověřit text AI'],
    'abandon'=>[$active,'Zrušit úlohu'],
]; foreach($buttons as $action=>[$show,$label]):if($show):?>
<?=formstart($action)?><input type="hidden" name="job" value="<?=esc($id)?>"><button><?=esc($label)?></button></form>
<?php endif;endforeach;?>
</div>
<?php if(!empty($j['repair_job'])):?><p><a href="?page=1#job-<?=esc($j['repair_job'])?>">Otevřít navazující úlohu</a></p><?php endif;?>
<?php if(in_array($j['status'],['review','needs_review','approved','rejected'],true)&&empty($j['repair_job'])):?>
<small>Vrácení textu zařadí opravu nebo novou AI kontrolu do fronty běžícího workeru a může čerpat jeho rozpočet. Nová grafika se tím neobjednává.</small>
<?php endif;?>
<?php if(!$active):?><details><summary>Pokročilé nástroje · volitelné opakování kroku</summary><?=formstart('retry')?>
<input type="hidden" name="job" value="<?=esc($id)?>">
<label>Krok<select name="mode"><?php foreach($labels as $key=>$label):?>
<option value="<?=esc($key)?>"><?=esc($label)?></option><?php endforeach;?></select></label>
<label class="check"><input type="checkbox" name="images" value="1" <?=!empty($j['images'])?'checked':''?>> Včetně grafiky při pokračování nebo opravě</label>
<button>Zařadit krok</button></form><small>Spuštění konkrétního kroku může znovu čerpat rozpočet.</small></details><?php endif;?>
</article><?php endforeach;?></section>
<?php endif;?></main></body></html>
