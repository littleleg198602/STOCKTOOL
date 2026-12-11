<?php
declare(strict_types=1);

require_once __DIR__.'/../site/studio-s7n4k2/studio-state.php';

function check(bool $ok, string $test): void {
    if (!$ok) throw new RuntimeException($test);
    echo "OK ".$test.PHP_EOL;
}

$included = studio_usage([['stage'=>'research', 'model'=>'codex-default', 'state'=>'done',
    'billing'=>'chatgpt', 'reserved_usd'=>0, 'estimated_usd'=>0,
    'usage'=>['input_tokens'=>100, 'output_tokens'=>50]]]);
check(($included[0]['billing']??null)==='chatgpt' && $included[0]['usage']['input_tokens']===100,
    'ChatGPT allowance is preserved separately from API billing');
$legacy = studio_usage([['stage'=>'review', 'model'=>'gpt-6.2-sol', 'state'=>'done', 'usage'=>[]]]);
check(($legacy[0]['billing']??null)==='api', 'legacy usage remains API-billed');
check(str_contains(studio_error_text('codex_usage_limit'),'předplatného')
    && str_contains(studio_error_text('image_api_disabled'),'vypnuté'), 'Codex limits and disabled images have clear messages');

$private = sys_get_temp_dir().'/stonio-test-'.bin2hex(random_bytes(6));
mkdir($private, 0700);
register_shutdown_function(function () use ($private) {
    foreach (glob($private.'/*') as $path) unlink($path);
    rmdir($private);
});
$now = 1764786000;
$item = ['id'=>'bezdez', 'name'=>'Bezděz', 'rarity'=>'UNASSIGNED'];
$items = ['bezdez'=>$item];
$state = ['jobs'=>[], 'worker_seen'=>null, 'attempts'=>[]];
$worker = str_repeat('a',32);
$second = str_repeat('b',32);
check(studio_queue($state, 'bezdez', 'resume', false, null, $now), 'queue');
check(!studio_queue($state, 'bezdez', 'draft', false, null, $now), 'duplicate castle blocked');
$claim = fn(string $identity) => ['protocol'=>3, 'action'=>'claim', 'worker_id'=>$identity];
[, $claimed] = studio_worker($state, $claim($worker), $items, $private, $now);
$job = $claimed['job'];
$id = $job['id'];
$lease = $job['lease'];
check($job['item'] === $item && $job['mode'] === 'resume' && $job['images'] === false, 'strict claim contract');

[, $foreign] = studio_worker($state, $claim($second), $items, $private, $now + 720);
check($foreign['job'] === null, 'expired job remains with original worker');
[, $again] = studio_worker($state, $claim($worker), $items, $private, $now + 720);
check($again['job'] === $job, 'lost claim response reuses lease');
$envelope = ['protocol'=>3, 'worker_id'=>$worker, 'id'=>$id, 'lease'=>$lease];
$events = ['draft'=>['state'=>'running','attempt'=>2,'at'=>studio_time($now)]];
[, $beat] = studio_worker($state, $envelope + ['action'=>'heartbeat','progress'=>$events], $items, $private, $now + 721);
check($beat['owned'] === true && $state['jobs'][$id]['lease_until'] === $now + 961
      && $state['jobs'][$id]['progress']['draft']['attempt'] === 2, 'heartbeat renews lease and shows agent');
$record = ['id'=>'bezdez', 'schema_version'=>'0.3.0', 'content_revision'=>str_repeat('c',64),
           'status'=>'ai_reviewed', 'human_reviewed'=>true, 'art_reviewed'=>true, 'engraving_production_ready'=>true];
$bad = ['outcome'=>'error','record'=>$record,'error'=>['stage'=>'draft','code'=>'step_failed','retryable'=>false],
        'manifest'=>[],'assets'=>[]];
