<?php
declare(strict_types=1);

const STONIO_LEASE_SECONDS = 240;
const STONIO_MODES = ['resume', 'repair', 'research', 'gps', 'draft', 'review', 'art', 'motif', 'render'];
const STONIO_STAGES = ['research', 'gps', 'draft', 'review', 'art', 'motif', 'render', 'delivery', 'export'];
const STONIO_ASSETS = ['stone', 'engraving'];

function studio_key(mixed $value, int $length): bool {
    return is_string($value) && strlen($value) === $length && preg_match('/^[a-f0-9]+$/D', $value) === 1;
}

function studio_time(int $now): string {
    return gmdate('c', $now);
}

function studio_atomic(string $path, string $bytes): void {
    $temp = tempnam(dirname($path), 'stonio-');
    if ($temp === false) {
        throw new RuntimeException('storage');
    }
    try {
        $file = fopen($temp, 'wb');
        if (!$file) {
            throw new RuntimeException('storage');
        }
        try {
            if (fwrite($file, $bytes) !== strlen($bytes) || !fflush($file)
                || (function_exists('fsync') && !fsync($file))) {
                throw new RuntimeException('storage');
            }
        } finally {
            fclose($file);
        }
        if (!rename($temp, $path)) {
            throw new RuntimeException('storage');
        }
    } finally {
        if (is_file($temp)) {
            unlink($temp);
        }
    }
}

function studio_queue(array &$state, string $castle, string $mode, bool $images, ?string $parent, int $now): bool {
    foreach ($state['jobs'] as $job) {
        if ($job['castle'] === $castle && in_array($job['status'], ['queued', 'running'], true)) {
            return false;
        }
    }
    $state['jobs'][bin2hex(random_bytes(12))] = [
        'castle' => $castle, 'mode' => $mode, 'images' => $images, 'parent' => $parent,
        'protocol' => 3, 'status' => 'queued', 'created' => studio_time($now),
    ];
    return true;
}

function studio_return_for_repair(array &$state, string $id, int $now): bool {
    $job = $state['jobs'][$id] ?? null;
    if (!is_array($job) || !in_array($job['status'], ['review', 'needs_review', 'approved', 'rejected'], true)) {
        return false;
    }
    // Replayed POSTs reuse the same successor instead of buying another repair.
    if (isset($job['repair_job'], $state['jobs'][$job['repair_job']])) return true;
    $record = $job['record'] ?? [];
    $mode = !empty($record['omissions']) || !empty($record['review_issues']) ? 'repair' : 'review';
    // Returning text must not silently order new paid graphics.
    if (!studio_queue($state, $job['castle'], $mode, false, $id, $now)) return false;
    $next = array_key_last($state['jobs']);
    $state['jobs'][$id]['status'] = 'rejected';
    $state['jobs'][$id]['returned_at'] = studio_time($now);
    $state['jobs'][$id]['repair_job'] = $next;
    return true;
}

function studio_public_progress(mixed $value): array {
    $out = [];
    foreach (is_array($value) ? $value : [] as $stage => $event) {
        if (!in_array($stage, STONIO_STAGES, true) || !is_array($event)) {
            continue;
        }
        $status = $event['state'] ?? '';
        if (!in_array($status, ['checking', 'running', 'reused', 'done', 'blocked', 'failed', 'invalid', 'uncertain', 'rejected', 'waiting'], true)) {
            continue;
        }
        $out[$stage] = [
            'state' => $status, 'attempt' => max(1, min(3, (int)($event['attempt'] ?? 1))),
            'at' => studio_short($event['at'] ?? ''),
            'error' => studio_code($event['error'] ?? null),
        ];
    }
    return $out;
}

function studio_short(mixed $value): string {
    return is_string($value) ? substr($value, 0, 100) : '';
}

