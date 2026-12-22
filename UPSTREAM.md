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

`next` was created from NetherGamesMC/PocketMine-MP `stable` at commit
[`eaa2e5815`](https://github.com/NetherGamesMC/PocketMine-MP/commit/eaa2e58155) (2026-11-02; it contains
Axolotl-PM 5.51.1 and its `VersionInfo` says 5.51.2-dev). Every later upstream sync shows up in
`git log next` as a merge commit "Merge upstream …". `git merge-base next upstream/stable` always
tells you the newest upstream commit already included.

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

### Adjusted packet classes

The NetherGames protocol library changed or removed calls that many PocketMine-MP 5 plugins make.
`build/codegen/fenix-protocol-copies.php` reads 12 classes from `vendor/nethergamesmc/bedrock-protocol`, applies a short
list of exact text replacements that bring those calls back, and writes the result to
`generated/network/mcpe/protocol/`. The `classmap` entry in `composer.json` makes Composer load these copies instead of
the library's classes, and `build/server-phar.php` refuses to build a phar in which that is not the case. A packet that no
plugin changed is sent with the same bytes as from the library's own class (`PacketCopyBytesTest`).

- **After every update of the library** (a sync that moves it in `composer.lock`), run `composer update-codegen` and
  commit the changed copies. Until then the server runs the old ones, and CI's code generation check and
  `PacketCopyBytesTest` fail.
- **If the generator stops**, the library changed a place that a replacement edits. The message names the file and the
  text: `expected exactly 1 match but found N in FILE for: …`, or `FILE is not in the library any more`. Read the new
  class in `vendor/`. If plugins still need the old call, adjust the replacement in the script; if the library accepts the
  old call again, delete the replacement. Then run `composer update-codegen` again, and the tests in
  `tests/phpunit/fenix/compat`, which replay the old calls.
