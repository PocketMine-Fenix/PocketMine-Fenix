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

## Fenix-owned files

Code that only exists in PocketMine-Fenix lives in `src/fenix/` (namespace `pocketmine\fenix`)
wherever possible, so upstream files only need one-line hooks.

| File(s) | Feature |
|---------|---------|
| `src/fenix/network/AcceptedProtocols.php` | `network.accepted-protocols` setting |
| `src/fenix/network/MultiversionInfo.php` | protocol range in logs, `--version`, `/version`, `/status`; `[MV]` server list tag |
| `src/fenix/network/NetherNetCheck.php` | startup error when NetherNet is not running |
| `src/fenix/network/nethernet/*` | WARNING with a hint when a client could not finish a NetherNet connection (rate limited) |
| `src/fenix/updater/*` | GitHub Releases update checker, background pre-download, self-update task |
| `src/fenix/command/UpdatePmCommand.php`, `WhatsNewCommand.php` | `/updatepm`, `/whatsnew` |
| `src/fenix/FenixHooks.php` | every call `src/Server.php` makes into Fenix code |
| `src/fenix/console/StartupBanner.php` | startup banner (from `PocketMine.php`) and the "ready" summary (from `FenixHooks::onNetworkStarted()`) |
| `src/fenix/network/SupportedVersions.php` | Minecraft version names (e.g. `1.20.0 - 1.26.60`) for protocol numbers |
| `src/fenix/wizard/FenixSetupWizard.php` | first-run set-up wizard (replaces upstream's `SetupWizard`, which stays untouched) |
| `src/fenix/lang/FenixLanguage.php`, `resources/fenix-translations/*.ini` | Fenix-only console strings (English and Spanish), kept out of `resources/translations/` |
| `install.ps1`, `install.sh`, `INSTALL.md` | one-line installers (latest release + PHP pinned by SHA-256, staged and tested before anything is replaced) and installation guide |
| `src/fenix/FenixCommands.php` | registers the Fenix permissions and commands |
| `src/fenix/player/PlayerSessionTracker.php` | client version/device and session length logs, update notice for operators |
| `src/fenix/performance/**`, `resources/fenix/performance-profiles/*.yml` | performance profiles, `/perf check`, `/timings paste` host fallback (see `PERFORMANCE.md`) |
| `tools/fenix-bench/*` | benchmark harness used to choose the profile values |
| `src/fenix/world/*` | experimental Java Edition 1.18+ world import (opt-in: `level-settings.experimental-java-import`); `JavaWorldFormats` replaces the `anvil` entry of `WorldProviderManager` and keeps upstream's `Anvil` for pre-1.13 worlds, and wraps the `anvil`, `mcregion` and `pmanvil` entries in a check that refuses worlds whose conversion would follow links (upstream's `FormatConverter`/`Filesystem::recursiveUnlink()` follow them); Java regions are read with its own read-only reader (upstream's `RegionLoader` opens them for writing) |
| `resources/fenix-java/*`, `build/fenix-java-mappings.php` | the Java-to-Bedrock block state and biome table and its generator; derived from GeyserMC/mappings and PrismarineJS/minecraft-data (both MIT; exact commits, file hashes and licence texts in `resources/fenix-java/`) |
| `tests/phpunit/fenix/**` | tests of Fenix code (including the updater against a fake release) |
| `.php-cs-fixer.fenix.php` | code style for Fenix files |
| `UPSTREAM.md`, `UPDATING.md`, `TESTING.md`, `PERFORMANCE.md`, `README.es.md`, `changelogs/fenix/*` | documentation |
| `.github/workflows/upstream-sync.yml` | automated upstream sync pull requests |
| `.github/dependabot.yaml`, `tools/fenix-check-action-pins.sh` | weekly, grouped Dependabot pull request against `next` that updates the commit-SHA pins of the GitHub Actions (github-actions only), and the check to run before merging it (see "Pinned GitHub Actions") |
| `.github/workflows/fenix-multiversion.yml` | boot smoke test (NetherNet + RakNet), multiversion coverage summary and the offline test of `tools/fenix-check-action-pins.sh`; the multiversion suite itself (`tests/phpunit/fenix/multiversion`) runs in upstream's PHPUnit job |
| `.github/workflows/fenix-release.yml`, `build/fenix-release.php`, `src/fenix/FenixVersion.php` | Fenix release numbers and release builds |

### Upstream files Fenix modifies

Every Fenix change inside an upstream PHP file is a one-line call into `src/fenix/` marked
`//PocketMine-Fenix`, apart from the few literal edits listed here.

| File | Change |
|------|--------|
| `src/Server.php` | six `FenixHooks::...` calls (config loaded, command map ready, world providers ready, update checker, network started, tick); crash report and statistics code defaults off; fewer links in the startup splash |
| `src/player/Player.php` | two `PlayerSessionTracker` calls |
| `src/ServerConfigGroup.php` | 4 one-line hooks: settings are read through `ProfileOverlay` (performance profiles) |
| `src/command/defaults/TimingsCommand.php` | 1 line: `TimingsHost::filterMode()`: no upload when `timings.host` is empty or the retired `timings.pmmp.io` |
| `src/network/mcpe/handler/SessionStartPacketHandler.php` | `AcceptedProtocols::isAccepted()` |
| `src/network/mcpe/raklib/RakLibInterface.php` | `[MV]` tag on the server's own MOTD |
| `src/network/mcpe/nethernet/NetherNetThread.php` | `NegotiationFailureReporter::observe()` wraps the NetherNet server configuration |
| `src/PocketMine.php`, `src/command/defaults/VersionCommand.php`, `StatusCommand.php` | Fenix release and multi-version lines (`VersionCommand` calls `MultiversionInfo::describeFor()`); `PocketMine.php` also prints `StartupBanner::logBanner()` and runs `FenixSetupWizard` instead of `SetupWizard`; `PocketMine.php` also points to live php-leveldb/install links |
| `src/VersionInfo.php` | `NAME`, `GITHUB_URL` (the version number stays upstream's) |
| `resources/pocketmine.yml`, `generated/YmlServerProperties.php` | Fenix settings and defaults (marked `PocketMine-Fenix:`) |
| `resources/translations/eng.ini` | crash message no longer refers to the Crash Archive |
| `composer.json`, `composer.lock` | package name, HTTPS repository URLs |
| `build/server-phar.php` | phar file name; embeds `FenixVersion::pharMetadata()` |
| `build/server-phar-stub.php`, `build/generate-build-info-json.php`, `docker/*`, `tests/travis.sh` | `PocketMine-Fenix.phar` file name |
| `start.cmd`, `start.ps1`, `start.sh` | `PocketMine-Fenix.phar`, falling back to `PocketMine-MP.phar` for migrated installs; clear messages for missing/broken/old PHP, missing extensions and a missing phar; webrtc warning |
| `phpstan.neon.dist` | `FenixVersion::IS_DEVELOPMENT_BUILD` is a dynamic constant |
| `.php-cs-fixer.php`, `.github/workflows/main.yml` | Fenix files are checked with `.php-cs-fixer.fenix.php` (their own licence header); `main.yml` runs with a read-only token |
| `.github/workflows/main.yml`, `main-php-matrix.yml` | actions pinned by commit; read-only `permissions:` blocks |
| `.github/ISSUE_TEMPLATE/*` | Fenix links |
| `README.md`, `BUILDING.md`, `CONTRIBUTING.md`, `SECURITY.md`, `doxygen/*`, `resources/translations/README.md`, `.gitignore` | documentation |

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
| PocketMine 5.51.2 | 2026-11-14 | not merged as of 2026-11-28 | 2+ weeks |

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
MULTIVERSION_STRICT_KNOWN_BUGS=1 vendor/bin/phpunit --bootstrap vendor/autoload.php tests/phpunit/fenix/multiversion   # lists known upstream bugs that the sync fixed
php-cs-fixer fix --dry-run --diff     # version from .github/workflows/main.yml
php src/PocketMine.php --version      # shows the accepted protocol range
```

Boot a test server (`php src/PocketMine.php --no-wizard --settings.enable-dev-builds=1` for a
development build) **with a PHP binary that includes `ext-webrtc`** (see "NetherNet" below), check
that the log shows `Started HTTP signaling on …`, run `php tools/ping-server.php 127.0.0.1 19132`,
and join with a client of the newest version. Push the branch and open a pull request against `next`.

### Resolving conflicts

- **`.github/`**: keep Fenix's. Workflows run with this repository's token and secrets, so upstream's
  changes there are ported by hand after reading them, never merged as they are; deleted files stay
  deleted (`git rm <file>`).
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

Normally there is nothing Fenix-specific to do: NetherGamesMC adds the protocol and the next sync
brings it in. After the sync, check `vendor/nethergamesmc/bedrock-protocol/src/ProtocolInfo.php`
(`ACCEPTED_PROTOCOL`).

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
RakNet still serves older clients. Without the extension, PocketMine-Fenix logs an ERROR block at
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

Status checked on 2026-11-28. Fenix keeps everything that sends data off by default.

| Setting / link | Endpoint | Status | On `next` |
|----------------|----------|--------|-----------|
| `auto-report` (crash upload) | yml `crash.axolotl-pm.org`, code fallback `crash.pmmp.io` | `crash.pmmp.io` has no DNS; `crash.axolotl-pm.org` answered 502 | off in yml **and** in code (Fenix) |
| `anonymous-statistics` | `stats.pocketmine.net` (plain HTTP) | no answer | off in yml (upstream) and in code (Fenix) |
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
   server starts without `settings.enable-dev-builds`), checks the phar metadata and creates a
   **draft** release with `PocketMine-Fenix.phar`.
4. Review and publish the draft. The updater installs it only because GitHub publishes the asset's
   SHA-256 digest; do not re-upload or replace assets of a published release. Authenticity rests
   entirely on GitHub (TLS plus the release digest): anyone who can publish a release here can ship
   an update, so protect the release process (see SECURITY.md, "Updates and release authenticity").

## Automated sync

`.github/workflows/upstream-sync.yml` runs daily (and on demand). NetherGamesMC has no releases,
so it watches commits: when NetherGamesMC's `stable` head is not merged into `next`, it creates
`upstream-sync/<sha>`, merges upstream and applies the automatic resolutions above. Upstream's
changes to `.github/` are never taken: the sync branch keeps `next`'s `.github/` (the job fails if it
would not), so it only ever runs Fenix's workflows, and the pull request lists the upstream changes
there for a maintainer to read and port. If conflicts
remain, the branch keeps the conflict markers, and the pull request title starts with `[conflicts]`
and lists the files. It never pushes to `stable` or `next`, never merges, and never creates tags or
releases.

It runs as two jobs. `merge` handles the untrusted upstream content with a read-only token (and is
the only job that runs a third-party action, pinned by commit). `publish` gets the merge result as a
git bundle, holds the write token, runs no third-party action, passes the token to `git push` in an
HTTP header (never in a URL or the checkout), pushes the branch and opens a
**draft** pull request against `next`. CI is not started automatically: a pull request opened with
`GITHUB_TOKEN` does not trigger workflows, so after looking at what upstream changed, start it from
Actions → CI → Run workflow on the sync branch. CI always runs with a read-only token
(`permissions: contents: read` in `main.yml`).

Requirements, set by a repository owner:

- Scheduled workflows only run from the **default branch**. Until `next` is the default branch,
  either copy this workflow file to `stable` or start it manually (Actions → Upstream sync → Run).
- "Allow GitHub Actions to create and approve pull requests" must be enabled (Settings → Actions),
  or an `UPSTREAM_SYNC_TOKEN` secret (fine-grained token with contents and pull-requests write on
  this repository only) must be provided; with that token the pull request also starts CI by itself.
- When upstream commits change workflow files, GitHub refuses to push them with `GITHUB_TOKEN` (even
  though the branch tip keeps Fenix's `.github/`); the job then says so. Either give
  `UPSTREAM_SYNC_TOKEN` the "Workflows: read and write" permission as well, or push that sync
  branch by hand.
- Make the CI checks **required status checks** on `next` (and `stable`): Settings → Rules →
  branch ruleset → "Require status checks to pass", with the jobs of `CI` (codestyle, shellcheck,
  translations and the PHPStan/PHPUnit/integration/codegen jobs of every PHP version) and of
  `Fenix multiversion checks`. Without that, a sync pull request with failing or missing CI can be
  merged.

Every action in every workflow, GitHub's own `actions/*` included, is pinned by full commit SHA
(the version is in a comment next to it). Every workflow has a top-level read-only `permissions:`
block; jobs that need more ask for it themselves (`fenix-release` draft, `pages` deploy,
`upstream-sync` publish). Jobs that hold a write token do not keep it in the checkout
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
