'use strict';

const stages = {
  research: 'Rešerše', gps: 'GPS agent', draft: 'Historik', review: 'Kontrolor',
  art: 'Grafické zadání', motif: 'Obrazový model', render: 'Vykreslení',
  delivery: 'Uložení výsledku nebo pracovního stavu', export: 'Databáze',
};
const stepStates = {
  checking: 'Čeká na ověření', running: 'Běží', done: 'Hotovo', reused: 'Použit uložený výsledek',
  blocked: 'Zastaveno', failed: 'Chyba', invalid: 'Neplatný výstup', uncertain: 'Nejasný stav volání',
  rejected: 'Poskytovatel požadavek odmítl', waiting: 'Čeká na obnovení limitu',
};
const jobStates = {
  queued: 'Ve frontě', running: 'Běží', review: 'Po AI kontrole', needs_review: 'K opravě',
  approved: 'Text schválen', error: 'Chyba', rejected: 'Vráceno', cancelled: 'Zrušeno',
};
const amounts = new Intl.NumberFormat('cs-CZ', {
  style: 'currency', currency: 'USD', maximumFractionDigits: 6,
});
const crowns = new Intl.NumberFormat('cs-CZ', { style: 'currency', currency: 'CZK' });
const errors = {
  provider_credit_balance_exhausted: 'OpenAI API: vyčerpaný kredit. Doplňte kredit a spusťte worker s --resume-provider.',
  provider_insufficient_quota: 'OpenAI API: nedostatečná kvóta nebo kredit. Zkontrolujte účtování a limity; poté worker spusťte s --resume-provider.',
  provider_usage_limit_exceeded: 'OpenAI API: dosažen limit využití účtu. Po úpravě limitu spusťte worker s --resume-provider.',
  provider_organization_usage_limit_exceeded: 'OpenAI API: dosažen schválený limit organizace. Po jeho úpravě spusťte worker s --resume-provider.',
  provider_organization_spend_limit_exceeded: 'OpenAI API: dosažen rozpočtový limit organizace. Po jeho úpravě spusťte worker s --resume-provider.',
  provider_project_spend_limit_exceeded: 'OpenAI API: dosažen rozpočtový limit projektu. Po jeho úpravě spusťte worker s --resume-provider.',
  provider_api_key_spend_limit_exceeded: 'OpenAI API: dosažen rozpočtový limit API klíče. Po jeho úpravě spusťte worker s --resume-provider.',
  provider_rate_limit: 'OpenAI API: dočasný limit požadavků nebo tokenů. Worker opakuje pouze odmítnuté volání s omezeným čekáním.',
  provider_http_429: 'OpenAI API odmítlo požadavek (429). Starší záznam nerozlišuje kredit a dočasný limit; ověřte konkrétní error.code v logu API.',
  provider_http_401: 'OpenAI API odmítlo klíč. Zkontrolujte OPENAI_API_KEY workeru.',
  provider_http_403: 'OpenAI API odmítlo přístup. Zkontrolujte oprávnění projektu a modelu.',
  codex_not_installed: 'Na počítači workeru chybí Codex CLI. Spusťte Nastavit-Codex.ps1.',
  codex_upgrade_required: 'Aktualizujte Codex CLI pomocí npm install -g @openai/codex.',
  codex_chatgpt_login_required: 'Codex vyžaduje přihlášení přes ChatGPT, nikoli API klíč. Spusťte codex login.',
  codex_login_required: 'Přihlášení Codexu je třeba obnovit. Poté spusťte worker s --resume-codex.',
  codex_usage_limit: 'Byl dosažen limit předplatného ChatGPT. Po obnovení limitu spusťte worker s --resume-codex.',
  codex_paused: 'Codex je pozastavený kvůli přihlášení nebo limitu. Důvod je uložený u workeru.',
  codex_timeout: 'Codex neodpověděl v časovém limitu. Stejný nejasný běh se automaticky neopakuje.',
  codex_execution_failed: 'Úloha Codexu selhala. Uložené podklady zůstaly zachované.',
  codex_incomplete: 'Codex nedokončil strukturovanou odpověď. Výsledek nebyl schválen.',
  image_api_disabled: 'Generování nových obrázků přes placené API je vypnuté. Text a uložená grafika zůstávají dostupné.',

  gps_browser_package_missing: 'GPS prohlížeč vyžaduje aktualizaci závislostí workeru: pip install -r requirements.txt.',
  gps_browser_configuration: 'Nastavení GPS prohlížeče není platné. Podporováno je msedge, chrome nebo chromium.',
  gps_browser_start_failed: 'GPS prohlížeč nelze spustit. Na Windows použijte Edge nebo Chrome; pro Chromium spusťte python -m playwright install chromium.',
  gps_browser_blocked: 'Mapa vyžaduje ověření člověkem nebo odmítla automatické dotazy. Automatické pokusy jsou na 24 hodin zastavené.',
  gps_browser_identity: 'Nalezený bod nebo jeho obec neodpovídá požadovanému hradu.',
  gps_browser_ambiguous: 'Mapa nabídla více stejnojmenných objektů. GPS nebyla vybrána odhadem.',
  gps_browser_no_result: 'Mapa nevrátila ověřitelný objekt hradu.',
  gps_browser_timeout: 'Mapa v časovém limitu neposkytla ověřitelný bod hradu.',
  gps_browser_unavailable: 'Mapu se z workeru nepodařilo načíst. Uložené důkazy zůstávají zachované.',
  budget_configuration_required: 'Pro zvolený model chybí sazby nebo je rozpočet vypnutý.',
  project_budget_exhausted: 'Celkový rozpočet projektu nedovoluje další placený krok.',
  budget_exhausted: 'Úloha dosáhla limitu nákladů nebo počtu volání.',
  previous_charge_uncertain: 'Zaúčtování předchozího volání vyžaduje kontrolu.',
  lease_lost: 'Úloha byla zrušena nebo worker ztratil její vlastnictví.',
  content_incomplete: 'Zakázka není dokončená. Uložen je pracovní stav s důvody blokace.',
  no_new_evidence: 'Další hledání nepřineslo podklady. Nedoložené údaje se výslovně vynechají.',
};
const timestamp = value => value ? new Date(value).toLocaleString('cs-CZ') : 'zatím bez kontaktu';
const articles = [...document.querySelectorAll('[data-job]')];
const liveQuery = new URLSearchParams(location.search);
liveQuery.set('live', '1');