- **If a whole copy is added or removed**, change `exclude-from-classmap` in `composer.json` to match (it only silences
  Composer's "ambiguous class" warning) and run `composer dump-autoload`. The generator does not delete the file of a
  removed copy: do that by hand.
- **To compare every packet**, not only the copied ones, run
  `php tests/phpunit/fenix/compat/packet-hashes.php --every-packet` with and without `--copies` and compare the two
  outputs. Only `PlayerSkinPacket zero` may differ (it contains a random ID).
- Do not delete `generated/network/mcpe/protocol/` before `composer install`: Composer stops when a classmap folder is
  missing. `git checkout -- generated` brings it back.

**When they can go:** an entry in the script, as soon as the library accepts the old form again. When no entry is left,
delete the script, the folder, `src/fenix/compat/ProtocolCopies.php` and the lines that mention them in `composer.json`,
`build/server-phar.php`, `phpstan.neon.dist`, `.php-cs-fixer.php` and `install-local-protocol.sh`.

## Fenix-owned files

Code that only exists in PocketMine-Fenix lives in `src/fenix/` (namespace `pocketmine\fenix`)
wherever possible, so upstream files only need one-line hooks.

| File(s) | Feature |
|---------|---------|
| `src/fenix/network/AcceptedProtocols.php` | `network.accepted-protocols` setting |
| `src/fenix/network/MultiversionInfo.php` | protocol range in logs, `--version`, `/version`, `/status`; `[MV]` server list tag |
| `src/fenix/network/NetherNetCheck.php` | startup error when NetherNet is not running |
| `src/fenix/network/nethernet/*` | WARNING with a hint when a client could not finish a NetherNet connection (rate limited) |
| `src/fenix/network/LoginErrorBarrier.php` | an unexpected error while handling a packet during login closes that connection instead of stopping the server. Can go when upstream does the same |
| `src/fenix/network/ChunkBlockNetworkIds.php` | encodes chunk packets in the async workers with a small map (block state ID to network ID) made on the main thread, so workers do not load the block table of every client version (5-9 MB per version and worker). It is a copy of `ChunkSerializer::serializeFullChunk()`: if `ChunkBlockNetworkIdsTest` fails after a sync, apply upstream's change to the copy. Delete it when upstream's `ChunkRequestTask::onRun()` no longer calls `TypeConverter::getInstance()` |
| `src/fenix/compat/*` | calls of the PocketMine-MP 5 API that NetherGames changed and plugins still make: `LegacyBlock*.php` (the old `World::createBlockUpdatePackets($blocks)`, used by InvMenu; delete them and the hook in `World.php` when upstream accepts the array form again), `LegacyCommandList.php` (command lists edited by old copies of Commando), `ProtocolCopies.php` (checks that the adjusted packet classes are the ones loaded) |
| `src/network/mcpe/protocol/types/command/CommandEnum.php` | a class that the library removed and old copies of Commando still create. Delete it together with `LegacyCommandList.php` when those copies no longer matter, or when the library has a class with this name again |
| `build/codegen/fenix-protocol-copies.php`, `generated/network/mcpe/protocol/*` | adjusted copies of 12 classes of the protocol library, and the script that writes them (see "Adjusted packet classes") |
| `src/fenix/crash/PluginCrashNotice.php` | after the crash dump of an error that involves a plugin: which plugin, what failed, where, and what to do, in the server's language. Nothing for out-of-memory errors, because the plugin that asked for memory last may not be the one that used it |
| `src/fenix/updater/*` | GitHub Releases update checker, background pre-download, self-update task; `TrialStart` starts the downloaded phar once with `--version` before `/updatepm` installs it |
| `src/fenix/command/UpdatePmCommand.php`, `WhatsNewCommand.php` | `/updatepm`, `/whatsnew` |
| `src/fenix/FenixHooks.php` | every call `src/Server.php` makes into Fenix code |
| `src/fenix/privacy/ExternalReports.php` | `fenix.allow-external-reports`: crash auto-report and anonymous statistics stay off without it, whether turned on in pocketmine.yml or on the command line (see "External services") |
| `src/fenix/privacy/TimezoneFallback.php` | no online time zone lookup: UTC plus a hint to set `date.timezone` in php.ini (see "External services") |
| `src/fenix/console/StartupBanner.php` | startup banner (from `PocketMine.php`) and the "ready" summary (from `FenixHooks::onNetworkStarted()`) |
| `src/fenix/network/SupportedVersions.php` | Minecraft version names (e.g. `1.20.0 - 1.26.70`) for protocol numbers |
| `src/fenix/wizard/FenixSetupWizard.php` | first-run set-up wizard (replaces upstream's `SetupWizard`, which stays untouched) |
| `src/fenix/lang/FenixLanguage.php`, `resources/fenix-translations/*.ini` | Fenix-only console strings (English and Spanish), kept out of `resources/translations/` |
| `install.ps1`, `install.sh`, `INSTALL.md` | one-line installers (latest release + PHP pinned by SHA-256, staged and tested before anything is replaced) and installation guide |
| `src/fenix/FenixCommands.php` | registers the Fenix permissions and commands |
| `src/fenix/player/PlayerSessionTracker.php` | client version/device and session length logs, update notice for operators |
| `src/fenix/performance/**`, `resources/fenix/performance-profiles/*.yml` | performance profiles, `/perf check`, `/timings paste` host fallback (see `PERFORMANCE.md`) |
| `tools/fenix-bench/*` | benchmark harness used to choose the profile values |
| `src/fenix/world/ChunkMemoryGuard*.php` | under memory pressure, unloads chunks nothing holds after 10 s down to 1 s (shrinking with the pressure) instead of 30 s (players moving fast over new terrain otherwise exhaust `memory.main-hard-limit`); driven from `FenixHooks::onTick()`, public `World` API only; from 65% of the limit on it also lets a world generate only one chunk at a time (`populationLimit()`, three lines in `World.php`); setting `memory.chunk-memory-guard.enabled` in `resources/pocketmine.yml` (see `PERFORMANCE.md`). Drop it if upstream fixes `World::unloadChunks()` / `MemoryManager` (draft issue for Axolotl-PM in the PR) |
| `src/fenix/world/RandomTickSections.php` | tells `World::tickChunk()` which subchunks have a block that ticks randomly, so that the others are skipped. Uses bit 30 of the chunk's dirty flags (`BLOCKS_CHANGED`): after a sync, check that upstream did not take that bit. Delete it when upstream skips such subchunks itself |
| `src/fenix/world/*` | experimental Java Edition 1.18+ world import (opt-in: `level-settings.experimental-java-import`); `JavaWorldFormats` replaces the `anvil` entry of `WorldProviderManager` and keeps upstream's `Anvil` for pre-1.13 worlds, and wraps the `anvil`, `mcregion` and `pmanvil` entries in a check that refuses worlds whose conversion would follow links (upstream's `FormatConverter`/`Filesystem::recursiveUnlink()` follow them); Java regions are read with its own read-only reader (upstream's `RegionLoader` opens them for writing) |
| `resources/fenix-java/*`, `build/fenix-java-mappings.php` | the Java-to-Bedrock block state and biome table and its generator; derived from GeyserMC/mappings and PrismarineJS/minecraft-data (both MIT; exact commits, file hashes and licence texts in `resources/fenix-java/`) |
| `tests/phpunit/fenix/**` | tests of Fenix code (including the updater against a fake release) |
| `.php-cs-fixer.fenix.php` | code style for Fenix files |
| `UPSTREAM.md`, `UPDATING.md`, `TESTING.md`, `PERFORMANCE.md`, `README.es.md`, `changelogs/fenix/*` | documentation |
| `.github/workflows/upstream-sync.yml` | automated upstream sync: a draft pull request, or an issue when that is refused (see "Automated sync") |
| `.github/workflows/docker.yml` | builds the Docker image and starts it, with the commands of `docker/README.md`, when the Docker files change; publishes nothing |
| `.github/dependabot.yaml`, `tools/fenix-check-action-pins.sh` | weekly, grouped Dependabot pull request against `next` that updates the commit-SHA pins of the GitHub Actions (github-actions only), and the check to run before merging it (see "Pinned GitHub Actions") |
| `.github/workflows/fenix-multiversion.yml` | boot smoke test (NetherNet + RakNet), join simulation with one simulated client per protocol, multiversion coverage summary and the offline test of `tools/fenix-check-action-pins.sh`; the multiversion suite itself (`tests/phpunit/fenix/multiversion`) runs in upstream's PHPUnit job |
| `.github/workflows/fenix-release.yml`, `build/fenix-release.php`, `src/fenix/FenixVersion.php` | Fenix release numbers and release builds |

### Upstream files Fenix modifies

Every Fenix change inside an upstream PHP file is a one-line call into `src/fenix/` marked
`//PocketMine-Fenix`, apart from the few literal edits listed here.

| File | Change |
|------|--------|
| `src/Server.php` | seven `FenixHooks::...` calls (config loaded, command map ready, world providers ready, update checker, network started, tick, crash dump written); crash report and statistics code defaults off; crash report host fallback `crash.axolotl-pm.org`; fewer links in the startup splash |
| `src/player/Player.php` | two `PlayerSessionTracker` calls |
| `src/ServerConfigGroup.php` | 5 one-line hooks: settings are read through `ProfileOverlay` (performance profiles; its pocketmine.yml hook also applies `ExternalReports`), and a pocketmine.yml setting given on the command line goes through `ExternalReports::commandLineProperty()` (the line that upstream has as `$this->propertyCache[$variable] = $v[$variable];`) |
| `src/utils/Timezone.php` | 1 line before upstream's `ip-api.com` lookup: `TimezoneFallback::useUtc()` sets UTC and returns, so the lookup never runs |
| `src/command/defaults/TimingsCommand.php` | 1 line: `TimingsHost::filterMode()`: no upload when `timings.host` is empty or the retired `timings.pmmp.io` |
| `src/network/mcpe/handler/SessionStartPacketHandler.php` | `AcceptedProtocols::isAccepted()` |
| `src/network/mcpe/raklib/RakLibTransport.php` | the "RakNet is deprecated, use NetherNet instead" warning is logged at DEBUG |
| `src/network/mcpe/raklib/RakLibInterface.php` | `[MV]` tag on the server's own MOTD; `LoginErrorBarrier::closeSession()` |
| `src/network/mcpe/nethernet/NetherNetInterface.php` | `LoginErrorBarrier::closeSession()`: an unexpected error while handling a packet before login finished closes that connection instead of stopping the server. Errors in the asynchronous steps of the login (`NetworkSession::setAuthenticationStatus()` and what it calls, for example a plugin error in `PlayerIdentityVerifyEvent`) still stop the server |
| `src/entity/Skin.php`, `src/network/mcpe/JwtUtils.php`, `NetworkSession.php`, `convert/LegacySkinAdapter.php` | input checks copied unchanged from the open pull request axolotl-pm/PocketMine-MP 97. Left out: its `InventoryManager` and `InGamePacketHandler` parts, and its `PacketRateLimiter` cap, which could disconnect players in game after a long lag spike. When upstream merges it, take upstream's version and delete this row |
| `src/network/mcpe/NetworkSession.php` | `isLoggedIn()` and `forceClose()`, a marked block used only by `LoginErrorBarrier`; three lines at the end of `syncAvailableCommands()` (and two imports) that key `$commandData` by command label, as PocketMine-MP does. Keep both when taking upstream's version of the row above |
| `src/network/mcpe/nethernet/NetherNetThread.php` | `NegotiationFailureReporter::observe()` wraps the NetherNet server configuration |
| `src/network/mcpe/ChunkRequestTask.php` | the constructor calls `ChunkBlockNetworkIds::collect()` and `onRun()` calls `ChunkBlockNetworkIds::serializeFullChunk()` in place of two upstream lines; the constructor's parameters are unchanged |
| `src/network/mcpe/StandardPacketBroadcaster.php`, `src/network/mcpe/convert/BlockStateDictionaryEntry.php`, `src/block/tile/Spawnable.php`, `src/world/particle/BlockParticle.php`, `src/world/particle/ProtocolParticle.php`, `src/world/sound/BlockSound.php`, `src/world/sound/ProtocolSound.php` | one or two lines each: what NetherGames added to these classes (protocol number, type converter, block translator, old block state) is optional again, because plugins for PocketMine-MP do not pass it. The default is the newest protocol (and no old block state). Each can go when upstream makes it optional itself |
| `src/world/World.php` | `createBlockUpdatePackets()` also takes PocketMine-MP's `(array $blocks)` and hands it to `LegacyBlockUpdates::create()`; `tickChunk()` loops over `RandomTickSections::get()` instead of all subchunks; `requestChunkPopulation()` and `drainPopulationRequestQueue()` compare with `ChunkMemoryGuard::populationLimit()` instead of the configured limit, and `drainPopulationRequestQueue()` is public so that the guard can continue the queue (`GenerationBrakeTest` runs all three on a real `World`) |
| `src/world/format/SubChunk.php` | `setBlockSkyLightArray()` and `setBlockLightArray()` store null instead of a completely dark array (null already means dark; an array costs 2.5 KB). Can go when upstream does the same |
| `src/world/format/Chunk.php` | `setBlockStateId()` and `setSubChunk()` also set the flag `RandomTickSections::BLOCKS_CHANGED` |
| `src/world/generator/PopulationTask.php` | two `collectGarbage()` lines in `onRun()`: the generated chunk and its changed neighbours are compacted in the worker. Can go when upstream does the same |
| `src/PocketMine.php`, `src/command/defaults/VersionCommand.php`, `StatusCommand.php` | Fenix release and multi-version lines (`VersionCommand` calls `MultiversionInfo::describeFor()`); `PocketMine.php` also prints `StartupBanner::logBanner()` and runs `FenixSetupWizard` instead of `SetupWizard`; `PocketMine.php` also points to live php-leveldb/install links, and its message about a missing requirement gives the installer command instead of asking to recompile PHP |
| `src/VersionInfo.php` | `NAME`, `GITHUB_URL` (the version number stays upstream's) |
| `resources/pocketmine.yml`, `generated/YmlServerProperties.php` | Fenix settings and defaults (marked `PocketMine-Fenix:`), including the `memory.chunk-memory-guard` block |
| `resources/translations/eng.ini` | crash message no longer refers to the Crash Archive |
| `composer.json`, `composer.lock` | package name, HTTPS repository URLs; for the adjusted packet classes: `classmap`, `exclude-from-classmap` and the first step of `update-codegen` |
| `build/server-phar.php` | phar file name; embeds `FenixVersion::pharMetadata()`; calls `ProtocolCopies::checkAutoloader()` |
| `build/server-phar-stub.php` | `PocketMine-Fenix.phar` file name; `useTmpDirectoryWithRoom()` runs before the first temporary file: if the temporary folder has less than 350 MB free or is not writable, the phar unpacks into `phar-cache/` beside itself when there is more room there. With less than 280 MB in the chosen place it prints a warning and tries anyway. `TrialStart` reads the line `Cache ready at`. Delete the part marked PocketMine-Fenix, and the CI step that starts the phar with a 100 MB temporary folder, once the phar unpacks in well under 100 MB (it takes about 270 MB for a moment today, and leaves 90 MB) |
| `build/generate-build-info-json.php`, `docker/*`, `tests/travis.sh` | `PocketMine-Fenix.phar` file name; `docker/start.sh` keeps a downloaded plugin only if it is a phar |
| `install-local-protocol.sh` | makes the adjusted packet classes again from the local library |
| `start.cmd`, `start.ps1`, `start.sh` | `PocketMine-Fenix.phar`, falling back to `PocketMine-MP.phar` for migrated installs; clear messages for missing/broken/old PHP, missing extensions and a missing phar; webrtc warning; `start.sh` stops with a clear message when run by `sh` (dash) instead of bash, no longer swaps the exit codes 137 (killed) and 143 (normal stop request), and does not pass its own `-p`/`-f`/`-l` on to the server (both can go when upstream's `start.sh` does the same); `start.cmd` quotes its folder in `cd` |
| `phpstan.neon.dist` | `FenixVersion::IS_DEVELOPMENT_BUILD` is a dynamic constant; `generated/network/mcpe/protocol` is not analysed (adjusted library code) |
| `.php-cs-fixer.php`, `.github/workflows/main.yml` | Fenix files are checked with `.php-cs-fixer.fenix.php` (their own licence header); `.php-cs-fixer.php` also skips `network/mcpe/protocol` (the copies and `CommandEnum`) |
| `.github/workflows/main.yml`, `main-php-matrix.yml` | actions pinned by commit; read-only `permissions:` blocks; no `secrets: inherit`, because CI also runs unreviewed sync branches; the PHP matrix stays at 8.1–8.5 (see below); the integration job also starts the built phar with a 100 MB temporary folder and boots it as a server |
| `.github/ISSUE_TEMPLATE/*` | Fenix links |
| `README.md`, `BUILDING.md`, `CONTRIBUTING.md`, `SECURITY.md`, `docker/README.md`, `doxygen/*`, `resources/translations/README.md`, `.gitignore` | documentation |

Fenix-authored files carry a "This file is part of PocketMine-Fenix" header; files that come from
upstream keep theirs.

### Upstream files Fenix deletes

`.github/FUNDING.yml`, `.github/dependabot.yml` (upstream's, which also updated Composer; Fenix's own is
`.github/dependabot.yaml`, GitHub Actions only), `.github/CODEOWNERS`, upstream's release workflows
(`draft-release.yml`, `draft-release-pr-check.yml`, replaced by `fenix-release.yml`) and the workflows that need upstream
infrastructure secrets: `branch-sync-cron-trigger.yml`, `crowdin-download-cron-trigger.yml`,
`discord-release-embed.php`, `discord-release-notify.yml`, `docker-image-publish.yml`,
`team-pr-auto-approve.yml`, `update-updater-api.yml`. Also the issue and pull request automation for upstream's
labels and tools, which Fenix does not use: `pr-remove-waiting-label.yml` (it failed on every pull request here),
`pr-stale.yml` ("Waiting on Author"), `support.yml` (closes issues labelled "Support request") and
`copilot-setup-steps.yml` (GitHub Copilot coding agent set-up).

## Syncing upstream (manual procedure)

NetherGamesMC publishes no releases or tags. Its `stable` branch is the thing to follow: it
merges each Axolotl-PM release (`Ready X.Y.Z` commits) and adds the multi-version protocol work.
Sync whenever that branch has new commits that matter (always when a new Minecraft version is
supported).

**Upstream latency.** NetherGamesMC trails Axolotl-PM by a variable amount, and that lag is
Fenix's lag too. Measured on NetherGames `stable`:

| Change | Axolotl-PM | NetherGamesMC `stable` | Lag |
|--------|------------|------------------------|-----|
| Bedrock 26.45 | 2026-08-28/29 | 2026-10-20 | ~7 weeks |
| Bedrock 26.50 | 2026-09-17/18 | 2026-10-21 | ~5 weeks |
| Bedrock 26.60 | 2026-10-27 | 2026-10-28 | 1 day |
| PocketMine 5.51.1 | 2026-11-02 | 2026-11-02 | same day |
| PocketMine 5.51.2 | 2026-11-14 | 2026-12-07 | ~3 weeks |
| PocketMine 5.51.3 | 2026-12-02 | 2026-12-07 | 5 days |
| PocketMine 5.52.0 | 2026-12-05 | 2026-12-07 | 2 days |
| Bedrock 26.70 | 2026-12-09 | 2026-12-09 | same day |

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
composer update-codegen               # commit what it changes (the packet class copies change with the library)
vendor/bin/phpstan analyze --no-progress --memory-limit=2G
vendor/bin/phpunit --bootstrap vendor/autoload.php --fail-on-warning tests/phpunit
MULTIVERSION_STRICT_KNOWN_BUGS=1 vendor/bin/phpunit --bootstrap vendor/autoload.php tests/phpunit/fenix/multiversion   # lists known upstream bugs that the sync fixed
php tests/phpunit/fenix/multiversion/smoke/join-simulation-test.php   # one simulated client per protocol joins and plays
php-cs-fixer fix --dry-run --diff     # version from .github/workflows/main.yml
php src/PocketMine.php --version      # shows the accepted protocol range
```

If the simulation or `PacketBytesTest` fails, see "When a check fails" in [TESTING.md](TESTING.md). Never record the
packet bytes again only to make a sync green.

Boot a test server (`php src/PocketMine.php --no-wizard --settings.enable-dev-builds=1` for a
development build) **with a PHP binary that includes `ext-webrtc`** (see "NetherNet" below), check
that the log shows `Started HTTP signaling on …`, run `php tools/ping-server.php 127.0.0.1 19132`,
and join with a client of the newest version. Push the branch and open a pull request against `next`.

**Merge a sync pull request with "Create a merge commit", never with squash or rebase.** Those leave upstream's commits
out of the history of `next`, and the next sync conflicts.

### Resolving conflicts

- **`.github/`**: keep Fenix's. Workflows run with this repository's token and secrets, so upstream's
  changes there are ported by hand after reading them, never merged as they are; deleted files stay
  deleted (`git rm <file>`).
  **Not ported (on purpose, for now):** upstream's PHP 8.6 entry in the `main.yml` matrix (ffc5d5259 "CI: Add PHP
  8.6", arrived with the 5.53.1 sync). Each matrix entry creates new job names, and the branch ruleset on `next`
  lists the required checks by name, so a repository owner has to add the 8.6 jobs to the required checks first;
  then add `"8.6"` to the matrix. Until then Fenix CI tests PHP 8.1–8.5.
- **`composer.lock`**: take upstream's (`git checkout --theirs composer.lock`), then
  `composer update --lock` to refresh the content hash for Fenix's `composer.json`.
- **`composer.json`**: take upstream's dependency changes; keep Fenix's `name`, `description`,
  `homepage`, the HTTPS repository URLs, `classmap`, `exclude-from-classmap` and the first line of
  `update-codegen`.
- **`resources/pocketmine.yml`**: take upstream's new settings; keep the lines marked
  `PocketMine-Fenix:`. Then run `composer update-codegen`.
- **Hook lines** in upstream PHP files: take upstream's version of the file and re-add the Fenix
  call (the table above says which). If upstream moved the code, put the hook where the same thing
  now happens.
- **`src/VersionInfo.php`**: take upstream's version numbers; keep Fenix's `NAME` and `GITHUB_URL`.

The sync workflow resolves two of these by itself: `composer.lock`, when `composer.json` has no conflict, and
`src/VersionInfo.php`, while those two constants are all that Fenix changes in that file.

## A new Minecraft version

Normally there is nothing Fenix-specific to do: NetherGamesMC adds the protocol and the next sync
brings it in. After the sync, check `vendor/nethergamesmc/bedrock-protocol/src/ProtocolInfo.php`
(`ACCEPTED_PROTOCOL`).

When the checks pass, run `php tests/phpunit/fenix/multiversion/record-packet-bytes.php` and commit `packet-bytes.hashes`.
Until then the new protocol only shows as incomplete in `PacketBytesTest`. Read the diff first: apart from the list of
protocols and the new protocol numbers, the hashes of older protocols must not change.

**Release it alone.** A sync that adds a Minecraft version or a security fix ships as its own patch release within
days. It does not wait for features that are in progress. (26.70 took 12 days to reach `next` and then waited for a
feature release, while players on 26.70 could not join any released version.)

### If NetherGames has not added the version

Axolotl-PM usually has it first, for one protocol only. For Minecraft 27.0 (protocol 2272 in the previews of December
2026) it had `bedrock-1.27.0` branches in PocketMine-MP, BedrockProtocol and BedrockData on 2026-12-19, when NetherGames
had none. A trial merge of its protocol branch into the NetherGames library conflicted in four files; BedrockData merged
cleanly. What to watch when doing it for real, on a fork and never in this repository:

- Fields that merge without a conflict and without a version check change the bytes sent to older clients
  (`ManagedChatJoinInfo` and `ClientboundTextureShiftPacket` did). The round-trip tests cannot see this, because encoder
  and decoder change together. Compare the encoded bytes of every packet before and after, for all older protocols.
- The previous version's data files must be kept under a versioned name, and the lookup tables extended.
- Drop the fork as soon as NetherGames ships the version, after comparing the bytes with ours.

### Which protocol does a client use?

[Mojang/bedrock-protocol-docs](https://github.com/Mojang/bedrock-protocol-docs) has a git tag per
game version (`v1.26.65`, `v1.26.70-preview.26`, …) and every `json/*.json` schema in it carries
`x-protocol-version`. Read the number, and diff the schemas against the previous release to see
whether the wire format changed at all:

```
git clone --filter=blob:none --no-checkout https://github.com/Mojang/bedrock-protocol-docs.git
cd bedrock-protocol-docs
git show v1.26.65:json/Vec3.json | grep x-protocol-version      # -> 2225
# structural diff, ignoring the version/description metadata that changes in every file:
git diff v1.26.60 v1.26.65 -- json ':!json/__protocoldoc.json' \
  | grep -E '^[-+]' | grep -vE '^(\+\+\+|---)|"(x-(minecraft|protocol|format)-version|description)"'
```

An empty structural diff means the new build speaks exactly the protocol of the older one. Values
measured this way (cross-checked with the Minecraft Wiki infoboxes, CloudburstMC/Protocol codecs
and GeyserMC's version table):

| Game versions | Protocol | Notes |
|---------------|----------|-------|
| 26.40–26.43 | 2168 | |
| 26.44 | 2168 | same number, but SetScore "remove" entries use a double optional; upstream tells 26.40 and 26.44 apart from the login `GameVersion` (internal 2167 for 26.40–26.43) |
| 26.45 | 2169 | |
| 26.50, 26.51, 26.52 | 2193 | schemas identical; 2192 was the 26.50 preview |
| 26.60, 26.61, 26.62, 26.65, 26.66 | 2225 | schemas identical |
| 26.70, 26.71 | 2259 | 26.71 only adds `x-runtime-constraint-description` text to `AnimatedImageData.json` and `SerializedSkin.json`; taken from Mojang's protocol docs, not measured with a real 26.71 client |

So a Windows client with package version 1.26.6501.0 (26.65) uses 2225, which upstream accepts.

If a release is urgent and upstream does not support it yet, the change has to go into the protocol
library, not into Fenix's `src/`. Options, in order of preference: wait for NetherGamesMC; send the
change to NetherGamesMC/BedrockProtocol as a pull request; or fork that repository into the
PocketMine-Fenix organisation, point `composer.json` at the fork, and drop the fork again once
upstream catches up.

## NetherNet, RakNet and PHP binaries

Current clients (verified with 26.65 on Windows) join IP servers only over **NetherNet**
(WebRTC, with HTTP signaling on the server port over TCP). With RakNet alone the server answers
pings but those clients never connect. NetherNet needs the `webrtc` PHP extension, shipped by the
[axolotl-pm/PHP-Binaries](https://github.com/axolotl-pm/PHP-Binaries/releases) builds (verified:
release `php-build-42`, PHP 8.4.28). Keep upstream's default `transport.name: nethernet,raknet`;
RakNet still serves older clients: they cannot join a server by address over NetherNet, so a multi-version server needs both. Upstream
warns at every start that RakNet is deprecated and tells owners to use NetherNet instead; Fenix logs that at DEBUG.
When a sync removes `src/network/mcpe/raklib/`, do not drop those clients: transports are pluggable
(`Network::registerTransport()`), so move the folder to `src/fenix/network/` and register it from `FenixHooks`.
Without the extension, PocketMine-Fenix logs an ERROR block at
startup (`src/fenix/network/NetherNetCheck.php`) instead of failing silently.

Troubleshooting a client that cannot join:

- Check that the log shows `Started HTTP signaling on …`. If not, the PHP binary lacks `webrtc`.
- On machines with VPN or virtual interfaces (Tailscale, Hyper-V, Docker), the server may offer
  the client an address it cannot reach. Set `transport.nethernet.advertise-addresses` in
  pocketmine.yml to the address the clients should use (LAN or public IP).
- A client that reached the signaling endpoint but could not finish the WebRTC connection is
  logged at WARNING (`NetherNet: a join (offered candidates: …) did not complete: …`), with the
  candidate addresses both sides offered and how far the connection got. The client's addresses are
  what its offer says, so they may be private or not its own. Each client is warned about once per 10 minutes
  and at most 5 such warnings are logged per 10 minutes; the rest go to DEBUG. Set
  `debug.level: 2` to see every join attempt.
- NetherNet gives a client 5 seconds after the answer to open both data channels
  (`ServerConfiguration::DEFAULT_CHANNEL_TIMEOUT` in axolotl-pm/nethernet). There is no
  pocketmine.yml setting for it; a plugin can change it with `NetherNetTransport::setConfigurator()`.
- `tests/phpunit/fenix/multiversion/smoke/nethernet-join-probe.php` joins a running server the way a
  client does (HTTP signaling, then both WebRTC data channels) and reports how long each step took,
  so join reliability can be measured without the game.
- TESTING.md, section 7, has the measured results and the procedure for measuring first joins with
  the real client (default, LAN-only and loopback-only `advertise-addresses`, and a 15 s data channel
  timeout through the test plugin next to the probe).
- `tests/phpunit/fenix/multiversion/smoke/nethernet-real-client-trials.php` runs that procedure: a fresh
  server from source per trial, conditions interleaved, the person only presses Play. Its log parser,
  `tests/phpunit/fenix/multiversion/smoke/NetherNetTrialObservation.php` (tested with fixture lines in
  `NetherNetTrialObservationTest.php`), reads the NetherNet DEBUG lines (`Signaling connection opened from <peer>`,
  `<peer>: POST /v1/join/<id> -> <status>`, `Session N opened for network id`, `Negotiation for <id> failed:`), the
  Fenix WARNING, PocketMine's `logged in with entity id` line and the test plugin's `Data channel timeout: 15 s`, so a
  change to those messages needs a change there.
- A first attempt can fail on the client with a "multiplayer services" error and nothing in the
  server log; retrying after a minute or two has worked.

## External services

Status checked on 2026-12-13.

What is guaranteed: upstream's two automatic uploads, crash auto-report and anonymous statistics, are sent only when
the operator gave **both** `fenix.allow-external-reports: true` (a Fenix-only setting that upstream never ships, so
no inherited file can contain it; default `false`, and `false` when missing) **and** the feature's own
`enabled: true`. Each can come from `pocketmine.yml` or from the command line (`--fenix.allow-external-reports=true`,
`--anonymous-statistics.enabled=true`, `--auto-report.enabled=true`); a command-line value wins over the file. The
opt-in, and command-line values of the two `enabled` switches, are read strictly: only `1`, `true`, `on` or `yes` (any
case) mean yes, so `--anonymous-statistics.enabled=false` is off (upstream would read the string `"false"` as on).
Without the opt-in, `src/fenix/privacy/ExternalReports.php` makes both switches read as `false` whatever the file or the
command line says (in memory only, the operator's `pocketmine.yml` is never rewritten), and when either of them was
turned on the server logs one WARNING at startup naming what was ignored, where it came from and the setting that
enables it. This matters for every `pocketmine.yml` carried over from Axolotl-PM 5.53+ or NetherGames `stable`, where
upstream turned statistics on by default. With the opt-in, upstream's behaviour applies (apart from the strict reading
of command-line values).

#### Every outbound connection in `src/`

Found by searching `src/` (upstream and Fenix) for `Internet::getURL`, `postURL`, `simpleCurl`, `getIP`, `BulkCurlTask`,
`curl_init`, `fsockopen`, `stream_socket_client`, `socket_connect`, `socket_sendto`, `gethostbyname`,
`dns_get_record` and hard-coded `http://`/`https://` hosts (checked 2026-12-13). "Without operator action" means it
can happen on a server whose operator never asked for it.

| What | Host | What is sent | Trigger | Without operator action? |
|------|------|--------------|---------|--------------------------|
| Update check (`src/fenix/updater`) | `api.github.com` (HTTPS, certificate checked) | GET of this repository's releases; User-Agent `PocketMine-Fenix/<version>`; the server's IP is visible to GitHub | startup and every `auto-updater.check-interval-minutes` (60) while `auto-updater.enabled: true` (the default); `/updatepm` | **yes, the one allowed exception**; off with `auto-updater.enabled: false` (or `--auto-updater.enabled=false` on the command line; Fenix reads `false`/`off`/`no`/`0` there as off) |
| Update download | `github.com`, `objects.githubusercontent.com`, `release-assets.githubusercontent.com` (HTTPS, redirects limited to these) | GET of the release phar | `/updatepm`; in the background only with `auto-updater.auto-download: true` (default `false`) | no |
| Xbox Live login keys (`src/network/mcpe/auth/FetchAuthKeysTask.php`, upstream) | `client.discovery.minecraft-services.net`, then the authorization service it names (fallback `authorization.franchise.minecraft-services.net`) and its `jwks_uri` (HTTPS) | three GETs: the discovery document for this server's game version (`/api/v1.0/discovery/MinecraftPE/builds/<version>`), the OpenID configuration and the public signing keys; User-Agent `Mozilla/5.0 … PocketMine-Fenix/<version>`; no player data | the first time a player logs in with an Xbox (OpenID) token, and again when a login uses a key ID the server does not know and the last fetch is over 30 minutes old (`AuthKeyProvider`); never at startup | yes, once a player joins; **required**: without the keys no Xbox player can be authenticated (with `xbox-auth: false` they are still fetched whenever a signed-in client joins, to check its token) |
| Anonymous statistics (`src/stats/SendUsageTask.php`) | `anonymous-statistics.host` (yml `stats.axolotl-pm.org`, code fallback `stats.pocketmine.net`), HTTPS | server and machine IDs, versions, OS/CPU/memory, player counts, plugin list; at start, every 5 minutes (6000 ticks) and at shutdown | `fenix.allow-external-reports` **and** `anonymous-statistics.enabled` | no |
| Crash auto-report (`src/Server.php`) | `auto-report.host` (yml `crash.axolotl-pm.org`), HTTPS unless `auto-report.use-https: false` | the crash dump (error, stack, parts of the code, settings and phpinfo depending on `auto-report.send-*`) | a crash, with `fenix.allow-external-reports` **and** `auto-report.enabled` | no |
| `/timings paste` (`src/command/defaults/TimingsCommand.php`) | `timings.host` (default `timings.axolotl-pm.org`), HTTPS | the timings report and the server's name/version | the operator types the command; nothing when `timings.host` is empty or the retired `timings.pmmp.io` (`TimingsHost`) | no |
| First-run wizard public IP (`src/fenix/wizard/FenixSetupWizard.php`) | `api.ipify.org`, falling back to `checkip.dyndns.org`, `www.checkip.org`, `checkmyip.org`, `ifconfig.me` (plain HTTP, `Internet::getIP()`) | GET; the hosts see the server's IP | only when the operator answers yes to the wizard's question (default no; no when nobody is typing) | no |
| Time zone lookup (`src/utils/Timezone.php`, upstream) | `ip-api.com` (plain HTTP) | — | **never**: when php.ini has no valid `date.timezone` and the system's cannot be read, Fenix uses UTC and logs a WARNING asking to set `date.timezone` (`TimezoneFallback`) | no |
| NetherNet STUN/TURN | the servers in `transport.nethernet.ice-servers` | STUN binding requests / TURN relay traffic for player connections | only servers the operator lists (none by default) | no |
| UPnP (`src/network/upnp`, upstream, deprecated) | the LAN router (SSDP multicast to `239.255.255.250:1900`, then HTTP to the router) | port-forwarding requests | `network.upnp-forwarding: true` (default `false`) | no; stays on the local network |
| `Internet::getInternalIP()` (startup banner, wizard, UPnP) | `8.8.8.8` | nothing: a UDP socket is "connected" only to read the local address, no packet leaves | — | nothing is sent |

Not outbound: replies to clients (RakNet, NetherNet signaling, Query) and NetherNet's LAN discovery broadcasts.
Upstream's own update check (`src/updater/UpdateCheckTask.php`, `update.axolotl-pm.org`) and upstream's set-up wizard
(`src/wizard/SetupWizard.php`, which looks up the public IP without asking) are still in the tree but never run:
`FenixHooks::createUpdateChecker()` and `FenixSetupWizard` replace them. Plugins can open any connection they like; this
list covers the server only.

| Setting / link | Endpoint | Status | On `next` |
|----------------|----------|--------|-----------|
| `auto-report` (crash upload) | yml `crash.axolotl-pm.org`, code fallback `crash.axolotl-pm.org` (Fenix, `src/Server.php`; upstream's is `crash.pmmp.io`) | `crash.pmmp.io` has no DNS; `crash.axolotl-pm.org` answers (405 to a HEAD request) | off in yml **and** in code (Fenix); sent only with `fenix.allow-external-reports: true` |
| `anonymous-statistics` | yml `stats.axolotl-pm.org`, code fallback `stats.pocketmine.net`, HTTPS since upstream 360280743 | `stats.axolotl-pm.org` up; `stats.pocketmine.net` no answer | **upstream turned it on** in 5.53 (360280743); Fenix keeps it off in yml **and** in code, and sends it only with `fenix.allow-external-reports: true` |
| `timings.host` | `timings.axolotl-pm.org` | up | upstream default kept |
| `auto-updater.host` | `update.axolotl-pm.org` | up | not used: Fenix reads GitHub Releases |
| Poggit (`poggit.pmmp.io`) | startup splash, docs, `docker/start.sh` | redirects to an archive repository | removed from splash and docs; `docker/start.sh` rejects non-phar downloads (Fenix) |
| php-leveldb / installation links in `src/PocketMine.php` | `pmmp/php-leveldb`, `pmmp.rtfd.io` | archived / gone | point to `axolotl-pm/php-leveldb` and BUILDING.md (Fenix) |
| CI actions | `axolotl-pm/setup-php-action` | up | already upstream |
| `.github/CODEOWNERS` | `@pmmp/server-developers` | not this organisation | deleted (Fenix) |

## Releasing PocketMine-Fenix

Fenix has its own release number, `FenixVersion::RELEASE` in `src/fenix/FenixVersion.php`
(continuing Fenix's 5.45–5.48 line; `next` starts at 5.49.0). It is independent of upstream's
`VersionInfo::BASE_VERSION`, which plugins see and which keeps following upstream, so a Fenix-only fix
can be released and the updater offers it. Tags are plain `X.Y.Z`.

1. On a branch, set `RELEASE` to the new number and add `changelogs/fenix/X.Y.md` with a `# X.Y.Z`
   heading (a patch release adds a `## X.Y.Z` section to the existing file). Merge it into `next`.
2. Push the tag `X.Y.Z` on that commit of `next`.
3. The *Fenix release* workflow checks the tag against `FenixVersion::RELEASE`, the changelog and the
   branch, builds the phar as a **release** build (`build/fenix-release.php prepare` sets
   `IS_DEVELOPMENT_BUILD` to false in `FenixVersion` and `VersionInfo` for that build only, so the
   server starts without `settings.enable-dev-builds`) and checks the phar metadata. A separate job then
   starts that exact file as a server and waits until it is ready (`boot-smoke-test.php --phar
   --release-build`). Only when that works does it create a **draft** release with
   `PocketMine-Fenix.phar`. CI also boots the phar it builds, on every pull request.
4. Review and publish the draft. The updater installs it only because GitHub publishes the asset's
   SHA-256 digest; do not re-upload or replace assets of a published release. Authenticity rests
   entirely on GitHub (TLS plus the release digest): anyone who can publish a release here can ship
   an update, so protect the release process (see SECURITY.md, "Updates and release authenticity").

## Automated sync

`.github/workflows/upstream-sync.yml` runs every six hours, and on demand (Actions → Upstream sync → Run workflow).
NetherGamesMC has no releases, so it watches commits: it looks at the newest one on NetherGamesMC's `stable`. It never
pushes to `stable` or `next`, never merges a pull request, and never creates tags or releases.

**When a commit counts as handled.** Nothing happens if the commit is already merged into `next`, or if a maintainer was
already told about it. That means one of these is open:

- a pull request of this repository whose branch is `upstream-sync/<sha>` or whose title contains the first nine
  characters of the commit;
- an issue with those characters in its title that the workflow itself opened.

A sync branch alone does not count, and neither do pull requests from forks or issues opened by other people. If the
sync pull request was merged with squash or rebase by mistake, the commit counts as handled too, and the run warns that
upstream's history is missing.

**What it does with a new commit:**

1. It creates `upstream-sync/<sha>` from `next`, merges upstream and resolves the two conflicts it knows
   (`composer.lock` and `src/VersionInfo.php`, see "Resolving conflicts"). Upstream's changes to `.github/` are never
   taken: the branch keeps `next`'s `.github/` (the run fails if it would not), so it only ever runs Fenix's workflows.
   They are listed for a maintainer to read and port. Other conflicts stay in the branch, with their markers.
2. If no conflict is left, it starts `CI` and `Fenix multiversion checks` on the branch. Upstream's code runs there
   before anybody has read it, so both have a read-only token and no secrets. With conflicts it starts nothing: fix them
   on the branch first (your push starts CI).
3. It opens a **draft** pull request against `next`. With conflicts, the title starts with `[conflicts]` and the text
   lists the files. Read what upstream changed before merging, and merge it with a merge commit.
4. If GitHub refuses the push or the pull request, it opens an **issue** instead ("Upstream sync waiting: …") with the
   reason and the same text. If such an issue is already open, it updates that one and adds a comment.

A branch that is already on GitHub is never rebuilt or overwritten, because somebody may have worked on it. If nobody was
told about it, the next run does only steps 2 to 4.

**Afterwards.** While the pull request or issue is open, the same commit is not tried again. Closing it without merging
makes the next run try again, for example after adding `UPSTREAM_SYNC_TOKEN`. The waiting issue is closed by itself when a
later run opens a pull request; after merging by hand, close it yourself. Every run that finds a newer upstream commit
opens another pull request, up to four a day: close the older ones.

A run is green when somebody was told. When a run fails, it opens the issue "Upstream sync failed", and closes it after
the next run that works. `UpstreamSyncWorkflowTest` runs the workflow's shell steps against local repositories and a
stand-in for `gh`; on Windows it is skipped unless `FENIX_TEST_WORKFLOWS=1` is set, because it takes minutes there.

The work is split into three jobs. `merge` handles the untrusted upstream content with a read-only token, and is the only
one that runs a third-party action (pinned by commit). `publish` gets the merge result as a git bundle and holds the
write token (contents, pull requests, issues, actions). It runs no third-party action, never checks out the merged code,
and passes the token to `git push` in an HTTP header, never in a URL or the checkout. `report` can only write issues.

Settings a repository owner can or should change:

- Optional: let the workflow open pull requests, with "Allow GitHub Actions to create and approve pull requests"
  (Settings → Actions) or with an `UPSTREAM_SYNC_TOKEN` secret (fine-grained token with contents and pull-requests write
  on this repository only). Without either, you get the issue. With the token, the push and the pull request start CI too,
  so it runs more than once. If GitHub refuses a push with that token, the run tries again with its own.
- When upstream commits change workflow files, GitHub refuses to push them with the workflow's own token, even though the
  branch tip keeps Fenix's `.github/`. The issue then says so. Either give `UPSTREAM_SYNC_TOKEN` the "Workflows: read and
  write" permission as well, or merge and push that sync by hand.
- Scheduled workflows only run from the **default branch** (`next`).
- Make the CI checks **required status checks** on `next` (and `stable`): Settings → Rules →
  branch ruleset → "Require status checks to pass", with the jobs of `CI` (codestyle, shellcheck,
  translations and the PHPStan/PHPUnit/integration/codegen jobs of every PHP version) and of
  `Fenix multiversion checks`. Without that, a sync pull request with failing or missing CI can be
  merged.

Every action in every workflow, GitHub's own `actions/*` included, is pinned by full commit SHA
(the version is in a comment next to it). Every workflow has a top-level read-only `permissions:`
block; jobs that need more ask for it themselves (`fenix-release` draft, `pages` deploy,
`upstream-sync` publish and report). Jobs that hold a write token do not keep it in the checkout
(`persist-credentials: false`). To update an action, resolve the new tag to its commit
(`gh api repos/<owner>/<repo>/git/ref/tags/<tag>`, and the tag object's commit for annotated tags).

### Pinned GitHub Actions

`.github/dependabot.yaml` (Fenix-owned; upstream's `dependabot.yml` stays deleted) makes Dependabot open **one grouped
pull request a week** (Mondays) against `next` that moves the pinned SHAs to newer releases and updates the `#vX.Y.Z`
comment next to each one. It covers the `github-actions` ecosystem only. **Composer is deliberately not enabled**: PHP
dependencies arrive through upstream syncs (see "Dependencies"), and a Dependabot bump of `composer.lock` would drift
from upstream.

Reviewing such a pull request, before merging:

1. Run `tools/fenix-check-action-pins.sh` on the pull request's branch. For every `uses: owner/repo@<sha> #<tag>` it
   checks, with read-only GitHub API calls, that `<sha>` is the commit `<tag>` points to **in `owner/repo` itself**
   (annotated tags are followed to their commit), and that no action from another repository is left unpinned. It
   is not a YAML parser; it reads the files byte-wise, line by line, and fails closed on whatever it cannot read
   with certainty. What it guarantees: every line of every `*.yml`/`*.yaml` file that mentions `uses` in any letter
   case is either a comment line, a local `./` path, a verified pin (`OK`) or reported. What it refuses: a whole file
   with a NUL byte, a CR not followed by LF, or a NEL/LS/PS character (all can put several YAML lines on one
   physical line) is `REJECTED`, and so is any symbolic link under the workflows folder (it is not followed; inside
   a Git work tree also an index entry with mode 120000, which `core.symlinks=false` checks out as a plain file);
   anywhere in a file, an explicit key (`? `), a backslash escape in a double-quoted key, an alias used as a key (`*name :`) or
   a non-comment line with a byte >= 0x80 (a look-alike key such as `u<U+017F>es:` could match `uses` for a
   Unicode-aware reader; use plain ASCII on that line or move the text into a comment line) is `UNVERIFIED`; so is
   any other line that mentions `uses` but is not a
   plain `[- ]uses: <value> [# <tag>]` (quoted key or value, any blanks, `# v1` with or without a space), for
   example `USES:`, a flow mapping, an anchor, a step name or `run:` text containing the word, or anything after the
   tag. Tags must start with a letter or digit, and tags and names with characters outside `A-Z a-z 0-9 . _ + -` (or
   with `..`) are rejected before any API call; a `docker://` image needs an `@sha256:` digest; a missing workflows
   folder or nothing verified is an `ERROR`. Any `MISMATCH`, `NOT PINNED`, `UNVERIFIED`, `REJECTED` or `ERROR` line,
   or a non-zero exit code, means: do not merge (rephrase a step name, `run:` or `if:` text that trips it so it no
   longer contains the word, or move it into a comment line). What an `OK` line proves is only "this SHA is what this
   tag points to in the repository named on the line": a pull request that changes the owner or repository
   (`attacker/checkout@<their sha> # v4`) prints `OK` too, which is why step 2 is needed. Its offline
   regression test, `tests/phpunit/fenix/tools/check-action-pins-test.sh` (stub `gh` that applies the `--jq` filter,
   no network, one case per known bypass), runs in the coverage job of `fenix-multiversion.yml`; change both
   together.
2. Check that only the SHA and the tag comment changed on each line, and that no `uses:` now points to a different
   owner or repository: read the `owner/repo` names in the checker's `OK` lines (step 1 does not do this for you).
3. For a major version, read the action's release notes (changed inputs, new runtime) and look at the workflows that
   use it. For third-party actions (anything outside `actions/*`), also look at what changed between the old and new
   commit: `gh api repos/<owner>/<repo>/compare/<old-sha>...<new-sha> --jq '.files[].filename'`.
4. Let CI run on the pull request (the required checks on `next`) and merge only when it is green. If a tag no longer
   matches its pinned commit later (a moved tag), treat it as a security issue: keep the old pin and investigate.
