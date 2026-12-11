<?php
declare(strict_types=1);
// Presentation only. Called exclusively from the authenticated studio.
function stonio_card_missing(array $record): array {
    $missing=[];
    foreach(['name'=>'Název','subtitle'=>'Podtitul','municipality'=>'Obec','region'=>'Kraj',
             'country'=>'Země','trivia'=>'Věděli jste?'] as $key=>$label) {
        if(!is_string($record[$key]??null)||trim($record[$key])==='') $missing[]=$label;
    }
    foreach(['history'=>'Dějiny','story'=>'Příběh','highlights'=>'Co si prohlédnout'] as $key=>$label) {
        foreach(['heading','text'] as $part) {
            if(!is_string($record[$key][$part]??null)||trim($record[$key][$part])==='') {
                $missing[]=$label;break;
            }
        }
    }
    if(!is_numeric($record['latitude']??null)||!is_numeric($record['longitude']??null)
       ||!is_finite((float)$record['latitude'])||!is_finite((float)$record['longitude'])
       ||abs((float)$record['latitude'])>90||abs((float)$record['longitude'])>180) $missing[]='GPS';
    return $missing;
}

function stonio_previous_preview(array $jobs,array $current,string $id,string $private): ?array {
    // Archived images remain separate from the new record and all approval gates.
    foreach(array_reverse($jobs,true) as $key=>$candidate) {
        if((string)$key===$id||($candidate['castle']??null)!==($current['castle']??null)
           ||!in_array($candidate['status']??'',['review','approved','needs_review'],true)
           ||strcmp((string)($candidate['created']??''),(string)($current['created']??''))>0
           ||!is_array($candidate['record']??null)||stonio_card_missing($candidate['record'])
           ||empty($candidate['assets']['stone'])||!studio_key($key,24)) continue;
        $path=$private.'/'.$key.'-stone.png';
        if(!is_file($path)||filesize($path)>4_000_000) continue;
        $image=@getimagesize($path);
        if(!$image||$image[2]!==IMAGETYPE_PNG) continue;
        if(($candidate['record']['schema_version']??'')==='0.3.0'
           &&!studio_art_valid($candidate,$private,$key)) continue;
        return ['id'=>$key,'job'=>$candidate];
    }
    return null;
}

