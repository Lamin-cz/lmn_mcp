# LMN MCP konektor (`lmn_mcp`)

**Čeština** | [English](README.en.md)

Modul pro PrestaShop, který na omezenou dobu zpřístupní obchod AI asistentovi (Claude Code a další MCP klienti) **jen pro čtení**: dotazy do živé databáze, logy, moduly, hooky, overrides a mazání cache. Volitelně umí asistent navrhnout změnu dat nebo novou verzi modulu. Provede se ale až po vašem schválení v administraci.

Komunikuje přes standardní **MCP (Model Context Protocol)** po HTTP, takže v Claude Code stačí jeden příkaz `claude mcp add` a nástroje jsou rovnou k dispozici.

## Kompatibilita

| | Otestováno |
|---|---|
| PrestaShop 1.7.8 (PHP 7.4, MariaDB 10.6) | ✅ instalace, všechny nástroje, administrace, klient Claude Code |
| PrestaShop 8.1 (PHP 8.1) | ✅ instalace, všechny nástroje |
| PrestaShop 9.0.3 (PHP 8.4) | ✅ instalace, všechny nástroje, administrace |
| MySQL 8.0 | ✅ relace jen pro čtení blokuje INSERT/UPDATE/DELETE i DDL |

- Minimálně **PHP 7.1**, `ps_versions_compliancy` od 1.7.0.0.
- Bez Composeru a bez závislostí: legacy front controller a `getContent()` fungují ve všech verzích 1.7–9.
- Endpoint funguje s friendly URL i bez nich.
- Funguje na sdíleném hostingu: nepotřebuje shell ani `mysqldump`, a když hosting zahazuje hlavičku `Authorization`, použije se `X-Lmn-Token`.

## Instalace

1. Nahrajte složku `lmn_mcp` do `modules/` (nebo ZIP přes Správce modulů) a modul nainstalujte.
2. **Moduly → LMN MCP konektor → Konfigurovat → Aktivovat.**
3. Zkopírujte token (zobrazí se jen jednou) a připojte klienta. Token se při aktivaci ani deaktivaci nemění, klienta tedy nastavujete jen jednou. Nový token vytvoříte ručně tlačítkem **Vygenerovat nový token**.

```bash
claude mcp add --transport http lmn-mujshop-cz "https://mujshop.cz/module/lmn_mcp/api" --header "X-Lmn-Token: lmn_…"
```

Druhá možnost je `.mcp.json` v repozitáři projektu, kde se token čte z proměnné prostředí, takže soubor lze commitnout:

```json
{"mcpServers":{"lmn-mujshop-cz":{"type":"http","url":"https://mujshop.cz/module/lmn_mcp/api","headers":{"X-Lmn-Token":"${LMN_MCP_TOKEN}"}}}}
```

### Claude na webu (vlastní konektor)

Claude na webu neumí posílat vlastní hlavičky, token proto může být přímo v adrese:

1. V **Nastavení** modulu zapněte **Token v adrese** a do **Povolených IP adres** zadejte adresy Anthropicu (`160.79.104.0/21, 153.61.216.0/21`) a případně svou.
2. V Claude: **Nastavení → Konektory → Přidat vlastní konektor** a vložte adresu `https://mujshop.cz/module/lmn_mcp/api?token=lmn_…` (administrace ji ukáže hned po vytvoření tokenu).

Konektor pak stačí nechat nastavený: mimo aktivní okno endpoint odpovídá chybou, po další aktivaci funguje znovu. Adresa s tokenem se může objevit v access logu webserveru, proto je volba ve výchozím stavu vypnutá.

## Nástroje

