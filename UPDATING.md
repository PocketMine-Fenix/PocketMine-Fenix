# Keeping PocketMine-Fenix up to date

This guide is written for **three audiences**. Pick yours:

| You are... | Read |
|------------|------|
| 🎮 A server owner (no programming) | [Section A](#a-for-server-owners-no-programming-needed) |
| 👨‍💻 A developer adding a new Minecraft version | [Section B](#b-for-developers-the-update-pattern) |
| 🤖 An AI agent / automation | [Section C](#c-for-ai-agents-executable-checklist) |

---

## A. For server owners (no programming needed)

### How do I know which Minecraft versions my server accepts?

Run this in your server folder, with the PHP the installer put there (a `php` from elsewhere usually lacks the
extensions PocketMine-Fenix needs):

```
bin\php\php.exe PocketMine-Fenix.phar --version          (Windows)
./bin/php7/bin/php PocketMine-Fenix.phar --version       (Linux/macOS)
```

You will see something like:

```
Multi-version support: Minecraft 1.20.0 - 1.26.70 (33 versions, protocols 589 to 2259)
```

Everything between those protocol numbers can join your server.
Protocol → game version mapping: https://minecraft.wiki/w/Protocol_version

### A new Minecraft version just came out. What do I do?

**Option 1 — automatic (recommended):** type this in the server console or as an OP in-game:

```
updatepm
```

It checks GitHub for the newest release, downloads it and swaps it into place.
Then **restart the server** to apply. You can also let the server warn you
automatically (`auto-updater.enabled` in `pocketmine.yml`, on by default).

> Servers on **5.48.0 or older** must use Option 2 once: the self-updater in releases 5.45–5.48 never
> replaced the installed file. `updatepm` works from Fenix release 5.49.0 onward.

**Option 2 — manual:**

1. Download `PocketMine-Fenix.phar` from the latest release.
2. Stop your server, replace the old `.phar` file with the new one.
3. Start the server. Done — old and new clients can both join.

**Do not delete** your `worlds/`, `players/`, `plugins/` or `pocketmine.yml` folders when updating.

**Copy the `worlds/` folder before you update.** A newer version may save worlds in a newer format, and an older
version cannot open them afterwards. The copy is what lets you go back.

### What `updatepm` does, and how to roll back

`updatepm` only installs a release whose `PocketMine-Fenix.phar` matches the SHA-256 digest GitHub
publishes for it and whose built-in version equals the release number. It downloads to a temporary
file, keeps a copy of your current version as `PocketMine-Fenix.phar.old`, and then puts the new file in
place of `PocketMine-Fenix.phar`; the new version runs after the next restart. Running `updatepm`
again before restarting does nothing ("already installed"). With
`auto-updater.auto-download: true` the new version is downloaded in the background beforehand as
`PocketMine-Fenix.phar.new`.

`PocketMine-Fenix.phar.old` is always the last version that actually ran. If a newer release comes
out before you restarted and you run `updatepm` again, the new one is installed but the backup stays
the version you were running. `updatepm` never installs a release that is older than (or the same
as) the installed file.

On Windows a running server's phar cannot be overwritten, so it is moved aside as
`PocketMine-Fenix.phar.replaced-…` and deleted at the next start. If the server stops at exactly that
moment and `PocketMine-Fenix.phar` is missing, `start.cmd`, `start.ps1` and `start.sh` put it back
by themselves (the verified new version if it is there, otherwise the old one) and say so.

The backup is never deleted automatically; the next update after a restart replaces it.

**To roll back**, stop the server first. If the start script restarts it in a loop, close the script (Ctrl+C) too.
Then do one of these:

- Delete `PocketMine-Fenix.phar` and rename `PocketMine-Fenix.phar.old` to `PocketMine-Fenix.phar`.
- Or install a release by number with the installer files from [INSTALL.md](INSTALL.md), in the server folder:
  `powershell -ExecutionPolicy Bypass -File install.ps1 -Version 5.49.0` (Windows) or `bash install.sh -v 5.49.0`
  (Linux/macOS). This also puts back that release's start scripts.

If the newer version already opened your worlds and the older one refuses them, put back the copy of `worlds/`.

`updatepm` and the background download only trust GitHub: the file must come over verified HTTPS from
GitHub's release hosts and match the SHA-256 digest that GitHub publishes for the release asset. That
protects against tampering on the network, broken or partial downloads and files that are not a
PocketMine-Fenix release. It does **not** protect against someone who can publish releases in this
repository (a compromised maintainer account or token), nor against GitHub itself. The phar's own
SHA-1 checksum only detects damage; it is not a signature. Releases are not signed with a project key.

### My players see "Outdated client" / "Outdated server"

| Message | Meaning |
|---------|---------|
| "Outdated client" | The player's Minecraft is too old for this server. Update the game, or lower the accepted versions in `pocketmine.yml`. |
| "Outdated server" | The server doesn't know the player's brand-new version yet. A newer PocketMine-Fenix release is needed — check the Releases page. |

---

## B. For developers: adding a new Minecraft version

PocketMine-Fenix gets new Minecraft versions from its upstream,
[NetherGamesMC/PocketMine-MP](https://github.com/NetherGamesMC/PocketMine-MP), whose protocol and
data libraries (`nethergamesmc/bedrock-protocol`, `nethergamesmc/bedrock-data`) are installed by
Composer. There are no hand-ported protocol tables in this repository any more.

1. **Find the protocol number** of the new client: tag `vX.Y.Z` of
   [Mojang/bedrock-protocol-docs](https://github.com/Mojang/bedrock-protocol-docs) has it as
   `x-protocol-version` in every `json/*.json` file; the Minecraft Wiki page of the version shows
   it in the infobox. Hotfixes often keep the protocol (26.60 to 26.66 all use 2225).
2. **Check whether upstream already accepts it**:
   `php src/PocketMine.php --version` prints the accepted range, and
   `vendor/nethergamesmc/bedrock-protocol/src/ProtocolInfo.php` lists `ACCEPTED_PROTOCOL`.
3. **If not, sync upstream** once NetherGamesMC has released it: follow
   [UPSTREAM.md](UPSTREAM.md) ("Syncing a new upstream release"), or run the *Upstream sync*
   workflow, which opens the pull request for you.
4. **Run the gates** listed in UPSTREAM.md (phpstan, phpunit, php-cs-fixer, `composer update-codegen`
   with no diff), boot a server and join with the new client.
5. **Release**: see "Releasing PocketMine-Fenix" in UPSTREAM.md (bump `FenixVersion::RELEASE`, add the
   changelog, push the tag); the *Fenix release* workflow builds
   `PocketMine-Fenix.phar` and creates a draft release for a maintainer to publish.

If the version is urgent and upstream has not released it, see "A new Minecraft version" in
UPSTREAM.md: the change belongs in the protocol library (pull request to NetherGamesMC, or a
temporary fork), never in hand-written tables in Fenix's `src/`.

---

## C. For AI agents: executable checklist

```
[ ] 1. Read UPSTREAM.md. Fenix code lives in src/fenix/; upstream files only get hook lines.
[ ] 2. CONFIRM the client's protocol from Mojang/bedrock-protocol-docs (x-protocol-version).
[ ] 3. CHECK vendor/nethergamesmc/bedrock-protocol/src/ProtocolInfo.php. Already accepted? Stop.
[ ] 4. git fetch upstream stable; branch from next; git merge --no-ff upstream/stable.
[ ] 5. RESOLVE conflicts with the rules in UPSTREAM.md ("Resolving conflicts").
[ ] 6. RUN composer install, then composer update-codegen (must produce no diff).
[ ] 7. GATE vendor/bin/phpstan analyze --no-progress --memory-limit=2G
[ ] 8. GATE vendor/bin/phpunit --bootstrap vendor/autoload.php --fail-on-warning tests/phpunit
[ ] 9. GATE php-cs-fixer fix --dry-run --diff
[ ] 10. BOOT php src/PocketMine.php --no-wizard --settings.enable-dev-builds=1, then
        php tools/ping-server.php 127.0.0.1 <port>; the reply carries the new protocol.
[ ] 11. PUSH the branch and open a pull request against next. Do not push to stable or next,
        do not tag, do not publish releases.
```

Rules of engagement:

- Never edit `LICENSE` files or source file LGPL headers.
- Never copy protocol libraries into this repository; change them upstream.
- If a step fails, fix it before going on; never comment out failing code to pass a gate.

---

## Resumen rápido en español

**¿Dueño de un servidor?** Cuando salga una versión nueva de Minecraft: espera a que aparezca una
release aquí, descarga el `PocketMine-Fenix.phar` nuevo, reemplaza el archivo viejo y reinicia
(en 5.48.0 o anterior hay que hacerlo a mano una vez; `updatepm` funciona a partir de la versión 5.49.0 de Fenix).
Antes de actualizar, copia la carpeta `worlds/`: una versión nueva puede guardar los mundos en un formato que la
anterior ya no abre. Para volver atrás, para el servidor y ejecuta el instalador con el número de versión, por ejemplo
`install.ps1 -Version 5.49.0` o `install.sh -v 5.49.0`. Con `php PocketMine-Fenix.phar --version` ves qué versiones
acepta tu servidor.

**¿Desarrollador?** Las versiones nuevas de Minecraft llegan desde upstream
(NetherGamesMC/PocketMine-MP) al fusionar su rama `stable`; no hay tablas de protocolo que portar a
mano. Sigue [UPSTREAM.md](UPSTREAM.md): fusiona upstream, resuelve conflictos con las reglas
indicadas, ejecuta `composer install` y `composer update-codegen`, y pasa phpstan, phpunit y
php-cs-fixer antes de abrir el pull request.
