# Installing PocketMine-Fenix

[English](#english) · [Español](#español)

---

## English

### Quick install (recommended)

One command downloads the server, a compatible PHP build, checks every file, and tells you how to start.
No administrator rights are needed, and nothing is sent anywhere: the installer only downloads from GitHub
(`api.github.com`, `github.com` and `*.githubusercontent.com`).

**Windows 10/11 (64-bit)** – open **PowerShell** (no need to run it as administrator) and paste:

```powershell
irm https://raw.githubusercontent.com/PocketMine-Fenix/PocketMine-Fenix/HEAD/install.ps1 | iex
```

**Linux (x86_64) and macOS (Apple Silicon or Intel)** – open a terminal and paste:

```bash
curl -fsSL https://raw.githubusercontent.com/PocketMine-Fenix/PocketMine-Fenix/HEAD/install.sh | bash
```

At the end the installer prints the exact folder and the two commands to start the server (`cd "<folder>"` and `.\start.cmd` or `./start.sh`); on Windows you can also double-click `start.cmd` in that folder.
The first start asks a few questions (language, server name, ports, your gamertag for OP, and, optionally, what the server is for, which picks a [performance profile](PERFORMANCE.md)). Press Enter to keep the default answers; for the server-type question the default is "not sure / skip", which changes nothing.

#### Where does it install?

- If you run the installer **inside an existing PocketMine-Fenix folder** (one with `PocketMine-Fenix.phar`, `pocketmine.yml` or `bin/.php-source`), it updates that folder.
- Otherwise it creates a `PocketMine-Fenix` folder inside the current folder. (A folder with only `server.properties` or a start script could belong to another server, such as Bedrock Dedicated Server, so it is not used.)
- To choose the folder yourself:
  - Windows: `$env:FENIX_DIR = "C:\MinecraftServer"; irm https://raw.githubusercontent.com/PocketMine-Fenix/PocketMine-Fenix/HEAD/install.ps1 | iex`
  - Linux/macOS: `curl -fsSL https://raw.githubusercontent.com/PocketMine-Fenix/PocketMine-Fenix/HEAD/install.sh | FENIX_DIR=~/minecraft-server bash`

#### What the installer changes (and what it never touches)

| It writes | It never touches |
|---|---|
| `PocketMine-Fenix.phar` (the previous one is kept as `.bak`) | `worlds/`, `players/`, `plugins/`, `plugin_data/`, `resource_packs/` |
| `start.cmd` + `start.ps1` (Windows) or `start.sh` (Linux/macOS), previous ones kept as `.bak` | `server.properties`, `pocketmine.yml`, `ops.txt`, `white-list.txt`, ban lists |
| `bin/php` (Windows) or `bin/php7` (Linux/macOS), plus `bin/.php-source`. **Local edits to its `php.ini` are lost** when PHP is replaced; the previous `php.ini` is kept as `bin/php.ini.bak` | any other file you created |

How the downloads are checked:

- **PHP** (the default source) is pinned: the installer contains the SHA-256 of each archive (table below) and refuses anything else, even if the file on GitHub were replaced under the same release tag. If you choose another PHP source or version (`-PhpSource`/`-s`, `-PhpVersion`/`-p`), the installer warns that PHP is **not pinned** and only accepts it if that release publishes a checksum and the file matches it.
- **`PocketMine-Fenix.phar` and the start scripts** are checked against the size and SHA-256 that the same GitHub release publishes. This detects a damaged download, not a compromised release.
- Everything is downloaded and checked in a temporary folder first, and the new PHP is started there to check its version and extensions. Only then are the old files replaced. If any check fails, **nothing is changed**; if replacing a file fails half-way (for example an antivirus still scanning the new `php.exe`), the previous files are put back.
- If the server in that folder is running, the installer stops and asks you to stop it first.

**Updating:** run the same command again in the server folder. Files that are already up to date are not downloaded again.

**Want to read the script before running it?** Download it first, read it, then run it:

```powershell
irm https://raw.githubusercontent.com/PocketMine-Fenix/PocketMine-Fenix/HEAD/install.ps1 -OutFile install.ps1
powershell -ExecutionPolicy Bypass -File .\install.ps1 -Dir C:\MinecraftServer
```

```bash
curl -fsSLO https://raw.githubusercontent.com/PocketMine-Fenix/PocketMine-Fenix/HEAD/install.sh
bash install.sh -d ~/minecraft-server
```

| Option (file) | Environment variable (also works with `irm \| iex` and `curl \| bash`) | Meaning |
|---|---|---|
| `-Dir` / `-d` | `FENIX_DIR` | server folder |
| `-Version` / `-v` | `FENIX_VERSION` | release tag, e.g. `5.48.0` (default: latest release) |
| `-PhpSource` / `-s` | `FENIX_PHP_SOURCE` | PHP binaries release, `owner/repo@tag` (not pinned) |
| `-PhpVersion` / `-p` | `FENIX_PHP_VERSION` | PHP version, e.g. `8.4` (not pinned unless it is the default) |
| `-SkipPhp` / `-n` | `FENIX_SKIP_PHP=1` | keep your own PHP |

When run as a file, the installer exits with code 1 on failure.

### Manual install

1. Create an empty folder for the server.
2. From the [latest release](https://github.com/PocketMine-Fenix/PocketMine-Fenix/releases/latest), download `PocketMine-Fenix.phar` and the start script for your system (`start.cmd` for Windows, `start.sh` for Linux/macOS) into that folder.
3. Download PHP from the [PHP binaries release](https://github.com/axolotl-pm/PHP-Binaries/releases/tag/php-build-42) used by the installer:

   | System | File | SHA-256 (pinned in the installers) |
   |---|---|---|
   | Windows 10/11 (64-bit) | `PHP-8.4-Windows-x64-PM5.zip` | `10d0a994b618282682aeeb3e15d4c8d4207910a9c9430e8e33de9e8726799d3a` |
   | Linux x86_64 | `PHP-8.4-Linux-x86_64-PM5.tar.gz` | `603bb1178cdcb95de2fb70da5d9130db6e61d792b3c40be6d367bc983b80fb09` |
   | macOS Apple Silicon | `PHP-8.4-MacOS-arm64-PM5.tar.gz` | `b7935415c2edac3722d48ad269f9acaea25e80b6b765975b0aa139d50c71be3f` |
   | macOS Intel | `PHP-8.4-MacOS-x86_64-PM5.tar.gz` | `79e4dcf82c03ed919364282cc613f7533421222d0c16b152633bf0a3e379daee` |

   Check the file before unpacking it: `Get-FileHash PHP-8.4-Windows-x64-PM5.zip` (Windows), `sha256sum <file>` (Linux) or `shasum -a 256 <file>` (macOS) must print exactly the value above.

4. Unpack it into the server folder:
   - **Windows:** extract the zip so that `bin\php\php.exe` exists inside the server folder. Also install the [Microsoft Visual C++ Redistributable](https://aka.ms/vs/17/release/vc_redist.x64.exe), or PHP will not start.
   - **Linux/macOS:** `tar -xzf PHP-8.4-*-PM5.tar.gz` inside the server folder, so that `bin/php7/bin/php` exists. Then fix the extension path in `php.ini`:

     ```bash
     EXTENSION_DIR=$(find "$(pwd)/bin/php7/lib/php/extensions" -maxdepth 1 -type d -name "no-debug-zts-*" | head -n 1)
     EXT_DIR_VALUE="$EXTENSION_DIR" awk '/^extension_dir/ { print "extension_dir=\"" ENVIRON["EXT_DIR_VALUE"] "\""; next } { print }' bin/php7/bin/php.ini > php.ini.new && mv php.ini.new bin/php7/bin/php.ini
     ```

5. Optional: compare the SHA-256 of the phar and start script with the `sha256:` value shown next to each file on the release page. That only shows the download is not damaged.
6. Start the server with `start.cmd` (double-click it) or `./start.sh`.

### Playing over the internet

Players on your own network (same Wi-Fi or router) can join with your local IP, shown in the server's "ready" summary. For players over the internet:

1. On your router, forward the server port (default `19132`) to the computer running the server, for **both TCP and UDP**. Older Minecraft versions (RakNet) only need this.
2. Current Minecraft versions connect through **NetherNet**, which also uses UDP ports for the connection itself. In `pocketmine.yml`, under `transport.nethernet`, set `port-range` to a fixed range (for example `[19140, 19150]`) and forward that UDP range as well.
3. Set `transport.nethernet.advertise-addresses` to your public IP, so the server tells clients an address they can reach.

> These NetherNet steps follow the comments in `pocketmine.yml`, but they have not been tested end-to-end by the Fenix team yet. If they don't work for you, please open an issue.

### If something goes wrong

The start scripts check the most common problems before starting and print what to do:

| Message | What to do |
|---|---|
| `PHP was not found` | Run the installer in the server folder, or do step 3–4 of the manual install. |
| `PocketMine-Fenix.phar was not found` | Run the installer in the server folder, or download the phar from the latest release. |
| `Microsoft Visual C++ Redistributable is missing` | Install it from <https://aka.ms/vs/17/release/vc_redist.x64.exe>. |
| `... is missing extensions that PocketMine-Fenix needs` | You are using a regular PHP (for example from XAMPP or your Linux distribution). PocketMine-Fenix needs the special PHP build: run the installer. |
| `needs PHP 8.1 or newer` | Run the installer to get a current PHP build. |
| `[WARNING] ... has no "webrtc" extension`, or `NetherNet transport is not running` in the server log | Players on current Minecraft versions **cannot join**: they connect through NetherNet, which needs this extension. Only older versions can still join over RakNet. Run the installer to get the default PHP build, which includes it. Older PHP builds (for example from `pmmp/PHP-Binaries`) don't have it. |
| Current Minecraft versions don't see the server or can't join, but there is no error | Check that the server log shows `Started HTTP signaling on ...`. On a computer with a VPN or virtual network adapters (Tailscale, Hyper-V, Docker...), set `transport.nethernet.advertise-addresses` in `pocketmine.yml` to the address players should use (your LAN or public IP). A first attempt sometimes fails with a "multiplayer services" error on the client; try again after a minute or two. |
| `opcache.so` / extension loading errors (Linux/macOS) | The `php.ini` extension path is wrong. Run the installer again, or the commands from step 4. |
| `needs bash` | You ran `sh install.sh` or `sh start.sh`; on Debian/Ubuntu `sh` is not bash. Use `bash install.sh` and `./start.sh`. |
| `There is no prebuilt PHP for Linux on aarch64` (Raspberry Pi, ARM servers) | There is no prebuilt PHP for Linux ARM yet. Build one with `compile.sh` from [`axolotl-pm/PHP-Binaries`](https://github.com/axolotl-pm/PHP-Binaries), put it in the server folder as `bin/php7` (for a new server `./PocketMine-Fenix/bin/php7`, or `DIR/bin/php7` with `-d DIR`), and run the installer with `-n`. `start.sh` uses `bin/php7/bin/php` in its own folder, otherwise `php` on your PATH, or the PHP given with `./start.sh -p /path/to/php`. |

Still stuck? Open an issue: <https://github.com/PocketMine-Fenix/PocketMine-Fenix/issues>.

### About the PHP builds

PocketMine-Fenix needs PHP with extra extensions (pmmpthread, chunkutils2, leveldb, morton, encoding, crypto, igbinary...), so a normal PHP install does not work.
It also needs `webrtc` for NetherNet, the connection current Minecraft clients use; only the Axolotl builds below include it
(verified on Windows with `php-build-42`, PHP 8.4.28: a Minecraft 26.65 client joined over NetherNet).
The original `pmmp/PHP-Binaries` repository is archived and will not get new builds. The installer uses the actively maintained
[`axolotl-pm/PHP-Binaries`](https://github.com/axolotl-pm/PHP-Binaries), pinned to a specific build and to the SHA-256 of each archive, so everyone gets the same tested binary.
The source is a single setting at the top of `install.ps1` and `install.sh` (`FENIX_DEFAULT_PHP_SOURCE`, next to the pinned checksums); you can also override it for one run with `FENIX_PHP_SOURCE=owner/repo@tag`, but then PHP is not pinned.
To build PHP yourself, use the `compile.sh` / `windows-compile-vs.ps1` scripts from [`axolotl-pm/PHP-Binaries`](https://github.com/axolotl-pm/PHP-Binaries), which include `webrtc`.

---

## Español

### Instalación rápida (recomendada)

Un solo comando descarga el servidor y una versión de PHP compatible, comprueba cada archivo y te dice cómo iniciarlo.
No necesitas permisos de administrador y no se envía nada a ningún sitio: el instalador solo descarga de GitHub
(`api.github.com`, `github.com` y `*.githubusercontent.com`).

**Windows 10/11 (64 bits)** – abre **PowerShell** (no hace falta abrirlo como administrador) y pega:

```powershell
irm https://raw.githubusercontent.com/PocketMine-Fenix/PocketMine-Fenix/HEAD/install.ps1 | iex
```

**Linux (x86_64) y macOS (Apple Silicon o Intel)** – abre una terminal y pega:

```bash
curl -fsSL https://raw.githubusercontent.com/PocketMine-Fenix/PocketMine-Fenix/HEAD/install.sh | bash
```

Al terminar, el instalador muestra la carpeta exacta y los dos comandos para iniciar el servidor (`cd "<carpeta>"` y `.\start.cmd` o `./start.sh`); en Windows también puedes hacer doble clic en `start.cmd` dentro de esa carpeta.
El primer inicio hace unas preguntas (idioma, nombre del servidor, puertos, tu gamertag para ser OP y, de forma opcional, para qué es el servidor, lo que elige un [perfil de rendimiento](PERFORMANCE.md)). Pulsa Enter para dejar las respuestas por defecto; en la pregunta del tipo de servidor la opción por defecto es "no estoy seguro / saltar", que no cambia nada.

#### ¿Dónde se instala?

- Si ejecutas el instalador **dentro de una carpeta de PocketMine-Fenix que ya existe** (con `PocketMine-Fenix.phar`, `pocketmine.yml` o `bin/.php-source`), actualiza esa carpeta.
- Si no, crea una carpeta `PocketMine-Fenix` dentro de la carpeta actual. (Una carpeta que solo tiene `server.properties` o un script de inicio podría ser de otro servidor, como Bedrock Dedicated Server, así que no se usa.)
- Para elegir tú la carpeta:
  - Windows: `$env:FENIX_DIR = "C:\ServidorMinecraft"; irm https://raw.githubusercontent.com/PocketMine-Fenix/PocketMine-Fenix/HEAD/install.ps1 | iex`
  - Linux/macOS: `curl -fsSL https://raw.githubusercontent.com/PocketMine-Fenix/PocketMine-Fenix/HEAD/install.sh | FENIX_DIR=~/servidor-minecraft bash`

#### Qué cambia el instalador (y qué no toca nunca)

| Escribe | Nunca toca |
|---|---|
| `PocketMine-Fenix.phar` (el anterior se guarda como `.bak`) | `worlds/`, `players/`, `plugins/`, `plugin_data/`, `resource_packs/` |
| `start.cmd` + `start.ps1` (Windows) o `start.sh` (Linux/macOS), los anteriores se guardan como `.bak` | `server.properties`, `pocketmine.yml`, `ops.txt`, `white-list.txt`, listas de baneos |
| `bin/php` (Windows) o `bin/php7` (Linux/macOS), y `bin/.php-source`. **Los cambios que hayas hecho en su `php.ini` se pierden** al reemplazar PHP; el `php.ini` anterior se guarda como `bin/php.ini.bak` | cualquier otro archivo que hayas creado |

Cómo se comprueban las descargas:

- **PHP** (la fuente por defecto) está fijado: el instalador contiene el SHA-256 de cada archivo (tabla de abajo) y rechaza cualquier otro, aunque el archivo de GitHub se reemplazara bajo la misma versión. Si eliges otra fuente o versión de PHP (`-PhpSource`/`-s`, `-PhpVersion`/`-p`), el instalador avisa de que ese PHP **no está fijado** y solo lo acepta si esa versión publica una suma de comprobación y el archivo coincide.
- **`PocketMine-Fenix.phar` y los scripts de inicio** se comprueban con el tamaño y el SHA-256 que publica la misma versión de GitHub. Eso detecta una descarga dañada, no una versión comprometida.
- Todo se descarga y se comprueba primero en una carpeta temporal, y el PHP nuevo se arranca ahí para comprobar su versión y sus extensiones. Solo entonces se reemplazan los archivos viejos. Si alguna comprobación falla, **no se cambia nada**; si reemplazar un archivo falla a medias (por ejemplo, un antivirus que todavía revisa el `php.exe` nuevo), se restauran los archivos anteriores.
- Si el servidor de esa carpeta está en marcha, el instalador se detiene y te pide que lo pares antes.

**Para actualizar:** ejecuta el mismo comando otra vez en la carpeta del servidor. Los archivos que ya están al día no se vuelven a descargar.

**¿Quieres leer el script antes de ejecutarlo?** Descárgalo, léelo y luego ejecútalo:

```powershell
irm https://raw.githubusercontent.com/PocketMine-Fenix/PocketMine-Fenix/HEAD/install.ps1 -OutFile install.ps1
powershell -ExecutionPolicy Bypass -File .\install.ps1 -Dir C:\ServidorMinecraft
```

```bash
curl -fsSLO https://raw.githubusercontent.com/PocketMine-Fenix/PocketMine-Fenix/HEAD/install.sh
bash install.sh -d ~/servidor-minecraft
```

| Opción (archivo) | Variable de entorno (también funciona con `irm \| iex` y `curl \| bash`) | Significado |
|---|---|---|
| `-Dir` / `-d` | `FENIX_DIR` | carpeta del servidor |
| `-Version` / `-v` | `FENIX_VERSION` | versión, por ejemplo `5.48.0` (por defecto: la última) |
| `-PhpSource` / `-s` | `FENIX_PHP_SOURCE` | versión de binarios de PHP, `dueño/repo@etiqueta` (no fijada) |
| `-PhpVersion` / `-p` | `FENIX_PHP_VERSION` | versión de PHP, por ejemplo `8.4` (no fijada salvo la de por defecto) |
| `-SkipPhp` / `-n` | `FENIX_SKIP_PHP=1` | usar tu propio PHP |

Cuando se ejecuta como archivo, el instalador termina con código 1 si falla.

### Instalación manual

1. Crea una carpeta vacía para el servidor.
2. Desde la [última versión](https://github.com/PocketMine-Fenix/PocketMine-Fenix/releases/latest), descarga `PocketMine-Fenix.phar` y el script de inicio de tu sistema (`start.cmd` para Windows, `start.sh` para Linux/macOS) en esa carpeta.
3. Descarga PHP desde la [versión de binarios de PHP](https://github.com/axolotl-pm/PHP-Binaries/releases/tag/php-build-42) que usa el instalador:

   | Sistema | Archivo | SHA-256 (fijado en los instaladores) |
   |---|---|---|
   | Windows 10/11 (64 bits) | `PHP-8.4-Windows-x64-PM5.zip` | `10d0a994b618282682aeeb3e15d4c8d4207910a9c9430e8e33de9e8726799d3a` |
   | Linux x86_64 | `PHP-8.4-Linux-x86_64-PM5.tar.gz` | `603bb1178cdcb95de2fb70da5d9130db6e61d792b3c40be6d367bc983b80fb09` |
   | macOS Apple Silicon | `PHP-8.4-MacOS-arm64-PM5.tar.gz` | `b7935415c2edac3722d48ad269f9acaea25e80b6b765975b0aa139d50c71be3f` |
   | macOS Intel | `PHP-8.4-MacOS-x86_64-PM5.tar.gz` | `79e4dcf82c03ed919364282cc613f7533421222d0c16b152633bf0a3e379daee` |

   Comprueba el archivo antes de descomprimirlo: `Get-FileHash PHP-8.4-Windows-x64-PM5.zip` (Windows), `sha256sum <archivo>` (Linux) o `shasum -a 256 <archivo>` (macOS) debe mostrar exactamente el valor de arriba.

4. Descomprímelo en la carpeta del servidor:
   - **Windows:** extrae el zip para que exista `bin\php\php.exe` dentro de la carpeta del servidor. Instala también el [Microsoft Visual C++ Redistributable](https://aka.ms/vs/17/release/vc_redist.x64.exe), o PHP no arrancará.
   - **Linux/macOS:** ejecuta `tar -xzf PHP-8.4-*-PM5.tar.gz` dentro de la carpeta del servidor, para que exista `bin/php7/bin/php`. Después corrige la ruta de extensiones en `php.ini`:

     ```bash
     EXTENSION_DIR=$(find "$(pwd)/bin/php7/lib/php/extensions" -maxdepth 1 -type d -name "no-debug-zts-*" | head -n 1)
     EXT_DIR_VALUE="$EXTENSION_DIR" awk '/^extension_dir/ { print "extension_dir=\"" ENVIRON["EXT_DIR_VALUE"] "\""; next } { print }' bin/php7/bin/php.ini > php.ini.new && mv php.ini.new bin/php7/bin/php.ini
     ```

5. Opcional: compara el SHA-256 del phar y del script de inicio con el valor `sha256:` que aparece junto a cada archivo en la página de la versión. Eso solo demuestra que la descarga no está dañada.
6. Inicia el servidor con `start.cmd` (doble clic) o `./start.sh`.

### Jugar por internet

Los jugadores de tu propia red (el mismo Wi-Fi o router) pueden entrar con tu IP local, que aparece en el resumen "listo" del servidor. Para jugadores de internet:

1. En tu router, redirige el puerto del servidor (por defecto `19132`) al equipo donde corre el servidor, **en TCP y en UDP**. Las versiones antiguas de Minecraft (RakNet) solo necesitan esto.
2. Las versiones actuales de Minecraft se conectan por **NetherNet**, que además usa puertos UDP para la conexión en sí. En `pocketmine.yml`, dentro de `transport.nethernet`, pon en `port-range` un rango fijo (por ejemplo `[19140, 19150]`) y redirige también ese rango UDP.
3. Pon tu IP pública en `transport.nethernet.advertise-addresses`, para que el servidor indique a los clientes una dirección a la que puedan llegar.

> Estos pasos de NetherNet siguen los comentarios de `pocketmine.yml`, pero el equipo de Fenix todavía no los ha probado de principio a fin. Si no te funcionan, abre un issue.

### Si algo sale mal

Los scripts de inicio revisan los problemas más comunes antes de arrancar y te dicen qué hacer:

| Mensaje | Qué hacer |
|---|---|
| `PHP was not found` | Ejecuta el instalador en la carpeta del servidor, o haz los pasos 3–4 de la instalación manual. |
| `PocketMine-Fenix.phar was not found` | Ejecuta el instalador en la carpeta del servidor, o descarga el phar de la última versión. |
| `Microsoft Visual C++ Redistributable is missing` | Instálalo desde <https://aka.ms/vs/17/release/vc_redist.x64.exe>. |
| `... is missing extensions that PocketMine-Fenix needs` | Estás usando un PHP normal (por ejemplo el de XAMPP o el de tu distribución de Linux). PocketMine-Fenix necesita su PHP especial: ejecuta el instalador. |
| `needs PHP 8.1 or newer` | Ejecuta el instalador para obtener un PHP actual. |
| `[WARNING] ... has no "webrtc" extension`, o `NetherNet transport is not running` en el registro del servidor | Los jugadores con versiones actuales de Minecraft **no pueden entrar**: se conectan por NetherNet, que necesita esta extensión. Solo las versiones antiguas pueden entrar por RakNet. Ejecuta el instalador para obtener el PHP por defecto, que la incluye. Los PHP antiguos (por ejemplo los de `pmmp/PHP-Binaries`) no la tienen. |
| Las versiones actuales de Minecraft no ven el servidor o no logran entrar, pero no hay ningún error | Comprueba que el registro del servidor muestre `Started HTTP signaling on ...`. En un equipo con VPN o adaptadores de red virtuales (Tailscale, Hyper-V, Docker...), pon en `transport.nethernet.advertise-addresses` de `pocketmine.yml` la dirección que deben usar los jugadores (tu IP local o pública). A veces el primer intento falla en el cliente con un error de "servicios multijugador"; vuelve a intentarlo tras uno o dos minutos. |
| Errores de `opcache.so` o al cargar extensiones (Linux/macOS) | La ruta de extensiones de `php.ini` es incorrecta. Ejecuta el instalador otra vez, o los comandos del paso 4. |
| `needs bash` | Ejecutaste `sh install.sh` o `sh start.sh`; en Debian/Ubuntu `sh` no es bash. Usa `bash install.sh` y `./start.sh`. |
| `There is no prebuilt PHP for Linux on aarch64` (Raspberry Pi, servidores ARM) | Aún no hay PHP precompilado para Linux ARM. Compílalo con `compile.sh` de [`axolotl-pm/PHP-Binaries`](https://github.com/axolotl-pm/PHP-Binaries), ponlo en la carpeta del servidor como `bin/php7` (para un servidor nuevo `./PocketMine-Fenix/bin/php7`, o `DIR/bin/php7` con `-d DIR`) y ejecuta el instalador con `-n`. `start.sh` usa `bin/php7/bin/php` de su propia carpeta; si no existe, el `php` de tu PATH, o el PHP que indiques con `./start.sh -p /ruta/a/php`. |

¿Sigues atascado? Abre un issue: <https://github.com/PocketMine-Fenix/PocketMine-Fenix/issues>.

### Sobre las versiones de PHP

PocketMine-Fenix necesita PHP con extensiones extra (pmmpthread, chunkutils2, leveldb, morton, encoding, crypto, igbinary...), así que un PHP normal no sirve.
También necesita `webrtc` para NetherNet, la conexión que usan los clientes actuales de Minecraft; solo la incluyen las compilaciones de Axolotl de abajo
(verificado en Windows con `php-build-42`, PHP 8.4.28: un cliente de Minecraft 26.65 entró por NetherNet).
El repositorio original `pmmp/PHP-Binaries` está archivado y no tendrá versiones nuevas. El instalador usa
[`axolotl-pm/PHP-Binaries`](https://github.com/axolotl-pm/PHP-Binaries), que sí se mantiene, fijado a una compilación concreta y al SHA-256 de cada archivo, para que todos reciban el mismo binario probado.
La fuente es un único ajuste al principio de `install.ps1` y de `install.sh` (`FENIX_DEFAULT_PHP_SOURCE`, junto a las sumas fijadas); también puedes cambiarla para una sola ejecución con `FENIX_PHP_SOURCE=dueño/repo@etiqueta`, pero entonces PHP no queda fijado.
Para compilar PHP tú mismo, usa los scripts `compile.sh` / `windows-compile-vs.ps1` de [`axolotl-pm/PHP-Binaries`](https://github.com/axolotl-pm/PHP-Binaries), que incluyen `webrtc`.
