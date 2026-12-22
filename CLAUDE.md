# PocketMine-Fenix: notes for Claude (and any new maintainer)

Read this first when picking the project up again. The owner works in Spanish; reply in Spanish, write code,
commits and docs in English (user-facing docs also in Spanish).

## What this project is

PocketMine-Fenix is a distribution of PocketMine-MP for Minecraft: Bedrock Edition: "the easy, always-up-to-date
multiversion PocketMine". It is **not** an independent engine. It is a small patch set on top of
[NetherGamesMC/PocketMine-MP](https://github.com/NetherGamesMC/PocketMine-MP) (multi-protocol), which follows
[Axolotl-PM](https://github.com/axolotl-pm/PocketMine-MP) (the continuation of PocketMine-MP after it was archived in
July 2026). New Minecraft versions arrive by merging upstream, never by hand-porting protocols.

What Fenix adds: one-command installers, a verified self-updater (`updatepm`), a friendlier console and first-run
wizard, performance profiles and `/perf`, a multiversion regression test suite, bilingual docs and website, and an
experimental Java world importer. Goal set by the owner: stable, low maintenance, always updatable.

Read `UPSTREAM.md` before changing code. It defines which files are Fenix-owned, how upstream syncs work and how
releases are cut.

## Rules that keep it maintainable

- Fenix code lives in `src/fenix/**`, tests in `tests/phpunit/fenix/**`, data in `resources/fenix*/`.
  Every edit to an upstream-owned file is a future merge conflict: use a one-line hook marked `//PocketMine-Fenix:`
  (most go through `pocketmine\fenix\FenixHooks`) and list it in `UPSTREAM.md`.
- The PocketMine-MP 5.x plugin API must stay compatible.
- `next` is the default branch and is protected: every change goes through a pull request with green CI
  (13 required checks). Tags can only be created by admins. Releases are immutable once published.
  `stable` is the old pre-rebase snapshot, kept only as history.
- Current Minecraft clients connect over NetherNet (WebRTC), not RakNet, so the server needs a PHP build that ships
  `ext-webrtc`. The installers pin `axolotl-pm/PHP-Binaries` by SHA-256. A PHP without `webrtc` boots but current
  clients cannot join.
- Nothing may be sent to an external host without an explicit operator action, except the update check against
  this repository's GitHub Releases.

## How work was done so far (it caught real defects every time)

1. Heavy work goes to separate agent sessions, one per area, each on its own branch with a PR against `next`.
2. Before merging, every PR gets (a) an independent, adversarial review by a fresh agent that only reads the code,
   and (b) a local run of the full suite. The review prompt names the threat model (untrusted downloads, untrusted
   world files, workflows with write tokens, small VPS machines) and asks for file/line, a concrete failure
   scenario and a verdict. Do not skip this for anything that touches the updater, installers, workflows or code
   that parses untrusted input.
3. Verify claims yourself: run the tests, boot the server, and join with a real client when the change can affect
   connectivity. Report what was not tested.
4. The owner delegated merges into `next` to Claude during the first session, with the expectation that each is
   verified first and reported afterwards. A release is different (owner's instruction, December 2026): before
   pushing a version tag or publishing, stop and ask the owner, with a summary of what the release brings, what was
   verified and what was not. A published release is immutable and `updatepm` delivers it to installed servers.
   Also ask before changing repository settings or branch protection. Do not write comments, issues or pull
   requests in third-party repositories: draft the text and show it to the owner. Ask again before anything
   unusual or irreversible.

## Useful commands

```
# dependencies and the whole test suite (needs the pinned PHP with all extensions; install.ps1 / install.sh fetch it)
composer install
vendor/bin/phpunit --bootstrap vendor/autoload.php tests/phpunit        # ~9,500 tests, about a minute and a half
vendor/bin/phpstan analyze
# boot from source
php src/PocketMine.php --no-wizard --settings.enable-dev-builds=1 --debug.level=2
php tools/ping-server.php 127.0.0.1 19132
```

- Releasing: see "Releasing PocketMine-Fenix" in `UPSTREAM.md` (bump `src/fenix/FenixVersion.php`, add the changelog,
  merge; then, only after the owner's yes, push tag `X.Y.Z` on `next`, check the draft's phar SHA-256 against the
  build summary and publish).
- Real-client testing is described in `TESTING.md`. Driving the game's menus by remote control is unreliable for
  repeated trials; use the assisted runner in section 7 and let a person press Play.

## State when work paused (2026-12-21)

Published: **5.49.0** (32 client protocols, Minecraft 1.20.0 to 26.66), verified at the time with a real 26.65
Windows client and with the public one-line installer on Windows.

**5.50.0 is prepared on `next` and NOT published.** `FenixVersion::RELEASE` is 5.50.0 and
`changelogs/fenix/5.50.md` is complete. Publishing needs the owner's explicit yes: push tag `5.50.0` on `next`,
check the draft's phar SHA-256 against the build summary, write the release notes (same layout as 5.49.0, English
and Spanish; a draft is in the body of the release pull request), publish.

**Decision of 2026-12-21: no rewrite.** Writing a new server from scratch was evaluated with evidence and rejected.
33 client versions work in simulation. The plugin API is the main asset, and a new engine would start with zero
compatible plugins. PocketMine ended for lack of people to port new versions, not because of its design. Comparable
rewrites stalled or died. Do not reopen this without new facts. The direction is to keep the upstream engine and own
few things: plugin compatibility, memory per chunk, the updater and the installers, and the safety of upstream syncs.
Each of them needs a test and a condition for its removal (`UPSTREAM.md` lists the conditions).

What 5.50.0 contains, all merged through pull requests with green CI. Each had an independent review before it
was merged, except #18–#20, which were reviewed afterwards (their fixes are #26):
upstream sync to 5.53.1 with Minecraft 26.70, protocol 2259, 33 client protocols (PR #24); crash reports and
statistics only with `fenix.allow-external-reports`, no external time-zone or public-IP lookups (#24);
performance profiles and `/perf` (#14), the wizard's profile step (#18), a container's CPU limit counted for the
"small machine" decision (#28); the chunk memory guard (#23); Java world import phases 1–2 and the conversion
checks (#17); install, start-script and updater fixes (#27); fixes for the review findings of #18–#20 (#26);
minor review follow-ups and Minecraft 26.71 in the tables (#29). Added on 2026-12-21: an error while handling a
packet during login closes that connection, not the server (#32); older engine and packet calls of API 5 plugins,
with adjusted copies of 12 protocol library classes (#34); less memory per chunk and in the workers (#35); the trial
start of updates and the notice that names the plugin behind a crash (#36); starting with a small temporary folder,
the sync workflow that opens an issue when it cannot open its pull request, and the release phar started before the
draft (#37); a brake on new terrain while the memory is nearly full (#38); a join simulation and frozen packet bytes for
every client version (#39); the documentation of all this and checked Docker instructions (#33).

How it was verified: the full suite, PHPStan and code generation on Windows with all branches together, a boot from
source with a status ping and the NetherNet handshake probe, a simulated join with every supported protocol, and CI,
which runs on Linux only (PHP 8.1 to 8.5). **Not verified:** a real Minecraft client on 26.70 or 26.71 (the last
real-client test was 26.65 on 5.49.0), any third-party plugin actually run on this version (the compatibility figure is
a static check), a hosting panel, macOS at all, Windows beyond one machine, a real Linux arm64 machine, GitHub's real
rate limit, the real update from 5.49.0 with `/updatepm`, breaking and placing blocks in game.

Open work:

1. **Publish 5.50.0** when the owner says yes. A real-client join on 26.70 or 26.71 before publishing would close
   the largest gap (`TESTING.md`, section 7). Until it is published, README and the website (generated from `next`)
   already list 26.70 and 26.71, while the one-line installer still installs 5.49.0, which stops at 26.66.
2. **Many players exploring fast: no crash any more in the simulation, but a slow server.** Dark light arrays are not
   stored, the chunk memory guard unloads sooner, and the brake (`ChunkMemoryGuard::populationLimit()`) slows new terrain
   down from 65% of the limit. 10 simulated players at 40 blocks/s now survive (3 of 3 runs) at 4 to 6 TPS; results in
   `PERFORMANCE.md`. Most of that time is the main thread taking in, saving and sending so much terrain, not the guard:
   shorter guard ticks did not help. Idea for the next step, not tried: use the same `populationLimit()` hook to generate
   less at a time whenever ticks get long, not only when memory is short. Not measured: many players flying over existing
   terrain, which is loaded from disk without a brake. A drafted upstream issue exists and was not posted.
3. **First join can fail on machines with VPN adapters** (client error "Door"; server log: negotiation failed after
   5 s). A retry works. Evidence points at the 5 s NetherNet data-channel limit being short for the first join after
   a server start, but it is not proven. Next step: the owner runs
   `bin\php\php.exe tests/phpunit/fenix/multiversion/smoke/nethernet-real-client-trials.php --trials=5` and presses
   Play each time; if the 15 s condition fixes first attempts, raise the limit from a Fenix-owned configurator and
   show the drafted issue for Axolotl-PM to the owner.
4. **Upstream contributions awaiting maintainers:** NetherGamesMC/BedrockProtocol PRs #128, #130, #131 and #132
   (from the fork `PocketMine-Fenix/BedrockProtocol`); their known-failure markers in the multiversion suite name
   the PRs. Resolved upstream, markers removed: axolotl-pm/BedrockProtocol issue #14 and
   NetherGamesMC/PocketMine-MP issue #635. PR #129 is still open but redundant since Axolotl-PM 83edb33bd; closing
   it is the owner's call.
5. **Safer upstream syncs.** A join simulation and a frozen-bytes test check every client version in CI (#39; what to do
   when they fail is in `TESTING.md`). The new *Upstream sync* workflow (#37) has not handled a real upstream commit yet: on 2026-12-21
   NetherGames `stable` was still at 5ad72fa21. Look at its first real run. It opens an issue while the repository
   setting "Allow GitHub Actions to create and approve pull requests" is off; turning it on is optional and the owner's
   call. Its tests are skipped on Windows unless `FENIX_TEST_WORKFLOWS=1` is set.
6. **Known minor defects, not fixed:** if `<world>_converted` is a real, separate world, upstream's converter
   deletes it; `NetworkSession::disconnectIncompatibleProtocol()` tells a too-new client to update when
   `network.accepted-protocols` is restricted (upstream file); a UTF-8 BOM on piped wizard answers; `start.ps1 -php`
   with a path containing spaces; the prerelease channel picks the newest-created release;
   `symfony/filesystem` below 6.4.50 has an advisory that is not reachable here (take the fix with the next sync);
   upstream reads `player.force_disable_vibrant_visuals` with `getConfigBool()`, that is from server.properties, so
   the pocketmine.yml setting does nothing (`NetworkSession.php`, upstream commit e31c15377; a drafted upstream
   issue was not posted); on the command line only `0`, `false`, `off` and `no` switch an `auto-updater.*` option
   off (`=n` or `=disabled` leave it on), and an empty list in pocketmine.yml reads as the default;
   `tools/fenix-check-action-pins.sh` trusts the caller's Git environment for its link check (a foreign `GIT_DIR`
   or a "dubious ownership" refusal skips that check without a message).
7. **Not done:** release signing with a project key (authenticity currently rests on GitHub; see `SECURITY.md`);
   Java import phases 3–4; a real-client test on Linux/macOS; uploading `branding/social-preview.png` in the
   repository settings (cannot be done by API); a cheap way for users to say whether a release works for them
   (proposed: a pinned Discussion linked from the release notes; nothing was published).

Known limits to be honest about in any report: PocketMine has no vanilla world generation, redstone or mob AI;
Fenix depends on NetherGames continuing to publish; servers on 5.48.0 or older must update by hand once because
their updater never replaced the installed file; `/updatepm` replaces only the phar, so fixes to the start scripts
reach an installed server only when the installer is run again.