function row(container, parts) {
  const item = document.createElement('li');
  item.textContent = parts.filter(Boolean).join(' · ');
  container.append(item);
}

function update(article, live) {
  article.querySelector('[data-job-state]').textContent = jobStates[live.status] || live.status;
  article.querySelector('[data-heartbeat]').textContent = live.stale
    ? 'Worker se odmlčel. Čeká se na obnovení původního workeru.'
    : live.heartbeat ? 'Kontakt workeru ' + timestamp(live.heartbeat) : '';
  article.querySelector('[data-result]').hidden = article.dataset.status === live.status
    || ['queued', 'running'].includes(live.status);
  const progress = document.createElement('ul');
  for (const [stage, event] of Object.entries(live.progress)) {
    row(progress, [stages[stage], stepStates[event.state], stage === 'gps' ? 'prohlížeč / bez Places API' : '', 'kolo ' + event.attempt, errors[event.error] || event.error]);
  }
  article.querySelector('[data-progress]').replaceChildren(progress.childElementCount ? progress : '');
  const usage = document.createElement('ul');
  for (const entry of live.usage) {
    const tokens = entry.usage;
    row(usage, [
      stages[entry.stage], entry.model, stepStates[entry.state],
      tokens.input_tokens == null ? '' : 'vstup ' + tokens.input_tokens,
      tokens.output_tokens == null ? '' : 'výstup ' + tokens.output_tokens,
      tokens.web_calls == null ? '' : 'hledání ' + tokens.web_calls,
      entry.billing === 'chatgpt' ? 'předplatné ChatGPT' : entry.reserved_usd == null ? '' : 'rezervace ' + amounts.format(entry.reserved_usd),
      entry.billing === 'chatgpt' ? '' : entry.estimated_usd == null ? 'cena nedostupná' : 'odhad ' + amounts.format(entry.estimated_usd),
    ]);
  }
  const header = document.createElement('p');
  const api = live.usage.filter(entry => entry.billing !== 'chatgpt');
  const included = live.usage.length - api.length;
  const reserved = api.reduce((sum, entry) => sum + (entry.reserved_usd || 0), 0);
  const estimated = api.reduce((sum, entry) => sum + (entry.estimated_usd || 0), 0);
  const unknown = api.filter(entry => entry.estimated_usd == null).length;
  header.textContent = (included ? 'ChatGPT · ' + included + ' kroků v rámci předplatného' : '')
    + (included && api.length ? ' · ' : '')
    + (api.length ? 'API · rezervováno ' + amounts.format(reserved)
    + ' · odhad známých volání ' + amounts.format(estimated)
    + (unknown ? ' · cena nedostupná u ' + unknown : '') : '');
  const box = article.querySelector('[data-usage]');
  box.replaceChildren(...(usage.childElementCount ? [header, usage] : []));
}

async function refresh() {
  const status = document.getElementById('poll-status');
  try {
    const response = await fetch('?' + liveQuery, { cache: 'no-store', credentials: 'same-origin' });
    if (response.status === 401) {
      status.textContent = 'Přihlášení vypršelo. Obnov stránku.';
      return;
    }
    if (!response.ok) throw new Error('live');
    const data = await response.json();
    document.getElementById('worker-state').textContent = 'Poslední kontakt ' + timestamp(data.worker_seen);
    const budget = data.project_budget;
    document.getElementById('project-budget').textContent = budget
      ? 'Celkový limit ' + crowns.format(budget.limit_czk)
        + ' · odhad nákladů a rezervace ' + crowns.format(budget.accounted_czk)
        + ' · zbývá ' + crowns.format(budget.remaining_czk)
        + ' · cíl ' + budget.target_items + ' hradů'
      : '';
    for (const article of articles) {
      const job = data.jobs[article.dataset.job];
      if (job) update(article, job);
    }
    status.textContent = '';
  } catch {
    status.textContent = 'Živý stav není dostupný. Spojení se zkusí znovu.';
  }
  window.setTimeout(refresh, 5000);
}

refresh();
