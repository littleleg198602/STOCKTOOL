# Soukromé STONIO Studio v0.3

Modul je v `site/studio-s7n4k2/` a používá přihlášení heslem, oddělený token workeru, HTTPS, ochranu CSRF a privátní úložiště mimo www. Ponechte stávající `stonio/config.php`, `state.json` a obrazové soubory v původním privátním adresáři. Generátor konfigurace pro novou instalaci je `php scripts/stonio-config.php`.

Aktualizaci připravte současně s Python workerem v0.3. Starý worker má před výměnou dokončit úlohy a doručení. Nový worker se Studiem používají protokol 3 a trvalou identitu workeru. Modul lze nasadit ručně přes dosavadní zabezpečený postup pro StockTool. Workflow nasazení se spouští výhradně ručně. Ostatní moduly nevyžadují změny.

## Ovládání

- Nová úloha může pokračovat z uložených kroků. Každý archivovaný výsledek nabízí cílenou opravu nebo jeden samostatný krok. Pracuje se s aktuálním stavem zvoleného hradu ve workeru.
- Samostatný krok `GPS agent` hledá polohu hradu s preferencí Google Maps a nezávislým potvrzením. Karta po změně GPS čeká na kontrolu stávajícím kontrolorem. V přehledu jsou vidět zdroje, případné výtky a náklady tohoto kroku.
- Živá sekce ukazuje čas posledního kontaktu, kroky agentů, stav obnovy, tokeny, rezervace a dostupné odhady ceny. U nedostupné spotřeby zobrazí chybějící odhad.
- AI kontrola pouze otevře lidské posouzení. Text, grafika a rytina pro výrobu mají samostatná tlačítka. Výrobní export vyžaduje všechna tři lidská rozhodnutí a oba ověřené soubory. Starší schválené záznamy zůstávají v exportu schváleného textu.
- Zrušením se uzavře lease. Volání, které poskytovatel právě zpracovává, může doběhnout. Další placené volání vyžaduje čerstvé potvrzení vlastnictví.

Offline kontrola je `php tests/stonio_studio_test.php` a `node --check site/studio-s7n4k2/studio.js`. Je také součástí GitHub Actions pro změny modulu Studio.

Funkční ověření doplněného GPS agenta provádí uživatel. Komit tohoto doplnění přeskakuje automatické testovací běhy. Kontrola přípravy zahrnuje čtení kódu a syntaxi.

Studio nově zobrazuje společný limit projektu v Kč, započtené odhady a aktivní rezervace i zůstatek. Výchozí profil workeru je 2 500 Kč s cílem 2 000 hradů. Limit se eviduje napříč novými úlohami a opakováním. Pokud je nutné doplnit cenu jiného modelu nebo je limit vyčerpaný, Studio zobrazí českou zprávu. Dosažení cílové průměrné ceny včetně grafiky je předmětem uživatelského ověření.

## Automatické vrácení textu k opravě (10. 12. 2026)

Původní akce „Vrátit k opravě“ pouze změnila stav výsledku na `rejected` a nevytvářela žádnou úlohu pro worker. Proto se po kliknutí nic dalšího nedělo. Akce nově v témže zamčeném zápisu založí navazující úlohu s odkazem na původní záznam. Pokud má karta vynechané údaje nebo výtky, použije `repair`; u úplného textu tlačítko výslovně nabízí novou AI kontrolu (`review`). Opravený výsledek má vlastní nové schvalování, původní text a obrázky zůstávají archivem.

Vrácení textu neobjednává další grafiku (`images=false`). Formulář uvádí, že navazující AI kroky mohou čerpat běžný rozpočet, a vyžaduje spuštěný worker. Opakované odeslání stejného požadavku používá existující navazující úlohu. Pokud pro hrad již běží jiná úloha, nová se nevytvoří a původní stav se nezmění. Dříve vrácený záznam bez navazující úlohy lze po aktualizaci odeslat znovu tlačítkem. Rodič zobrazuje odkaz na navazující úlohu v nejnovější stránce seznamu.

