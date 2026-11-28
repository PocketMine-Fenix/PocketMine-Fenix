# Where PocketMine-Fenix comes from, and how to keep it in sync

PocketMine-Fenix is a small set of changes on top of an actively maintained upstream.
It does **not** maintain its own copy of the Minecraft protocol: new game versions arrive by
merging upstream. This file explains the lineage, which files are Fenix's own, and the exact
procedure for pulling in a new upstream release.

## Lineage

| Project | Role |
|---------|------|
| [pmmp/PocketMine-MP](https://github.com/pmmp/PocketMine-MP) | The original server (archived in July 2026). |
| [axolotl-pm/PocketMine-MP](https://github.com/axolotl-pm/PocketMine-MP) | Active continuation of PocketMine-MP (single protocol). Also maintains BedrockProtocol, BedrockData, the block/item upgrade schemas, PHP-Binaries and NetherNet. |
| [NetherGamesMC/PocketMine-MP](https://github.com/NetherGamesMC/PocketMine-MP) | Axolotl-PM plus **multi-version support** (one server, many client protocols). Merges every Axolotl-PM release. Its protocol/data libraries are [NetherGamesMC/BedrockProtocol](https://github.com/NetherGamesMC/BedrockProtocol) and [NetherGamesMC/BedrockData](https://github.com/NetherGamesMC/BedrockData). |
| **PocketMine-Fenix** (branch `next`) | NetherGamesMC/PocketMine-MP `stable` + the Fenix changes listed below, as ordinary commits on top of the full upstream history. |

All of these are LGPL-3.0. Keep upstream license headers and copyright notices untouched.

The `stable` branch (releases 5.45.0–5.48.0) is older: it was a squashed snapshot of
NetherGamesMC/PocketMine-MP commit `d519b9051` (2026-06-23) with protocol libraries copied into
`libs/` and ported by hand, so it shares no history with upstream. `next` replaces that approach.

## Dependencies

The protocol and data libraries are **not vendored**. Composer installs them at the exact commits
pinned in `composer.lock`, the same way upstream does:

| Package | Source |
|---------|--------|
| `nethergamesmc/bedrock-protocol`, `nethergamesmc/bedrock-data` | NetherGamesMC (VCS repositories in `composer.json`, `dev-master` pinned by commit in `composer.lock`) |
| `axolotl-pm/bedrock-block-upgrade-schema`, `axolotl-pm/bedrock-item-upgrade-schema`, `axolotl-pm/nethernet` | Packagist |
| everything else (`pocketmine/*`, etc.) | Packagist |

Why not vendored: every copy in `libs/` had to be re-ported by hand for each Minecraft release,
which is how `stable` fell three months behind. With Composer, a new game version is one upstream
merge plus `composer install`. The one risk is that the NetherGames repositories rewrite history and
the pinned commit disappears; if that ever happens, fork those two repositories into the
PocketMine-Fenix organisation and point `composer.json` at the forks.

## Fenix-owned files

Code that only exists in PocketMine-Fenix lives in `src/fenix/` (namespace `pocketmine\fenix`)
wherever possible, so upstream files only need one-line hooks.

| File(s) | Feature |
|---------|---------|
| `src/fenix/network/AcceptedProtocols.php` | `network.accepted-protocols` setting |
| `src/fenix/network/MultiversionInfo.php` | protocol range in logs, `--version`, `/version`, `/status`; `[MV]` server list tag |
| `src/fenix/updater/*` | GitHub Releases update checker, background pre-download, self-update task |
| `src/fenix/command/UpdatePmCommand.php`, `WhatsNewCommand.php` | `/updatepm`, `/whatsnew` |
| `src/fenix/FenixCommands.php` | registers the Fenix permissions and commands |
| `src/fenix/player/PlayerSessionTracker.php` | client version/device and session length logs, update notice for operators |
| `src/fenix/world/JavaNbtReader.php` | reads `TAG_Long_Array` in Java Edition chunks |
| `src/world/format/io/region/JavaBlockStateTranslator.php`, `ModernJavaAnvilDeserializer.php` | Java Edition 1.18+ world import |
| `resources/java-mappings/*`, `tools/generate-java-block-mappings.php` | Java → Bedrock block mappings |
| `resources/php-recommended.ini` | recommended PHP settings |
| `tests/phpunit/fenix/**` | tests of Fenix code |
| `UPSTREAM.md`, `UPDATING.md`, `TESTING.md`, `README.es.md`, `changelogs/fenix/*` | documentation |
| `.github/workflows/upstream-sync.yml` | automated upstream sync pull requests |

### Upstream files Fenix modifies

| File | Change |
|------|--------|
| `src/Server.php` | `getAcceptedProtocols()`, startup log line, `FenixCommands::register()`, `GitHubUpdateChecker`, updater tick, fewer community links in the startup splash |
| `src/player/Player.php` | two `PlayerSessionTracker` calls |
| `src/network/mcpe/NetworkSession.php` | `getServer()`; reused encoding buffers |
| `src/network/mcpe/StandardPacketBroadcaster.php` | reused encoding buffers |
| `src/network/mcpe/handler/SessionStartPacketHandler.php` | checks `Server::getAcceptedProtocols()` |
| `src/network/mcpe/raklib/RakLibInterface.php` | `[MV]` tag |
| `src/PocketMine.php`, `src/command/defaults/VersionCommand.php`, `StatusCommand.php` | multi-version info lines |
| `src/GarbageCollectorManager.php` | only slow GC runs are logged |
| `src/VersionInfo.php` | `NAME`, `GITHUB_URL` (the version number stays upstream's) |
| `src/world/WorldManager.php`, `src/world/format/io/{FormatConverter,data/JavaWorldData,region/Anvil,region/LegacyAnvilChunkTrait,region/PMAnvil}.php` | Java world import |
| `resources/pocketmine.yml`, `generated/YmlServerProperties.php` | Fenix settings and defaults (marked `PocketMine-Fenix:` in comments) |
| `composer.json`, `composer.lock` | package name, HTTPS repository URLs |
| `build/server-phar*.php`, `build/generate-build-info-json.php`, `start.*`, `docker/*`, `tests/travis.sh` | `PocketMine-Fenix.phar` file name |
| `.github/workflows/draft-release*.yml`, `support.yml`, `.github/ISSUE_TEMPLATE/*` | Fenix releases and links |
| `README.md`, `BUILDING.md`, `CONTRIBUTING.md`, `SECURITY.md`, `doxygen/*`, `resources/translations/README.md`, `.gitignore` | documentation |

### Upstream files Fenix deletes

`.github/FUNDING.yml`, `.github/dependabot.yml` and the workflows that need upstream
infrastructure secrets: `branch-sync-cron-trigger.yml`, `crowdin-download-cron-trigger.yml`,
`discord-release-embed.php`, `discord-release-notify.yml`, `docker-image-publish.yml`,
`team-pr-auto-approve.yml`, `update-updater-api.yml`.

## Syncing a new upstream release (manual procedure)

NetherGamesMC does not tag releases. A release is a merge of an Axolotl-PM `Ready X.Y.Z` commit
into their `stable`; `src/VersionInfo.php` `BASE_VERSION` then changes.

```
git remote add upstream https://github.com/NetherGamesMC/PocketMine-MP.git   # once
git fetch upstream stable
git switch next && git pull
git switch -c upstream-sync/<version>
git merge --no-ff upstream/stable
```

Resolve conflicts (see below), then:

```
composer install                      # installs the protocol/data commits upstream pinned
composer update-codegen               # must leave no diff
vendor/bin/phpstan analyze --no-progress --memory-limit=2G
vendor/bin/phpunit --bootstrap vendor/autoload.php --fail-on-warning tests/phpunit
php-cs-fixer fix --dry-run --diff     # version from .github/workflows/main.yml
php src/PocketMine.php --version      # shows the accepted protocol range
```

Boot a test server (`php src/PocketMine.php --no-wizard --settings.enable-dev-builds=1` for a
development build), run `php tools/ping-server.php 127.0.0.1 19132`, and join with a client of the
newest version. Push the branch and open a pull request against `next`.

### Resolving conflicts

- **Workflows Fenix deleted** (list above): keep them deleted (`git rm <file>`).
- **`composer.lock`**: take upstream's (`git checkout --theirs composer.lock`), then
  `composer update --lock` to refresh the content hash for Fenix's `composer.json`.
- **`composer.json`**: take upstream's dependency changes; keep Fenix's `name`, `description`,
  `homepage` and the HTTPS repository URLs.
- **`resources/pocketmine.yml`**: take upstream's new settings; keep the lines marked
  `PocketMine-Fenix:`. Then run `composer update-codegen`.
- **Hook lines** in upstream PHP files: take upstream's version of the file and re-add the Fenix
  call (the table above says which). If upstream moved the code, put the hook where the same thing
  now happens.
- **`src/VersionInfo.php`**: take upstream's version numbers; keep Fenix's `NAME` and `GITHUB_URL`.

## A new Minecraft version

Normally there is nothing Fenix-specific to do: NetherGamesMC adds the protocol (usually within
days of the release) and the next sync brings it in. After the sync, check
`vendor/nethergamesmc/bedrock-protocol/src/ProtocolInfo.php` (`ACCEPTED_PROTOCOL`).

To find which protocol a client build uses, read `x-protocol-version` in
[Mojang/bedrock-protocol-docs](https://github.com/Mojang/bedrock-protocol-docs) for the tag of that
game version (for example tag `v1.26.65` → `2225`), or the infobox of the version's Minecraft Wiki page.

If a release is urgent and upstream does not support it yet, the change has to go into the protocol
library, not into Fenix's `src/`. Options, in order of preference: wait for NetherGamesMC; send the
change to NetherGamesMC/BedrockProtocol as a pull request; or fork that repository into the
PocketMine-Fenix organisation, point `composer.json` at the fork, and drop the fork again once
upstream catches up.

## Automated sync

`.github/workflows/upstream-sync.yml` runs daily (and on demand). When NetherGamesMC's `stable`
has a new `BASE_VERSION` that is not merged into `next`, it creates `upstream-sync/<version>-<sha>`,
merges upstream, applies the automatic resolutions above, pushes the branch, opens a **draft** pull
request against `next` and starts CI on it. If conflicts remain, the branch keeps the conflict
markers, the pull request title starts with `[conflicts]` and lists the files. It never pushes to
`stable` or `next`, never merges, and never creates tags or releases.

Requirements, set by a repository owner:

- Scheduled workflows only run from the **default branch**. Until `next` is the default branch,
  either copy this workflow file to `stable` or start it manually (Actions → Upstream sync → Run).
- "Allow GitHub Actions to create and approve pull requests" must be enabled (Settings → Actions),
  or an `UPSTREAM_SYNC_TOKEN` secret (fine-grained token with contents and pull-requests write) must
  be provided.