function studio_error_text(?string $code): string {
    return [
        'provider_credit_balance_exhausted' => 'OpenAI API: vyčerpaný kredit. Doplňte kredit a spusťte worker s --resume-provider.',
        'provider_insufficient_quota' => 'OpenAI API: nedostatečná kvóta nebo kredit. Zkontrolujte účtování a limity; poté worker spusťte s --resume-provider.',
        'provider_usage_limit_exceeded' => 'OpenAI API: dosažen limit využití účtu. Po úpravě limitu spusťte worker s --resume-provider.',
        'provider_organization_usage_limit_exceeded' => 'OpenAI API: dosažen schválený limit organizace. Po jeho úpravě spusťte worker s --resume-provider.',
        'provider_organization_spend_limit_exceeded' => 'OpenAI API: dosažen rozpočtový limit organizace. Po jeho úpravě spusťte worker s --resume-provider.',
        'provider_project_spend_limit_exceeded' => 'OpenAI API: dosažen rozpočtový limit projektu. Po jeho úpravě spusťte worker s --resume-provider.',
        'provider_api_key_spend_limit_exceeded' => 'OpenAI API: dosažen rozpočtový limit API klíče. Po jeho úpravě spusťte worker s --resume-provider.',
        'provider_rate_limit' => 'OpenAI API: dočasný limit požadavků nebo tokenů. Worker opakuje pouze odmítnuté volání s omezeným čekáním.',
        'provider_http_429' => 'OpenAI API odmítlo požadavek (429). Starší záznam nerozlišuje kredit a dočasný limit; ověřte konkrétní error.code v logu API.',
        'provider_http_401' => 'OpenAI API odmítlo klíč. Zkontrolujte OPENAI_API_KEY workeru.',
        'provider_http_403' => 'OpenAI API odmítlo přístup. Zkontrolujte oprávnění projektu a modelu.',
        'codex_not_installed' => 'Na počítači workeru chybí Codex CLI. Spusťte Nastavit-Codex.ps1.',
        'codex_upgrade_required' => 'Aktualizujte Codex CLI pomocí npm install -g @openai/codex.',
        'codex_chatgpt_login_required' => 'Codex vyžaduje přihlášení přes ChatGPT, nikoli API klíč. Spusťte codex login.',
        'codex_login_required' => 'Přihlášení Codexu je třeba obnovit. Poté spusťte worker s --resume-codex.',
        'codex_usage_limit' => 'Byl dosažen limit předplatného ChatGPT. Po obnovení limitu spusťte worker s --resume-codex.',
        'codex_paused' => 'Codex je pozastavený kvůli přihlášení nebo limitu. Důvod je uložený u workeru.',
        'codex_timeout' => 'Codex neodpověděl v časovém limitu. Stejný nejasný běh se automaticky neopakuje.',
        'codex_execution_failed' => 'Úloha Codexu selhala. Uložené podklady zůstaly zachované.',
        'codex_incomplete' => 'Codex nedokončil strukturovanou odpověď. Výsledek nebyl schválen.',
        'image_api_disabled' => 'Generování nových obrázků přes placené API je vypnuté. Text a uložená grafika zůstávají dostupné.',
        'gps_browser_package_missing' => 'GPS prohlížeč vyžaduje aktualizaci závislostí workeru: pip install -r requirements.txt.',
        'gps_browser_configuration' => 'Nastavení GPS prohlížeče není platné. Podporováno je msedge, chrome nebo chromium.',
        'gps_browser_start_failed' => 'GPS prohlížeč nelze spustit. Na Windows použijte Edge nebo Chrome; pro Chromium spusťte python -m playwright install chromium.',
        'gps_browser_blocked' => 'Mapa vyžaduje ověření člověkem nebo odmítla automatické dotazy. Automatické pokusy jsou na 24 hodin zastavené.',
        'gps_browser_identity' => 'Nalezený bod nebo jeho obec neodpovídá požadovanému hradu.',
        'gps_browser_ambiguous' => 'Mapa nabídla více stejnojmenných objektů. GPS nebyla vybrána odhadem.',
        'gps_browser_no_result' => 'Mapa nevrátila ověřitelný objekt hradu.',
        'gps_browser_timeout' => 'Mapa v časovém limitu neposkytla ověřitelný bod hradu.',
        'gps_browser_unavailable' => 'Mapu se z workeru nepodařilo načíst. Uložené důkazy zůstávají zachované.',
        'budget_configuration_required' => 'Pro zvolený model chybí sazby nebo je rozpočet vypnutý.',
        'project_budget_exhausted' => 'Celkový rozpočet projektu nedovoluje další placený krok.',
        'budget_exhausted' => 'Úloha dosáhla limitu nákladů nebo počtu volání.',
        'content_incomplete' => 'Zakázka není dokončená. Uložen je pracovní stav s důvody blokace.',
        'no_new_evidence' => 'Cílené hledání nepřineslo další ověřitelné podklady. Chybějící údaje budou výslovně vynechány.',
        'previous_charge_uncertain' => 'Zaúčtování předchozího volání vyžaduje kontrolu.',
        'lease_lost' => 'Úloha byla zrušena nebo worker ztratil její vlastnictví.',
    ][$code ?? ''] ?? ($code ?? 'Neznámá chyba');
}