$finish = $envelope + ['action'=>'finish','delivery_id'=>str_repeat('e',64)];
[$status, ] = studio_worker($state, $finish + ['result'=>$bad], $items, $private, $now);
check($status === 422 && $state['jobs'][$id]['status'] === 'running', 'ambiguous result rejected');
$work = ['workflow_version'=>'0.4.0','article'=>'Pracovní přehled <script>test</script>',
         'roles'=>[['role'=>'author','model'=>'offline','turns'=>[['answer'=>'Uložená odpověď']]]]];
$record['author_work'] = $work;
$valid = ['outcome'=>'success','record'=>$record,'error'=>null,'manifest'=>[],'assets'=>[]];
[$status, $receipt] = studio_worker($state, $finish + ['result'=>$valid], $items, $private, $now);
check($status === 200 && $receipt['receipt'] === 'stored' && $receipt['id'] === $id, 'checked receipt');
check(!isset($state['jobs'][$id]['record']['author_work'])
    && studio_author_work($state['jobs'][$id], $private, $id) === $work,
    'conversation is stored privately outside the main job state');
$workPath = $private.'/'.$id.'-author-work.json';
$workBytes = file_get_contents($workPath);
studio_atomic($workPath, '{}');
check(studio_author_work($state['jobs'][$id], $private, $id) === null,
    'conversation hash rejects changed archive contents');
studio_atomic($workPath, $workBytes);
check(studio_author_work($state['jobs'][$id], $private, '../invalid') === null,
    'conversation path requires a valid job identifier');

[, $receipt] = studio_worker($state, $finish + ['result'=>$valid], $items, $private, $now);
check($receipt['receipt'] === 'already_stored', 'delivery idempotent');
check(!studio_export($state,'human',$private) && !studio_export($state,'release',$private), 'AI cannot approve release');
check(studio_apply_approval($state['jobs'][$id], 'approve', $now, $private, $id) &&
      count(studio_export($state,'human',$private)) === 1 && !studio_export($state,'release',$private), 'human gate separate');
check(!studio_apply_approval($state['jobs'][$id], 'approve_production', $now, $private, $id), 'no manufacturing without art');
$pngChunk = fn(string $tag, string $data) => pack('N', strlen($data)).$tag.$data.pack('N', crc32($tag.$data));
$png = "\x89PNG\r\n\x1a\n".$pngChunk('IHDR', pack('NNCCCCC', 1024, 1024, 8, 0, 0, 0, 0))
    .$pngChunk('IDAT', gzcompress(str_repeat("\x00".str_repeat("\xff", 1024), 1024))).$pngChunk('IEND', '');
$metadata = ['status'=>'ready','bytes'=>strlen($png),'sha256'=>hash('sha256', $png)];
$state['jobs'][$id]['assets'] = ['stone'=>true,'engraving'=>true];
$state['jobs'][$id]['record']['art_revision'] = str_repeat('d',64);
$state['jobs'][$id]['record']['asset_manifest'] = ['stone'=>$metadata,'engraving'=>$metadata];
studio_atomic($private.'/'.$id.'-stone.png', $png);
studio_atomic($private.'/'.$id.'-engraving.png', $png);
check(studio_apply_approval($state['jobs'][$id], 'approve_art', $now, $private, $id) && !studio_export($state,'release',$private),
      'art gate separate');
check(studio_apply_approval($state['jobs'][$id], 'approve_production', $now, $private, $id)
      && studio_export($state,'release',$private)[0]['release_status'] === 'release_ready', 'production gate and release');

check(studio_queue($state, 'bezdez', 'motif', false, $id, $now), 'rerun linked to archived job');
[, $queued] = studio_worker($state, $claim($worker), $items, $private, $now);
$rerun = $queued['job']['id'];
$newLease = $queued['job']['lease'];
$key = ['protocol'=>3,'worker_id'=>$worker,'id'=>$rerun,'lease'=>$newLease];
$state['jobs'][$rerun]['cancelled_lease'] = hash('sha256', $newLease);
$state['jobs'][$rerun]['status'] = 'cancelled';
[, $receipt] = studio_worker($state, $key + ['action'=>'finish','delivery_id'=>str_repeat('f',64)], $items, $private, $now);
check($receipt['receipt'] === 'cancelled' && $receipt['id'] === $rerun, 'cancelled delivery authenticated');
check(count(studio_export($state,'release',$private)) === 1, 'old job unaffected by retry');
check(studio_png('bad', ['status'=>'ready','bytes'=>10,'sha256'=>str_repeat('0',64)]) === null, 'invalid PNG rejected');

