# Backtesting 2.0 na StockTool.eu

## Aktivace na testovacím webu

1. Obvyklým ručním postupem přes `Deploy-StockTool.bat v3` nahraj současně celý obsah `site/` z hlavní větve. Web potřebuje nové PHP i JavaScript. Ověř v záhlaví verzi 2.0 a v nabídce šest strategií.
2. Nech dokončit synchronizaci akcií. Automatický agent v repozitáři kontroluje stažení skriptu po šesti hodinách. Starší instalace s lokální kopií Pythonu potřebují aktuální `scripts/stocktool_mt5_sync.py`. První doplnění je delší a odesílá nejvýše 300 svíček na jeden požadavek.
3. Pro indexy obnov běh `scripts/StockTool-MT5-MARKET-START.bat` s druhým MT5. V Market Data Manageru ověř přesné názvy indexů, D1, rozsah historie a časové značení. Výchozí US500 a NAS100 jsou upravitelné. Posun se vztahuje pouze na indexy. Kontroluj shodu obchodní seance i při změnách letního času.
4. Výchozí cíl pro D1 je 2 500 dokončených svíček včetně existujících instalací. U vlastního příkazu lze použít `--d1-bars 5000`. Rozsah omezuje historie dostupná v terminálu a u brokera. Při kratší historii se konektor pokusí doplnit zbytek po týdnu. Krátké testovací BAT soubory mají svůj menší rozsah.
5. Spusť test až po dokončení synchronizace. Změna seznamu akciových souborů, jejich velikosti či času změny během načítání ruší výsledek. Otisk metadat nemusí zachytit přepis se stejnou velikostí ve stejné sekundě. Data indexů se načítají odděleně.

## Co ověřit na skutečné historii

- Zvol všech šest strategií a stejné náklady jako v referenčním běhu. Přidej 1 D1 pro všech 30 kombinací. V tabulce PANIC porovnej směry u přesně stejných přijatých obchodů po nákladech. Samostatný PANIC LONG používá i jinak klasifikované případy paniky. Vzorky proto mohou mít jiný počet obchodů.
- U EXHAUSTION LONG projdi i 20 a 60 D1. Sleduj počet dnů vstupu a citlivost na pět nejlepších obchodů. Výsledek podle původního souhrnu je hypotéza vybraná zpětně. Pro nové ověření si zaznamenej nastavení předem a vyhraď dosud nevyhodnocené období.
- V přehledu indexů ověř počet spárovaných obchodů. Průměr strategie se počítá pouze pro páry, kde jsou obě ceny indexu k dispozici. Rozdíl s indexem LONG zahrnuje i odlišnou směrovou expozici u shortů. Režim se určuje ze závěru indexu v den signálu. Pokud index zavírá až po vstupu nebo jsou seance špatně spárované, filtr nepoužívej.
- U modelového účtu porovnej základní a dvojnásobné náklady, vynechané vstupy, stále otevřené pozice a ocenění poslední dostupnou cenou. Denní CSV patří k vybranému účtu. CSV obchodů obsahuje scénáře před aplikací limitů účtu. Syntetický propad v tabulce má jinou definici než denní propad účtu.
- Walk-forward vybírá horizont jen ze zadaných možností podle uzavřených obchodů. Výsledek je průměr na obchod. Dlouhé obchody mohou přesahovat celý testovací úsek. Prázdný úsek nedává odhad výnosu. Monte Carlo používá bloky výnosů téhož historického účtu a neověřuje samostatně predikční schopnost strategie.

Historie současných symbolů může vynechat zaniklé tituly. Model neověřuje splity, dividendy, historickou dostupnost shortu, financování ani skutečné provize. Jedna měna, zlomkové kusy, bez přenosu příkazů do MT5.

## Automatické kontroly

Workflow `backtesting-tests.yml` kontroluje syntaxi, shodu šesti strategií se skenery, časování, náklady, portfolia a shodu prohlížeče s referenčním PHP výpočtem. Test stránky používá umělé odpovědi v Chromu. Nepřipojuje se k účtu ani k hostingu.
