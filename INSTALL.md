# Installing PocketMine-Fenix

[English](#english) · [Español](#español)

---

## English

### Quick install (recommended)

One command downloads the server, a compatible PHP build, checks every file, and tells you how to start.
No administrator rights are needed, and nothing is sent anywhere: the installer only talks to GitHub to download.

**Windows 10/11 (64-bit)** – open **PowerShell** (no need to run it as administrator) and paste:

```powershell
irm https://raw.githubusercontent.com/PocketMine-Fenix/PocketMine-Fenix/stable/install.ps1 | iex
```

Then start the server:

```powershell
cd PocketMine-Fenix
.\start.cmd
```

**Linux (x86_64) and macOS (Apple Silicon or Intel)** – open a terminal and paste:

```bash
curl -fsSL https://raw.githubusercontent.com/PocketMine-Fenix/PocketMine-Fenix/stable/install.sh | bash
cd PocketMine-Fenix && ./start.sh
```

The first start asks a few questions (language, server name, ports, your gamertag for OP). Press Enter to keep the default answers.

#### Where does it install?

- If you run the installer **inside an existing server folder** (one with `PocketMine-Fenix.phar`, `server.properties`, `pocketmine.yml` or a start script), it updates that folder.
- Otherwise it creates a `PocketMine-Fenix` folder inside the current folder.
- To choose the folder yourself:
  - Windows: `$env:FENIX_DIR = "C:\MinecraftServer"; irm https://raw.githubusercontent.com/PocketMine-Fenix/PocketMine-Fenix/stable/install.ps1 | iex`
  - Linux/macOS: `curl -fsSL https://raw.githubusercontent.com/PocketMine-Fenix/PocketMine-Fenix/stable/install.sh | FENIX_DIR=~/minecraft-server bash`

#### What the installer changes (and what it never touches)

| It writes | It never touches |
|---|---|
| `PocketMine-Fenix.phar` (the previous one is kept as `.bak`) | `worlds/`, `players/`, `plugins/`, `plugin_data/`, `resource_packs/` |
| `start.cmd` + `start.ps1` (Windows) or `start.sh` (Linux/macOS), previous ones kept as `.bak` | `server.properties`, `pocketmine.yml`, `ops.txt`, `white-list.txt`, ban lists |
| `bin/php` (Windows) or `bin/php7` (Linux/macOS), plus `bin/.php-source` | any other file you created |

Every download is checked against the size and SHA-256 checksum that GitHub publishes for it. If a check fails, nothing is installed.

**Updating:** run the same command again in the server folder (stop the server first). Files that are already up to date are not downloaded again.

**Want to read the script before running it?** Download it first, read it, then run it:

```powershell
irm https://raw.githubusercontent.com/PocketMine-Fenix/PocketMine-Fenix/stable/install.ps1 -OutFile install.ps1
powershell -ExecutionPolicy Bypass -File .\install.ps1 -Dir C:\MinecraftServer
```

```bash
curl -fsSLO https://raw.githubusercontent.com/PocketMine-Fenix/PocketMine-Fenix/stable/install.sh
bash install.sh -d ~/minecraft-server
```

Options: `-Dir`/`-d` (folder), `-Version`/`-v` (release tag, e.g. `5.48.0`), `-PhpSource`/`-s` (`owner/repo@tag`), `-PhpVersion`/`-p` (e.g. `8.4`), `-SkipPhp`/`-n` (keep your own PHP).

### Manual install

1. Create an empty folder for the server.
2. From the [latest release](https://github.com/PocketMine-Fenix/PocketMine-Fenix/releases/latest), download `PocketMine-Fenix.phar` and the start script for your system (`start.cmd` for Windows, `start.sh` for Linux/macOS) into that folder.
3. Download PHP from the [PHP binaries release](https://github.com/axolotl-pm/PHP-Binaries/releases/tag/php-build-42) used by the installer:

   | System | File |
   |---|---|
   | Windows 10/11 (64-bit) | `PHP-8.4-Windows-x64-PM5.zip` |
   | Linux x86_64 | `PHP-8.4-Linux-x86_64-PM5.tar.gz` |
   | macOS Apple Silicon | `PHP-8.4-MacOS-arm64-PM5.tar.gz` |
   | macOS Intel | `PHP-8.4-MacOS-x86_64-PM5.tar.gz` |

4. Unpack it into the server folder:
   - **Windows:** extract the zip so that `bin\php\php.exe` exists inside the server folder. Also install the [Microsoft Visual C++ Redistributable](https://aka.ms/vs/17/release/vc_redist.x64.exe), or PHP will not start.
   - **Linux/macOS:** `tar -xzf PHP-8.4-*-PM5.tar.gz` inside the server folder, so that `bin/php7/bin/php` exists. Then fix the extension path in `php.ini`:

     ```bash
     EXTENSION_DIR=$(find "$(pwd)/bin/php7/lib/php/extensions" -maxdepth 1 -type d -name "no-debug-zts-*" | head -n 1)
     sed -i.bak "s{^extension_dir=.*{extension_dir=\"$EXTENSION_DIR\"{" bin/php7/bin/php.ini
     ```

5. Optional but recommended: compare each file's SHA-256 with the `sha256:` value shown next to it on the release page (`Get-FileHash file` on Windows, `sha256sum file` on Linux, `shasum -a 256 file` on macOS).
6. Start the server with `start.cmd` (double-click it) or `./start.sh`.

### If something goes wrong

The start scripts check the most common problems before starting and print what to do:

| Message | What to do |
|---|---|
| `PHP was not found` | Run the installer in the server folder, or do step 3–4 of the manual install. |
| `PocketMine-Fenix.phar was not found` | Run the installer in the server folder, or download the phar from the latest release. |
| `Microsoft Visual C++ Redistributable is missing` | Install it from <https://aka.ms/vs/17/release/vc_redist.x64.exe>. |
| `... is missing extensions that PocketMine-Fenix needs` | You are using a regular PHP (for example from XAMPP or your Linux distribution). PocketMine-Fenix needs the special PHP build: run the installer. |
| `needs PHP 8.1 or newer` | Run the installer to get a current PHP build. |
| `[WARNING] ... has no "webrtc" extension` | The server still starts. Current Minecraft versions connect through NetherNet, which needs this extension; on a PocketMine-Fenix version that uses NetherNet, players on those versions cannot join without it (they don't see the server or can't connect). Run the installer to get the default PHP build, which includes it. Older PHP builds (for example from `pmmp/PHP-Binaries`) don't have it. |
| `opcache.so` / extension loading errors (Linux/macOS) | The `php.ini` extension path is wrong. Run the installer again, or the `sed` command from step 4. |

Still stuck? Open an issue: <https://github.com/PocketMine-Fenix/PocketMine-Fenix/issues>.

### About the PHP builds

PocketMine-Fenix needs PHP with extra extensions (pmmpthread, chunkutils2, leveldb, morton, encoding, crypto, igbinary...), so a normal PHP install does not work.
Versions that use NetherNet, the connection current Minecraft clients use, also need `webrtc`, which only the Axolotl builds below include.
The original `pmmp/PHP-Binaries` repository is archived and will not get new builds. The installer uses the actively maintained
[`axolotl-pm/PHP-Binaries`](https://github.com/axolotl-pm/PHP-Binaries), pinned to a specific build so everyone gets the same tested binary.
The source is a single setting at the top of `install.ps1` and `install.sh` (`FENIX_DEFAULT_PHP_SOURCE`); you can also override it for one run with `FENIX_PHP_SOURCE=owner/repo@tag`.
To build PHP yourself, use the scripts in [`build/php`](build/php/README.md).

---

## Español

### Instalación rápida (recomendada)

Un solo comando descarga el servidor y una versión de PHP compatible, comprueba cada archivo y te dice cómo iniciarlo.
No necesitas permisos de administrador y no se envía nada a ningún sitio: el instalador solo se conecta a GitHub para descargar.

**Windows 10/11 (64 bits)** – abre **PowerShell** (no hace falta abrirlo como administrador) y pega:

```powershell
irm https://raw.githubusercontent.com/PocketMine-Fenix/PocketMine-Fenix/stable/install.ps1 | iex
```

Después inicia el servidor:

```powershell
cd PocketMine-Fenix
.\start.cmd
```

**Linux (x86_64) y macOS (Apple Silicon o Intel)** – abre una terminal y pega:

```bash
curl -fsSL https://raw.githubusercontent.com/PocketMine-Fenix/PocketMine-Fenix/stable/install.sh | bash
cd PocketMine-Fenix && ./start.sh
```

El primer inicio hace unas preguntas (idioma, nombre del servidor, puertos, tu gamertag para ser OP). Pulsa Enter para dejar las respuestas por defecto.

#### ¿Dónde se instala?

- Si ejecutas el instalador **dentro de la carpeta de un servidor que ya existe** (con `PocketMine-Fenix.phar`, `server.properties`, `pocketmine.yml` o un script de inicio), actualiza esa carpeta.
- Si no, crea una carpeta `PocketMine-Fenix` dentro de la carpeta actual.
- Para elegir tú la carpeta:
  - Windows: `$env:FENIX_DIR = "C:\ServidorMinecraft"; irm https://raw.githubusercontent.com/PocketMine-Fenix/PocketMine-Fenix/stable/install.ps1 | iex`
  - Linux/macOS: `curl -fsSL https://raw.githubusercontent.com/PocketMine-Fenix/PocketMine-Fenix/stable/install.sh | FENIX_DIR=~/servidor-minecraft bash`

#### Qué cambia el instalador (y qué no toca nunca)

| Escribe | Nunca toca |
|---|---|
| `PocketMine-Fenix.phar` (el anterior se guarda como `.bak`) | `worlds/`, `players/`, `plugins/`, `plugin_data/`, `resource_packs/` |
| `start.cmd` + `start.ps1` (Windows) o `start.sh` (Linux/macOS), los anteriores se guardan como `.bak` | `server.properties`, `pocketmine.yml`, `ops.txt`, `white-list.txt`, listas de baneos |
| `bin/php` (Windows) o `bin/php7` (Linux/macOS), y `bin/.php-source` | cualquier otro archivo que hayas creado |

Cada descarga se comprueba con el tamaño y la suma SHA-256 que GitHub publica para ella. Si alguna comprobación falla, no se instala nada.

**Para actualizar:** ejecuta el mismo comando otra vez en la carpeta del servidor (detén el servidor antes). Los archivos que ya están al día no se vuelven a descargar.

**¿Quieres leer el script antes de ejecutarlo?** Descárgalo, léelo y luego ejecútalo:

```powershell
irm https://raw.githubusercontent.com/PocketMine-Fenix/PocketMine-Fenix/stable/install.ps1 -OutFile install.ps1
powershell -ExecutionPolicy Bypass -File .\install.ps1 -Dir C:\ServidorMinecraft
```

```bash
curl -fsSLO https://raw.githubusercontent.com/PocketMine-Fenix/PocketMine-Fenix/stable/install.sh
bash install.sh -d ~/servidor-minecraft
```

Opciones: `-Dir`/`-d` (carpeta), `-Version`/`-v` (versión, por ejemplo `5.48.0`), `-PhpSource`/`-s` (`dueño/repo@etiqueta`), `-PhpVersion`/`-p` (por ejemplo `8.4`), `-SkipPhp`/`-n` (usar tu propio PHP).

### Instalación manual

1. Crea una carpeta vacía para el servidor.
2. Desde la [última versión](https://github.com/PocketMine-Fenix/PocketMine-Fenix/releases/latest), descarga `PocketMine-Fenix.phar` y el script de inicio de tu sistema (`start.cmd` para Windows, `start.sh` para Linux/macOS) en esa carpeta.
3. Descarga PHP desde la [versión de binarios de PHP](https://github.com/axolotl-pm/PHP-Binaries/releases/tag/php-build-42) que usa el instalador:

   | Sistema | Archivo |
   |---|---|
   | Windows 10/11 (64 bits) | `PHP-8.4-Windows-x64-PM5.zip` |
   | Linux x86_64 | `PHP-8.4-Linux-x86_64-PM5.tar.gz` |
   | macOS Apple Silicon | `PHP-8.4-MacOS-arm64-PM5.tar.gz` |
   | macOS Intel | `PHP-8.4-MacOS-x86_64-PM5.tar.gz` |

4. Descomprímelo en la carpeta del servidor:
   - **Windows:** extrae el zip para que exista `bin\php\php.exe` dentro de la carpeta del servidor. Instala también el [Microsoft Visual C++ Redistributable](https://aka.ms/vs/17/release/vc_redist.x64.exe), o PHP no arrancará.
   - **Linux/macOS:** ejecuta `tar -xzf PHP-8.4-*-PM5.tar.gz` dentro de la carpeta del servidor, para que exista `bin/php7/bin/php`. Después corrige la ruta de extensiones en `php.ini`:

     ```bash
     EXTENSION_DIR=$(find "$(pwd)/bin/php7/lib/php/extensions" -maxdepth 1 -type d -name "no-debug-zts-*" | head -n 1)
     sed -i.bak "s{^extension_dir=.*{extension_dir=\"$EXTENSION_DIR\"{" bin/php7/bin/php.ini
     ```

5. Opcional pero recomendado: compara el SHA-256 de cada archivo con el valor `sha256:` que aparece a su lado en la página de la versión (`Get-FileHash archivo` en Windows, `sha256sum archivo` en Linux, `shasum -a 256 archivo` en macOS).
6. Inicia el servidor con `start.cmd` (doble clic) o `./start.sh`.

### Si algo sale mal

Los scripts de inicio revisan los problemas más comunes antes de arrancar y te dicen qué hacer:

| Mensaje | Qué hacer |
|---|---|
| `PHP was not found` | Ejecuta el instalador en la carpeta del servidor, o haz los pasos 3–4 de la instalación manual. |
| `PocketMine-Fenix.phar was not found` | Ejecuta el instalador en la carpeta del servidor, o descarga el phar de la última versión. |
| `Microsoft Visual C++ Redistributable is missing` | Instálalo desde <https://aka.ms/vs/17/release/vc_redist.x64.exe>. |
| `... is missing extensions that PocketMine-Fenix needs` | Estás usando un PHP normal (por ejemplo el de XAMPP o el de tu distribución de Linux). PocketMine-Fenix necesita su PHP especial: ejecuta el instalador. |
| `needs PHP 8.1 or newer` | Ejecuta el instalador para obtener un PHP actual. |
| `[WARNING] ... has no "webrtc" extension` | El servidor arranca igual. Las versiones actuales de Minecraft se conectan por NetherNet, que necesita esta extensión; en una versión de PocketMine-Fenix que use NetherNet, los jugadores con esas versiones no podrán entrar sin ella (no ven el servidor o no logran conectarse). Ejecuta el instalador para obtener el PHP por defecto, que la incluye. Los PHP antiguos (por ejemplo los de `pmmp/PHP-Binaries`) no la tienen. |
| Errores de `opcache.so` o al cargar extensiones (Linux/macOS) | La ruta de extensiones de `php.ini` es incorrecta. Ejecuta el instalador otra vez, o el comando `sed` del paso 4. |

¿Sigues atascado? Abre un issue: <https://github.com/PocketMine-Fenix/PocketMine-Fenix/issues>.

### Sobre las versiones de PHP

PocketMine-Fenix necesita PHP con extensiones extra (pmmpthread, chunkutils2, leveldb, morton, encoding, crypto, igbinary...), así que un PHP normal no sirve.
Las versiones que usan NetherNet, la conexión que usan los clientes actuales de Minecraft, también necesitan `webrtc`, que solo incluyen las compilaciones de Axolotl de abajo.
El repositorio original `pmmp/PHP-Binaries` está archivado y no tendrá versiones nuevas. El instalador usa
[`axolotl-pm/PHP-Binaries`](https://github.com/axolotl-pm/PHP-Binaries), que sí se mantiene, fijado a una compilación concreta para que todos reciban el mismo binario probado.
La fuente es un único ajuste al principio de `install.ps1` y de `install.sh` (`FENIX_DEFAULT_PHP_SOURCE`); también puedes cambiarla para una sola ejecución con `FENIX_PHP_SOURCE=dueño/repo@etiqueta`.
Para compilar PHP tú mismo, usa los scripts de [`build/php`](build/php/README.md).