function stonio_review_preview(array $record): array {
    $labels=['subtitle'=>'Podtitul','municipality'=>'Obec','region'=>'Kraj','country'=>'Země',
        'history'=>'Historie','story'=>'Příběh','highlights'=>'Co si prohlédnout',
        'trivia'=>'Věděli jste?','appearance'=>'Vzhled hradu','gps'=>'GPS','name'=>'Název'];
    $warnings=[];$duplicates=[];
    foreach(array_merge($record['omissions']??[],$record['review_issues']??[],$record['preview_issues']??[]) as $issue) {
        if(is_array($issue)&&isset($labels[$issue['field']??'']))
            $warnings[$issue['field']]=$issue['reason']??'Vyžaduje ruční ověření.';
        if(($issue['kind']??'')==='format'&&str_starts_with($issue['reason']??'','Opakovaná informace:'))
            $duplicates[$issue['field']]=true;
    }
    $proposals=[];
    foreach(($record['author_work']['roles']??[]) as $role) {
        if(($role['role']??'')!=='author')continue;
        foreach(($role['turns']??[]) as $turn) {
            $answer=$turn['answer']??'';
            if(!is_string($answer))continue;
            $start=strpos($answer,'{');$end=strrpos($answer,'}');
            if($start===false||$end===false)continue;
            $packet=json_decode(substr($answer,$start,$end-$start+1),true);
            foreach(($packet['draft']['fields']??[]) as $entry)
                if(is_array($entry)&&!empty($entry['claims']))$proposals[$entry['field']]=$entry;
        }
    }
    foreach(array_merge($record['omitted_drafts']??[],$record['draft_candidates']??[]) as $entry)
        if(is_array($entry)&&(!empty($entry['claims'])||!empty($entry['point_evidence_id'])))
            $proposals[$entry['field']]=$entry;
    // One rule for every public field, including legacy exports without omissions.
    foreach(['subtitle','municipality','region','country','history','story','highlights','trivia'] as $field) {
        $text=is_array($record[$field]??null)?($record[$field]['text']??null):($record[$field]??null);
        if(!is_string($text)||trim($text)==='')
            $warnings[$field]=$warnings[$field]??$labels[$field].': chybí výsledný text. Vyžaduje doplnění nebo ruční ověření uloženého návrhu.';
    }
    if(!is_numeric($record['latitude']??null)||!is_numeric($record['longitude']??null)
       ||!is_finite((float)$record['latitude'])||!is_finite((float)$record['longitude'])
       ||abs((float)$record['latitude'])>90||abs((float)$record['longitude'])>180) {
        $warnings['gps']=$warnings['gps']??'Chybí ověřený pár souřadnic. Nalezený pracovní bod vyžaduje ruční kontrolu.';
        unset($record['latitude'],$record['longitude']);
    }
    foreach($warnings as $field=>$reason) {
        if(in_array($field,['name','gps','appearance'],true))continue;
        $claims=[];
        foreach((isset($duplicates[$field])?[]:($proposals[$field]['claims']??[])) as $claim)
            if(is_string($claim['text']??null))$claims[]=$claim['text'];
        $text=implode(' ',$claims);
        if($text==='')$text=is_array($record[$field]??null)?($record[$field]['text']??''):($record[$field]??'');
        if(!is_string($text)||trim($text)==='')$text=in_array($field,['history','story','highlights','trivia'],true)
            ?'Čeká na doplnění.':$labels[$field].': čeká na doplnění';
        $record[$field]=in_array($field,['history','story','highlights'],true)
            ?['heading'=>$labels[$field],'text'=>$text]:$text;
    }
    if(isset($warnings['gps'])) {
        $key=$proposals['gps']['point_evidence_id']??null;
        $points=[];
        foreach(array_merge($record['evidence']??[],$record['unused_evidence']??[]) as $entry)
            if($key!==null&&($entry['evidence_id']??null)===$key)$points[]=$entry;
        $browser=$record['gps_diagnostics']['browser']??[];
        if(is_array($browser['point']??null))$points[]=['point'=>$browser['point'],'url'=>$browser['url']??''];
        $observed=$browser['last_observation']??[];
        $observedUrl=$observed['url']??'';
        if(is_string($observedUrl)&&stripos((string)($observed['heading']??''),(string)($record['name']??''))!==false
           &&in_array(parse_url($observedUrl,PHP_URL_HOST),['www.google.com','google.com','maps.google.com','www.google.cz','maps.google.cz','google.cz'],true)
           &&preg_match('/!3d(-?[0-9]+(?:\.[0-9]+)?)!4d(-?[0-9]+(?:\.[0-9]+)?)/',$observedUrl,$match))
            $points[]=['point'=>['latitude'=>(float)$match[1],'longitude'=>(float)$match[2]],'url'=>$observedUrl];

        foreach($points as $entry) {
            $point=$entry['point']??[];
            if(!is_numeric($point['latitude']??null)||!is_numeric($point['longitude']??null))continue;
            $lat=(float)$point['latitude'];$lon=(float)$point['longitude'];
            if(!is_finite($lat)||!is_finite($lon)||abs($lat)>90||abs($lon)>180)continue;
            $record['latitude']=$lat;$record['longitude']=$lon;
            if(is_string($entry['url']??null))$record['field_sources']['latitude']=[$entry['url']];
            break;
        }
    }
    return [$record,$warnings];
}

function stonio_review_warning(array $warnings,string $field): string {
    if(!isset($warnings[$field]))return '';
    return '<details class="st-unverified"><summary>⚠ Neověřeno — zkontrolovat ručně</summary>'
        .esc((string)$warnings[$field]).'</details>';
}