function studio_project_budget(mixed $value): array {
    if (!is_array($value)) return [];
    $out = [];
    foreach (['limit_czk', 'accounted_czk', 'remaining_czk'] as $field) {
        $number = $value[$field] ?? null;
        if (!is_numeric($number) || !is_finite((float)$number) || (float)$number < 0) return [];
        $out[$field] = (float)$number;
    }
    $target = $value['target_items'] ?? null;
    if (!is_int($target) || $target < 1 || $target > 1000000) return [];
    $out['target_items'] = $target;
    return $out;
}

function studio_code(mixed $value): ?string {
    return is_string($value) && preg_match('/^[a-z0-9_]{1,60}$/D', $value) ? $value : null;
}

function studio_usage(mixed $value): array {
    $out = [];
    foreach (array_slice(is_array($value) ? $value : [], 0, 20) as $entry) {
        if (!is_array($entry) || !in_array($entry['stage'] ?? null, STONIO_STAGES, true)
            || !is_string($entry['model'] ?? null) || !preg_match('/^[a-zA-Z0-9._-]{1,80}$/D', $entry['model'])) {
            continue;
        }
        $usage = [];
        foreach (['input_tokens', 'output_tokens', 'cached_input_tokens', 'image_input_tokens',
                  'image_output_tokens', 'web_calls', 'image_calls'] as $key) {
            $count = $entry['usage'][$key] ?? null;
            if (is_int($count) && $count >= 0) {
                $usage[$key] = $count;
            }
        }
        $reserved = $entry['reserved_usd'] ?? null;
        $estimated = $entry['estimated_usd'] ?? null;
        $out[] = [
            'stage' => $entry['stage'], 'model' => $entry['model'], 'state' => studio_code($entry['state'] ?? null),
            'billing' => ($entry['billing'] ?? 'api') === 'chatgpt' ? 'chatgpt' : 'api',
            'started' => studio_short($entry['started'] ?? ''), 'finished' => studio_short($entry['finished'] ?? ''),
            'reserved_usd' => is_numeric($reserved) && (float)$reserved >= 0 ? (float)$reserved : null,
            'estimated_usd' => is_numeric($estimated) && (float)$estimated >= 0 ? (float)$estimated : null,
            'usage' => $usage, 'error' => studio_code($entry['error'] ?? null),
        ];
    }
    return $out;
}

function studio_claim(array &$state, array $items, string $worker, int $now): array {
    $selected = null;
    foreach ($state['jobs'] as $id => $job) {
        if (($job['protocol'] ?? null) === 3 && $job['status'] === 'running'
            && ($job['worker_id'] ?? null) === $worker) {
            $selected = $id;
            break;
        }
        if ($selected === null && $job['status'] === 'queued' && isset($items[$job['castle']])) {
            $selected = $id;
        }
    }
    if ($selected === null) {
        return ['protocol' => 3, 'job' => null];
    }
    $job = &$state['jobs'][$selected];
    if ($job['status'] === 'queued') {
        $job['status'] = 'running';
        $job['protocol'] = 3;
        $job['lease'] = bin2hex(random_bytes(24));
        $job['worker_id'] = $worker;
        $job['started'] = studio_time($now);
    }
    $job['lease_until'] = $now + STONIO_LEASE_SECONDS;
    $job['heartbeat'] = studio_time($now);
    return ['protocol' => 3, 'job' => [
        'id' => $selected, 'item' => $items[$job['castle']], 'images' => ($job['images'] ?? false) === true,
        'mode' => $job['mode'] ?? 'resume', 'lease' => $job['lease'],
    ]];
}