check(studio_png(base64_encode($png), $metadata) === $png, 'valid PNG and hash checked');
check(studio_png(base64_encode($png), ['sha256'=>str_repeat('0',64)] + $metadata) === null, 'wrong hash rejected');
$assetJob = ['mode'=>'motif','castle'=>'bezdez'];
$record['art_revision'] = str_repeat('a',64);
$graphic = ['outcome'=>'success','record'=>$record,'error'=>null,'manifest'=>['stone'=>$metadata,'engraving'=>$metadata],
            'assets'=>['stone'=>base64_encode($png),'engraving'=>base64_encode($png)]];
check(count(studio_result($assetJob, $graphic)['decoded'] ?? []) === 2, 'complete graphics result accepted');
$graphic['manifest']['stone'] = ['status'=>'asset_too_large'];
unset($graphic['assets']['stone']);
check(studio_result($assetJob, $graphic) === null, 'required oversized asset prevents full success');
$graphic['outcome'] = 'partial';
$graphic['error'] = ['code'=>'required_asset_unavailable','stage'=>'delivery','retryable'=>true];
check((studio_result($assetJob, $graphic)['manifest']['stone']['status'] ?? '') === 'asset_too_large',
      'partial result preserves required asset error');

studio_atomic($private.'/'.$id.'-engraving.png', str_repeat('x', strlen($png)));
check(!studio_export($state,'release',$private), 'altered on-disk asset blocks release');

// Saved artwork may accompany a text step. It still needs both valid hashes and fresh approvals.
$textJob = ['mode'=>'gps','images'=>false,'castle'=>'bezdez'];
$graphic['outcome']='success';$graphic['error']=null;
$graphic['manifest']=['stone'=>$metadata,'engraving'=>$metadata];
$graphic['assets']=['stone'=>base64_encode($png),'engraving'=>base64_encode($png)];
$carried=studio_result($textJob,$graphic);
check(count($carried['decoded']??[])===2 && $carried['record']['art_reviewed']===false
    && $carried['record']['engraving_production_ready']===false, 'saved artwork travels with text without approval');
unset($graphic['manifest']['engraving'],$graphic['assets']['engraving']);
check(studio_result($textJob,$graphic)===null,'partial optional artwork rejected');