Přihlášení, CSRF, token workeru, soukromé soubory a oddělená lidská/grafická/výrobní schválení se nemění. Změna vyžaduje ruční aktualizaci webu; commit ani ověření nespouštějí Forpsi deploy.

Ověření přípravy: syntaxe obou PHP souborů a rozšířeného testovacího souboru prošla parserem PHP 8.2 (`php-parser`). Nativní PHP v přípravném prostředí nebylo dostupné, proto nebyl spuštěn `php -l` ani sada stavových scénářů. Přidané offline scénáře v `tests/stonio_studio_test.php` pokrývají zařazení a převzetí opravy workerem, uchování archivu, zákaz nové grafiky, opakovaný POST, starý vrácený záznam, novou kontrolu úplného textu a kolizi s aktivní úlohou. Živý web, placené AI ani automatické nasazení nebyly spuštěny.

## Rozhovor autora a kontrolora ve v0.4

Větev `dev/stonio-v0.4` zobrazuje doplňkovou část záznamu `author_work`. Obsahuje verzi průchodu, souvislý pracovní přehled, použitý model, jednotlivé odpovědi, výtky a zdrojové odkazy. Text odpovědí se vykresluje jako escapovaný text uvnitř rozbalovacího panelu. Stav ověření a schválení se odvozuje ze stávajícího výsledku karty. Worker ukládá úplný rozhovor také místně a dodává jej s výsledkem úlohy. Protokol doručení je 3 a schéma záznamu 0.3.0. Aktualizaci modulu provádí uživatel stávajícím ručním postupem.

Při doručení se rozhovor uloží do soukromého souboru podle ID úlohy. Hlavní stav úloh obsahuje jeho kontrolní součet. Přihlášená stránka načítá rozhovor podle ID úlohy a ověří hash. Úplný záznam zobrazený ve Studiu jej znovu připojí k exportu pro diagnostiku. Záloha soukromé složky zahrnuje také tyto soubory.

## Ruční kontrola označená na kartě

Karta nyní skládá dostupný obsah se zachovanými pracovními návrhy. U neověřeného oddílu zobrazuje rozbalovací výstrahu „⚠ Neověřeno — zkontrolovat ručně“ a důvod. Text načítá z draft_candidates, starších omitted_drafts nebo dostupného rozhovoru autora. Pozorovaný mapový bod má stejnou výstrahu; pro chybějící souřadnice zůstává vysvětlující řádek GPS. Zobrazení pracuje s kopií dat pro náhled. Samostatnou evidenci mají ověřená tvrzení, nálezy a lidská schválení. Prošly scénáře obnovení textu, escapování a bodu z mapového odkazu v sadě 52 PHP kontrol.

## Audit společných pravidel 11. 12. 2026

Vývojová větev rozlišuje explicitní odmítnutí API, nedostatek kreditu/kvóty a dočasný limit. Stavy waiting/rejected jsou viditelné v živém postupu; staré provider_http_429 neumožňuje zpětně určit kredit. Worker při billingové chybě doručí zachovanou práci a zastaví přebírání dalších úloh. Po vyřešení účtu lze pauzu zrušit spuštěním python worker.py --resume-provider. Rate-limit opakování má omezený počet, respektuje Retry-After a společnou čekací dobu před další úlohou. Žádné automatické dobíjení ani změna rozpočtu.

Stejné pravidlo zachování pracovního textu a výstrahy nyní pokrývá všechny veřejné oddíly i staré exporty bez metadat o vynechání. Worker obsahuje audit_pilot.py pro přehled všech 20 skutečných výsledků; chybějící údaje nebo samotné placeholdery nesplňují jeho PASS. Skutečné výsledky nejsou dostupné v tomto vývojovém prostředí, takže dokončení pilotu zatím není ověřeno.