function studio_apply_approval(array &$job, string $action, int $now, string $private, string $id): bool {
    if (!isset($job['record']) || ($job['record']['status'] ?? '') !== 'ai_reviewed'
        || !studio_content_complete($job['record'])
        || !in_array($job['status'], ['review', 'approved'], true)) {
        return false;
    }
    $record = &$job['record'];
    $hasArt = $action !== 'approve' && studio_art_valid($job, $private, $id);
    if ($action === 'approve') {
        $job['status'] = 'approved';
        $record['human_reviewed'] = true;
    } elseif ($action === 'approve_art' && $hasArt) {
        $record['art_reviewed'] = true;
    } elseif ($action === 'approve_production' && $hasArt && ($record['human_reviewed'] ?? false) === true
              && ($record['art_reviewed'] ?? false) === true) {
        $record['engraving_production_ready'] = true;
    } else {
        return false;
    }
    $job['approval_log'][] = [
        'gate' => $action, 'at' => studio_time($now), 'content_revision' => $record['content_revision'] ?? null,
        'art_revision' => $record['art_revision'] ?? null,
    ];
    return true;
}

function studio_art_valid(array $job, string $private, string $id): bool {
    if (($job['record']['schema_version'] ?? '') !== '0.3.0'
        || !studio_key($job['record']['art_revision'] ?? null, 64) || !studio_key($id, 24)) {
        return false;
    }
    foreach (STONIO_ASSETS as $name) {
        $asset = $job['record']['asset_manifest'][$name] ?? [];
        $path = $private.'/'.$id.'-'.$name.'.png';
        if (empty($job['assets'][$name]) || ($asset['status'] ?? '') !== 'ready'
            || !studio_key($asset['sha256'] ?? null, 64) || !is_file($path)
            || filesize($path) !== ($asset['bytes'] ?? null)
            || !hash_equals($asset['sha256'], (string)hash_file('sha256', $path))) {
            return false;
        }
    }
    return true;
}

function studio_export(array $state, string $kind, string $private): array {
    $rows = [];
    foreach ($state['jobs'] as $id => $job) {
        if ($job['status'] !== 'approved' || ($job['record']['human_reviewed'] ?? false) !== true
            || !studio_content_complete($job['record'])) {
            continue;
        }
        if ($kind === 'release' && (($job['record']['art_reviewed'] ?? false) !== true
            || ($job['record']['engraving_production_ready'] ?? false) !== true
            || !studio_art_valid($job, $private, $id))) {
            continue;
        }
        $row = $job['record'];
        if ($kind === 'release') {
            $row['release_status'] = 'release_ready';
            $row['studio_job'] = $id;
            $row['approval_log'] = $job['approval_log'] ?? [];
        }
        $rows[$job['castle']] = $row;
    }
    return array_values($rows);
}

function studio_png(mixed $base64, array $metadata): ?string {
    if (!is_string($base64) || strlen($base64) > 5_333_336 || !studio_key($metadata['sha256'] ?? null, 64)) {
        return null;
    }
    $bytes = base64_decode($base64, true);
    if ($bytes === false || strlen($bytes) > 4_000_000 || ($metadata['bytes'] ?? null) !== strlen($bytes)
        || !hash_equals($metadata['sha256'], hash('sha256', $bytes))) {
        return null;
    }
    $info = @getimagesizefromstring($bytes);
    return $info && $info[0] === 1024 && $info[1] === 1024 && $info[2] === IMAGETYPE_PNG ? $bytes : null;
}

function studio_author_work(array $job, string $private, string $id): ?array {
    if (is_array($job['record']['author_work'] ?? null)) return $job['record']['author_work'];
    $expected = $job['author_work_sha256'] ?? null;
    if (!studio_key($id, 24) || !studio_key($expected, 64)) return null;
    $path = $private.'/'.$id.'-author-work.json';
    if (!is_file($path)) return null;
    $bytes = file_get_contents($path);
    if ($bytes === false || !hash_equals($expected, hash('sha256', $bytes))) return null;
    $work = json_decode($bytes, true);
    return is_array($work) ? $work : null;
}

function studio_content_complete(array $record): bool {
    return ($record['completeness'] ?? 'complete') === 'complete' && empty($record['omissions']);
}

