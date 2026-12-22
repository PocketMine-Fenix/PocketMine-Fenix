# Testing PocketMine-Fenix

Two kinds of tests live in this repository:

1. **Automated tests** (this section, English) — run on every push and pull request in CI.
2. **Manual test checklist** ([below](#-guía-de-pruebas-manuales--pocketmine-fenix), Spanish) — things only a real game client can verify.

## Automated tests

Requirements: PHP 8.1+ with the PocketMine extensions (the [axolotl-pm/PHP-Binaries](https://github.com/axolotl-pm/PHP-Binaries/releases)
builds; they include `ext-webrtc`, which NetherNet needs) and `composer install` (with dev dependencies). Without
`ext-webrtc`, add `--ignore-platform-req=ext-webrtc` to `composer install`; everything below still runs except the
NetherNet part of the boot smoke test. All commands run from the repository root.

| What | Command | Time* |
|------|---------|-------|
| Whole unit suite (upstream + Fenix tests) | `vendor/bin/phpunit --bootstrap vendor/autoload.php --fail-on-warning tests/phpunit` | ~1.5 min |
| Multiversion suite only | `vendor/bin/phpunit --bootstrap vendor/autoload.php --fail-on-warning tests/phpunit/fenix/multiversion` | ~20 s |
| Show the reason of every known bug | add `--display-incomplete` to either command above | |
| Fail when a known-bug entry no longer reproduces | prefix with `MULTIVERSION_STRICT_KNOWN_BUGS=1` (do this after every upstream sync) | |
| Packet × protocol coverage table (Markdown) | `php tests/phpunit/fenix/multiversion/coverage-report.php` | ~1 s |
| Boot smoke test | `php tests/phpunit/fenix/multiversion/smoke/boot-smoke-test.php [--port=N] [--timeout=S] [--keep-data] [--require-nethernet] [--phar=FILE [--release-build]]` | ~5 s |
| Join simulation (every protocol joins a real server) | `php tests/phpunit/fenix/multiversion/smoke/join-simulation-test.php [--port=N] [--timeout=S] [--keep-data]` | ~30-60 s |
| Accept changed packet bytes, or record a new protocol | `php tests/phpunit/fenix/multiversion/record-packet-bytes.php` | ~10 s |
| Static analysis | `vendor/bin/phpstan analyze --no-progress --memory-limit=2G` | minutes |
| Integration (TesterPlugin on a built phar) | `bash tests/travis.sh -t4` | minutes |

\* on a typical developer machine.

CI: the upstream `CI` workflow runs all of `tests/phpunit` (so the multiversion suite too) on PHP 8.1–8.5. The
Fenix-owned `.github/workflows/fenix-multiversion.yml` adds the boot smoke test on every PHP version (with
`--require-nethernet`) and publishes the coverage table in the job summary. `CI` also runs the boot smoke test on the phar
it builds, and the release workflow runs it on the phar it is about to publish.

### The multiversion regression suite (`tests/phpunit/fenix/multiversion/`)

Its purpose: **a new Bedrock version (or an upstream sync) must never silently break an older one.** Everything is
data-driven over `ProtocolInfo`: every protocol in `ACCEPTED_PROTOCOL` plus every *internal* protocol (a
`PROTOCOL_*` constant that is not accepted on the wire but that sessions are switched to after login, such as
upstream's 2167 for 26.40–26.43 clients). New protocols are covered without test edits.

| Test | What it guarantees |
|------|--------------------|
| `PacketRoundTripTest` | For every packet in `PacketPool` and every protocol: build instances, encode, decode with the same protocol, re-encode; the bytes must be identical and the buffer fully consumed. One PHPUnit test per packet × protocol. Variants the encoder explicitly refuses for a protocol ("… is not supported by protocol N") count as *not applicable*. |
| `ProtocolTableCompletenessTest` | Every protocol has an entry in each per-protocol table (`BlockTranslator`, `ItemTypeDictionaryFromDataHelper`, `ItemTagToIdMap` `PATHS`, `ItemTranslator::getItemSchemaId()`), the referenced data files exist and parse, suffixes never go back in time, `WorldDataVersions` is a known protocol not newer than the newest, and no version-suffixed data file is orphaned. |
| `TranslationSanityTest` | Per protocol: every registered block state translates to a palette entry (or the documented `info_update` fallback) without throwing; the newest protocol has no fallbacks; a block supported by one protocol stays supported by all newer ones; every registered item survives core → network → core (or becomes the fallback item). |
| `VersionNegotiationTest` | `RequestNetworkSettings` accepts exactly the accepted protocols (and the configured `network.accepted-protocols` subset) and rejects everything else, including gaps and internal protocols; config parsing; the 26.40 / 26.44 login sniffing in `LoginPacketHandler`. |
| `smoke/boot-smoke-test.php` | Starts the server from source (or the phar given with `--phar=FILE`) with a clean data dir and the default transports. **RakNet**: pings it with `tools/ping-server.php` and checks the advertised protocol / version. **NetherNet** (only with `ext-webrtc`): checks `Started HTTP signaling on …` and that `GET /v1/join` is answered with 2xx; the WebRTC data channel itself needs a real client. Stops the server and fails on any ERROR/CRITICAL/EMERGENCY/ALERT line or non-zero exit (without `ext-webrtc`, only the three documented `NetherNetCheck` lines are tolerated). The last line states which transports were exercised. |
| `PacketBytesTest` | Every protocol still gets the bytes recorded in `packet-bytes.hashes` for every packet fixture. This catches a field that was added without a version check, which the round-trip test cannot see. It also fails when something that was recorded is no longer built. Packets, cases and protocols that are not recorded yet are incomplete, not failures. |
| `smoke/join-simulation-test.php` | One server and one simulated client per known protocol (no network; login checks and encryption off). Each client must join, receive the spawn status, read its chunks in its own block IDs, move, break and place a block, chat, run a command, answer a form, see another player and decode every packet it is sent. It also fails on any ERROR, CRITICAL or EMERGENCY line in the server log, when a protocol was not simulated, and when nothing ran. It does not replace a test with a real client. |

#### How packet instances are produced

`fixture/ValueFactory` fills every typed property by reflection in three modes — **zero** (0, "", false, null, []),
**sample** (non-default scalars, non-null optionals) and **rich** (one-element lists, element types read from PHPDoc).
Abstract payload types (transaction data, pack settings, shapes, stack request actions, …) are discovered
automatically, in a platform-independent order, and every implementation is tried in turn. `fixture/PacketFixtures`
only holds what reflection cannot know: value types with invariants, enum-like strings, and cross-field rules.

When a packet does not round-trip:

1. If the fixture is wrong (invalid value for a validated field), add an override or a tweak in `PacketFixtures`.
2. If it cannot be built at all yet, add it to `PacketRoundTripTest::skippedPackets()` with a reason. The skip list is
   printed as skipped tests and in the coverage report — never ignore a packet silently.
3. If the encoder and decoder really disagree, it is a bug. The protocol library is upstream's
   (`nethergamesmc/bedrock-protocol`): report it there (see `KnownPacketBugs` for the format), and add an entry to
   `KnownPacketBugs` with the protocol range and a precise reason. Known bugs show up as *incomplete* tests, keep CI
   green, and still catch any *new* failure. Item translation bugs are tracked the same way in `KnownTranslationBugs`.

### After an upstream sync

Run the multiversion suite with `MULTIVERSION_STRICT_KNOWN_BUGS=1`: entries for bugs upstream has fixed are reported
and can be deleted. Typical failures and their meaning:

- `PATHS has no entry for protocol(s) …` — a per-protocol table lacks the new (or internal) protocol.
- `getItemSchemaId() has no match arm …` — `ItemTranslator::getItemSchemaId()` was not extended.
- `Version-suffixed data files that no per-protocol table references` — dead data, or a missing table entry.
- `PacketRoundTripTest` failures on **old** protocols — a packet change for the new version leaked into older ones.
- `protocol X shows the fallback block for states that protocol Y supports` — the new palette lost blocks.

---

# 🧪 Guía de pruebas manuales — PocketMine-Fenix

Lista de verificación para probar a mano las funciones nuevas y existentes.
Arranca el servidor desde la carpeta `test-server` con `start.ps1`.

---

### When a check fails

**Join simulation.** It prints one line per protocol. The server log is kept after a failure, and always with `--keep-data`.

- `decode <Packet>` for some protocols: the server sends that packet in a form those clients cannot read. Look at what the
  merge changed in that packet (bedrock-protocol) or in the code under `src/` that fills it. Do not release.
- `chunk contents`: the blocks, biomes or block entities of a chunk are wrong for those protocols.
- Any other step (`break`, `place`, `chat`, `command`, `form`, no movement, no spawn status, disconnected): that step
  stopped working for those protocols. The reason is in the server log.
- The server stopped, or "nothing ran": it crashed or never started. Read the last lines it printed.

**`PacketBytesTest`.** It names the packet and the protocols that now get other bytes. That is either a correction from
upstream or a missing version check.

- Older protocols changed, and the merge added a field for a newer version: most likely a missing version check. Report it or
  fix it. Do not record.
- Upstream corrected on purpose what those versions receive: run `record-packet-bytes.php`, read the diff of
  `packet-bytes.hashes` and commit it with the reason.
- A change in the test fixtures also changes hashes. Record again after checking that only the expected packets changed.

## 1. Arranque e identidad

| # | Prueba | Resultado esperado |
|---|--------|--------------------|
| 1.1 | Iniciar el servidor | Banner muestra: `PocketMine-Fenix version <versión>` (en la rama `next` es la versión base de upstream, p. ej. 5.53.1) |
| 1.2 | Observar línea tras "Starting Minecraft..." | `Multi-version support: Minecraft 1.20.0 - 1.26.70 (33 versions, protocols 589 to 2259)` |
| 1.3 | Consola durante el arranque | **Ya no aparece** el spam de `Cyclic Garbage Collector Run #1...` de cada worker |
| 1.4 | Mensaje final de arranque | Solo enlaces propios: *Source code* (GitHub Fenix) y *Bug reporting* — sin Discord/docs/Poggit |

## 2. Comandos nuevos

| # | Prueba | Resultado esperado |
|---|--------|--------------------|
| 2.1 | `version` en consola | Muestra además: `Multi-version support: Minecraft 1.20.0 - 1.26.70 (33 versions, protocols 589 to 2259)` |
| 2.2 | `updatepm` en consola | Si estás al día: *"You are already running the latest version"* |
| 2.4 | Jugador sin OP escribe `/updatepm` | Mensaje de falta de permiso |
| 2.5 | `whatsnew` en consola (espera ~3 seg tras arranque) | Notas de la última release desde GitHub + enlace *Details* |

## 3. Multiversión (lo importante)

| # | Prueba | Resultado esperado |
|---|--------|--------------------|
| 3.1 | Entrar con cliente **más reciente** | Entra sin problemas; consola registra su conexión |
| 3.2 | Entrar con un cliente **antiguo** (ej. 1.21.x) | También entra y puede jugar junto al moderno |
| 3.3 | Línea de consola al conectar cada jugador | `[Player: Nombre] Connected with Minecraft 1.26.65 (protocol 2225) on Windows (desktop, Win32/GDK)` (versión/protocolo/plataforma reales del cliente) |
| 3.4 | `status` con jugadores conectados | Nueva sección `Client versions:` agrupando por versión (ej. `1.26.65 x2, 1.21.90 x1`) + rango de protocolos soportados |
| 3.5 | Ver el servidor en la lista de servidores del juego | El nombre termina en `[MV]` |

## 4. Autoupdater

| # | Prueba | Resultado esperado |
|---|--------|--------------------|
| 4.1 | Con todo al día, arrancar | Sin avisos falsos (silencioso) |
| 4.2 | Poner `auto-updater.enabled: false` en pocketmine.yml y arrancar | No intenta ninguna comprobación |
| 4.3 | Cuando salga una release nueva y un OP entre | Recibe un mensaje privado dorado: *"PocketMine-Fenix X.Y.Z is available! Use /updatepm..."* |
| 4.4 | `/updatepm` cuando HAY versión nueva | Descarga, comprueba que la versión nueva arranca, reemplaza el phar y pide reiniciar; tras reiniciar queda actualizado |

> 4.3/4.4 solo se pueden probar cuando publiquemos una versión más nueva que la instalada.

## 5. Configuración (toggles)

Todas en `pocketmine.yml`:

| Clave | Default | Efecto al cambiarla |
|-------|---------|---------------------|
| `network.accepted-protocols` | `[]` (todas) | Lista tipo `[2193, 2225]`: solo esas versiones entran |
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

## 7. NetherNet: fiabilidad de la primera conexión

En equipos con adaptadores VPN o virtuales (Tailscale, Hyper-V, Docker), el primer intento de un cliente
actual de Windows puede fallar con *"Error de conexión multijugador"* y el reintento funciona. En el log del
servidor se ve como `NetherNet: a join (offered candidates: …) did not complete: …` (WARNING).

**Dónde está el límite.** NetherNet da al cliente **5 segundos** desde la respuesta SDP para que ICE, DTLS, SCTP
y los dos canales de datos terminen (`ServerConfiguration::DEFAULT_CHANNEL_TIMEOUT` en `axolotl-pm/nethernet`).
No hay ajuste en `pocketmine.yml`; solo un plugin puede cambiarlo (`NetherNetTransport::setConfigurator()`).
Los candidatos los recoge ext-webrtc (libdatachannel), uno por interfaz; `advertise-addresses` sustituye en la
respuesta los candidatos del servidor por las direcciones indicadas.

**Medido sin el juego** (cliente de prueba `nethernet-join-probe.php`, mismo equipo, `next` en la release 5.49.0):

| Configuración del servidor | Uniones correctas | Canales abiertos tras la respuesta |
|---|---|---|
| `advertise-addresses` vacío (por defecto) | 20/20 | 14–15 ms |
| `advertise-addresses: [192.168.100.11]` (LAN) | 20/20 | 14–15 ms |
| `advertise-addresses: [127.0.0.1]` | 20/20 | 14–15 ms |

La primera respuesta de un servidor recién arrancado tardó 2 s (las siguientes, unos 26 ms). El cliente de
prueba nunca falla, así que el fallo depende de cómo negocia el juego; hay que medirlo con el cliente real.

**Prueba con el cliente real (asistida).** El script `nethernet-real-client-trials.php` hace todo menos pulsar
*Jugar*: en cada prueba arranca un servidor nuevo desde el código fuente (carpeta de datos nueva, log limpio,
`debug.level: 2`, puerto 19132), espera a que esté listo, te pide que pulses *Jugar*, lee el log hasta que el
jugador entra, la conexión falla o pasan 60 s, expulsa al jugador con un mensaje amable (el juego vuelve solo a
la lista de servidores) y para el servidor. Cada prueba es un primer intento con el servidor recién arrancado.

Antes de empezar: cierra cualquier servidor que use el puerto 19132, abre Minecraft en el mismo equipo y deja
la pestaña *Servidores* con el servidor guardado `127.0.0.1` (puerto 19132) a la vista. Luego, desde la raíz del
repositorio, con el PHP de axolotl-pm/PHP-Binaries (lleva `ext-webrtc`):

```
bin\php\php.exe tests/phpunit/fenix/multiversion/smoke/nethernet-real-client-trials.php --trials=5
```

(Si el PHP está en otra carpeta, ejecútalo con su ruta o pásala con `--php=RUTA`; también vale la variable de
entorno `PHP_BINARY`.) Al empezar pregunta dos cosas, que también se pueden pasar como opciones:

- **Tu gamertag** (`--player=GAMERTAG`). Los servidores escuchan en todas las interfaces y sin lista blanca (la
  condición C lo necesita), así que cualquiera de la red podría entrar: solo cuenta quien prueba; si entra otro
  jugador, queda anotado en `results.json` (`other_players`) pero no cuenta.
- **La dirección LAN para la condición C** (`--lan=IP`). El script enumera las IPv4 privadas del equipo, pero no
  elige ninguna, porque entre ellas puede haber adaptadores de WSL, Hyper-V, Docker o una VPN: escribe la dirección
  con la que el dispositivo del juego llega a este equipo, o pulsa Intro para hacer las pruebas sin C.

Cada vez que la consola muestre
`>>> Round N, condition X: press Play now … / … pulsa Jugar ahora en 127.0.0.1`, pulsa *Jugar* en ese servidor
una sola vez. Si el juego muestra un error, ciérralo y espera la siguiente línea `>>>`; no reintentes a mano.
Las condiciones se turnan (A, B, C, D, A, B, …), así que 5 pruebas por condición son 20 en total, unos 15 minutos:

| Condición | Servidor |
|---|---|
| A | Configuración por defecto |
| B | Por defecto + el plugin de prueba que sube el límite de los canales de datos a 15 s (el script lo construye; en el log, `Data channel timeout: 15 s`; si esa línea falta, la prueba se anota como `invalid-plugin-not-active` y no entra en la tabla, porque en realidad fue con la configuración por defecto) |
| C | `advertise-addresses: [<IP LAN>]` (la que escribas al empezar, o `--lan=IP`; sin ella el script se la salta) |
| D | `advertise-addresses: [127.0.0.1]` |

Al final imprime una tabla por condición (entradas al primer intento, entradas tras un reintento del propio
juego, fallos, otros, y las medianas en ms de *oferta → respuesta* y *respuesta → los dos canales abiertos*) y
guarda en `nethernet-trials-<fecha>-<hora>/` el `results.json` con todos los datos y el log de cada prueba.
Las pruebas cuyo servidor no llegó a arrancar (`server-did-not-start`) tampoco entran en la tabla; si el servidor se
cierra nada más arrancar, el script lo dice y muestra las últimas líneas de su log.
Opciones: `--conditions=A,B` (elige y ordena), `--wait=S`, `--port=N`, `--out=CARPETA` (una carpeta que ya tenga
un `results.json` o logs de pruebas `round*.log` se rechaza, para no sobrescribirlos). El script no toca nada fuera
de esa carpeta y de las carpetas temporales que crea y borra (los enlaces y *junctions* que haya dentro se quitan sin
seguirlos); solo detiene los servidores que él mismo arrancó (si uno no se para con
`stop` en 30 s, lo termina, y 10 s después lo mata). Ctrl+C detiene el servidor de la prueba en curso y borra sus
carpetas temporales antes de salir (un segundo Ctrl+C sale en el acto). `--self-test` lo comprueba sin el juego (el
cliente de prueba hace de jugador).

**Cómo leer el resultado.** `joined` = entró al primer intento; `joined-after-retry` = falló una negociación y el
juego entró al reintentar solo; `failed` = no entró (la columna `stage` / el WARNING dicen dónde se paró);
`no-attempt` = el servidor no recibió ninguna oferta (no se pulsó *Jugar* a tiempo, o el juego no usó NetherNet).
Si **B** arregla los primeros intentos, el límite de 5 s es corto para este cliente. Si **C** o **D** los arreglan
y **B** no, el problema es la elección de candidatos (adaptadores VPN o virtuales). En el WARNING,
*"no ICE candidate pair worked, or the DTLS handshake did not finish"* = la conexión nunca llegó a establecerse;
*"the client announced both data channels, but they did not open"* o *"opened only …"* = ICE y DTLS funcionaron
y lo lento fue SCTP o los canales.

El plugin de prueba está en `tests/phpunit/fenix/multiversion/smoke/nethernet-timeout-plugin/`; para usarlo en
otro servidor, constrúyelo con
`php -d phar.readonly=0 tests/phpunit/fenix/multiversion/smoke/build-nethernet-timeout-plugin.php` (deja
`FenixNetherNetTimeout.phar` en la carpeta actual, que se copia a `plugins/`). Para medir sin el juego contra un
servidor en marcha:
`php tests/phpunit/fenix/multiversion/smoke/nethernet-join-probe.php --port=19132 --attempts=10 --verbose`.

---

**Si algo falla:** anota el número de prueba, copia el texto exacto de la consola
y lo revisamos juntos.