require_once __DIR__.'/../site/studio-s7n4k2/card-preview.php';
function esc(mixed $value): string {return htmlspecialchars((string)$value,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');}
$complete=['id'=>'bezdez','name'=>'Bezděz','subtitle'=>'Královský hrad','municipality'=>'Bezděz',
    'region'=>'Liberecký kraj','country'=>'Česko','trivia'=>'Ukázkový text.',
    'latitude'=>50.53904,'longitude'=>14.71989];
foreach(['history','story','highlights'] as $field) $complete[$field]=['heading'=>'Nadpis','text'=>'Doložený text.'];
check(stonio_card_missing($complete)===[],'complete card fields detected');
$incomplete=['id'=>'bezdez','name'=>'<Bezděz>','status'=>'needs_review','schema_version'=>'0.3.0'];
ob_start();stonio_preview($incomplete,[],str_repeat('1',24));$html=ob_get_clean();
check(str_contains($html,'rozpracováno')&&str_contains($html,'&lt;Bezděz&gt;')
    &&str_contains($html,'stonio-detail')&&!str_contains($html,'st-hero'), 'incomplete record keeps an escaped working card visible');
$archiveId=str_repeat('8',24);
studio_atomic($private.'/'.$archiveId.'-stone.png',$png);
$archive=['castle'=>'bezdez','status'=>'review','created'=>'2026-12-09T10:00:00+00:00',
          'record'=>$complete,'assets'=>['stone'=>true]];
$current=['castle'=>'bezdez','created'=>'2026-12-09T11:00:00+00:00'];
$jobs=[$archiveId=>$archive];$before=$jobs;
$previous=stonio_previous_preview($jobs,$current,str_repeat('9',24),$private);
check(($previous['id']??null)===$archiveId&&$jobs===$before, 'archived full card found without modifying stored data');
check(stonio_previous_preview($jobs,['castle'=>'kost']+$current,str_repeat('9',24),$private)===null,
    'other castle artwork never substituted');
ob_start();stonio_preview($incomplete,[],str_repeat('9',24),$previous);$html=ob_get_clean();
check(str_contains($html,'archiv')&&str_contains($html,'job='.$archiveId.'&amp;asset=stone'),
    'archive uses original protected artwork URL');
studio_atomic($private.'/'.$archiveId.'-stone.png','not a PNG');
check(stonio_previous_preview($jobs,$current,str_repeat('9',24),$private)===null,'missing or corrupt archive image skipped');

$working=$valid;$working['record']['status']='needs_review';
$normalized=studio_result(['castle'=>'bezdez','mode'=>'resume','images'=>false],$working);
check(($normalized['outcome']??'')==='partial'&&($normalized['error']['code']??'')==='content_incomplete',
    'legacy incomplete success is stored as checkpoint rather than finished work');
$omitted=$complete;
unset($omitted['latitude'],$omitted['longitude'],$omitted['trivia']);
$omitted+=['appearance'=>'Doložená podoba hradu.','schema_version'=>'0.3.0','status'=>'ai_reviewed',
    'completeness'=>'with_omissions','omissions'=>[
        ['field'=>'gps','reason'=>'Nepodařilo se získat nezávislé potvrzení.','attempts'=>2],
        ['field'=>'trivia','reason'=>'Po cíleném hledání chybí doložená zajímavost.','attempts'=>2]]];
check(studio_declared_content($omitted),'verified subset with explicit omission reasons is a valid checkpoint');
$omittedPayload=$valid;$omittedPayload['record']=$omitted+['content_revision'=>str_repeat('f',64)];
$omittedPayload['manifest']=[];$omittedPayload['assets']=[];
$normalized=studio_result(['castle'=>'bezdez','mode'=>'resume','images'=>false],$omittedPayload);
check(($normalized['outcome']??'')==='partial'&&($normalized['record']['status']??'')==='needs_review'
    &&($normalized['error']['code']??'')==='content_incomplete','legacy reviewed subset cannot finish successfully');
$omittedJob=['status'=>'review','record'=>$omitted];
check(!studio_apply_approval($omittedJob,'approve',$now,$private,str_repeat('8',24)),
    'legacy subset cannot be approved');
$omittedJob['status']='approved';$omittedJob['record']['human_reviewed']=true;
check(studio_export(['jobs'=>[str_repeat('8',24)=>$omittedJob]],'human',$private)===[],
    'legacy approved subset cannot enter export');
$unexplained=$omitted;array_pop($unexplained['omissions']);
check(!studio_declared_content($unexplained),'undeclared missing field cannot masquerade as reviewed subset');
$contradictory=$omitted;$contradictory['trivia']='Přesto zveřejněné nedoložené tvrzení.';
check(!studio_declared_content($contradictory),'omitted content must actually be removed');
ob_start();stonio_preview($omitted,[],str_repeat('9',24));$html=ob_get_clean();
check(str_contains($html,'st-title')&&str_contains($html,'Nepodařilo se získat nezávislé potvrzení.')
    &&str_contains($html,'GPS: Souřadnice zatím nejsou k dispozici.')&&str_contains($html,'st-info st-trivia')&&!str_contains($html,'st-hero'),
    'unavailable values remain explicit marked rows in the working card');
ob_start();stonio_preview($omitted,[],str_repeat('9',24),$previous);$html=ob_get_clean();
check(str_contains($html,'job='.$archiveId.'&amp;asset=stone')&&str_contains($html,'ze starší úlohy'),
    'qualified card may preview archived illustration with explicit provenance');

// Returning incomplete text must actually create one worker job, without buying artwork.
$returnState = ['jobs'=>['parent'=>['castle'=>'bezdez','mode'=>'resume','images'=>true,
    'status'=>'review','record'=>['omissions'=>[['field'=>'trivia','reason'=>'Chybí podklad.']]]]]];
check(studio_return_for_repair($returnState,'parent',$now),'return queues automatic repair');
$repairId = $returnState['jobs']['parent']['repair_job'];
check($returnState['jobs']['parent']['status']==='rejected'
    && $returnState['jobs'][$repairId]['status']==='queued'
    && $returnState['jobs'][$repairId]['mode']==='repair'
    && $returnState['jobs'][$repairId]['parent']==='parent'
    && $returnState['jobs'][$repairId]['images']===false,'repair preserves archive and disables new graphics');
check(studio_return_for_repair($returnState,'parent',$now+1) && count($returnState['jobs'])===2,
    'replayed return does not create another paid task');
$repairClaim=studio_claim($returnState,$items,$worker,$now+2);
check($repairClaim['job']['id']===$repairId && $repairClaim['job']['mode']==='repair',
    'worker can claim automatically queued repair');
$legacyReturn=['jobs'=>['old'=>['castle'=>'bezdez','status'=>'rejected',
    'record'=>['omissions'=>[['field'=>'gps','reason'=>'Není ověřeno.']]]]]];
check(studio_return_for_repair($legacyReturn,'old',$now) && count($legacyReturn['jobs'])===2,
    'old returned record without successor can be repaired');
$completeReturn=['jobs'=>['old'=>['castle'=>'bezdez','status'=>'approved','record'=>['omissions'=>[],'review_issues'=>[]]]]];
check(studio_return_for_repair($completeReturn,'old',$now)
    && $completeReturn['jobs'][$completeReturn['jobs']['old']['repair_job']]['mode']==='review',
    'complete text requests a fresh review rather than repair with no findings');
$blockedReturn=['jobs'=>['old'=>['castle'=>'bezdez','status'=>'review','record'=>[]],
    'active'=>['castle'=>'bezdez','status'=>'queued']]];
check(!studio_return_for_repair($blockedReturn,'old',$now) && count($blockedReturn['jobs'])===2
    && $blockedReturn['jobs']['old']['status']==='review','active task prevents duplicate return without losing state');

// A rejected saved story must remain visible with its own explicit warning.
$reviewCard=$complete;
unset($reviewCard['story'],$reviewCard['latitude'],$reviewCard['longitude']);
$story='Původní návrh příběhu o erbovním znamení <script>test</script>.';
$reviewCard['omissions']=[['field'=>'story','reason'=>'Citace zatím nepotvrzuje erbovní znamení.'],
    ['field'=>'gps','reason'=>'Mapa neposkytla ověřený bod.']];
$reviewCard['omitted_drafts']=[['field'=>'story','claims'=>[['text'=>$story,'evidence_ids'=>['missing']]]]];
$before=$reviewCard;
ob_start();stonio_preview($reviewCard,[],str_repeat('9',24));$html=ob_get_clean();
check(str_contains($html,esc($story))&&str_contains($html,'⚠ Neověřeno — zkontrolovat ručně')
    &&str_contains($html,'Citace zatím nepotvrzuje erbovní znamení.')
    &&$reviewCard===$before,'rejected story stays in card with escaped text and per-field warning');
$reviewCard['gps_diagnostics']['browser']=['point'=>['latitude'=>50.53904,'longitude'=>14.71989],
    'url'=>'https://www.google.com/maps/place/test/'];
ob_start();stonio_preview($reviewCard,[],str_repeat('9',24));$html=ob_get_clean();
check(str_contains($html,'GPS: 50.53904° N, 14.71989° E')
    &&str_contains($html,'Mapa neposkytla ověřený bod.'),'observed unverified GPS stays visible with warning');
$raw=$reviewCard;
unset($raw['omitted_drafts']);
$raw['author_work']=['roles'=>[['role'=>'author','turns'=>[['answer'=>json_encode(['draft'=>['fields'=>[
    ['field'=>'story','claims'=>[['text'=>$story]]]]]],JSON_UNESCAPED_UNICODE)]]]]];
ob_start();stonio_preview($raw,[],str_repeat('9',24));$html=ob_get_clean();
check(str_contains($html,esc($story)),'legacy archived author response restores missing story without a model call');
$reviewCard['gps_diagnostics']['browser']=['last_observation'=>[
    'heading'=>'Hrad Bezděz','url'=>'https://www.google.com/maps/place/Hrad+Bezd%C4%9Bz/data=!4m2!3d50.53904!4d14.71989']];
ob_start();stonio_preview($reviewCard,[],str_repeat('9',24));$html=ob_get_clean();
check(str_contains($html,'GPS: 50.53904° N, 14.71989° E')
    &&str_contains($html,'Mapa neposkytla ověřený bod.'),'observed map URL supplies an explicitly unverified preview point');

// A legacy record without trivia and without omission metadata still shows the row.
foreach([null,'','   '] as $emptyTrivia) {
    $card=$complete;$card['trivia']=$emptyTrivia;
    unset($card['omissions'],$card['review_issues'],$card['preview_issues']);
    $before=$card;
    ob_start();stonio_preview($card,[],str_repeat('9',24));$html=ob_get_clean();
    check(str_contains($html,'Věděli jste?')&&str_contains($html,'Čeká na doplnění.')
        &&str_contains($html,'⚠ Neověřeno — zkontrolovat ručně')&&$card===$before,
        'missing trivia without metadata remains visible and explicitly pending');
}
$card['draft_candidates']=[['field'=>'trivia','claims'=>[['text'=>'Uložený pracovní návrh.']]]];
[$view,$warnings]=stonio_review_preview($card);
check($view['trivia']==='Uložený pracovní návrh.'&&isset($warnings['trivia']),
    'missing trivia restores saved proposal even without omission metadata');
$card['trivia']='Ověřená zajímavost.';
check(!isset(stonio_review_preview($card)[1]['trivia']),'existing trivia does not acquire a missing-text warning');

foreach(['subtitle','municipality','region','country','history','story','highlights','trivia'] as $field) {
    $card=$complete;unset($card[$field],$card['omissions'],$card['review_issues'],$card['preview_issues']);
    $card['draft_candidates']=[['field'=>$field,'claims'=>[['text'=>'Uložený pracovní návrh oddílu.']]]];
    $original=$card;
    ob_start();stonio_preview($card,[],str_repeat('9',24));$html=ob_get_clean();
    check(str_contains($html,'Uložený pracovní návrh oddílu.')
        &&str_contains($html,'⚠ Neověřeno — zkontrolovat ručně')&&$card===$original,
        'same missing-metadata recovery rule covers '.$field);
}
check(str_contains(studio_error_text('provider_credit_balance_exhausted'),'kredit')
    &&str_contains(studio_error_text('provider_rate_limit'),'dočasný')
    &&str_contains(studio_error_text('provider_http_429'),'nerozlišuje'),
    'credit exhaustion, temporary rate limit and old unknown 429 are distinct');
$progress=studio_public_progress(['review'=>['state'=>'waiting'], 'research'=>['state'=>'rejected']]);
check($progress['review']['state']==='waiting'&&$progress['research']['state']==='rejected',
    'waiting and explicit rejection survive delivery filtering');