function studio_declared_content(array $record): bool {
    if (!isset($record['completeness'])) return true; // Archived protocol-3 deliveries.
    if (!in_array($record['completeness'], ['complete','with_omissions'], true)) return false;
    $omissions=$record['omissions']??[];
    if (!is_array($omissions)||!array_is_list($omissions)||count($omissions)>10) return false;
    $optional=['subtitle','municipality','region','country','history','story','highlights','trivia','gps','appearance'];
    $declared=[];
    foreach($omissions as $entry) {
        if(!is_array($entry)||!in_array($entry['field']??null,$optional,true)
           ||!is_string($entry['reason']??null)||trim($entry['reason'])===''||strlen($entry['reason'])>1600
           ||!is_int($entry['attempts']??null)||$entry['attempts']<1||$entry['attempts']>3
           ||isset($declared[$entry['field']])) return false;
        $declared[$entry['field']]=true;
    }
    if(($record['completeness']==='with_omissions')!==($declared!==[])) return false;
    // Work in progress is saved as a checkpoint, not a successful publishable card.
    if(($record['status']??'')!=='ai_reviewed') return true;
    if(!is_string($record['name']??null)||trim($record['name'])==='') return false;
    foreach($optional as $field) {
        $present=$field==='gps' ? isset($record['latitude'],$record['longitude']) : isset($record[$field]);
        if(isset($declared[$field])===$present) return false;
    }
    return true;
}

function studio_result(array $job, mixed $result): ?array {
    if (!is_array($result)) {
        return null;
    }
    $record = $result['record'] ?? null;
    $error = $result['error'] ?? null;
    $outcome = $result['outcome'] ?? null;
    if (!in_array($outcome, ['success', 'partial', 'error'], true)
        || ($outcome === 'success' && (!is_array($record) || $error !== null))
        || ($outcome === 'partial' && (!is_array($record) || !is_array($error)))
        || ($outcome === 'error' && ($record !== null || !is_array($error)))) {
        return null;
    }
    if ($error !== null && (!studio_code($error['code'] ?? null) || !is_bool($error['retryable'] ?? null)
        || (isset($error['stage']) && !in_array($error['stage'], STONIO_STAGES, true)))) {
        return null;
    }
    if ($record !== null && (($record['id'] ?? null) !== $job['castle']
        || ($record['schema_version'] ?? '') !== '0.3.0' || !studio_key($record['content_revision'] ?? null, 64)
        || !in_array($record['status'] ?? null, ['ai_reviewed', 'needs_review'], true))) {
        return null;
    }
    if($record !== null && !studio_declared_content($record)) return null;
    // Older saved deliveries called any record a success. Normalize that without losing its checkpoint.
    if ($record !== null && (($record['status'] ?? '') === 'needs_review'
        || !studio_content_complete($record)) && $outcome === 'success') {
        $outcome = 'partial';
        $error = ['code'=>'content_incomplete','stage'=>'review','retryable'=>false];
    }
    $manifest = $result['manifest'] ?? null;
    $assets = $result['assets'] ?? null;
    if (!is_array($manifest) || !is_array($assets) || array_diff(array_keys($manifest), STONIO_ASSETS)
        || array_diff(array_keys($assets), STONIO_ASSETS)) {
        return null;
    }
    $expectsArt = in_array($job['mode'] ?? '', ['motif', 'render'], true)
        || (($job['images'] ?? false) === true && in_array($job['mode'] ?? 'resume', ['resume', 'repair'], true));
    if (($expectsArt && count($manifest) !== 2)
        || (!$expectsArt && $manifest && count($manifest) !== 2)) {
        return null;
    }
    $decoded = [];
    foreach ($manifest as $name => $meta) {
        if (!is_array($meta) || !studio_code($meta['status'] ?? null)) {
            return null;
        }
        if ($meta['status'] === 'ready') {
            $data = studio_png($assets[$name] ?? null, $meta);
            if ($data === null || ($record['status'] ?? null) !== 'ai_reviewed'
                || !studio_key($record['art_revision'] ?? null, 64)) {
                return null;
            }
            $decoded[$name] = $data;
        } elseif (isset($assets[$name])) {
            return null;
        }
    }
    if (count($decoded) !== count($assets) || ($outcome === 'success' && $expectsArt
        && ($record['status'] ?? null) === 'ai_reviewed' && count($decoded) !== 2)) {
        return null;
    }
    // Text steps may carry an already saved pair, with the same checks as a graphics delivery.
    if (!$expectsArt && $manifest && count($decoded) !== 2) return null;
    if ($record !== null) {
        if (!studio_content_complete($record)) $record['status'] = 'needs_review';
        $record['asset_manifest'] = $manifest;
        $record['human_reviewed'] = false;
        $record['art_reviewed'] = false;
        $record['engraving_production_ready'] = false;
    }
    return ['record' => $record, 'error' => $error, 'outcome' => $outcome, 'manifest' => $manifest,
            'decoded' => $decoded, 'usage' => studio_usage($result['usage'] ?? []),
            'progress' => studio_public_progress($result['progress'] ?? [])];
}

