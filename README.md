# LMN MCP konektor (`lmn_mcp`)

**Čeština** | [English](README.en.md)

Modul pro PrestaShop, který na omezenou dobu zpřístupní obchod AI asistentovi (Claude Code a další MCP klienti) **jen pro čtení**: dotazy do živé databáze, logy, moduly, hooky, overrides a mazání cache.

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
3. Zkopírujte token (zobrazí se jen jednou) a připojte klienta:

```bash
claude mcp add --transport http lmn-mujshop-cz "https://mujshop.cz/module/lmn_mcp/api" --header "X-Lmn-Token: lmn_…"
```

Druhá možnost je `.mcp.json` v repozitáři projektu, kde se token čte z proměnné prostředí, takže soubor lze commitnout:

```json
{"mcpServers":{"lmn-mujshop-cz":{"type":"http","url":"https://mujshop.cz/module/lmn_mcp/api","headers":{"X-Lmn-Token":"${LMN_MCP_TOKEN}"}}}}
```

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

## Ukazatel v administraci

Když je relace aktivní, je v horní liště administrace vedle vyhledávání pulzující štítek **MCP**. Ukazuje odpočet do konce relace a počet dotazů, které asistent v relaci provedl.

- **Po najetí myší:** zobrazí se karta s časem, do kdy relace platí, zbývajícím časem, počtem dotazů a chyb, posledním nástrojem, klientem a počtem odmítnutých požadavků.
- **Obnovování:** data se načítají každých 15 s přes skrytý controller `AdminLmnMcpStatus`. Každý nový dotaz štítek krátce rozbliká.
- **Barvy:** posledních 5 minut je štítek oranžový, poslední minutu červený. Po vypršení zešedne a zmizí.
- **Kliknutí:** otevře konfiguraci modulu.

## Bezpečnost

Konektor **nikdy neprovádí zápis do databáze**. Zápisy hlídá několik vrstev:

1. **Časové okno**: výchozí délka 30 minut, maximum 8 hodin, tlačítka Prodloužit a Ihned deaktivovat. Mimo okno endpoint odmítá všechny požadavky.
2. **Token**: 256 bitů, při každé aktivaci nový. V DB je uložen jen jeho SHA-256 hash.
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
10. **Auditní log** všech volání v administraci, uchovávaný 30 dní.

Endpoint obchází `FrontController::init()`. API volání proto nevytváří cookies, košíky ani návštěvníky a neblokuje je režim údržby.

## Plán dalších fází

- **Fáze 2 – návrhy zápisů**: asistent pošle SQL s popisem a modul ho spustí nanečisto v transakci s ROLLBACK, aby zjistil přesný počet řádků. Uživatel ho schválí **jen v administraci** a před provedením se uloží záloha dotčených řádků pro „undo“.
- **Fáze 3 – dump pro lokální Docker**: streamovaný dump v PHP bez `mysqldump`, profily (struktura / katalog / plný), vynechání velkých tabulek a anonymizace osobních údajů už při exportu.
- **Fáze 4 – nahrání verze modulu**: jen moduly `lmn_*`, ukázka diffu, schválení v administraci, automatická záloha a rollback.
- Čtení souborů modulů a šablon na produkci, např. pro porovnání s repozitářem.

## Licence

© 2026 Roman Pospíšilík. Modul je zveřejněný pod licencí **[PolyForm Shield 1.0.0](https://polyformproject.org/licenses/shield/1.0.0)**, plné znění je v souboru [`LICENSE`](LICENSE).

- **Smíte:** modul zdarma používat i na vlastním (komerčním) e-shopu, upravovat ho a sdílet. Vždy s textem licence a řádkem `Required Notice`.
- **Nesmíte:** modul ani jeho upravenou verzi prodávat ani nabízet jako produkt nebo službu, která mu nebo službám autora konkuruje (např. placený modul na PrestaShop Addons nebo placená MCP služba). Zakázaný je konkurenční produkt i tehdy, když je nabízený zdarma.

O jiné využití se můžete s autorem dohodnout.
