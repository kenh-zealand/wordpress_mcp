# KEHA MCP

WordPress-pluginet bag forbindelsen **keha wp mcp** til [keha.dk](https://keha.dk). Version 0.5.0 eksponerer 31 MCP-værktøjer til indhold, medier, temafiler, afgrænset filadgang til `/ad/` og skrivebeskyttet indsigt (databaseforespørgsler og plugin-filer) uden WPVibe. Andre plugins kan tilføje værktøjer; med LinkedFetch er der 35.

## Version og kilde

Grundlaget er installationspakken `keha-mcp-0.2.1.zip`. Version 0.3.0 tilføjede filværktøjer til Aktivitetsdesigner. Version 0.4.0 tilføjer filteret `keha_mcp_ability_names`, så andre plugins kan lægge egne værktøjer på serveren (bruges af LinkedFetch). OAuth, forbindelser, endpoint og eksisterende værktøjer bevares.

## Installation

1. Brug WordPress 6.9 eller nyere og PHP 7.4 eller nyere.
2. Installer og aktiver pluginet **MCP Adapter**.
3. Kopiér mappen `keha-mcp` til `wp-content/plugins/`, og aktiver **KEHA MCP**.
4. Administrer OAuth-forbindelser under **Indstillinger → KEHA MCP**.

Alternativt kan mappen `keha-mcp` pakkes som ZIP og uploades via WordPress' plugininstallation.

## Forbindelse

MCP-endpoint på keha.dk:

```text
https://keha.dk/wp-json/keha-mcp/mcp
```

Pluginet understøtter OAuth med PKCE og WordPress Application Passwords. Loginoplysninger og tokens skal oprettes og opbevares på den relevante installation; de indgår ikke i repositoryet.

Se [pluginets vejledning](keha-mcp/readme.txt) for opsætning, værktøjer, adgangskontrol og fejlfinding.

## Indhold

- `keha-mcp/keha-mcp.php`: pluginindgang og MCP-serverregistrering.
- `keha-mcp/includes/abilities-content.php`: sider, indlæg, kategorier og tags.
- `keha-mcp/includes/abilities-media.php`: mediebibliotek og uploads.
- `keha-mcp/includes/abilities-theme.php`: læsning, ændring og backup af temafiler.
- `keha-mcp/includes/abilities-ad.php`: filadgang afgrænset til `/ad/`, versionskontrol og private backups.
- `keha-mcp/includes/abilities-inspect.php`: skrivebeskyttede databaseforespørgsler (`db-query`) og læsning af plugin-filer (`list-plugin-files`, `read-plugin-file`).
- `keha-mcp/includes/oauth.php`: OAuth og tokengodkendelse.
- `keha-mcp/includes/admin.php`: administrationsside.
- `keha-mcp/includes/helpers.php`: fælles hjælpefunktioner.

## Licens

Pluginets kildefil angiver **GPL-2.0-or-later**.

## AD-filer og kontrol

Se [AD-vejledningen](docs/ad-files.md) for installation, værktøjer, backupplacering og eksempler.

Kør `php tests/ad-files.php`, `php tests/ad-files.php --disallow-edit` og `php tests/ad-files.php --disallow-mods`. Testene anvender rigtige midlertidige filer og lette WordPress-stubs. De erstatter ikke en kontrol af MCP-endpointet efter installation.

På Windows kan junction-afgrænsningen testes med `node tests/junctions.cjs C:\sti\til\php.exe`. Byg installationspakken med `python build.py`; scriptet kontrollerer hele ZIP-indholdet og skriver en SHA-256-fil i `dist/`.

## Indsigt: database og plugin-filer (kun læsning)

Fra version 0.5.0 kan KEHA MCP det samme som WPVibe til fejlsøgning, men kun læsende:

| Værktøj | Hvad det gør |
| --- | --- |
| `db-query` | Én SQL-sætning, der kun læser (SELECT, SHOW, DESCRIBE, EXPLAIN eller WITH … SELECT). `{prefix}` erstattes med tabelpræfikset. Højst 100 rækker som standard, op til 1000 |
| `list-plugin-files` | Filer i `wp-content/plugins` eller `mu-plugins` med størrelse, filtrering og sider |
| `read-plugin-file` | En plugin-fil med linjenumre, i bidder for store filer |

Sikring af `db-query`:
1. Sætningen tjekkes: kun én sætning, kun læsende nøgleord. Skrivning, `INTO OUTFILE`, `LOAD_FILE`, `SLEEP` m.fl. afvises.
2. Den køres i en `READ ONLY`-transaktion, så databasen selv afviser skrivning, hvis tjekket skulle overses.
3. Tidsgrænse på 10 sekunder.
4. Adgangskode-hashes, sessionsnøgler og hemmelige indstillinger vises som `[skjult]`.

Skrivende SQL og ændring af plugin-filer er bevidst udeladt.

Test: `php tests/inspect.php`. Med en rigtig MySQL/MariaDB kontrolleres også, at databasen afviser skrivning: `KEHA_TEST_DB="host;bruger;adgangskode;database" php tests/inspect.php`.

