<?php
declare(strict_types=1);
// Presentation only. Called exclusively from the authenticated studio.
function stonio_preview(array $record,array $job,string $id): void {
    $name=(string)($record['name']??'');
    $subtitle=(string)($record['subtitle']??'');
    $rarity=strtoupper((string)($record['rarity']??'UNASSIGNED'));
    if(!in_array($rarity,['COMMON','UNCOMMON','RARE','EPIC','LEGENDARY'],true))$rarity='NEURČENO';
    $stone='?job='.rawurlencode($id).'&asset=stone';
    $hasStone=!empty($job['assets']['stone']);
    $lat=is_numeric($record['latitude']??null)?number_format((float)$record['latitude'],5,'.','').'° N':'—';
    $lon=is_numeric($record['longitude']??null)?number_format((float)$record['longitude'],5,'.','').'° E':'—';
    $sections=['history'=>'crown','story'=>'history','highlights'=>'castle'];
    ?>
    <div class="stonio-previews">
      <h4>Náhled sběratelských karet</h4>
      <p class="stonio-note">Šablona STONIO v0.2 · existující data a grafika · bez dalšího volání AI. Vzácnost zatím podle záznamu, prodej a sdílení pouze náhled.</p>
      <?php if(!$hasStone):?><p class="stonio-note">Grafika zatím není k dispozici. Zobrazen je pouze textový návrh.</p><?php endif;?>
      <div class="stonio-layout">
        <div class="stonio-column"><p class="stonio-caption">Karta do sbírky · 1:1</p>
          <div class="stonio-card stonio-square">
            <div class="st-head"><b>STONIO</b><span class="st-rarity"><?=stonio_icon('star')?> <?=esc($rarity)?></span></div>
            <div class="st-square-art"><?php if($hasStone):?><img src="<?=esc($stone)?>" alt="<?=esc('Ilustrace kamene – '.$name)?>"><?php else:?><span class="st-placeholder">Grafika kamene</span><?php endif;?></div>
            <div class="st-square-title"><div class="st-name"><?=esc($name)?></div><div class="st-subtitle"><?=esc($subtitle)?></div><div class="st-rule"><i></i></div></div>
          </div>
          <p class="stonio-note">Náhled pro inventář hry</p>
        </div>
        <div class="stonio-column"><p class="stonio-caption">Detailní karta</p>
          <div class="stonio-card stonio-detail">
            <div class="st-head"><b>STONIO</b><span class="st-rarity"><?=stonio_icon('star')?> <?=esc($rarity)?></span></div>
            <div class="st-hero">
              <svg class="st-landscape" viewBox="0 0 480 250" preserveAspectRatio="xMidYMid slice" aria-hidden="true"><defs><linearGradient id="sky-<?=esc($id)?>" x2="0" y2="1"><stop stop-color="#7eb0c7"/><stop offset="1" stop-color="#f6e5bb"/></linearGradient></defs><rect width="480" height="250" fill="url(#sky-<?=esc($id)?>)"/><path d="M0 146 Q48 91 105 130 T216 113 Q271 77 333 128 T480 101V250H0Z" fill="#80957a"/><path d="M0 183 Q85 122 163 166 T305 154 T480 141V250H0Z" fill="#4d7350"/><path d="M0 217 Q84 184 173 213 T343 192 T480 206V250H0Z" fill="#304e32"/></svg>
              <?php if($hasStone):?><img src="<?=esc($stone)?>" alt="<?=esc('Ilustrace kamene – '.$name)?>"><?php else:?><span class="st-placeholder">Grafika kamene</span><?php endif;?>
            </div>
            <div class="st-title"><div class="st-name"><?=esc($name)?></div><div class="st-rule"><i></i></div><div class="st-subtitle"><?=esc($subtitle)?></div></div>
            <div class="st-content">
            <?php foreach($sections as $field=>$icon):?>
              <div class="st-info"><span class="st-icon"><?=stonio_icon($icon)?></span><div><h5><?=esc($record[$field]['heading']??'')?></h5><p><?=esc($record[$field]['text']??'')?></p></div></div>
            <?php endforeach;?>
              <div class="st-info st-trivia"><span class="st-icon"><?=stonio_icon('bulb')?></span><div><h5>Věděli jste?</h5><p><?=esc($record['trivia']??'')?></p></div></div>
              <div class="st-location"><span class="st-icon"><?=stonio_icon('pin')?></span><div><b><?=esc($record['municipality']??'')?></b> · <?=esc($record['region']??'')?> · <?=esc($record['country']??'')?></div></div>
              <div class="st-location"><span class="st-icon"><?=stonio_icon('map')?></span><div><b>GPS: <?=esc($lat)?>, <?=esc($lon)?></b><small>Poloha hradu</small></div></div>
            </div>
            <div class="st-foot"><div class="st-rule"><i></i></div><div class="st-collection">SBÍRKA HRADY A ZÁMKY</div><p>Skutečný kámen s laserovým gravírováním</p>
              <div class="st-buy" aria-label="Neaktivní náhled tlačítka koupit"><?=stonio_icon('bag')?> Koupit kámen <span>›</span></div><small>Přejít do obchodu</small>
              <div class="st-share" aria-label="Neaktivní náhled tlačítka sdílet"><?=stonio_icon('share')?> Sdílet s přáteli</div>
              <small>Koncept STONIO · ilustrativní krajina</small>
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
