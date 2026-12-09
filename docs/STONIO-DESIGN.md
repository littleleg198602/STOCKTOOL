# STONIO – předloha a pracovní návrhy

Vizuální referenci dodanou uživatelem dne 9. 12. 2026 uchovává soukromý repozitář STONIO v `design/approved-reference-20261209.png`. Specifikace a otevřená omezení jsou v jeho `DESIGN.md`.

Studio používá kompaktní pergamenovou kartu se zlatým rámem, rostlinnými rohy a fotografickým pozadím Bezdězu. Kopie fotografie `site/studio-s7n4k2/card-backdrop-bezdez.jpg` je nezměněný snímek od Lovecz, public domain, původem z https://commons.wikimedia.org/wiki/File:Bezd%C4%9Bz_castle.JPG. Jeho SHA-256 je `776622fc4c921fbfde0540693cb8e0a133c103e370e617d51a165b0aca96e03c`. Tato změna negeneruje fotorealistický kámen ani neoznačuje grafiku jako vizuálně schválenou.

Neúplný nebo neověřený záznam dostává pracovní přehled dostupného textu a chybějících polí. Celá starší karta zůstává samostatným archivním náhledem se svým původním chráněným obrázkem. Výběr archivu kontroluje shodný hrad, čas, úplnost a existenci platného PNG. Nezapisuje do stavu ani do schválení.

Textový výsledek může obsahovat již existující dvojici obrázků v0.3. Oba soubory nadále potřebují správné rozměry a kontrolní součty. Neúplná volitelná dvojice je odmítnuta. Lidské, grafické a výrobní schválení se při příjmu výsledku obnovuje na neschváleno.

Ověření proběhlo offline. Prošlo 32 scénářů PHP a dva cílené testy Pythonu ve STONIO. Automatické vizuální porovnání neproběhlo, protože nebyl dostupný prohlížeč Chromium. Placená API ani automatický deploy na Forpsi se nespouštěly. Při ruční aktualizaci je třeba nasadit Studio před restartem nového workeru.

## Následné upřesnění automatického dokončení

Uživatel požaduje automatické dohledávání a následně kartu z ověřeného obsahu i tehdy, když některý volitelný údaj nelze doložit. Aktuální Studio proto přijímá `complete` a `with_omissions`. Každé vynechané pole musí mít důvod, počet kol a nesmí současně obsahovat publikovaný text. Karta s výjimkami nemá prázdné oddíly ani prázdnou GPS. Neověřený pracovní stav zůstává oddělený a není úspěšnou zakázkou. Běžné vytvoření karty nevyžaduje ruční Pokračovat. Pokročilé opakování jednotlivého kroku zůstává volitelné. Lidské, grafické a výrobní brány se zachovávají.

## GPS přes prohlížeč

Worker čte ověřený pojmenovaný bod Google Maps přes izolovaný prohlížeč a ukládá důkaz soukromě. Studio zobrazuje zdrojový odkaz u GPS a podrobnosti v „Zdroj a kontrola GPS · mapový prohlížeč“. GPS krok nemá Places API ani další modelové volání; v přehledu není vykazován jako placené hledání. Textová AI kontrola celého záznamu zůstává placená podle rozpočtu. Nové instalační chyby prohlížeče mají české vysvětlení. Přihlášení, token, soukromé cesty a ostatní aplikace se nemění. Nasazení zůstává ruční.