function stonio_preview(array $record,array $job,string $id,?array $previous=null): void {
    [$record,$warnings]=stonio_review_preview($record);

    $missing=stonio_card_missing($record);
    $omissions=is_array($record['omissions']??null)?$record['omissions']:[];
    $labels=['name'=>'Název','subtitle'=>'Podtitul','municipality'=>'Obec','region'=>'Kraj','country'=>'Země',
             'history'=>'Dějiny','story'=>'Příběh','highlights'=>'Co si prohlédnout','trivia'=>'Věděli jste?',
             'gps'=>'GPS','appearance'=>'Vzhled hradu'];
    $declared=[];
    foreach($omissions as $entry) if(is_array($entry)&&is_string($entry['reason']??null)
        &&trim($entry['reason'])!=='') $declared[]=$labels[$entry['field']??'']??'';
    $unexplained=array_diff($missing,$declared);
    $pending=($record['schema_version']??'')==='0.3.0'&&($record['status']??'')!=='ai_reviewed';
    if($unexplained||$pending) {
        ?>
        <div class="stonio-draft" role="region" aria-label="Rozpracovaná karta">
          <h4><?=esc($record['name']??'Karta')?> · rozpracováno</h4>
          <p>Pracovní karta. Údaje označené výstrahou vyžadují ruční kontrolu.</p>
          <?php if($missing):?><p><strong>Zbývá doplnit</strong> <?=esc(implode(' · ',$missing))?></p><?php endif;?>
          <?php if($previous):?><details><summary>Poslední úplná karta s uloženou grafikou · archiv</summary>
            <p>Starší náhled pro porovnání. Jeho text a grafika se nepřenášejí do nového záznamu ani do výrobního schválení.</p>
            <?php stonio_preview($previous['job']['record'],$previous['job'],(string)$previous['id']);?>
          </details><?php endif;?>
        </div>
        <?php
    }
    $name=(string)($record['name']??'');
    $subtitle=(string)($record['subtitle']??'');
    $rarity=strtoupper((string)($record['rarity']??'UNASSIGNED'));
    if(!in_array($rarity,['COMMON','UNCOMMON','RARE','EPIC','LEGENDARY'],true))$rarity='NEURČENO';
    $hasStone=!empty($job['assets']['stone']);
    $archiveArt=!$hasStone&&$previous!==null;
    $artId=$archiveArt?(string)$previous['id']:$id;
    $hasStone=$hasStone||$archiveArt;
    $stone='?job='.rawurlencode($artId).'&asset=stone';
    $lat=is_numeric($record['latitude']??null)?number_format((float)$record['latitude'],5,'.','').'° N':'—';
    $lon=is_numeric($record['longitude']??null)?number_format((float)$record['longitude'],5,'.','').'° E':'—';
    $googleMap='';
    foreach($record['field_sources']['latitude']??[] as $source) {
        if(is_string($source)&&str_starts_with($source,'https://')
           &&in_array(parse_url($source,PHP_URL_HOST),['www.google.com','google.com','maps.google.com','www.google.cz','maps.google.cz','google.cz'],true)) {
            $googleMap=$source;break;
        }
    }
    $sections=['history'=>'crown','story'=>'history','highlights'=>'castle'];
    ?>
    <div class="stonio-previews">
      <h4><?= $warnings?'Karta k ruční kontrole':'Náhled sběratelských karet'?></h4>
      <?php if($omissions):?><details class="stonio-omissions"><summary>Podrobnosti ruční kontroly</summary><ul>
      <?php foreach($omissions as $entry):?><li><b><?=esc($labels[$entry['field']??'']??($entry['field']??''))?></b> · <?=esc($entry['reason']??'')?>
      <?php if(isset($entry['attempts'])):?> · počet kol <?=esc($entry['attempts'])?><?php endif;?></li><?php endforeach;?></ul></details><?php endif;?>
      <?php if($archiveArt):?><p class="stonio-note">Ilustrace je převzatá pouze pro tento náhled ze starší úlohy. Aktuální schválení grafiky ani výroby se tím nemění.</p><?php endif;?>
      <p class="stonio-note">STONIO v0.3 · náhled podle dodané grafické předlohy · uložená grafika bez dalšího volání AI. Prodej a sdílení jsou ukázkou vzhledu.</p>
      <?php if(($record['schema_version']??'')==='0.3.0'):?><p class="stonio-note">Vzhled kamene vyžaduje vizuální schválení podle předlohy. Dokončený výpočet ani AI kontrola neznamenají schválenou grafiku.</p><?php endif;?>
      <?php if(($record['id']??'')==='bezdez'):?><p class="stonio-note">Fotografie pozadí <a href="https://commons.wikimedia.org/wiki/File:Bezd%C4%9Bz_castle.JPG">Lovecz · public domain</a>. Schválení pro výrobu probíhá samostatně.</p><?php endif;?>
      <?php if(!$hasStone):?><p class="stonio-note">Textová karta. U tohoto výsledku není k dispozici obrázek kamene.</p><?php endif;?>
      <div class="stonio-layout <?=!$hasStone?'stonio-text-only':''?>">
        <?php if($hasStone):?>
        <div class="stonio-column"><p class="stonio-caption">Karta do sbírky · 1:1</p>
          <div class="stonio-card stonio-square" data-castle="<?=esc($record['id']??'')?>">
            <div class="st-head"><b>STONIO</b><span class="st-rarity"><?=stonio_icon('star')?> <?=esc($rarity)?></span></div>
            <div class="st-square-art"><?php if($hasStone):?><img src="<?=esc($stone)?>" alt="<?=esc('Ilustrace kamene – '.$name)?>"><?php else:?><span class="st-placeholder">Grafika kamene</span><?php endif;?></div>
            <div class="st-square-title"><div class="st-name"><?=esc($name)?></div><?=stonio_review_warning($warnings,'name')?><div class="st-subtitle"><?=esc($subtitle)?></div><?=stonio_review_warning($warnings,'subtitle')?><div class="st-rule"><i></i></div></div>
          </div>
          <p class="stonio-note">Náhled pro inventář hry</p>
        </div>
        <?php endif;?>
        <div class="stonio-column"><p class="stonio-caption">Detailní karta</p>
          <div class="stonio-card stonio-detail <?=!$hasStone?'stonio-without-art':''?>" data-castle="<?=esc($record['id']??'')?>">
            <div class="st-head"><b>STONIO</b><span class="st-rarity"><?=stonio_icon('star')?> <?=esc($rarity)?></span></div>
            <?php if($hasStone):?><div class="st-hero">
              <?php if($hasStone):?><img src="<?=esc($stone)?>" alt="<?=esc('Ilustrace kamene – '.$name)?>"><?php else:?><span class="st-placeholder">Grafika kamene</span><?php endif;?>
            </div><?php endif;?>
            <div class="st-title"><div class="st-name"><?=esc($name)?></div><?=stonio_review_warning($warnings,'name')?><div class="st-rule"><i></i></div><div class="st-subtitle"><?=esc($subtitle)?></div><?=stonio_review_warning($warnings,'subtitle')?></div>
            <div class="st-content">
            <?php foreach($sections as $field=>$icon):if(empty($record[$field]['text']))continue;?>
              <div class="st-info"><span class="st-icon"><?=stonio_icon($icon)?></span><div><h5><?=esc($record[$field]['heading']??'')?></h5><p><?=esc($record[$field]['text']??'')?></p><?=stonio_review_warning($warnings,$field)?></div></div>
            <?php endforeach;?>
              <?php if(!empty($record['trivia'])):?><div class="st-info st-trivia"><span class="st-icon"><?=stonio_icon('bulb')?></span><div><h5>Věděli jste?</h5><p><?=esc($record['trivia'])?></p><?=stonio_review_warning($warnings,'trivia')?></div></div><?php endif;?>
              <?php $place=array_filter([$record['municipality']??'',$record['region']??'',$record['country']??'']);if($place):?>
              <div class="st-location"><span class="st-icon"><?=stonio_icon('pin')?></span><div><?=esc(implode(' · ',$place))?><?php foreach(['municipality','region','country'] as $field)echo stonio_review_warning($warnings,$field);?></div></div><?php endif;?>
              <?php if($lat!=='—'&&$lon!=='—'):?><div class="st-location"><span class="st-icon"><?=stonio_icon('map')?></span><div><b>GPS: <?=esc($lat)?>, <?=esc($lon)?></b><small><?=isset($warnings['gps'])?'Nalezený bod':'Poloha hradu'?><?php if($googleMap):?> · <a href="<?=esc($googleMap)?>">Google Maps</a><?php endif;?></small><?=stonio_review_warning($warnings,'gps')?></div></div>
              <?php elseif(isset($warnings['gps'])):?><div class="st-location"><span class="st-icon"><?=stonio_icon('map')?></span><div><b>GPS: Souřadnice zatím nejsou k dispozici.</b><?=stonio_review_warning($warnings,'gps')?></div></div><?php endif;?>
            </div>
            <div class="st-foot"><div class="st-rule"><i></i></div><div class="st-collection">SBÍRKA HRADY A ZÁMKY</div><p>Skutečný kámen s laserovým gravírováním</p>
              <div class="st-buy" aria-label="Neaktivní náhled tlačítka koupit"><?=stonio_icon('bag')?> Koupit kámen <span>›</span></div><small>Přejít do obchodu</small>
              <div class="st-share" aria-label="Neaktivní náhled tlačítka sdílet"><?=stonio_icon('share')?> Sdílet s přáteli</div>
              <small>Náhled STONIO · schválení textu, grafiky a výroby samostatně</small>
            </div>
          </div>
        </div>
      </div>
    </div>
    <?php
}
function stonio_icon(string $name): string {
    $paths=[
      'star'=>'<path d="m12 2 3 6 7 1-5 5 1 7-6-3-6 3 1-7-5-5 7-1z" fill="currentColor"/>',
      'crown'=>'<path d="m3 6 5 5 4-8 4 8 5-5-3 13H6z" fill="currentColor"/><path d="M6 22h12"/>',
      'history'=>'<path d="m3 7 9-5 9 5M3 9h18M5 10v9m5-9v9m4-9v9m5-9v9M3 21h18"/>',
      'castle'=>'<path d="M3 21V8h3v3h3V5h2v3h2V5h2v6h3V8h3v13z"/><path d="M10 21v-5a2 2 0 0 1 4 0v5"/>',
      'bulb'=>'<path d="M8 16a7 7 0 1 1 8 0l-1 3H9zm1 6h6"/>',
      'pin'=>'<path d="M12 22S4 14 4 9a8 8 0 1 1 16 0c0 5-8 13-8 13z" fill="currentColor"/><circle cx="12" cy="9" r="3" fill="#f3e5b4" stroke="none"/>',
      'map'=>'<path d="m3 5 6-3 6 3 6-3v17l-6 3-6-3-6 3zM9 2v17M15 5v17"/>',
      'bag'=>'<path d="M4 8h16l2 14H2zm4 0V6a4 4 0 0 1 8 0v2"/>',
      'share'=>'<circle cx="5" cy="12" r="3" fill="currentColor"/><circle cx="19" cy="5" r="3" fill="currentColor"/><circle cx="19" cy="19" r="3" fill="currentColor"/><path d="m8 11 8-5M8 13l8 5"/>'
    ];
    return '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">'.$paths[$name].'</svg>';
}