| Nástroj | Co dělá |
|---|---|
| `session_info` | verze PS, PHP a DB, prefix, obchody, jazyky, příznaky (dev mód, cache, overrides…), zbývající čas a aktivní bezpečnostní vrstvy |
| `sql_select` | jeden dotaz SELECT, WITH, SHOW, DESCRIBE nebo EXPLAIN s limitem řádků |
| `db_tables` / `db_describe` | seznam tabulek s velikostí; `SHOW CREATE TABLE` |
| `config_get` | hodnoty z `ps_configuration` včetně hodnot pro jednotlivé obchody |
| `modules_list` | verze v DB a na disku, upozornění na čekající upgrade |
| `hooks_list` | registrace hooků a jejich pozice |
| `overrides_list` | soubory v `/override` a metody, které definují |
| `logs_list` / `log_read` | konec logu s filtrem (`var/logs`, `app/logs`, `log/`, PHP error log) |
| `ps_logs` | tabulka `ps_log` |
| `cache_clear` | cache Smarty, Symfony, media, XML nebo vše (jediná operace, která něco mění) |
| `change_propose` / `change_list` | návrh INSERT/UPDATE/DELETE: spustí se jen nanečisto a čeká na schválení v administraci; stav návrhů |
| `db_dump_url` | jednorázový odkaz na dump databáze pro lokální Docker (anonymizovaný) |
| `module_upload_url` / `module_upload_list` | nahrání ZIPu modulu; instalace nebo upgrade až po schválení v administraci |
| `files_list` / `file_read` | soubory modulů, šablon a overrides; `git_sha1` pro porovnání s repozitářem |

