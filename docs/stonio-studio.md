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
