# Testing PocketMine-Fenix

Two kinds of tests live in this repository:

1. **Automated tests** (this section, English) — run on every push and pull request in CI.
2. **Manual test checklist** ([below](#-guía-de-pruebas-manuales--pocketmine-fenix), Spanish) — things only a real game client can verify.

## Automated tests

Requirements: PHP 8.1+ with the PocketMine extensions (the `bin/php` binary from the installer works) and
`composer install` (with dev dependencies). All commands run from the repository root.

| What | Command | Time* |
|------|---------|-------|
| Whole unit suite (includes the multiversion suite) | `vendor/bin/phpunit --bootstrap vendor/autoload.php --fail-on-warning tests/phpunit` | ~25 s |
| Multiversion suite only | `vendor/bin/phpunit --bootstrap vendor/autoload.php --fail-on-warning tests/phpunit/multiversion` | ~15 s |
| Show the reason of every known bug | add `--display-incomplete` to either command above | |
| Fail when a known-bug entry no longer reproduces | prefix with `MULTIVERSION_STRICT_KNOWN_BUGS=1` | |
| Packet × protocol coverage table (Markdown) | `php tests/phpunit/multiversion/coverage-report.php` | ~1 s |
| Boot smoke test | `php tests/phpunit/multiversion/smoke/boot-smoke-test.php [--port=N] [--timeout=S] [--keep-data]` | ~5 s |
| Static analysis | `vendor/bin/phpstan analyze --no-progress --memory-limit=2G` | ~2 min |
| Integration (TesterPlugin on a built phar) | `bash tests/travis.sh -t4` | minutes |

\* on a typical developer machine.

### The multiversion regression suite (`tests/phpunit/multiversion/`)

Its purpose: **adding a new Bedrock version must never silently break an older one.** Everything is data-driven
over `ProtocolInfo::ACCEPTED_PROTOCOL`; a protocol added to that list is covered automatically, with no test edits.

| Test | What it guarantees |
|------|--------------------|
| `PacketRoundTripTest` | For every packet in `PacketPool` and every accepted protocol: build instances, encode, decode with the same protocol, re-encode; the bytes must be identical and the buffer fully consumed. One PHPUnit test per packet × protocol. |
| `ProtocolTableCompletenessTest` | Every accepted protocol has an entry in each per-protocol table (`BlockTranslator`, `ItemTypeDictionaryFromDataHelper`, `ItemTagToIdMap` `PATHS`, `ItemTranslator::getItemSchemaId()`), the referenced data files exist and parse, suffixes never go back in time, `WorldDataVersions` matches the newest version, and no version-suffixed data file is orphaned. |
| `TranslationSanityTest` | Per protocol: every registered block state translates to a palette entry (or the documented `info_update` fallback) without throwing; the newest protocol has no fallbacks; a block supported by one protocol stays supported by all newer ones; every registered item survives core → network → core (or becomes the fallback item). |
| `VersionNegotiationTest` | `RequestNetworkSettings` accepts exactly the accepted protocols (and the configured subset), rejects everything else including protocols in the gaps; `network.accepted-protocols` parsing; the 1.26.44 login sniffing in `LoginPacketHandler`; every `PROTOCOL_*` constant is accepted. |
| `smoke/boot-smoke-test.php` | Starts the server from source with a clean data dir, waits for "Done", pings it with `tools/ping-server.php`, checks the advertised protocol / version, stops it, and fails on any ERROR/CRITICAL/EMERGENCY/ALERT log line or non-zero exit. |

#### How packet instances are produced

`fixture/ValueFactory` fills every typed property by reflection in three modes — **zero** (0, "", false, null, []),
**sample** (non-default scalars, non-null optionals) and **rich** (one-element lists, element types read from PHPDoc).
Abstract payload types (transaction data, pack settings, shapes, …) are discovered automatically and every
implementation is tried in turn. `fixture/PacketFixtures` only holds what reflection cannot know: value types with
invariants, enum-like strings, and cross-field rules (bitset flags that announce optional sections, …).

When a new packet does not round-trip:

1. If the fixture is wrong (invalid value for a validated field), add an override or a tweak in `PacketFixtures`.
2. If it cannot be built at all yet, add it to `PacketRoundTripTest::skippedPackets()` with a reason. The skip list is
   printed as skipped tests and in the coverage report — never ignore a packet silently.
3. If the encoder and decoder really disagree, it is a bug: fix it, or, if you do not own that code, add an entry to
   `KnownPacketBugs` with the protocol range and a precise reason (field, expected vs actual). Known bugs show up as
   *incomplete* tests, keep CI green, and still catch any *new* failure.

Item translation bugs are tracked the same way in `KnownTranslationBugs`.

### Adding a protocol: what the suite will tell you

After following [UPDATING.md](UPDATING.md), run the multiversion suite. Typical failures and their meaning:

- `PATHS has no entry for accepted protocol(s) …` — a per-protocol table was not extended.
- `getItemSchemaId() has no match arm …` — `ItemTranslator::getItemSchemaId()` was not extended.
- `Version-suffixed data files that no per-protocol table references` — you renamed the old data files but did not
  point the previous protocol's table entry at the new suffix.
- `PacketRoundTripTest` failures on **old** protocols — a packet change for the new version leaked into older ones.
- `protocol X shows the fallback block for states that protocol Y supports` — the new palette lost blocks.

---

# 🧪 Guía de pruebas manuales — PocketMine-Fenix

Lista de verificación para probar a mano las funciones nuevas y existentes.
Arranca el servidor desde la carpeta `test-server` con `start.ps1`.

---

## 1. Arranque e identidad

| # | Prueba | Resultado esperado |
|---|--------|--------------------|
| 1.1 | Iniciar el servidor | Banner muestra: `PocketMine-Fenix version 5.46.0` |
| 1.2 | Observar línea tras "Starting Minecraft..." | `Multi-version support: accepting client protocols from 589 up to 2169 (30 versions supported)` |
| 1.3 | Consola durante el arranque | **Ya no aparece** el spam de `Cyclic Garbage Collector Run #1...` de cada worker |
| 1.4 | Mensaje final de arranque | Solo enlaces propios: *Source code* (GitHub Fenix), *Free plugins* (Poggit), *Bug reporting* — sin Discord/docs de pmmp |

## 2. Comandos nuevos

| # | Prueba | Resultado esperado |
|---|--------|--------------------|
| 2.1 | `version` en consola | Muestra además: `Multi-version support: 30 client protocols supported (589 - 2169)` |
| 2.2 | `updatepm` en consola | Si estás al día: *"You are already running the latest version"* |
| 2.3 | `upm` (alias) | Igual que 2.2 |
| 2.4 | Jugador sin OP escribe `/updatepm` | Mensaje de falta de permiso |
| 2.5 | `whatsnew` en consola (espera ~3 seg tras arranque) | Notas de la última release desde GitHub + enlace *Details* |
| 2.6 | `changelog` (alias) | Igual que 2.5 |

## 3. Multiversión (lo importante)

| # | Prueba | Resultado esperado |
|---|--------|--------------------|
| 3.1 | Entrar con cliente **más reciente** | Entra sin problemas; consola registra su conexión |
| 3.2 | Entrar con un cliente **antiguo** (ej. 1.21.x) | También entra y puede jugar junto al moderno |
| 3.3 | Línea de consola al conectar cada jugador | `[Player: Nombre] Connected with Minecraft 1.26.44 (protocol 2169) on Android` (versión/protocolo/plataforma reales del cliente) |
| 3.4 | `status` con jugadores conectados | Nueva sección `Client versions:` agrupando por versión (ej. `1.26.44 x2, 1.21.90 x1`) + rango de protocolos soportados |
| 3.5 | Ver el servidor en la lista de servidores del juego | El nombre termina en `[MV]` |

## 4. Autoupdater

| # | Prueba | Resultado esperado |
|---|--------|--------------------|
| 4.1 | Con todo al día, arrancar | Sin avisos falsos (silencioso) |
| 4.2 | Poner `auto-updater.enabled: false` en pocketmine.yml y arrancar | No intenta ninguna comprobación |
| 4.3 | Cuando salga una release nueva y un OP entre | Recibe un mensaje privado dorado: *"PocketMine-Fenix X.Y.Z is available! Use /updatepm..."* |
| 4.4 | `/updatepm` cuando HAY versión nueva | Descarga, reemplaza el phar y pide reiniciar; tras reiniciar queda actualizado |

> 4.3/4.4 solo se pueden probar cuando publiquemos una versión más nueva que la instalada.

## 5. Configuración (toggles)

Todas en `pocketmine.yml`:

| Clave | Default | Efecto al cambiarla |
|-------|---------|---------------------|
| `network.accepted-protocols` | `[]` (todas) | Lista tipo `[1001, 2169]`: solo esas versiones entran |
| `network.query-multiversion-tag` | `true` | `false` quita el `[MV]` de la lista de servidores |
| `auto-updater.enabled` | `true` | `false` desactiva comprobaciones de updates |
| `auto-updater.notify-ops-on-join` | `true` | `false` deja de avisar a los OPs al entrar |
| `auto-updater.check-interval-minutes` | `60` | Minutos entre re-chequeos mientras corre; `0` = solo al arrancar |
| `auto-updater.auto-download` | `false` | `true` pre-descarga updates en background (updatepm instantáneo) |
| `auto-report.enabled` | `false` ahora | Los crashes ya no se suben a ningún archivo externo (se guardan en `crashdumps/`) |

## 6. Regresión (que nada se haya roto)

| # | Prueba | Resultado esperado |
|---|--------|--------------------|
| 6.1 | Romper/colocar bloques, moverse, saltar | Fluidos, sin kicks |
| 6.2 | Abrir inventario, craftear, horno | Funciona (recetas nuevas van por UUID en clientes nuevos) |
| 6.3 | Comandos clásicos: `plugins`, `status`, `seed`, `time set day` | Responden normal |
| 6.4 | Chat entre jugadores de versiones distintas | Todos ven los mensajes |
| 6.5 | Matar al jugador / caídas / mobs | Comportamiento normal |

---

**Si algo falla:** anota el número de prueba, copia el texto exacto de la consola
y lo revisamos juntos.
