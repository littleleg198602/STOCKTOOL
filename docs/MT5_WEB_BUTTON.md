# Aktualizace tlačítkem přímo v MT5

Data Manager používá stávající frontu požadavků. Nová verze `StockToolBridge`
přebírá požadavek uvnitř MT5; nepotřebuje běžící Python proces ani úlohu Windows.
Původní Python přenos zůstává kompatibilní jako alternativní možnost.

## Jednorázové nastavení

1. Soubor `StockToolBridge.ex5` patří do `MQL5/Experts/StockToolWeb/` datové složky správného
   akciového MT5. Otevři ji přes Soubor → Otevřít složku dat. Zdroj je v
   `mt5/StockToolBridge.mq5`, hotový modul na webu v
   `/test/data-manager/downloads/StockToolBridge.ex5`.
2. Připoj StockToolWeb → StockToolBridge z Navigátoru k jednomu grafu. Parametr `InpApiKey`
   nastav na existující klíč Data Manageru. Klíč není vložen do repozitáře ani
   předkompilovaného modulu. Přístupový klíč nikam neposílej.
3. V Nástroje → Možnosti → Expertní poradci povol WebRequest pro
   `https://www.stocktool.eu`. DLL nejsou potřeba. Modul neobsahuje obchodní příkazy.
4. V Data Manageru klikni na **Aktualizovat data z MT5**. Nech MT5 a příslušný
   graf otevřený do dokončení přenosu. Nastavení grafu si MT5 běžně uchová do
   dalšího spuštění; zavřený graf nebo odebraný modul požadavky nepřebírá.

Samotné spuštění libovolného MT5 bez připojeného modulu nestačí. Není nutné mít
graf pro každou akcii. Není nutné povolit obchodování na účtu ani spouštět Python.
Při použití nativního modulu není důvod souběžně spouštět starého Python agenta.

## Přenos dat

- Modul každých 10 sekund ověřuje požadavek přes stejné autentizované API.
- Plán přebírá seznam existujících akcií z Data Manageru, nejvýše 1000 symbolů.
  Pro každou zpracuje H1/H4/D1/W1; nevymýšlí náhradní symboly jiných brokerů.
- Při prvním přenosu intervalu bere výchozích 300 dokončených svíček. U existujících
  dat doplní všechny brokerem dostupné svíčky od posledního zápisu do poslední
  uzavřené svíčky. Aktuální otevřená svíčka se neodesílá.
- Jedna dávka obsahuje nejvýše 300 svíček. Limit doplnění je 20 000 svíček na
  interval; při překročení modul oznámí chybu místo tichého vynechání historie.
- Dočasně nedostupná historie/odeslání se opakuje nejvýše šestkrát. Chybějící
  symbol, neúplná historie nebo nepotvrzený upload nedostanou úspěšný výsledek.
- Odeslaná data se ukládají průběžně. Pokud část přenosu selže, server označí celý
  požadavek jako neúspěšný; již potvrzené svíčky zůstanou uložené.
- Restart stejného MT5 může obnovit převzatý požadavek podle uloženého ID úlohy.
  Soubor neobsahuje klíč. V jednom terminálu je dovolena pouze jedna instance.

## Rozhraní

`datasets.php?format=mt5` a `sync-control.php?worker=poll&client=mt5&format=mt5`
vracejí malý verzovaný textový protokol. Obě varianty vyžadují původní API klíč
v hlavičce; přihlašovací cookie nestačí. Běžné JSON rozhraní webu a Pythonu
zůstává zachované. Klient nemůže přes frontu zadat skript, obchod nebo URL.

## Ověření této změny

Pouze překlad MQL5 a kontrola syntaxe JavaScriptu/PHP. Živý přenos, analýzu,
trénink a funkční testy provádí podle svého přání uživatel.
