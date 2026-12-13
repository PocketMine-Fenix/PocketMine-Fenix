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
4. The owner delegated merges, releases and repository settings to Claude during the first session, with the
   expectation that each is verified first and reported afterwards. Ask again before anything unusual or
   irreversible.

## Useful commands

```
# dependencies and the whole test suite (needs the pinned PHP with all extensions; install.ps1 / install.sh fetch it)
composer install
vendor/bin/phpunit --bootstrap vendor/autoload.php tests/phpunit        # ~8,700 tests, under a minute
vendor/bin/phpstan analyze
# boot from source
php src/PocketMine.php --no-wizard --settings.enable-dev-builds=1 --debug.level=2
php tools/ping-server.php 127.0.0.1 19132
```

- Releasing: see "Releasing PocketMine-Fenix" in `UPSTREAM.md` (bump `src/fenix/FenixVersion.php`, add the changelog,
  merge, push tag `X.Y.Z` on `next`, check the draft's phar SHA-256 against the build summary, publish).
- Real-client testing is described in `TESTING.md`. Driving the game's menus by remote control is unreliable for
  repeated trials; use the assisted runner in section 7 and let a person press Play.

## State when work paused (2026-11-28)

Released: **5.49.0** from `next` (32 client protocols, Minecraft 1.20.0 to 26.66). Verified with a real 26.65
Windows client and with the public one-line installer on Windows. Linux and macOS are covered by CI boot tests
only. Breaking and placing blocks in game was not verified.

Merged into `next` after 5.49.0 and **not released yet** (next release should be 5.50.0): performance profiles
and `/perf` (PR #14), the NetherNet first-join investigation (PR #16), the wizard's performance-profile step
(PR #18), Dependabot for pinned actions (PR #19) and the assisted trial runner (PR #20). PRs #18–#20 were merged
with green CI but **without** the independent review; review them before releasing.

Open work, check the open pull requests for the exact state:

1. **Java world import, phases 1–2 (PR #17).** Exact block states, waterlogging, renames, biomes, from GeyserMC and
   minecraft-data tables. An independent review required five fixes before merge: bound and sanitise unknown block
   names (memory exhaustion), a `level.dat` without `LevelName` crashes startup, overlapping region sectors and
   uncounted skipped tags (CPU amplification), water must go in layer 0 under kelp/seagrass, and refuse worlds
   containing symlinks. Fixes were pushed; PHPStan on PHP 8.1 and 8.5 was failing when work paused. It needs: green
   CI, a second independent review, then merge. The feature must stay opt-in and experimental until phase 3
   (block entities, container items) exists.
2. **Server crash when players explore fast.** The benchmark showed 10 simulated players flying at 40 blocks/s over
   new terrain exhaust main-thread memory in `PopulationTask` within 30–40 s, with any worker count or view
   distance. Open questions: does it happen at real speeds, whose bug is it, and a minimal back-pressure fix. Work
   in progress is in a draft PR from the performance session.
3. **First join can fail on machines with VPN adapters** (client error "Door"; server log: negotiation failed after
   5 s). A retry works. Evidence points at the 5 s NetherNet data-channel limit being short for the first join after
   a server start, but it is not proven. Next step: the owner runs
   `bin\php\php.exe tests/phpunit/fenix/multiversion/smoke/nethernet-real-client-trials.php --trials=5` and presses
   Play each time; if the 15 s condition fixes first attempts, raise the limit from a Fenix-owned configurator and
   send the drafted issue to Axolotl-PM.
4. **Upstream contributions awaiting maintainers:** NetherGamesMC/BedrockProtocol PRs #128–#132 (from the fork
   `PocketMine-Fenix/BedrockProtocol`), axolotl-pm/BedrockProtocol issue #14, NetherGamesMC/PocketMine-MP issue #635
   (item stacks rejected for old clients; this one affects players on old versions). Follow up politely; drop the
   corresponding known-failure markers in the multiversion suite when they are fixed upstream.
5. **Not done:** release signing with a project key (authenticity currently rests on GitHub; see `SECURITY.md`);
   a decision on how upstream-sync PRs get CI (GitHub App token or manual run); Java import phases 3–4; a real-client
   test on Linux/macOS; uploading `branding/social-preview.png` in the repository settings (cannot be done by API).

Known limits to be honest about in any report: PocketMine has no vanilla world generation, redstone or mob AI;
Fenix depends on NetherGames continuing to publish; servers on 5.48.0 or older must update by hand once because
their updater never replaced the installed file.