Nástroje druhé až čtvrté skupiny se klientovi nabízejí jen tehdy, když je funkce zapnutá v nastavení (viz [Rozšíření](#rozšíření)).

## Ukazatel v administraci

Když je relace aktivní, je v horní liště administrace vedle vyhledávání pulzující štítek **MCP**. Ukazuje odpočet do konce relace a počet dotazů, které asistent v relaci provedl.

- **Po najetí myší:** zobrazí se karta s časem, do kdy relace platí, zbývajícím časem, počtem dotazů a chyb, posledním nástrojem, klientem a počtem odmítnutých požadavků.
- **Obnovování:** data se načítají každých 15 s přes skrytý controller `AdminLmnMcpStatus`. Každý nový dotaz štítek krátce rozbliká.
- **Barvy:** posledních 5 minut je štítek oranžový, poslední minutu červený. Po vypršení zešedne a zmizí.
- **Kliknutí:** otevře konfiguraci modulu.

## Bezpečnost

Konektor **sám nikdy nezapisuje do databáze**. Zápis navržený přes `change_propose` provede až zaměstnanec v administraci (viz [Rozšíření](#rozšíření)). Čtení hlídá několik vrstev:

1. **Časové okno**: výchozí délka 30 minut, maximum 8 hodin, tlačítka Prodloužit a Ihned deaktivovat. Mimo okno endpoint odmítá všechny požadavky.
2. **Token**: 256 bitů, v DB je uložen jen jeho SHA-256 hash. Vznikne při první aktivaci a zůstává stejný, dokud ho ručně nevygenerujete znovu. Bez aktivního okna nic neodemkne. Posílá se v hlavičce, v adrese (`?token=`) jen po zapnutí v nastavení.
3. **Relace databáze READ ONLY**: zápis odmítne samotný MySQL/MariaDB server (ověřeno i pro DDL). Pokud server relaci READ ONLY nepodporuje a není nastavený samostatný uživatel, konektor odmítne fungovat.
4. **Volitelný samostatný MySQL uživatel jen s právem SELECT** (doporučeno). Návod je přímo v administraci modulu.
5. **Kontrola SQL**: jen jeden příkaz, žádné `INTO OUTFILE`, `SLEEP`, `LOAD_FILE`, `FOR UPDATE` ani spustitelné komentáře `/*! */`.
6. **Timeout dotazu** (výchozí 10 s) a **limit řádků**. U SELECT se limit aplikuje přímo na serveru.
7. **Anonymizace osobních údajů** (výchozí stav: zapnuto):
   - **Sloupce s osobními údaji** (e-mail, jména, telefony, adresy, IP, zprávy zákazníků, poznámky…) se vrací jako `[masked]`. Pravidlo lze omezit na tabulku, např. `customer_message.message`, takže `ps_log.message` zůstane čitelný.
   - **Kontrola SQL** hlídá, aby osobní údaje neodešly pod jiným názvem:
     - alias, `CONCAT`, `GROUP_CONCAT` nebo `JSON_OBJECT` v hlavním SELECTu se zamaskuje,
     - totéž v poddotazu, odvozené tabulce, CTE nebo `UNION` se odmítne.

     Filtrovat a řadit podle osobních sloupců (`WHERE`, `JOIN`, `ORDER BY`) a počítat je přes `COUNT()` jde normálně.
   - **E-mailové adresy** se maskují podle hodnoty všude, **IP adresy** navíc v logech. Chybové hlášky databáze se maskují také.
   - **Tajné hodnoty v konfiguraci** (klíče, hesla, tokeny) se maskují.

   Je to ochrana soukromí proti běžnému použití, ne neprolomitelná hranice: podmínkou ve `WHERE` lze hodnotu zjistit pokusy. Tvrdou hranici zajistí samostatný MySQL uživatel bez práva SELECT na osobní sloupce.
8. **HTTPS povinně**: vypínejte jen pro lokální Docker.
9. **Další ochrany**:
   - volitelný whitelist IP adres (i rozsahy CIDR),
   - limit požadavků za minutu,
   - odmítání požadavků z prohlížeče (hlavička `Origin`).
10. **Auditní log** všech volání v administraci, uchovávaný 30 dní. Zaznamenává i stažení dumpu, nahrání modulu a každé schválení, zamítnutí a vrácení zpět.
11. **Jednorázové odkazy** pro dump a nahrání modulu: platí 10 minut, jen jednou a jen během aktivní relace. Nový token nebo deaktivace je zruší. MCP token se do těchto odkazů nikdy nedává.

Endpoint obchází `FrontController::init()`. API volání proto nevytváří cookies, košíky ani návštěvníky a neblokuje je režim údržby.

## Rozšíření

Všechna rozšíření kromě čtení souborů jsou po instalaci **vypnutá** a zapínají se v **Nastavení → Rozšíření**. Asistent sám nic nezapisuje ani neinstaluje: vytvoří jen návrh a provede ho až zaměstnanec v administraci.

### Navržené změny dat

1. Asistent pošle přes `change_propose` jeden příkaz INSERT, UPDATE nebo DELETE nad jednou tabulkou a popis změny.
2. Modul příkaz spustí v transakci, kterou vždy vrátí (ROLLBACK). Zjistí tak přesný počet nalezených a změněných řádků a připraví náhled „před / po“.
3. V administraci se v panelu **Navržené změny dat** zobrazí SQL, popis, počty řádků, náhled a varování (např. chybějící `WHERE`). Návrh můžete **schválit**, **znovu spustit nanečisto** nebo **zamítnout**.
4. Po schválení se ve stejné transakci nejdřív zazálohují dotčené řádky a pak se příkaz provede. Pokud se mezitím změnil počet řádků, nic se neprovede a návrh čeká na nové schválení.
5. Provedenou změnu lze tlačítkem **Vrátit zpět** obnovit ze zálohy (UPDATE a DELETE podle primárního klíče, INSERT smazáním vložených řádků).

Omezení:
- Jen tabulky InnoDB bez triggerů, jinak nejde změnu bezpečně vyzkoušet.
- UPDATE a DELETE bez JOINů (filtr přes jiné tabulky jde poddotazem ve `WHERE`). Nepodporuje se `REPLACE`, `ON DUPLICATE KEY UPDATE` ani změny struktury.
- Vrácení zpět vyžaduje primární klíč; u INSERT navíc auto-increment klíč. Když to nejde, administrace to u návrhu ukáže.
- Limit řádků na jednu změnu (výchozí 1000). Tabulky konektoru a nastavení `LMN_MCP_*` měnit nelze.
- Zápisy používají databázového uživatele obchodu na samostatném spojení s krátkým čekáním na zámky (5 s).

### Dump pro lokální Docker

`db_dump_url` vrátí jednorázový odkaz platný 10 minut a příkaz `curl`, kterým si asistent stáhne gzipovaný SQL dump. Stejný dump jde stáhnout i v administraci v panelu **Dump databáze pro lokální kopii**.

- **Profily:** `structure` (jen tabulky), `catalog` (bez zákazníků, objednávek, košíků a zpráv), `full` (vše kromě logů a statistik).
- **Anonymizace přímo při exportu**, takže osobní údaje vůbec neopustí server:
  - maskované sloupce dostanou náhradní hodnoty správného typu,
  - e-maily v libovolném textu se nahradí `anon@example.invalid`,
  - tajné hodnoty v konfiguraci se vyprázdní,
  - zákazníci a zaměstnanci dostanou e-mail `customer<ID>@example.invalid` / `employee<ID>@example.invalid` a společné heslo, které je v hlavičce dumpu.

  Přes MCP se anonymizace řídí nastavením maskování a asistent ji vypnout nemůže.
- **Volby:** vynechání dat vybraných tabulek, limit velikosti tabulky, lokální doména (`local_domain`: přepíše doménu obchodu, vypne SSL a volitelně e-maily).
- Dump čte přes spojení jen pro čtení v jednom konzistentním snapshotu a nepotřebuje `mysqldump` ani shell.

### Nahrání modulu

V nastavení zvlášť povolíte **instalaci nových modulů** a **upgrade nainstalovaných modulů**. Volitelně omezíte, kterých modulů se to týká (např. `lmn_*, mujmodul`). Prázdné pole znamená jakýkoli modul. Konektor nikdy nepřepíše sám sebe.

1. `module_upload_url` vrátí jednorázový odkaz a příkaz `curl`, kterým asistent nahraje ZIP. ZIP musí mít jednu složku pojmenovanou podle modulu (např. `git archive --prefix=mujmodul/ -o mujmodul.zip HEAD`).
2. Modul zkontroluje strukturu ZIPu (cesty, symlinky, velikost, hlavní soubor) a uloží ho mimo `modules/` do `var/lmn_mcp/`. Nic se zatím nerozbaluje.
3. V administraci v panelu **Nahrané moduly** uvidíte verze, seznam nových a změněných souborů a **diff** proti souborům na serveru.
4. Po schválení se aktuální složka modulu zazálohuje do ZIPu, soubory se přepíšou a v dalším požadavku se modul nainstaluje nebo se spustí jeho upgrade skripty (`upgrade/upgrade-X.Y.Z.php`).
5. Tlačítko **Vrátit zpět** obnoví soubory ze zálohy a původní číslo verze. Nový modul odinstaluje. Změny databáze z instalačních a upgrade skriptů se nevracejí.

Soubory, které na serveru jsou, ale v ZIPu ne, zůstávají (stejně jako u nahrání přes Správce modulů).

### Čtení souborů

`files_list` a `file_read` čtou textové soubory ve složkách `modules/`, `themes/` a `override/`. `files_list` umí vrátit `git_sha1` (stejný jako `git hash-object`), takže asistent porovná produkci s repozitářem bez čtení obsahu. Konfigurační soubory, `.env`, klíče a certifikáty číst nelze a cesta nesmí opustit povolenou složku (ani přes symlink).

## Licence

© 2026 Roman Pospíšilík. Modul je zveřejněný pod licencí **[PolyForm Shield 1.0.0](https://polyformproject.org/licenses/shield/1.0.0)**, plné znění je v souboru [`LICENSE`](LICENSE).

- **Smíte:** modul zdarma používat i na vlastním (komerčním) e-shopu, upravovat ho a sdílet. Vždy s textem licence a řádkem `Required Notice`.
- **Nesmíte:** modul ani jeho upravenou verzi prodávat ani nabízet jako produkt nebo službu, která mu nebo službám autora konkuruje (např. placený modul na PrestaShop Addons nebo placená MCP služba). Zakázaný je konkurenční produkt i tehdy, když je nabízený zdarma.

O jiné využití se můžete s autorem dohodnout.