function studio_worker(array &$state, array $input, array $items, string $private, int $now): array {
    $worker = $input['worker_id'] ?? null;
    $action = $input['action'] ?? null;
    if (($input['protocol'] ?? null) !== 3 || !studio_key($worker, 32)) {
        return [426, ['error' => 'protocol']];
    }
    if ($action === 'claim') {
        $state['worker_seen'] = studio_time($now);
        if ($budget = studio_project_budget($input['project_budget'] ?? null)) $state['project_budget'] = $budget;
        return [200, studio_claim($state, $items, $worker, $now)];
    }
    $id = $input['id'] ?? null;
    $lease = $input['lease'] ?? null;
    if (!studio_key($id, 24) || !studio_key($lease, 48) || !isset($state['jobs'][$id])) {
        return [404, ['error' => 'job']];
    }
    $job = &$state['jobs'][$id];
    $leaseHash = hash('sha256', $lease);
    $sameWorker = ($job['worker_id'] ?? null) === $worker;
    $owned = $sameWorker && $job['status'] === 'running' && hash_equals($job['lease'] ?? '', $lease);
    $delivered = $sameWorker && hash_equals($job['finished_lease'] ?? '', $leaseHash);
    $cancelled = $sameWorker && $job['status'] === 'cancelled'
        && hash_equals($job['cancelled_lease'] ?? '', $leaseHash);
    if ($action === 'heartbeat' || $action === 'resume') {
        if ($owned) {
            $job['lease_until'] = $now + STONIO_LEASE_SECONDS;
            $job['heartbeat'] = $state['worker_seen'] = studio_time($now);
            if ($budget = studio_project_budget($input['project_budget'] ?? null)) $state['project_budget'] = $budget;
            if ($action === 'heartbeat') {
                $job['progress'] = studio_public_progress($input['progress'] ?? []);
                $job['usage'] = studio_usage($input['usage'] ?? []);
            }
        }
        return [200, ['id' => $id, 'owned' => $owned, 'terminal' => $delivered || $cancelled]];
    }
    $delivery = $input['delivery_id'] ?? null;
    if ($action !== 'finish' || !studio_key($delivery, 64)) {
        return [400, ['error' => 'action']];
    }
    $receipt = ['id' => $id, 'delivery_id' => $delivery];
    if ($cancelled) {
        return [200, $receipt + ['receipt' => 'cancelled']];
    }
    if ($delivered && ($job['delivery_id'] ?? null) === $delivery) {
        return [200, $receipt + ['receipt' => 'already_stored']];
    }
    if (!$owned) {
        return [409, ['error' => 'lease_mismatch']];
    }
    $result = studio_result($job, $input['result'] ?? null);
    if ($result === null) {
        return [422, ['error' => 'result_contract']];
    }
    foreach ($result['decoded'] as $name => $bytes) {
        studio_atomic($private.'/'.$id.'-'.$name.'.png', $bytes);
        $job['assets'][$name] = true;
    }
    if (is_array($result['record']['author_work'] ?? null)) {
        $workBytes = json_encode($result['record']['author_work'],
            JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
        studio_atomic($private.'/'.$id.'-author-work.json', $workBytes);
        $job['author_work_sha256'] = hash('sha256', $workBytes);
        unset($result['record']['author_work']);
    }
    $job['record'] = $result['record'];
    $job['error'] = $result['error'];
    $job['outcome'] = $result['outcome'];
    $job['asset_manifest'] = $result['manifest'];
    $job['usage'] = $result['usage'];
    $job['progress'] = $result['progress'];
    $job['progress']['delivery'] = ['state' => 'done', 'attempt' => 1, 'at' => studio_time($now), 'error' => null];
    $job['status'] = $result['record'] === null ? 'error'
        : ($result['record']['status'] === 'ai_reviewed' ? 'review' : 'needs_review');
    $job['finished'] = $state['worker_seen'] = studio_time($now);
    if ($budget = studio_project_budget($input['project_budget'] ?? null)) $state['project_budget'] = $budget;
    $job['finished_lease'] = $leaseHash;
    $job['delivery_id'] = $delivery;
    unset($job['lease'], $job['lease_until']);
    return [200, $receipt + ['receipt' => 'stored']];
}
