# Performance / Rendimiento

[English](#english) · [Español](#español)

---

## English

PocketMine-Fenix ships with **performance profiles** (ready-made sets of settings for common kinds of servers) and a
**built-in performance check** that tells you, in plain words, where your server spends its time and what to change.
The profile values come from measurements; the method, the raw data and every number are at the end. Tick times
vary by about ±15% between identical runs on this shared PC (on 32 threads and with 4 CPUs; with 2 CPUs by up to 4×),
so read small differences as "no difference".

### In three steps

1. While players are online, type `/perf check` in the console (or in game, as an operator). After 30 seconds you get
   a report like the one below, and a copy is saved in the `timings` folder.
2. If it suggests a profile, choose one: `/perf profile survival` (or `lobby`, `minigames`, `low-resources`).
3. Restart the server. `/perf profile` shows what the profile changed; `/perf profile none` undoes it.

### Commands

| Command | What it does |
|---|---|
| `/perf check [seconds]` | Measures the server for 30 s (5-300) and prints a report. Also `/perf diagnose`. |
| `/perf profiles` | Lists the profiles. The active one has a `*`. |
| `/perf profile` | Shows the active profile and, for every setting, whether it is applied or your own value is kept. |
| `/perf profile <name>` | Selects a profile (one line in `server.properties`, applied at the next start). |
| `/perf profile none` | Stops using a profile. |

`/performance` is the long name of `/perf`. Permission: `pocketmine.command.performance` (operators). Every change of
profile is announced to operators and written to the console log, with who made it.

### The profiles

| Profile | For | Setting | Value | Why |
|---|---|---|---|---|
| **`lobby`** | Hub or lobby: a small pre-built map where players wait, chat and pick a game. Nothing needs to grow. | `server.properties` `view-distance` | 6 | 6 chunks are enough to see a lobby: 55% fewer loaded chunks than 16 in the benchmark (2034 vs 4543), so less memory and less data sent to each player. |
|  |  | `pocketmine.yml` `chunk-ticking.tick-radius` | 0 | Turns off random block ticking (crops, grass, leaves, ice), the biggest cost measured. On a fast desktop limited to 4 CPUs the tick went from 7.7 to 4.1 ms and the main thread used 118 MB instead of 328 MB; part of that is light data, because with radius 0 the server never computes light for chunks (plugins that read light levels get 0; players still see normal lighting, which the client computes). |
|  |  | `pocketmine.yml` `settings.async-workers` | at most 4 | At most 4 background workers (a lobby generates no terrain). Machines with 6 cores or fewer already get 4 or fewer, so nothing changes there; on a 32-thread PC memory went from 3.1 GB to 0.85 GB. |
| **`minigames`** | Arenas and minigames (BedWars, SkyWars, duels, parkour): pre-built maps that are reset after each round. | `server.properties` `view-distance` | 8 | 8 chunks still show a whole arena: 44% fewer loaded chunks than 16 in the benchmark (2562 vs 4543), so less memory and less data per player. |
|  |  | `pocketmine.yml` `chunk-ticking.tick-radius` | 0 | Arenas do not need crops to grow or leaves to decay, so random block ticking is off. On a fast desktop limited to 4 CPUs the tick went from 7.7 to 4.1 ms and the main thread used 118 MB instead of 328 MB; part of that is light data, because with radius 0 the server never computes light for chunks (plugins that read light levels get 0; players still see normal lighting, which the client computes). |
|  |  | `pocketmine.yml` `settings.async-workers` | at most 4 | At most 4 background workers (pre-built arenas generate no terrain). Machines with 6 cores or fewer already get 4 or fewer; on bigger ones each worker saved is about 85 MB. |
| **`survival`** | Open-world survival or creative: farms grow, players explore and new terrain keeps being generated. | `server.properties` `view-distance` | 10 | 10 chunks still give a wide view with about a third fewer loaded chunks than 16 in the benchmark (3079 vs 4543), so less memory and less data per player. |
|  |  | `pocketmine.yml` `settings.async-workers` | at most 4 | At most 4 background workers: players exploring at 10 blocks/s got the same amount of new terrain with 2, 4, 8 or 30 workers (about 6040 chunks in 45 s). Machines with 6 cores or fewer already get 4 or fewer. |
| **`low-resources`** | Small VPS, Raspberry Pi, old PC or free host (1-4 CPU cores, 1-2 GB RAM): any game mode, as light as possible while crops still grow. | `server.properties` `view-distance` | 6 | 55% fewer loaded chunks than 16 in the benchmark (2034 vs 4543): less memory and much less data to send on a slow connection. |
|  |  | `pocketmine.yml` `chunk-ticking.tick-radius` | 2 | Crops and grass still grow near players, but in 158 instead of 358 chunks: together with view-distance 6 the tick went from 7.7 to 5.0 ms on a fast desktop limited to 4 CPUs. |

With `chunk-ticking.tick-radius: 0` (`lobby`, `minigames`) the server also never computes light for chunks: plugins that read light levels get 0. Players still see normal lighting, which the client computes itself.

Settings a profile does not list keep your own value or the Fenix default. `survival` keeps random block ticking at the default on purpose: farms must keep growing, so on a small machine it saves memory but does not make the tick faster.

### How a profile is applied, exactly

The selection is one line in `server.properties`: `performance-profile=survival` (or start the server with
`--performance-profile=survival`). `/perf profile <name>` changes **only that line** on disk: it re-reads the file and
leaves every other line and comment as it is, and it also updates the server's own copy of the file in memory. Note
that, as in upstream, commands that change server settings (`/whitelist on`, `/difficulty`, a plugin calling
`setConfig*()`) make the server write that copy over the whole file when it stops, which drops edits made in the file
meanwhile; the profile selection itself is kept either way.

When the server starts, for every setting of the profile, in this order:

1. A value given on the command line (`--view-distance=12`) wins.
2. A setting listed in `performance-profile-keep` in `server.properties` is never touched, for example
   `performance-profile-keep=view-distance,settings.async-workers`.
3. A value in your file that is **different from the value Fenix ships** wins, and the console says so at startup:
   `Kept your own values (changed by hand or listed in performance-profile-keep): view-distance=12`.
4. Otherwise the profile value is used. This includes a value you set on purpose to the shipped default: for example
   `view-distance=16` is the default, so the profile changes it. Use rule 2 to keep such a value.
5. `settings.async-workers` is a **cap**: the server uses the smaller of the profile value and what `auto` gives on this
   machine (CPU cores − 2; 2 on 1–2 cores, 1 on 3 cores). A profile never gives a machine more workers than the
   default does.

Values are applied in memory only; Fenix never writes them into your files. A `server.properties` value that a plugin
changes while the server runs is used as is (except a change to exactly the value the file had at startup, which
cannot be told apart from no change). Profiles can only change the settings listed in the code
(`ProfileKeys`), within fixed ranges: view distance, random block ticking, chunk sending and generation queue,
async workers and compression level; never anything about saving data, logins, network security or memory limits.
Profiles are part of Fenix, so an update can bring better-tuned profiles; undo with `/perf profile none` (or delete the
line) and restart.

**First-run wizard:** after the usual questions the set-up wizard asks, in plain words, what the server is for:
1 open world (survival), 2 minigames or arenas (minigames), 3 lobby or hub (lobby), 4 small computer (low-resources),
or 0 "not sure / skip", which is the default and leaves everything as it is. On a small machine (2 CPU cores or less,
or 2 GB of memory or less when that can be read; inside a container its CPU and memory limits count) answer 1 selects `low-resources` instead of `survival`, the same advice
`/perf check` gives there. The choice is written exactly like `/perf profile` writes it, and the wizard then shows in
two lines what the profile is for and what it changes (and which of your own values it keeps). English and Spanish.

### Reading `/perf check`

Real output of `/perf check` on `next` under the benchmark load with 300 mobs and 1,200 dropped items and no profile (the simulated players are not real players, so the report shows 0 players):

```
=== Performance report (30 s, 600 ticks) ===
TPS 20.0/20 | average tick 19.5 ms of 50 ms (39% busy) | slowest tick 541.1 ms | 18 ticks over 50 ms
Verdict: smooth on average but with lag spikes (players notice them as short freezes).
Performance profile: none

Where the tick time goes (ms per tick, share of the tick):
13.0 ms   64%  Entities (mobs, items, projectiles)
4.70 ms   23%  Random block ticking (crops, grass, leaves)
0.98 ms    5%  Plugins (tasks and events)
0.93 ms    5%  Loading chunks from disk
0.27 ms    1%  PHP garbage collector
0.15 ms    1%  Network (packets, compression)
0.13 ms    1%  Other server work
0.12 ms    1%  Collecting async results
0.10 ms    0%  Preparing chunks for players
0.05 ms    0%  World tick (blocks, light, chunk ticking)

Worlds (memory is an estimate based on loaded chunks):
world: 3269 chunks loaded (360 ticking), 1453 entities (1153 dropped items), 0 players, ~65 MB
Memory: main thread 298 MB of 1024 MB hard limit; 30 async workers (each worker is a separate thread with its own memory)

Plugins (ms per tick):
0.98 ms  FenixBench v1.0.0

Suggestions:
- Random block ticking takes 4.70 ms per tick. Lower chunk-ticking.tick-radius in pocketmine.yml (now 3) or chunk-ticking.blocks-per-subchunk-per-tick (now 3); on lobbies and minigames use the "lobby" or "minigames" profile, which turn it off.
- Entities take 13.0 ms per tick and 1153 of them are dropped items in world "world" (each item costs about 0.002 ms per tick). Clear them with a clear-lag plugin or find the farm or machine that creates them.
- No performance profile is selected. If nothing on this server needs to grow (lobby, arenas), /perf profile lobby or /perf profile minigames switch random block ticking off; for an open world use /perf profile survival. See /perf profiles.
Full report saved to timings/performance_2026-11-28_19.14.02.txt
```

- **TPS / average tick**: a Minecraft server does its work 20 times per second, so each "tick" has 50 ms. The report
  shows how much of those 50 ms is used. Below 60% is comfortable.
- **Where the tick time goes**: the built-in timings, grouped into a few plain categories that add up to the whole tick.
- **Worlds**: loaded chunks, entities (dropped items separately) and players per world. Memory per world is an
  estimate: loaded chunks × 0.02 MB, the main-thread memory per chunk measured by the benchmark.
- **Plugins**: time spent in each plugin's tasks and event handlers.
- **Suggestions**: each one names the exact setting or profile to change. When nothing stands out it says so. The check
  cannot know what your server is for, so for the choice of profile it lists the options instead of guessing.

Cost and timings: nothing runs when no check is running. During a check the built-in timings are switched on and
switched off again at the end; if they were already on, they stay on and only the measured seconds are counted (the
categories then show a spike only if it was larger than any earlier one; the "slowest tick" line is always measured). If
someone switches timings off during the check, the check is cancelled; if someone resets them, the report says so and
covers the time since the reset. (If you type `/timings on` while a check runs, timings are already on, so the check
still switches them off at the end: type it again afterwards.)

### Timings

`/timings on`, `/timings report` and `/timings paste` work as in upstream. Checked on 2026-11-28:

| `timings.host` | What happens |
|---|---|
| `timings.axolotl-pm.org` (default) | **Works.** A real report uploaded as private returned an id and access token, and the viewer page rendered it. |
| `timings.pmmp.io` (old default, still in `pocketmine.yml` of servers created with PocketMine-MP or Fenix 5.45-5.48) | **Dead**: the PocketMine-MP project is archived and the host only answers `301`. Nothing is uploaded anywhere else without your choice: the report is saved in the `timings` folder and the console says how to set `timings.host` (to `timings.axolotl-pm.org`, or empty to keep reports local). |
| empty (`host: ""` or `host:` with nothing after it) | **Uploads are disabled**: `/timings paste` saves the report in the `timings` folder, like `/timings report`. |

`/perf check` gives a readable summary without uploading anything. Hosting: nothing to do now. If the default viewer
ever goes away, the viewer (`pmmp/aikar-timings`, MIT, plain PHP) can be self-hosted; then add the old host to
`TimingsHost::RETIRED_HOSTS` and point `DEFAULT_HOST` and `timings.host` at the new one.

### Benchmark

**Where.** Branch `next` (PocketMine 5.51.2-dev, Bedrock 26.60) run from source with the axolotl-pm PHP 8.4.28 build
(`ext-webrtc`, NetherNet on), on a Ryzen 9 9950X desktop (16 cores / 32 threads, 32 GB, Windows 11) shared with other
work. The profiles were also measured on this desktop **limited to 4 (or 2) CPUs** by CPU affinity, and
`settings.async-workers` set to what `auto` gives there (2), which is also what the profiles' worker cap gives there.
PocketMine reads the real core count, so that part cannot be faked; memory is the server's own, not a limit.

**Load.** `tools/fenix-bench/FenixBench.php` simulates players without a Minecraft client: each owns a chunk loader and a
chunk ticker like a real `Player`, requests chunks at `chunk-sending.per-tick` in the same order, sends every chunk
through the real `ChunkCache` (serialisation and compression on the async workers) and walks at 4.3 blocks/s. Default
load: 10 players around spawn, client asking for 16 chunks, 60 mobs moving every half second, 300 dropped items. Fixed
world (seed `20261128`, 10,882 chunks), copied fresh for every run; 20 s warm-up, 45 s measured. Tables show the median
with the min-max of the runs. CPU is the whole process (100% = one core); RSS is the process memory; "main MB used" is
the main thread's PHP memory actually in use.

**Limits.** No real client, so network sending (bandwidth, per-player packet encoding, encryption,
`network.async-compression`) is not exercised. Tick times move by about ±15% between identical runs on this shared PC
(on 32 threads and with 4 CPUs; with 2 CPUs by up to 4×): treat smaller differences as noise. A fast desktop limited
to a few CPUs is not the same as a slow small machine: each CPU is much faster than on a cheap VPS. Memory and chunk counts are stable. The small-machine runs are interleaved (every
variant once, then again...); the earlier 32-thread runs were grouped by variant.

#### The profiles on a fast desktop limited to 4 CPUs (3 runs each, interleaved, timings on)

| Variant | Runs | ms/tick median (min–max) | vs no-profile | p95 ms | worst ms | CPU % | RSS MB (min–max) | vs no-profile | main MB used | loaded chunks | ticking chunks |
|---|---|---|---|---|---|---|---|---|---|---|---|
| `no-profile` | 3 | 7.74 (7.48–8.90) | - | 14.5 | 59 | 24 | 678 (675–687) | - | 328 | 4543 | 358 |
| `profile=lobby` | 3 | 3.58 (3.24–3.66) | -54% | 8.8 | 35 | 9 | 386 (385–386) | -43% | 84 | 2034 | 0 |
| `profile=minigames` | 3 | 3.43 (3.11–3.97) | -56% | 9.3 | 40 | 8 | 400 (398–401) | -41% | 92 | 2562 | 0 |
| `profile=survival` | 3 | 7.72 (6.30–8.12) | +0% | 14.7 | 50 | 20 | 644 (644–645) | -5% | 308 | 3079 | 358 |
| `profile=low-resources` | 3 | 4.99 (4.41–5.73) | -36% | 10.9 | 42 | 14 | 559 (558–559) | -18% | 237 | 2034 | 158 |
| `tick-radius=0` | 3 | 4.13 (3.29–6.68) | -47% | 10.2 | 46 | 10 | 446 (446–447) | -34% | 118 | 4543 | 0 |

#### The profiles on a fast desktop limited to 2 CPUs (3 runs each, interleaved, timings on)

| Variant | Runs | ms/tick median (min–max) | vs no-profile | p95 ms | worst ms | CPU % | RSS MB (min–max) | vs no-profile | main MB used | loaded chunks | ticking chunks |
|---|---|---|---|---|---|---|---|---|---|---|---|
| `no-profile` | 3 | 13.17 (8.73–36.62) | - | 31.3 | 113 | 27 | 687 (678–688) | - | 328 | 4543 | 358 |
| `profile=lobby` | 3 | 3.54 (3.36–3.89) | - | 9.4 | 34 | 8 | 386 (385–387) | -44% | 84 | 2034 | 0 |
| `profile=minigames` | 3 | 3.76 (3.51–19.74) | - | 10.4 | 67 | 8 | 399 (399–399) | -42% | 92 | 2562 | 0 |
| `profile=survival` | 3 | 15.20 (8.79–15.70) | - | 34.6 | 144 | 29 | 646 (644–647) | -6% | 307 | 3079 | 358 |
| `profile=low-resources` | 3 | 8.72 (7.41–9.48) | - | 22.7 | 77 | 20 | 558 (558–560) | -19% | 237 | 2034 | 158 |
| `tick-radius=0` | 3 | 5.40 (5.06–7.50) | - | 13.6 | 72 | 8 | 446 (445–449) | -35% | 118 | 4543 | 0 |

On 2 CPUs the tick times of identical runs differed by up to 4× (`no-profile`: 8.7 to 36.6 ms), so no tick percentages are given here; the memory columns are as stable as on 4 CPUs.

#### One setting at a time (32 threads, `auto` = 30 workers, 3 runs each)

| Variant | Runs | ms/tick median (min–max) | vs defaults | p95 ms | worst ms | CPU % | RSS MB (min–max) | vs defaults | main MB used | loaded chunks | ticking chunks |
|---|---|---|---|---|---|---|---|---|---|---|---|
| `defaults` | 3 | 7.00 (6.65–7.78) | - | 13.5 | 69 | 20 | 3115 (3111–3115) | - | - | 4543 | 358 |
| `view-distance=6` | 3 | 6.14 (6.06–6.62) | -12% | 11.9 | 38 | 21 | 3032 (3031–3033) | -3% | - | 2034 | 358 |
| `view-distance=8` | 3 | 6.93 (6.85–7.08) | -1% | 13.9 | 41 | 25 | 3061 (3060–3062) | -2% | - | 2562 | 358 |
| `view-distance=10` | 2 | 6.24 (5.92–6.57) | -11% | 11.5 | 41 | 20 | 3075 (3068–3083) | -1% | - | 3079 | 358 |
| `view-distance=12` | 3 | 6.16 (6.02–6.21) | -12% | 12.3 | 35 | 22 | 3090 (3090–3090) | -1% | - | 3559 | 358 |
| `tick-radius=0` | 3 | 2.86 (2.83–3.09) | -59% | 8.0 | 41 | 8 | 2872 (2871–2874) | -8% | - | 4543 | 0 |
| `tick-radius=2` | 3 | 4.60 (4.56–4.64) | -34% | 10.3 | 37 | 15 | 3066 (3065–3067) | -2% | - | 4543 | 158 |
| `tick-radius=6` | 3 | 14.71 (13.79–16.77) | +110% | 24.8 | 81 | 43 | 3214 (3213–3226) | +3% | - | 4543 | 1317 |
| `blocks-per-subchunk=1` | 3 | 5.22 (5.17–5.73) | -25% | 10.8 | 43 | 17 | 3114 (3112–3124) | +0% | - | 4543 | 358 |
| `blocks-per-subchunk=10` | 3 | 10.00 (9.80–11.01) | +43% | 17.1 | 57 | 27 | 3113 (3112–3113) | +0% | - | 4543 | 358 |
| `disable-ticking=grass,leaves` | 3 | 6.38 (5.72–6.41) | -9% | 12.9 | 44 | 17 | 3113 (3112–3114) | +0% | - | 4543 | 358 |
| `per-tick=4` | 3 | 7.07 (6.78–7.53) | +1% | 11.8 | 53 | 19 | 3111 (3110–3116) | +0% | - | 4531 | 358 |
| `per-tick=16` | 3 | 7.57 (7.51–7.83) | +8% | 17.4 | 62 | 27 | 3120 (3092–3124) | +0% | - | 4543 | 358 |
| `compression-level=1` | 3 | 6.83 (6.79–6.84) | -2% | 12.9 | 48 | 23 | 3116 (3115–3117) | +0% | - | 4543 | 358 |
| `compression-level=6` | 2 | 6.21 (6.09–6.32) | -11% | 11.2 | 48 | 21 | 3107 (3106–3108) | +0% | - | 4543 | 358 |
| `compression-level=7` | 3 | 6.55 (6.52–7.59) | -6% | 11.7 | 48 | 21 | 3120 (3118–3120) | +0% | - | 4543 | 358 |
| `async-compression=false` | 2 | 6.23 (6.13–6.34) | -11% | 11.6 | 51 | 25 | 3106 (3106–3107) | +0% | - | 4543 | 358 |
| `async-workers=2` | 3 | 6.38 (6.19–6.97) | -9% | 11.6 | 45 | 21 | 680 (679–680) | -78% | - | 4543 | 358 |
| `async-workers=4` | 3 | 6.59 (6.32–6.61) | -6% | 11.5 | 49 | 19 | 855 (854–856) | -73% | - | 4543 | 358 |
| `async-workers=8` | 3 | 6.70 (6.43–6.86) | -4% | 12.0 | 55 | 21 | 1203 (1203–1204) | -61% | - | 4543 | 358 |
| `autosave-every-30s` | 3 | 6.73 (6.45–6.78) | -4% | 12.0 | 102 | 20 | 3117 (3116–3118) | +0% | - | 4543 | 358 |
| `auto-save=off` | 3 | 6.45 (6.42–6.63) | -8% | 11.8 | 48 | 22 | 3119 (3118–3120) | +0% | - | 4543 | 358 |
| `gc-period=1200` | 3 | 6.76 (6.47–7.08) | -3% | 12.1 | 190 | 28 | 2980 (2979–2981) | -4% | - | 4543 | 358 |
| `no-entities` | 3 | 4.91 (4.68–5.68) | -30% | 10.2 | 41 | 19 | 3115 (3115–3116) | +0% | - | 4543 | 358 |
| `mobs=300` | 3 | 12.06 (11.73–12.70) | +72% | 19.4 | 58 | 34 | 3115 (3015–3123) | +0% | - | 4543 | 358 |
| `items=2000` | 3 | 10.60 (10.56–11.34) | +51% | 17.7 | 82 | 31 | 3122 (3122–3123) | +0% | - | 4543 | 358 |
| `protocols=3` | 3 | 7.12 (7.03–7.81) | +2% | 13.9 | 72 | 26 | 3525 (3522–3530) | +13% | - | 4543 | 358 |
| `players-standing` | 3 | 6.44 (6.28–6.76) | -8% | 8.1 | 33 | 13 | 2898 (2896–2900) | -7% | - | 2179 | 343 |

#### New terrain (32 threads; players at 10 blocks/s on an empty world with the same seed, 2 runs each)

| Variant | Runs | ms/tick median (min–max) | vs gen-defaults | p95 ms | worst ms | CPU % | RSS MB (min–max) | vs gen-defaults | main MB used | loaded chunks | ticking chunks |
|---|---|---|---|---|---|---|---|---|---|---|---|
| `gen-defaults` | 2 | 11.06 (10.28–11.85) | - | 23.1 | 86 | 143 | 3291 (2989–3594) | - | - | 9109 | 356 |
| `gen-population-queue=8` | 2 | 9.98 (9.75–10.22) | -10% | 19.5 | 81 | 149 | 3580 (3548–3612) | +9% | - | 9109 | 356 |
| `gen-population-queue=128` | 2 | 9.54 (9.33–9.74) | -14% | 18.9 | 78 | 140 | 3623 (3623–3624) | +10% | - | 9115 | 356 |
| `gen-async-workers=2` | 2 | 9.41 (9.39–9.42) | -15% | 13.9 | 85 | 122 | 1123 (1123–1123) | -66% | - | 9086 | 344 |
| `gen-async-workers=4` | 2 | 9.24 (9.23–9.25) | -16% | 16.8 | 72 | 122 | 1304 (1303–1305) | -60% | - | 9105 | 355 |
| `gen-async-workers=8` | 2 | 9.15 (9.14–9.15) | -17% | 17.5 | 79 | 122 | 1666 (1666–1666) | -49% | - | 9113 | 356 |
| `gen-view-distance=8` | 2 | 8.62 (8.59–8.65) | -22% | 17.3 | 55 | 108 | 3442 (3442–3443) | +5% | - | 5617 | 356 |

#### Compression of real chunk data (`network.compression-level`)

300 loaded chunks of the benchmark world, serialised as full `LevelChunk` payloads for protocol 2225 (26.60) and
compressed with `libdeflate`, as `ZlibCompressor` does / 300 chunks del mundo del benchmark, serializados como
`LevelChunk` completos para el protocolo 2225 (26.60) y comprimidos con `libdeflate`, igual que `ZlibCompressor`:

| compression-level | ms per chunk / ms por chunk | bytes per chunk / bytes por chunk | size vs uncompressed / tamaño frente a sin comprimir |
|---|---|---|---|
| (none / ninguno) | 0 | 10,823 | 100% |
| 1 | 0.017 | 1,102 | 10.2% |
| 4 (Fenix `next`) | 0.025 | 999 | 9.2% |
| 6 (upstream) | 0.035 | 926 | 8.6% |
| 7 | 0.048 | 912 | 8.4% |
| 9 | 0.126 | 902 | 8.3% |

#### Moving fast over new terrain: the crash and the chunk memory guard

**What crashed.** With enough players moving fast over terrain that was never generated, the main thread ran out of
memory (`memory.main-hard-limit`, 1024 MB by default: "Allowed memory size of 1073741824 bytes exhausted", the last
allocation usually in `PopulationTask`). An earlier version of this page blamed pending generation; that was wrong.
Pending population requests stayed below 25 and generation kept up. The cause is unloading: upstream unloads a chunk
only **30 seconds after the last player left it** (`World::unloadChunks()`), so every fast player drags a trail of
chunks nobody uses (speed × view width × 30 s, about 2,000 chunks at 40 blocks/s and view distance 16) on top of its
own view area (about 800 chunks), at about 0.05-0.06 MB each. Upstream's low-memory handling does not help:
`MemoryManager` only queues more unloads, which wait the same 30 s, and `memory.main-limit` is off by default.
Neither the worker count, the population queue size nor the view distance prevents it. The same code is in
NetherGames and Axolotl-PM `stable`: it is an upstream bug, not a Fenix one.

Traced once per second (10 players at 40 blocks/s, no guard):

| second | main-thread memory | loaded chunks | with a loader | waiting < 30 s to unload | population requests |
|---|---|---|---|---|---|
| 2 | 158 MB | 799 | 478 | 325 | 21 |
| 11 | 558 MB | 7,167 | 6,051 | 1,114 | 9 |
| 20 | 964 MB | 14,165 | 8,417 | 5,741 | 5 |

**How fast players really move** (Java Edition values, Bedrock is close; blocks per second): walking 4.3, sprinting
5.6, sprint-jumping 7.1, minecart 8, horse up to 14.6, creative flight 11 (sprinting about 22), elytra gliding about
30, elytra with firework rockets about 33.5, boat on packed ice about 40, boat on blue ice about 73. The server only
rejects movements over 15 blocks in one movement packet, so none of these is stopped.

**Threshold without the guard.** Simulated players flying apart over an empty world, view distance 16, defaults
otherwise, 3 minutes; memory is what PHP had allocated at the end. Players moved per tick here; these servers stayed
near 20 TPS until they crashed or finished (5 players at 30 blocks/s: 19.5 TPS), so the speeds are close to real:

| players \ blocks/s | 10 | 20 | 30 | 40 |
|---|---|---|---|---|
| 1 | ok, 182 MB | ok, 216 MB | ok, 254 MB | ok, 288 MB |
| 2 | ok, 256 MB | ok, 330 MB | ok, 406 MB | ok, 476 MB |
| 5 | ok, 522 MB | ok, 704 MB | ok, 890 MB, 19.5 TPS | **crash at 44 s** |
| 10 | ok, 916 MB (89%) | **crash at 42 s** | **crash at 28 s** | **crash at 21 s** |

Walking, riding and normal flight are safe. It takes several players at elytra-and-rocket or ice-boat speed at the
same time, far apart, on terrain that was never generated, which is realistic on an open survival server.

**The fix: the chunk memory guard** (`src/fenix/world/ChunkMemoryGuard.php`, on by default). When the memory the main
thread really uses reaches `start-percent` (55%) of `memory.main-hard-limit`, chunks that no player, plugin or other
chunk loader holds are unloaded after a **grace time that shrinks with the pressure** instead of 30 seconds: 10 s
while memory is at `start-percent`, falling in a straight line to 1 s as the memory PHP has *allocated* reaches 80% of
the limit (the limit is enforced on allocated memory, which after much chunk churn is up to 40% more than the memory in
use). Oldest first, taking turns between worlds, until memory is back below `stop-percent` (50%). Per tick it does at
most 96 unloads (as upstream does) within a time limit that grows with the pressure: 5 ms at 55%, 50 ms from 70%, and
150 ms once allocated memory reaches 80%. Long ticks are deliberate there: chunk requests and generation are per tick,
so the server slows down. Chunks are saved as usual and `ChunkUnloadEvent` is fired; a chunk whose unload a plugin
cancels is left alone for 30 s. Never touched: chunks with a chunk loader (players, generation in progress, plugins
that registered one), spawn chunks, locked chunks, and chunks with unsaved block changes in a world whose autosave is
off. Without a memory limit (`main-hard-limit: 0`) it does nothing; a limit it cannot read is reported once in the log.

```yaml
memory:
  chunk-memory-guard:
    enabled: true        # false: upstream behaviour (also --memory.chunk-memory-guard.enabled=false)
    start-percent: 55    # 10-95
    stop-percent: 50     # 5 to start-percent minus 1
```

Servers created before 5.50 do not have these lines in their `pocketmine.yml`; the defaults apply. The log says it
once per episode, as a warning, the first time chunks are unloaded early after memory was fine for at least 10 minutes
(memory hovering around the thresholds counts as one episode), then at most once an hour as a notice while it lasts,
only if chunks were unloaded since. The text says memory use is high and how to raise `main-hard-limit`, tune the
thresholds or turn the guard off.

**For plugin developers.** A chunk a plugin reads or edits over several ticks (copying or scanning an area, arena
snapshots, world-edit style tasks) must be held with a `ChunkLoader` (`World::registerChunkLoader()`) or
`World::lockChunk()` while the plugin works on it. That was already the rule upstream: an unloaded chunk reads as air
from `World::getBlockAt()` and `getChunk()` returns `null`. Upstream's 30 seconds usually hid a missing loader; under
memory pressure the guard gives 10 s down to 1 s, so a missing loader shows up as holes.

**Results at real speed** (second review, 2026-12-13). The first version of this page measured speed in blocks per
*tick*, so the simulated players slowed down with the server: the guarded "10 players, 40 blocks/s" runs really moved
at 15-16 blocks/s because the server ran at 8 TPS. The benchmark now moves players by real time (`--movement=wall`,
the default; `--movement=tick` keeps the old mode) and reports the speed achieved. Single runs each, on a Ryzen 9
9950X that was **not idle** (other projects' test suites, and the guard-on and guard-off runs of a case side by side).
Survival, crash time and peak memory are what the runs show; tick times are indicative only.

| case (speed really achieved) | guard off | guard on (this version) |
|---|---|---|
| 10 players, **40 blocks/s**, 3 min | **crash at 21 s** (peak 996 MB allocated / 862 MB in use) | **crash at 97 s** (peak 1012 / 822 MB). About 7 TPS from 22 s on, when allocated memory reached 80%; about 46% of the main thread spent unloading; 46,208 early unloads |
| 10 players, 40 blocks/s, 3 min, previous guard (grace always 1-2 s) | | **crash at 47 s** (peak 1004 / 789 MB) |
| 5 players, **33.5 blocks/s**, 5 min | ok, peak **958 MB allocated (94%)** / 765 MB in use, 17.5 TPS, mean / p95 tick 40.5 / 83 ms, one 36.4 s tick (autosave at tick 6000) | ok, peak **824 MB (80%)** / 648 MB, 16.9 TPS, mean / p95 42.5 / 136 ms, worst 727 ms (the run ended before tick 6000, so no autosave), 101,668 early unloads, about a third of the main thread spent unloading |

So, at real speed: the guard does **not** stop 10 players at 40 blocks/s from crashing the server; it delays the crash
(97 s instead of 21 s, single runs), and the server is at about 7 TPS meanwhile. With 5 players at 33.5 blocks/s the
server survives either way; the guard keeps it at 80% of the limit instead of 94%, at the price of a worse p95 tick.

Earlier runs, per-tick movement (speed really achieved = nominal × TPS / 20), first guard version (grace 1-2 s):

| case | speed really achieved | without the guard | with the guard | TPS | peak allocated / max in use | chunks unloaded early |
|---|---|---|---|---|---|---|
| 1 player, 40 blocks/s, 3 min | 40 | ok, 288 MB | ok, guard never on | 20 | 290 / 212 MB | 0 |
| 2 players, 40 blocks/s, 3 min | 40 | ok, 476 MB | ok, guard never on | 20 | 476 / 369 MB | 0 |
| 10 players, 20 blocks/s, 3 min | ~20 off, 17.9 on | crash at 42 s | **ok** | 17.85 | 824 / 644 MB | 64,738 |
| 10 players, 40 blocks/s, 3 min | ~40 off, **15.3** on | crash at 21 s | ok | 7.63 | 840 / 657 MB | 149,925 |
| 10 players, 40 blocks/s, 5 min | ~40 off, **16.3** on | crash at 21 s | ok | 8.13 | 868 / 650 MB | 255,147 |
| 5 players, 34 blocks/s, 5 min | 22.2 off, 31.0 on | ok, 13.3 TPS, 948 MB (93%) | ok | 18.49 | 800 / 623 MB | 96,023 |

The guarded 40 blocks/s rows survived only because the players had slowed down to 15-16 blocks/s; they are not
evidence for 40. The 10 players at 20 blocks/s row (17.9 achieved with the guard) is the case where the guard turned
a crash into a survival; it was not repeated with the current grace curve. That earlier build also **crashed** with 10
players at 40 blocks/s (per tick) after 86 s with a 50 ms cap and no 80% level: PHP had allocated 1022 MB while only
737 MB were in use. That is why the 80% level exists.

**A server that sits above the threshold for good** (many plugins or worlds, so more than 55% of the limit is used
outside chunks): the guard then stays on. With the graduated grace, near `start-percent` a chunk waits about 10 s
instead of 30, so the extra cost is small; the measurement below was made with the first version (grace 1-2 s) and
`start-percent: 10` (always on), 10 players walking back and forth (turning every 5 s) on the fixed world, 45 s, 2 runs
each, so it is the worst case:

| guard | mean ms per tick (2 runs) | p95 ms | worst ms | chunks loaded at the end | chunks re-loaded from disk in 45 s | early unloads | guard time (unload + scan) |
|---|---|---|---|---|---|---|---|
| off | 11.3 / 10.8 | 23.1 / 19.8 | 96 / 47 | 2,287 | 0 | 0 | 0 |
| always on | 15.5 / 8.3 | 32.5 / 15.1 | 213 / 58 | 2,213 | 780 | 1,006 | 45 + 184 ms / 35 + 137 ms |

The tick times of the two runs went in opposite directions, so they are within noise; the counts are exact. The cost
is bounded by how fast players leave and re-enter chunks. Owners who prefer upstream's behaviour set `enabled: false`;
owners whose plugins legitimately use more memory can raise `start-percent` and `stop-percent` or `main-hard-limit`.

**The very long tick at tick 6000 is autosave, not the guard.** Without the guard, 5 players at 33.5 blocks/s had one
36.4 s tick in the run above (40.7 s in the earlier per-tick run): it was tick 6000 (`ticks-per.autosave`), with about
16,000 freshly generated chunks loaded. Upstream's autosave writes every loaded chunk in one tick. With the guard (per
tick, earlier run) the same moment took 24.6 s with 13,696 chunks loaded, and the guard's counters did not move during
that tick. A long autosave with thousands of freshly generated chunks loaded is upstream behaviour, worth its own issue.

What it does not fix: the view area itself still costs memory (players × view distance²), and saving a freshly
generated chunk costs about 1 ms on the main thread, so when players generate terrain faster than the server can save
it (10 players at a real 40 blocks/s on this machine) the guard only delays the crash. For open worlds with fast
travel, pre-generating the map, a world border or `/perf profile survival` (view distance 10) still matter most.
Simulated players never slow down the way a real client on a real connection does; this was not tried with real
clients.

Benchmarks: `php tools/fenix-bench/run.php --work=<new folder> --suite=oom-wall --repeat=1` runs the four real-speed
cases above (guard on and off). `--suite=oom-long` is the older regression check, pinned to per-tick movement (two
5-minute runs; exit code 2 if a run crashes or allocated memory goes over 920 MB for 10 players or 880 MB for 5; the
bounds date from the first guard version and were not re-measured). `--suite=oom-before` runs those cases with the
guard off, `--suite=oom-steady` the always-on comparison.

#### Re-check on the final base (32 threads, 2 runs each)

| Variant | Runs | ms/tick median (min–max) | vs defaults | p95 ms | worst ms | CPU % | RSS MB (min–max) | vs defaults | main MB used | loaded chunks | ticking chunks |
|---|---|---|---|---|---|---|---|---|---|---|---|
| `defaults` | 2 | 6.09 (5.98–6.20) | - | 11.1 | 51 | 22 | 3112 (3108–3117) | - | - | 4543 | 358 |
| `tick-radius=0` | 2 | 2.68 (2.67–2.69) | -56% | 7.1 | 37 | 6 | 2869 (2868–2869) | -8% | - | 4543 | 0 |
| `async-workers=4` | 2 | 5.81 (5.78–5.84) | -5% | 10.7 | 43 | 17 | 850 (849–851) | -73% | - | 4543 | 358 |
| `profile=lobby` | 2 | 2.85 (2.84–2.86) | -53% | 7.2 | 46 | 7 | 559 (558–561) | -82% | - | 2034 | 0 |
| `profile=survival` | 2 | 6.28 (6.26–6.30) | +3% | 11.0 | 41 | 20 | 1164 (1163–1164) | -63% | - | 3079 | 358 |

#### What mattered and what did not

- **Random block ticking is the biggest cost.** `chunk-ticking.tick-radius` 3 → 0: 7.7 → 4.1 ms per tick with 4 CPUs
  (7.0 → 2.9 ms on 32 threads), and the main thread used 118 MB instead of 328 MB (checked with the memory actually in
  use, not only what PHP reserved); part of that is light data, which the server never computes with radius 0. 3 → 2: −34%; 3 → 6: more than double. `blocks-per-subchunk-per-tick` 1: −25%,
  10: +43%. Turning it off only for grass and leaves (`disable-block-ticking`) moved less than the noise (−9%).
- **Async workers cost memory, not speed, and only on big machines.** About 85 MB per worker that has done work: on
  32 threads `auto` means 30 workers and 3.1 GB, 4 workers 0.85 GB, with no slower ticks; generation at 10 blocks/s was
  the same with 2, 4, 8 or 30 workers. On 1–4 cores `auto` gives 1 or 2, so a cap of 4 changes nothing there. An idle
  server uses 153 MB because workers only start when needed.
- **Entities:** ≈0.02 ms per moving mob and ≈0.002 ms per dropped item per tick. No existing setting limits them.
- **View distance changes memory and the data sent, not tick time here.** 16 → 6 loaded 55% fewer chunks and generated
  30% fewer new chunks; main-thread memory was ≈0.02 MB lower per chunk. The mean tick did not move beyond noise. The
  real gain (bandwidth, client load) needs real clients to measure.
- **Three client versions at once:** +410 MB and +6% CPU (every chunk is encoded once per protocol), same tick time.
- **Within noise:** `chunk-sending.per-tick` 4/8 (16 raised the 95th percentile tick from 13.5 to 17.4 ms),
  `network.compression-level` 1/6/7 for tick time, `auto-save` on/off, `ticks-per.autosave`,
  `memory.garbage-collection.period`, `chunk-generation.population-queue-size` 8/32/128. Saving every 30 s or collecting
  garbage every minute only made the worst tick longer (102 and 190 ms).
- **What the profiles do with 4 CPUs:** `lobby` and `minigames` roughly halve the tick and cut memory by about
  40%; `low-resources` −36% tick and −18% memory while crops still grow; `survival` keeps farms growing, so its tick
  time stays the same and it only saves the memory of the smaller view distance.

#### Upstream defaults under review ("Operational defaults for small self-hosted servers")

| Change on `next` | Measured | Verdict |
|---|---|---|
| `network.compression-level` 6 → 4 | Real chunks: level 4 costs 0.025 ms and gives 999 bytes per chunk, level 6 0.035 ms and 926 bytes. The extra 0.01 ms runs on an async worker; at 160 chunks/s that is 1.6 ms of worker time per second. No effect on tick time (1/6/7 all within noise). | **Not worth a diff.** Level 6 sends 7% less data for a cost nobody will notice; going back to upstream's 6 removes one difference. The old comment ("95% of the compression at 60% of the CPU") is roughly right (93% / 71%) but the absolute cost is tiny. |
| `network.async-compression` false → true | Not measurable here: it only affects packets sent to real network sessions, and the benchmark has none (chunks are always compressed on the workers). `async-compression=false` ran within noise of the default, as expected. | **No evidence either way.** Keep it out unless someone measures it with real clients. |
| `chunk-sending.per-tick` 4 → 8 | No change in mean tick time (7.07 vs 7.00 ms); 95th percentile 11.8 vs 13.5 ms, inside the noise; 16 raised it to 17.4 ms. The benefit (twice as many chunks per second to a joining player) needs real clients to measure. | **No measured cost, benefit not measured.** Harmless; keep only if you value faster world loading on join. |
| `NetworkSession` / `StandardPacketBroadcaster` buffer reuse | Not exercised: packet encoding per player needs real sessions. | **No evidence.** Stays out. |
| `GarbageCollectorManager` log level | Logging only; the GC itself is unchanged. `gc-period=1200` showed GC pauses up to 190 ms, so seeing slow GC runs in the log is useful, but that is not a performance change. | **Not a performance change.** Up to the owner. |

#### New settings

One setting was added, for a crash rather than for speed: `memory.chunk-memory-guard` (see "Moving fast over new
terrain" above). Two real costs have no complete fix in a profile:

1. **`settings.async-workers: auto` on big machines.** "CPU threads − 2" gives a 32-thread PC 30 workers and ~3.1 GB
   once they have all worked, with no measured gain over 4. The profiles cap it at 4, but owners who choose no profile
   keep the expensive default. Proposal (not implemented: it needs a hook in `Server.php` and a new `pocketmine.yml`
   key): cap `auto` itself at 8. It changes nothing on machines with 10 cores or fewer and saves ~1.9 GB on this one.
2. **Entities** have no limit in core. A cap or a shorter item despawn time changes gameplay, so it belongs in a plugin
   (clear-lag style); `/perf check` reports the counts per world and names the dominant entity type instead.

The raw results of every run are in `tools/fenix-bench/results/` (`php tools/fenix-bench/table.php <file>` prints them).

### For developers

- Code: `src/fenix/performance/` (profiles, allow-list, overlay, selection file, command, diagnosis). Data:
  `resources/fenix/performance-profiles/*.yml`. Texts: `resources/fenix-translations/{eng,spa}.ini`
  (`pocketmine.fenix.performance.*`). Tests: `tests/phpunit/fenix/performance/`. Benchmark: `tools/fenix-bench/`.
- Hooks into upstream-owned files, each one line marked `//PocketMine-Fenix:`, to re-apply after merging upstream:
  - `src/ServerConfigGroup.php`: `getProperty()`, `getConfigString()`, `getConfigInt()`, `getConfigBool()` ask
    `ProfileOverlay` for the value (4 lines).
  - `src/command/defaults/TimingsCommand.php`: `TimingsHost::filterMode()` on the mode (1 line): no upload when
    `timings.host` is empty or retired.
  - The command and its permission are registered in `src/fenix/FenixCommands.php` and the check is driven from
    `FenixHooks::onTick()`, both Fenix-owned files.
- API used by the first-run wizard (`src/fenix/wizard/FenixSetupWizard.php`, `askPerformanceProfile()`: `isLowResourceMachine()`, `selectInFile()`, `ProfileOverlay::preview()`) and available to plugins, `pocketmine\fenix\performance\PerformanceProfiles`:
  `getAll()`, `get($name)`, `recommend(GameMode $gameMode, int $maxPlayers, ?int $totalRamMb, ?int $cores)` (memory and
  cores are detected when null; memory only on Linux), `select(Config $serverProperties, ?string $name)` for a new
  server (the caller saves), `selectInFile($path, $name)` to change only that line of a server's file while it is
  stopped (`/perf profile` also updates the running server's in-memory copy), `getSelected()`.
  `ProfileOverlay::preview($dataPath, $name)` tells what a profile would change without writing anything.
- Run the benchmark: `php tools/fenix-bench/run.php --work=<new folder outside the repo> --suite=small --cores=4 --interleave`
  (suites: `settings`, `generation`, `profiles`, `small`, `extra`, `fastgen`, `compression`, `idle`, and for the memory guard `oom`, `oom-matrix`, `oom-wall`, `oom-long`, `oom-before`, `oom-steady`; `--movement=wall|tick`; `--list` shows
  the variants). `php tools/fenix-bench/table.php <results.json>` prints a table. The raw results behind this page are
  in `tools/fenix-bench/results/`.

---

## Español

PocketMine-Fenix incluye **perfiles de rendimiento** (conjuntos de ajustes listos para los tipos de servidor más
comunes) y una **revisión de rendimiento integrada** que te dice, con palabras sencillas, en qué gasta el tiempo tu
servidor y qué cambiar. Los valores de los perfiles salen de mediciones; el método, los datos en bruto y todos los
números están al final. El tiempo de tick varía alrededor de ±15% entre ejecuciones idénticas en este PC compartido
(con 32 hilos y con 4 CPU; con 2 CPU hasta 4 veces), así que diferencias pequeñas significan "sin diferencia".

### En tres pasos

1. Con jugadores conectados, escribe `/perf check` en la consola (o en el juego, siendo operador). A los 30 segundos
   recibes un informe como el de abajo, y se guarda una copia en la carpeta `timings`.
2. Si te sugiere un perfil, elige uno: `/perf profile survival` (o `lobby`, `minigames`, `low-resources`).
3. Reinicia el servidor. `/perf profile` muestra lo que cambió el perfil; `/perf profile none` lo deshace.

### Comandos

| Comando | Qué hace |
|---|---|
| `/perf check [segundos]` | Mide el servidor 30 s (de 5 a 300) y muestra un informe. También `/perf diagnose`. |
| `/perf profiles` | Lista los perfiles. El activo lleva un `*`. |
| `/perf profile` | Muestra el perfil activo y, para cada ajuste, si se aplica o se mantiene tu propio valor. |
| `/perf profile <nombre>` | Elige un perfil (una línea en `server.properties`, se aplica al siguiente arranque). |
| `/perf profile none` | Deja de usar un perfil. |

`/performance` es el nombre largo de `/perf`. Permiso: `pocketmine.command.performance` (operadores). Cada cambio de
perfil se anuncia a los operadores y queda en el log de la consola, con quién lo hizo.

### Los perfiles

| Perfil | Para qué | Ajuste | Valor | Por qué |
|---|---|---|---|---|
| **`lobby`** | Hub o lobby: un mapa pequeño ya construido donde los jugadores esperan, hablan y eligen juego. No hace falta que nada crezca. | `server.properties` `view-distance` | 6 | 6 chunks bastan para ver un lobby: un 55% menos de chunks cargados que con 16 en el benchmark (2034 frente a 4543), así que menos memoria y menos datos enviados a cada jugador. |
|  |  | `pocketmine.yml` `chunk-ticking.tick-radius` | 0 | Apaga el tick aleatorio de bloques (cultivos, césped, hojas, hielo), el mayor coste medido. En un PC rápido limitado a 4 CPU el tick pasó de 7,7 a 4,1 ms y el hilo principal usó 118 MB en vez de 328 MB; parte de eso son datos de luz, porque con radio 0 el servidor nunca calcula la luz de los chunks (los plugins que leen niveles de luz obtienen 0; los jugadores siguen viendo la iluminación normal, que calcula el cliente). |
|  |  | `pocketmine.yml` `settings.async-workers` | máx. 4 | Como máximo 4 workers en segundo plano (un lobby no genera terreno). Las máquinas de 6 núcleos o menos ya tienen 4 o menos, así que ahí no cambia nada; en un PC de 32 hilos la memoria bajó de 3,1 GB a 0,85 GB. |
| **`minigames`** | Arenas y minijuegos (BedWars, SkyWars, duelos, parkour): mapas ya construidos que se reinician tras cada ronda. | `server.properties` `view-distance` | 8 | 8 chunks siguen mostrando una arena entera: un 44% menos de chunks cargados que con 16 en el benchmark (2562 frente a 4543), así que menos memoria y menos datos por jugador. |
|  |  | `pocketmine.yml` `chunk-ticking.tick-radius` | 0 | Las arenas no necesitan que crezcan cultivos ni que caigan hojas, así que el tick aleatorio de bloques se apaga. En un PC rápido limitado a 4 CPU el tick pasó de 7,7 a 4,1 ms y el hilo principal usó 118 MB en vez de 328 MB; parte de eso son datos de luz, porque con radio 0 el servidor nunca calcula la luz de los chunks (los plugins que leen niveles de luz obtienen 0; los jugadores siguen viendo la iluminación normal, que calcula el cliente). |
|  |  | `pocketmine.yml` `settings.async-workers` | máx. 4 | Como máximo 4 workers en segundo plano (las arenas ya construidas no generan terreno). Las máquinas de 6 núcleos o menos ya tienen 4 o menos; en las más grandes cada worker de menos son unos 85 MB. |
| **`survival`** | Supervivencia o creativo de mundo abierto: las granjas crecen, los jugadores exploran y se sigue generando terreno nuevo. | `server.properties` `view-distance` | 10 | 10 chunks siguen dando una vista amplia con un tercio menos de chunks cargados que con 16 en el benchmark (3079 frente a 4543), así que menos memoria y menos datos por jugador. |
|  |  | `pocketmine.yml` `settings.async-workers` | máx. 4 | Como máximo 4 workers en segundo plano: con jugadores explorando a 10 bloques/s se generó el mismo terreno nuevo con 2, 4, 8 o 30 workers (unos 6040 chunks en 45 s). Las máquinas de 6 núcleos o menos ya tienen 4 o menos. |
| **`low-resources`** | VPS pequeño, Raspberry Pi, PC viejo o hosting gratis (1-4 núcleos, 1-2 GB de RAM): cualquier modo de juego, lo más ligero posible sin que dejen de crecer los cultivos. | `server.properties` `view-distance` | 6 | Un 55% menos de chunks cargados que con 16 en el benchmark (2034 frente a 4543): menos memoria y muchos menos datos que enviar por una conexión lenta. |
|  |  | `pocketmine.yml` `chunk-ticking.tick-radius` | 2 | Cultivos y césped siguen creciendo cerca de los jugadores, pero en 158 chunks en vez de 358: junto con view-distance 6 el tick pasó de 7,7 a 5,0 ms en un PC rápido limitado a 4 CPU. |

Con `chunk-ticking.tick-radius: 0` (`lobby`, `minigames`) el servidor tampoco calcula nunca la luz de los chunks: los plugins que leen niveles de luz obtienen 0. Los jugadores siguen viendo la iluminación normal, que calcula el propio cliente.

Los ajustes que un perfil no lista mantienen tu valor o el de Fenix. `survival` deja a propósito el tick aleatorio de bloques por defecto: las granjas tienen que seguir creciendo, así que en una máquina pequeña ahorra memoria pero no hace el tick más rápido.

### Cómo se aplica un perfil, exactamente

La elección es una línea en `server.properties`: `performance-profile=survival` (o arranca con
`--performance-profile=survival`). `/perf profile <nombre>` cambia **solo esa línea** en el disco: vuelve a leer el
archivo y deja el resto de líneas y comentarios como están, y además actualiza la copia en memoria del servidor. Ojo:
como en upstream, los comandos que cambian ajustes del servidor (`/whitelist on`, `/difficulty`, un plugin que llama a
`setConfig*()`) hacen que el servidor escriba esa copia sobre todo el archivo al apagarse, lo que borra lo editado en el
archivo mientras tanto; la elección de perfil se conserva en cualquier caso.

Al arrancar, para cada ajuste del perfil, en este orden:

1. Un valor dado en la línea de comandos (`--view-distance=12`) gana.
2. Un ajuste listado en `performance-profile-keep` en `server.properties` nunca se toca, por ejemplo
   `performance-profile-keep=view-distance,settings.async-workers`.
3. Un valor de tu archivo **distinto del que trae Fenix** gana, y la consola lo dice al arrancar:
   `Se mantienen tus propios valores (cambiados a mano o listados en performance-profile-keep): view-distance=12`.
4. Si no, se usa el valor del perfil. Esto incluye un valor que pusiste a propósito igual al de fábrica: por ejemplo
   `view-distance=16` es el valor por defecto, así que el perfil lo cambia. Usa la regla 2 para conservarlo.
5. `settings.async-workers` es un **tope**: el servidor usa el menor entre el valor del perfil y lo que da `auto` en esta
   máquina (núcleos de CPU − 2; 2 con 1–2 núcleos, 1 con 3 núcleos). Un perfil nunca da a una máquina más workers
   que el valor por defecto.

Los valores se aplican solo en memoria; Fenix nunca los escribe en tus archivos. Un valor de `server.properties` que un
plugin cambia con el servidor encendido se usa tal cual (salvo un cambio exactamente al valor que tenía el archivo al
arrancar, que no se distingue de no cambiar nada). Los perfiles solo pueden cambiar los ajustes listados en el
código (`ProfileKeys`) y dentro de rangos fijos: distancia de visión, tick aleatorio de bloques, envío de chunks y cola
de generación, workers asíncronos y nivel de compresión; nunca nada sobre guardar datos, inicio de sesión, seguridad de
red o límites de memoria. Los perfiles son parte de Fenix, así que una actualización puede traer perfiles mejor
ajustados; se deshace con `/perf profile none` (o borrando la línea) y reiniciando.

**Asistente del primer arranque:** después de las preguntas de siempre, el asistente pregunta con palabras sencillas
para qué es el servidor: 1 mundo abierto (survival), 2 minijuegos o arenas (minigames), 3 lobby o hub (lobby), 4 equipo
pequeño (low-resources), o 0 "no estoy seguro / saltar", que es la opción por defecto y deja todo como está. En una
máquina pequeña (2 núcleos o menos, o 2 GB de memoria o menos cuando se puede leer; dentro de un contenedor cuentan sus límites de CPU y memoria) la respuesta 1 elige `low-resources`
en lugar de `survival`, el mismo consejo que da `/perf check` ahí. La elección se escribe exactamente igual que con
`/perf profile`, y el asistente muestra en dos líneas para qué es el perfil y qué cambia (y qué valores tuyos mantiene).
En inglés y en español.

### Cómo leer `/perf check`

Salida real de `/perf check` en `next` con la carga del benchmark, 300 mobs y 1.200 objetos tirados y sin perfil (los jugadores simulados no son jugadores reales, por eso el informe muestra 0 jugadores):

```
=== Informe de rendimiento (30 s, 600 ticks) ===
TPS 20.0/20 | tick medio 15.5 ms de 50 ms (31% ocupado) | tick más lento 61.2 ms | 2 ticks de más de 50 ms
Veredicto: sano. Al servidor le sobra tiempo en cada tick.
Perfil de rendimiento: ninguno

En qué se va el tiempo de cada tick (ms por tick, parte del tick):
10.7 ms   69%  Entidades (mobs, objetos, proyectiles)
3.06 ms   20%  Tick aleatorio de bloques (cultivos, césped, hojas)
0.96 ms    6%  Cargar chunks del disco
0.25 ms    2%  Plugins (tareas y eventos)
0.13 ms    1%  Recolector de basura de PHP
0.13 ms    1%  Red (paquetes, compresión)
0.13 ms    1%  Recoger resultados asíncronos
0.09 ms    1%  Preparar chunks para los jugadores
0.09 ms    1%  Otro trabajo del servidor

Mundos (la memoria es una estimación según los chunks cargados):
world: 4207 chunks cargados (360 con tick), 1633 entidades (1193 objetos tirados), 0 jugadores, ~84 MB
Memoria: hilo principal 372 MB de 1024 MB de límite; 30 workers asíncronos (cada worker es un hilo aparte con su propia memoria)

Plugins (ms por tick):
0.25 ms  FenixBench v1.0.0

Sugerencias:
- El tick aleatorio de bloques gasta 3.06 ms por tick. Baja chunk-ticking.tick-radius en pocketmine.yml (ahora 3) o chunk-ticking.blocks-per-subchunk-per-tick (ahora 3); en lobbies y minijuegos usa el perfil "lobby" o "minigames", que lo apagan.
- Las entidades gastan 10.7 ms por tick y 1193 de ellas son objetos tirados en el mundo "world" (cada objeto cuesta unos 0,002 ms por tick). Límpialos con un plugin de clear-lag o busca la granja o máquina que los genera.
Informe completo guardado en timings/performance_2026-11-28_19.15.09.txt
```

- **TPS / tick medio**: un servidor de Minecraft trabaja 20 veces por segundo, así que cada "tick" tiene 50 ms. El
  informe muestra cuánto de esos 50 ms se usa. Por debajo del 60% va holgado.
- **En qué se va el tiempo**: los timings integrados, agrupados en pocas categorías sencillas que suman el tick completo.
- **Mundos**: chunks cargados, entidades (los objetos tirados aparte) y jugadores por mundo. La memoria por mundo es una
  estimación: chunks cargados × 0,02 MB, la memoria del hilo principal por chunk medida en el benchmark.
- **Plugins**: tiempo gastado en las tareas y eventos de cada plugin.
- **Sugerencias**: cada una nombra el ajuste o perfil exacto que cambiar. Si nada destaca, lo dice. La revisión no puede
  saber para qué es tu servidor, así que para elegir perfil muestra las opciones en vez de adivinar.

Coste y timings: no se ejecuta nada si no hay ninguna revisión en marcha. Durante la revisión se encienden los timings
integrados y se apagan al final; si ya estaban encendidos, siguen así y solo se cuentan los segundos medidos (las
categorías solo muestran un pico si fue mayor que cualquier otro anterior; la línea "tick más lento" se mide siempre). Si alguien
apaga los timings durante la revisión, se cancela; si alguien los reinicia, el informe lo indica y cubre desde el
reinicio. (Si escribes `/timings on` durante una revisión, los timings ya están encendidos, así que la revisión los
apaga igualmente al final: vuelve a escribirlo después.)

### Timings

`/timings on`, `/timings report` y `/timings paste` funcionan como en upstream. Comprobado el 2026-11-28:

| `timings.host` | Qué pasa |
|---|---|
| `timings.axolotl-pm.org` (por defecto) | **Funciona.** Un informe real subido como privado devolvió un id y un token de acceso, y la página del visor lo mostró. |
| `timings.pmmp.io` (antiguo valor por defecto, sigue en el `pocketmine.yml` de servidores creados con PocketMine-MP o Fenix 5.45-5.48) | **Caído**: el proyecto PocketMine-MP está archivado y el host solo responde `301`. No se sube nada a otro sitio sin que lo elijas: el informe se guarda en la carpeta `timings` y la consola explica cómo poner `timings.host` (en `timings.axolotl-pm.org`, o vacío para guardar los informes en local). |
| vacío (`host: ""` o `host:` sin nada detrás) | **Subidas desactivadas**: `/timings paste` guarda el informe en la carpeta `timings`, como `/timings report`. |

`/perf check` da un resumen legible sin subir nada. Alojamiento: no hace falta hacer nada ahora. Si el visor por defecto
desaparece, el visor (`pmmp/aikar-timings`, MIT, PHP simple) se puede alojar uno mismo; entonces añade el host viejo a
`TimingsHost::RETIRED_HOSTS` y apunta `DEFAULT_HOST` y `timings.host` al nuevo.

### Benchmark

**Dónde.** Rama `next` (PocketMine 5.51.2-dev, Bedrock 26.60) ejecutada desde el código fuente con el PHP 8.4.28 de
axolotl-pm (`ext-webrtc`, NetherNet activo), en un PC Ryzen 9 9950X (16 núcleos / 32 hilos, 32 GB, Windows 11)
compartido con otros trabajos. Los perfiles también se midieron en este PC **limitado a 4 (o 2) CPU** por afinidad
de CPU, y `settings.async-workers` con lo que da `auto` ahí (2), que es también lo que da el
tope de workers de los perfiles. PocketMine lee el número real de núcleos, así que esa parte no se puede simular; la
memoria es la del propio servidor, no un límite.

**Carga.** `tools/fenix-bench/FenixBench.php` simula jugadores sin cliente de Minecraft: cada uno tiene un cargador y un
ticker de chunks como un `Player` real, pide chunks a `chunk-sending.per-tick` en el mismo orden, envía cada chunk por
el `ChunkCache` real (serialización y compresión en los workers asíncronos) y camina a 4,3 bloques/s. Carga por
defecto: 10 jugadores alrededor del spawn, el cliente pide 16 chunks, 60 mobs que se mueven cada medio segundo, 300
objetos tirados. Mundo fijo (semilla `20261128`, 10.882 chunks), copiado de nuevo en cada ejecución; 20 s de
calentamiento y 45 s medidos. Las tablas muestran la mediana con el mínimo y el máximo de las ejecuciones. La CPU es el
proceso entero (100% = un núcleo); RSS es la memoria del proceso; "main MB used" es la memoria PHP del hilo principal
realmente en uso.

**Límites.** No hay cliente real, así que el envío por red (ancho de banda, codificación de paquetes por jugador,
cifrado, `network.async-compression`) no se ejercita. El tiempo de tick varía alrededor de ±15% entre ejecuciones
idénticas en este PC compartido (con 32 hilos y con 4 CPU; con 2 CPU hasta 4 veces): diferencias menores son ruido. Un
PC rápido limitado a pocas CPU no es lo mismo que una máquina pequeña lenta: cada CPU es mucho más rápida que en un VPS
barato. La memoria y los recuentos de chunks son estables. Las
ejecuciones de máquina pequeña van intercaladas (cada variante una vez, luego otra...); las de 32 hilos iban agrupadas
por variante.

Las tablas se dejan con los nombres en inglés de las variantes (son los nombres de los ajustes).

#### Los perfiles en un PC rápido limitado a 4 CPU (3 ejecuciones cada uno, intercaladas, timings activos)

| Variant | Runs | ms/tick median (min–max) | vs no-profile | p95 ms | worst ms | CPU % | RSS MB (min–max) | vs no-profile | main MB used | loaded chunks | ticking chunks |
|---|---|---|---|---|---|---|---|---|---|---|---|
| `no-profile` | 3 | 7.74 (7.48–8.90) | - | 14.5 | 59 | 24 | 678 (675–687) | - | 328 | 4543 | 358 |
| `profile=lobby` | 3 | 3.58 (3.24–3.66) | -54% | 8.8 | 35 | 9 | 386 (385–386) | -43% | 84 | 2034 | 0 |
| `profile=minigames` | 3 | 3.43 (3.11–3.97) | -56% | 9.3 | 40 | 8 | 400 (398–401) | -41% | 92 | 2562 | 0 |
| `profile=survival` | 3 | 7.72 (6.30–8.12) | +0% | 14.7 | 50 | 20 | 644 (644–645) | -5% | 308 | 3079 | 358 |
| `profile=low-resources` | 3 | 4.99 (4.41–5.73) | -36% | 10.9 | 42 | 14 | 559 (558–559) | -18% | 237 | 2034 | 158 |
| `tick-radius=0` | 3 | 4.13 (3.29–6.68) | -47% | 10.2 | 46 | 10 | 446 (446–447) | -34% | 118 | 4543 | 0 |

#### Los perfiles en un PC rápido limitado a 2 CPU (3 ejecuciones cada uno, intercaladas, timings activos)

| Variant | Runs | ms/tick median (min–max) | vs no-profile | p95 ms | worst ms | CPU % | RSS MB (min–max) | vs no-profile | main MB used | loaded chunks | ticking chunks |
|---|---|---|---|---|---|---|---|---|---|---|---|
| `no-profile` | 3 | 13.17 (8.73–36.62) | - | 31.3 | 113 | 27 | 687 (678–688) | - | 328 | 4543 | 358 |
| `profile=lobby` | 3 | 3.54 (3.36–3.89) | - | 9.4 | 34 | 8 | 386 (385–387) | -44% | 84 | 2034 | 0 |
| `profile=minigames` | 3 | 3.76 (3.51–19.74) | - | 10.4 | 67 | 8 | 399 (399–399) | -42% | 92 | 2562 | 0 |
| `profile=survival` | 3 | 15.20 (8.79–15.70) | - | 34.6 | 144 | 29 | 646 (644–647) | -6% | 307 | 3079 | 358 |
| `profile=low-resources` | 3 | 8.72 (7.41–9.48) | - | 22.7 | 77 | 20 | 558 (558–560) | -19% | 237 | 2034 | 158 |
| `tick-radius=0` | 3 | 5.40 (5.06–7.50) | - | 13.6 | 72 | 8 | 446 (445–449) | -35% | 118 | 4543 | 0 |

Con 2 CPU los tiempos de tick de ejecuciones idénticas variaron hasta 4 veces (`no-profile`: de 8,7 a 36,6 ms), así que aquí no se dan porcentajes de tick; las columnas de memoria son tan estables como con 4 CPU.

#### Un ajuste cada vez (32 hilos, `auto` = 30 workers, 3 ejecuciones cada uno)

| Variant | Runs | ms/tick median (min–max) | vs defaults | p95 ms | worst ms | CPU % | RSS MB (min–max) | vs defaults | main MB used | loaded chunks | ticking chunks |
|---|---|---|---|---|---|---|---|---|---|---|---|
| `defaults` | 3 | 7.00 (6.65–7.78) | - | 13.5 | 69 | 20 | 3115 (3111–3115) | - | - | 4543 | 358 |
| `view-distance=6` | 3 | 6.14 (6.06–6.62) | -12% | 11.9 | 38 | 21 | 3032 (3031–3033) | -3% | - | 2034 | 358 |
| `view-distance=8` | 3 | 6.93 (6.85–7.08) | -1% | 13.9 | 41 | 25 | 3061 (3060–3062) | -2% | - | 2562 | 358 |
| `view-distance=10` | 2 | 6.24 (5.92–6.57) | -11% | 11.5 | 41 | 20 | 3075 (3068–3083) | -1% | - | 3079 | 358 |
| `view-distance=12` | 3 | 6.16 (6.02–6.21) | -12% | 12.3 | 35 | 22 | 3090 (3090–3090) | -1% | - | 3559 | 358 |
| `tick-radius=0` | 3 | 2.86 (2.83–3.09) | -59% | 8.0 | 41 | 8 | 2872 (2871–2874) | -8% | - | 4543 | 0 |
| `tick-radius=2` | 3 | 4.60 (4.56–4.64) | -34% | 10.3 | 37 | 15 | 3066 (3065–3067) | -2% | - | 4543 | 158 |
| `tick-radius=6` | 3 | 14.71 (13.79–16.77) | +110% | 24.8 | 81 | 43 | 3214 (3213–3226) | +3% | - | 4543 | 1317 |
| `blocks-per-subchunk=1` | 3 | 5.22 (5.17–5.73) | -25% | 10.8 | 43 | 17 | 3114 (3112–3124) | +0% | - | 4543 | 358 |
| `blocks-per-subchunk=10` | 3 | 10.00 (9.80–11.01) | +43% | 17.1 | 57 | 27 | 3113 (3112–3113) | +0% | - | 4543 | 358 |
| `disable-ticking=grass,leaves` | 3 | 6.38 (5.72–6.41) | -9% | 12.9 | 44 | 17 | 3113 (3112–3114) | +0% | - | 4543 | 358 |
| `per-tick=4` | 3 | 7.07 (6.78–7.53) | +1% | 11.8 | 53 | 19 | 3111 (3110–3116) | +0% | - | 4531 | 358 |
| `per-tick=16` | 3 | 7.57 (7.51–7.83) | +8% | 17.4 | 62 | 27 | 3120 (3092–3124) | +0% | - | 4543 | 358 |
| `compression-level=1` | 3 | 6.83 (6.79–6.84) | -2% | 12.9 | 48 | 23 | 3116 (3115–3117) | +0% | - | 4543 | 358 |
| `compression-level=6` | 2 | 6.21 (6.09–6.32) | -11% | 11.2 | 48 | 21 | 3107 (3106–3108) | +0% | - | 4543 | 358 |
| `compression-level=7` | 3 | 6.55 (6.52–7.59) | -6% | 11.7 | 48 | 21 | 3120 (3118–3120) | +0% | - | 4543 | 358 |
| `async-compression=false` | 2 | 6.23 (6.13–6.34) | -11% | 11.6 | 51 | 25 | 3106 (3106–3107) | +0% | - | 4543 | 358 |
| `async-workers=2` | 3 | 6.38 (6.19–6.97) | -9% | 11.6 | 45 | 21 | 680 (679–680) | -78% | - | 4543 | 358 |
| `async-workers=4` | 3 | 6.59 (6.32–6.61) | -6% | 11.5 | 49 | 19 | 855 (854–856) | -73% | - | 4543 | 358 |
| `async-workers=8` | 3 | 6.70 (6.43–6.86) | -4% | 12.0 | 55 | 21 | 1203 (1203–1204) | -61% | - | 4543 | 358 |
| `autosave-every-30s` | 3 | 6.73 (6.45–6.78) | -4% | 12.0 | 102 | 20 | 3117 (3116–3118) | +0% | - | 4543 | 358 |
| `auto-save=off` | 3 | 6.45 (6.42–6.63) | -8% | 11.8 | 48 | 22 | 3119 (3118–3120) | +0% | - | 4543 | 358 |
| `gc-period=1200` | 3 | 6.76 (6.47–7.08) | -3% | 12.1 | 190 | 28 | 2980 (2979–2981) | -4% | - | 4543 | 358 |
| `no-entities` | 3 | 4.91 (4.68–5.68) | -30% | 10.2 | 41 | 19 | 3115 (3115–3116) | +0% | - | 4543 | 358 |
| `mobs=300` | 3 | 12.06 (11.73–12.70) | +72% | 19.4 | 58 | 34 | 3115 (3015–3123) | +0% | - | 4543 | 358 |
| `items=2000` | 3 | 10.60 (10.56–11.34) | +51% | 17.7 | 82 | 31 | 3122 (3122–3123) | +0% | - | 4543 | 358 |
| `protocols=3` | 3 | 7.12 (7.03–7.81) | +2% | 13.9 | 72 | 26 | 3525 (3522–3530) | +13% | - | 4543 | 358 |
| `players-standing` | 3 | 6.44 (6.28–6.76) | -8% | 8.1 | 33 | 13 | 2898 (2896–2900) | -7% | - | 2179 | 343 |

#### Terreno nuevo (32 hilos; jugadores a 10 bloques/s en un mundo vacío con la misma semilla, 2 ejecuciones cada uno)

| Variant | Runs | ms/tick median (min–max) | vs gen-defaults | p95 ms | worst ms | CPU % | RSS MB (min–max) | vs gen-defaults | main MB used | loaded chunks | ticking chunks |
|---|---|---|---|---|---|---|---|---|---|---|---|
| `gen-defaults` | 2 | 11.06 (10.28–11.85) | - | 23.1 | 86 | 143 | 3291 (2989–3594) | - | - | 9109 | 356 |
| `gen-population-queue=8` | 2 | 9.98 (9.75–10.22) | -10% | 19.5 | 81 | 149 | 3580 (3548–3612) | +9% | - | 9109 | 356 |
| `gen-population-queue=128` | 2 | 9.54 (9.33–9.74) | -14% | 18.9 | 78 | 140 | 3623 (3623–3624) | +10% | - | 9115 | 356 |
| `gen-async-workers=2` | 2 | 9.41 (9.39–9.42) | -15% | 13.9 | 85 | 122 | 1123 (1123–1123) | -66% | - | 9086 | 344 |
| `gen-async-workers=4` | 2 | 9.24 (9.23–9.25) | -16% | 16.8 | 72 | 122 | 1304 (1303–1305) | -60% | - | 9105 | 355 |
| `gen-async-workers=8` | 2 | 9.15 (9.14–9.15) | -17% | 17.5 | 79 | 122 | 1666 (1666–1666) | -49% | - | 9113 | 356 |
| `gen-view-distance=8` | 2 | 8.62 (8.59–8.65) | -22% | 17.3 | 55 | 108 | 3442 (3442–3443) | +5% | - | 5617 | 356 |

#### Compresión de datos reales de chunks (`network.compression-level`)

300 loaded chunks of the benchmark world, serialised as full `LevelChunk` payloads for protocol 2225 (26.60) and
compressed with `libdeflate`, as `ZlibCompressor` does / 300 chunks del mundo del benchmark, serializados como
`LevelChunk` completos para el protocolo 2225 (26.60) y comprimidos con `libdeflate`, igual que `ZlibCompressor`:

| compression-level | ms per chunk / ms por chunk | bytes per chunk / bytes por chunk | size vs uncompressed / tamaño frente a sin comprimir |
|---|---|---|---|
| (none / ninguno) | 0 | 10,823 | 100% |
| 1 | 0.017 | 1,102 | 10.2% |
| 4 (Fenix `next`) | 0.025 | 999 | 9.2% |
| 6 (upstream) | 0.035 | 926 | 8.6% |
| 7 | 0.048 | 912 | 8.4% |
| 9 | 0.126 | 902 | 8.3% |

#### Moverse rápido sobre terreno nuevo: el cierre por memoria y el guardián de memoria de chunks

**Qué se caía.** Con suficientes jugadores moviéndose rápido sobre terreno que nunca se había generado, el hilo
principal se quedaba sin memoria (`memory.main-hard-limit`, 1024 MB por defecto: "Allowed memory size of 1073741824
bytes exhausted", con la última reserva casi siempre en `PopulationTask`). Una versión anterior de esta página culpaba
a la generación pendiente; era un error. Las peticiones de población pendientes no pasaron de 25 y la generación iba al
día. La causa es la descarga: upstream descarga un chunk solo **30 segundos después de que el último jugador lo dejó**
(`World::unloadChunks()`), así que cada jugador rápido arrastra una estela de chunks que nadie usa (velocidad × ancho de
visión × 30 s, unos 2.000 chunks a 40 bloques/s con distancia 16) además de su propia zona de visión (unos 800 chunks),
a unos 0,05-0,06 MB cada uno. La gestión de memoria baja de upstream no ayuda: `MemoryManager` solo pone más descargas
en cola, que esperan los mismos 30 s, y `memory.main-limit` viene desactivado. Ni el número de workers, ni el tamaño de
la cola de población, ni la distancia de visión lo evitan. El mismo código está en NetherGames y en Axolotl-PM
`stable`: es un fallo de upstream, no de Fenix.

Medido una vez por segundo (10 jugadores a 40 bloques/s, sin guardián):

| segundo | memoria del hilo principal | chunks cargados | con cargador | esperando < 30 s para descargarse | peticiones de población |
|---|---|---|---|---|---|
| 2 | 158 MB | 799 | 478 | 325 | 21 |
| 11 | 558 MB | 7.167 | 6.051 | 1.114 | 9 |
| 20 | 964 MB | 14.165 | 8.417 | 5.741 | 5 |

**A qué velocidad se mueven de verdad los jugadores** (valores de Java Edition, Bedrock es parecido; bloques por
segundo): andar 4,3, correr 5,6, correr saltando 7,1, vagoneta 8, caballo hasta 14,6, vuelo en creativo 11 (corriendo
unos 22), planear con élitros unos 30, élitros con cohetes unos 33,5, barca sobre hielo compacto unos 40, barca sobre
hielo azul unos 73. El servidor solo rechaza movimientos de más de 15 bloques en un paquete, así que ninguno de estos se
frena.

**Umbral sin el guardián.** Jugadores simulados volando en direcciones distintas sobre un mundo vacío, distancia de
visión 16, el resto por defecto, 3 minutos; la memoria es la que PHP tenía reservada al final. Aquí los jugadores se
movían por tick; estos servidores estuvieron cerca de 20 TPS hasta caerse o terminar (5 jugadores a 30 bloques/s:
19,5 TPS), así que las velocidades son casi las reales:

| jugadores \ bloques/s | 10 | 20 | 30 | 40 |
|---|---|---|---|---|
| 1 | bien, 182 MB | bien, 216 MB | bien, 254 MB | bien, 288 MB |
| 2 | bien, 256 MB | bien, 330 MB | bien, 406 MB | bien, 476 MB |
| 5 | bien, 522 MB | bien, 704 MB | bien, 890 MB, 19,5 TPS | **se cae a los 44 s** |
| 10 | bien, 916 MB (89%) | **se cae a los 42 s** | **se cae a los 28 s** | **se cae a los 21 s** |

Andar, montar y volar normal no son un problema. Hace falta que varios jugadores vayan a la vez a velocidad de élitros
con cohetes o de barca sobre hielo, lejos unos de otros, por terreno nunca generado, algo realista en un servidor de
supervivencia de mundo abierto.

**La solución: el guardián de memoria de chunks** (`src/fenix/world/ChunkMemoryGuard.php`, activado por defecto).
Cuando la memoria que el hilo principal usa de verdad llega a `start-percent` (55%) de `memory.main-hard-limit`, los
chunks que no retiene ningún jugador, plugin ni otro cargador de chunks se descargan tras una **espera que se acorta con
la presión** en vez de 30 segundos: 10 s mientras la memoria está en `start-percent`, bajando en línea recta hasta 1 s
cuando la memoria que PHP tiene *reservada* llega al 80% del límite (el límite se aplica a la memoria reservada, que
tras mucho trasiego de chunks es hasta un 40% más que la usada). Los más antiguos primero y por turnos entre mundos,
hasta volver por debajo de `stop-percent` (50%). En cada tick hace como mucho 96 descargas (como upstream) dentro de un
límite de tiempo que crece con la presión: 5 ms al 55%, 50 ms desde el 70%, y 150 ms en cuanto la memoria reservada
llega al 80%. Ahí los ticks largos son a propósito: las peticiones de chunks y la generación van por tick, así que el
servidor va más lento. Los chunks se guardan como siempre y se lanza `ChunkUnloadEvent`; si un plugin cancela la
descarga de un chunk, lo deja en paz 30 s. Nunca toca: chunks con un cargador (jugadores, generación en curso, plugins
que registraron uno), chunks del spawn, chunks bloqueados y chunks con bloques sin guardar en un mundo con el
autoguardado desactivado. Sin límite de memoria (`main-hard-limit: 0`) no hace nada; si no puede leer el límite, lo
dice una vez en el registro.

```yaml
memory:
  chunk-memory-guard:
    enabled: true        # false: lo mismo que upstream (también --memory.chunk-memory-guard.enabled=false)
    start-percent: 55    # 10-95
    stop-percent: 50     # de 5 a start-percent menos 1
```

Los servidores creados antes de la 5.50 no tienen estas líneas en su `pocketmine.yml`; se usan los valores por
defecto. El registro lo dice una vez por episodio, como aviso, la primera vez que descarga chunks antes de tiempo
después de que la memoria estuviera bien al menos 10 minutos (la memoria que sube y baja alrededor de los umbrales
cuenta como un solo episodio), y después como mucho una vez por hora, como nota, mientras dure y solo si descargó
chunks desde entonces. El texto dice que el uso de memoria está alto y cómo subir `main-hard-limit`, ajustar los
umbrales o desactivar el guardián.

**Para quien desarrolla plugins.** Un chunk que un plugin lee o modifica durante varios ticks (copiar o recorrer una
zona, instantáneas de arenas, tareas tipo world-edit) debe retenerse con un `ChunkLoader`
(`World::registerChunkLoader()`) o con `World::lockChunk()` mientras el plugin trabaja en él. Esa ya era la regla en
upstream: un chunk descargado se lee como aire en `World::getBlockAt()` y `getChunk()` devuelve `null`. Los 30 segundos
de upstream solían tapar la falta de un cargador; con presión de memoria el guardián da de 10 s a 1 s, así que la falta
de un cargador se nota como agujeros.

**Resultados a velocidad real** (segunda revisión, 2026-12-13). La primera versión de esta página medía la velocidad en
bloques por *tick*, así que los jugadores simulados frenaban con el servidor: las ejecuciones con guardián de
"10 jugadores, 40 bloques/s" iban de verdad a 15-16 bloques/s porque el servidor iba a 8 TPS. Ahora el benchmark mueve
a los jugadores según el tiempo real (`--movement=wall`, por defecto; `--movement=tick` conserva el modo antiguo) e
indica la velocidad conseguida. Una ejecución por caso, en un Ryzen 9 9950X que **no estaba libre** (suites de pruebas
de otros proyectos, y las ejecuciones con y sin guardián de un caso a la vez). Si aguanta, cuándo se cae y la memoria
máxima son lo que muestran las ejecuciones; los tiempos de tick son solo orientativos.

| caso (velocidad conseguida) | sin el guardián | con el guardián (esta versión) |
|---|---|---|
| 10 jugadores, **40 bloques/s**, 3 min | **se cae a los 21 s** (pico de 996 MB reservados / 862 MB en uso) | **se cae a los 97 s** (pico de 1012 / 822 MB). Unos 7 TPS desde los 22 s, cuando la memoria reservada llegó al 80%; un 46% del hilo principal descargando; 46.208 descargas antes de tiempo |
| 10 jugadores, 40 bloques/s, 3 min, guardián anterior (espera siempre de 1-2 s) | | **se cae a los 47 s** (pico de 1004 / 789 MB) |
| 5 jugadores, **33,5 bloques/s**, 5 min | bien, pico de **958 MB reservados (94%)** / 765 MB en uso, 17,5 TPS, tick medio / p95 40,5 / 83 ms, un tick de 36,4 s (autoguardado en el tick 6000) | bien, pico de **824 MB (80%)** / 648 MB, 16,9 TPS, media / p95 42,5 / 136 ms, peor 727 ms (la ejecución acabó antes del tick 6000, sin autoguardado), 101.668 descargas antes de tiempo, un tercio del hilo principal descargando |

Así que, a velocidad real: el guardián **no** evita que 10 jugadores a 40 bloques/s tiren el servidor; retrasa la
caída (97 s en vez de 21 s, una ejecución cada uno), y mientras tanto el servidor va a unos 7 TPS. Con 5 jugadores a
33,5 bloques/s el servidor aguanta en los dos casos; el guardián lo deja en el 80% del límite en vez del 94%, a cambio
de un p95 de tick peor.

Ejecuciones anteriores, movimiento por tick (velocidad conseguida = nominal × TPS / 20), primera versión del guardián
(espera de 1-2 s):

| caso | velocidad conseguida | sin el guardián | con el guardián | TPS | pico reservado / máximo en uso | chunks descargados antes de tiempo |
|---|---|---|---|---|---|---|
| 1 jugador, 40 bloques/s, 3 min | 40 | bien, 288 MB | bien, el guardián no llega a activarse | 20 | 290 / 212 MB | 0 |
| 2 jugadores, 40 bloques/s, 3 min | 40 | bien, 476 MB | bien, el guardián no llega a activarse | 20 | 476 / 369 MB | 0 |
| 10 jugadores, 20 bloques/s, 3 min | ~20 sin, 17,9 con | se cae a los 42 s | **bien** | 17,85 | 824 / 644 MB | 64.738 |
| 10 jugadores, 40 bloques/s, 3 min | ~40 sin, **15,3** con | se cae a los 21 s | bien | 7,63 | 840 / 657 MB | 149.925 |
| 10 jugadores, 40 bloques/s, 5 min | ~40 sin, **16,3** con | se cae a los 21 s | bien | 8,13 | 868 / 650 MB | 255.147 |
| 5 jugadores, 34 bloques/s, 5 min | 22,2 sin, 31,0 con | bien, 13,3 TPS, 948 MB (93%) | bien | 18,49 | 800 / 623 MB | 96.023 |

Las filas de 40 bloques/s con guardián aguantaron solo porque los jugadores habían frenado a 15-16 bloques/s; no
demuestran nada a 40. La fila de 10 jugadores a 20 bloques/s (17,9 conseguidos con el guardián) es el caso en el que el
guardián convirtió una caída en un servidor que aguanta; no se repitió con la curva de espera actual. Esa versión
anterior también **se cayó** con 10 jugadores a 40 bloques/s (por tick) a los 86 s con un tope de 50 ms y sin el nivel
del 80%: PHP tenía reservados 1022 MB y solo usaba 737 MB. Por eso existe el nivel del 80%.

**Un servidor que se queda por encima del umbral para siempre** (muchos plugins o mundos, de modo que más del 55% del
límite se usa fuera de los chunks): el guardián se queda activo. Con la espera graduada, cerca de `start-percent` un
chunk espera unos 10 s en vez de 30, así que el coste extra es pequeño; la medición de abajo se hizo con la primera
versión (espera de 1-2 s) y `start-percent: 10` (siempre activo), 10 jugadores andando adelante y atrás (dan la vuelta
cada 5 s) en el mundo fijo, 45 s, 2 ejecuciones cada uno, así que es el peor caso:

| guardián | ms medios por tick (2 ejecuciones) | p95 ms | peor ms | chunks cargados al final | chunks vueltos a cargar del disco en 45 s | descargas antes de tiempo | tiempo del guardián (descargar + buscar) |
|---|---|---|---|---|---|---|---|
| desactivado | 11,3 / 10,8 | 23,1 / 19,8 | 96 / 47 | 2.287 | 0 | 0 | 0 |
| siempre activo | 15,5 / 8,3 | 32,5 / 15,1 | 213 / 58 | 2.213 | 780 | 1.006 | 45 + 184 ms / 35 + 137 ms |

Los tiempos de tick de las dos ejecuciones van en direcciones opuestas, así que están dentro del ruido; los recuentos
son exactos. El coste está acotado por lo rápido que los jugadores salen de los chunks y vuelven a ellos. Quien prefiera
el comportamiento de upstream pone `enabled: false`; quien tenga plugins que de verdad usan más memoria puede subir
`start-percent` y `stop-percent` o `main-hard-limit`.

**El tick larguísimo del tick 6000 es el autoguardado, no el guardián.** Sin el guardián, 5 jugadores a 33,5 bloques/s
tuvieron un tick de 36,4 s en la ejecución de arriba (40,7 s en la ejecución anterior por tick): era el tick 6000
(`ticks-per.autosave`), con unos 16.000 chunks recién generados cargados. El autoguardado de upstream escribe todos los
chunks cargados en un solo tick. Con el guardián (por tick, ejecución anterior) el mismo momento duró 24,6 s con 13.696
chunks cargados, y los contadores del guardián no se movieron durante ese tick. Un autoguardado largo con miles de
chunks recién generados cargados es comportamiento de upstream, merece su propio issue.

Lo que no arregla: la zona de visión en sí sigue costando memoria (jugadores × distancia de visión²), y guardar un chunk
recién generado cuesta alrededor de 1 ms en el hilo principal, así que cuando los jugadores generan terreno más rápido de
lo que el servidor puede guardarlo (10 jugadores a 40 bloques/s reales en esta máquina) el guardián solo retrasa la
caída. Para mundos abiertos con viajes rápidos lo que más ayuda sigue siendo pre-generar el mapa, un borde de mundo o
`/perf profile survival` (distancia de visión 10). Los jugadores simulados nunca frenan como un cliente real con una
conexión real; no se probó con clientes reales.

Benchmarks: `php tools/fenix-bench/run.php --work=<carpeta nueva> --suite=oom-wall --repeat=1` ejecuta los cuatro casos
a velocidad real de arriba (con y sin guardián). `--suite=oom-long` es la comprobación de regresión anterior, fijada al
movimiento por tick (dos ejecuciones de 5 minutos; sale con código 2 si una se cae o la memoria reservada pasa de 920 MB
con 10 jugadores u 880 MB con 5; los límites son de la primera versión del guardián y no se volvieron a medir).
`--suite=oom-before` ejecuta esos casos con el guardián desactivado y `--suite=oom-steady` la comparación con el
guardián siempre activo.

#### Comprobación sobre la base final (32 hilos, 2 ejecuciones cada uno)

| Variant | Runs | ms/tick median (min–max) | vs defaults | p95 ms | worst ms | CPU % | RSS MB (min–max) | vs defaults | main MB used | loaded chunks | ticking chunks |
|---|---|---|---|---|---|---|---|---|---|---|---|
| `defaults` | 2 | 6.09 (5.98–6.20) | - | 11.1 | 51 | 22 | 3112 (3108–3117) | - | - | 4543 | 358 |
| `tick-radius=0` | 2 | 2.68 (2.67–2.69) | -56% | 7.1 | 37 | 6 | 2869 (2868–2869) | -8% | - | 4543 | 0 |
| `async-workers=4` | 2 | 5.81 (5.78–5.84) | -5% | 10.7 | 43 | 17 | 850 (849–851) | -73% | - | 4543 | 358 |
| `profile=lobby` | 2 | 2.85 (2.84–2.86) | -53% | 7.2 | 46 | 7 | 559 (558–561) | -82% | - | 2034 | 0 |
| `profile=survival` | 2 | 6.28 (6.26–6.30) | +3% | 11.0 | 41 | 20 | 1164 (1163–1164) | -63% | - | 3079 | 358 |

#### Qué importó y qué no

- **El tick aleatorio de bloques es el mayor coste.** `chunk-ticking.tick-radius` de 3 a 0: de 7,7 a 4,1 ms por tick
  con 4 CPU (de 7,0 a 2,9 ms con 32 hilos), y el hilo principal usó 118 MB en vez de 328 MB (comprobado con la
  memoria realmente en uso, no solo la que PHP reserva); parte de eso son datos de luz, que con radio 0 el servidor nunca
  calcula. De 3 a 2: −34%; de 3 a 6: más del doble.
  `blocks-per-subchunk-per-tick` en 1: −25%; en 10: +43%. Apagarlo solo para césped y hojas (`disable-block-ticking`)
  movió menos que el ruido (−9%).
- **Los workers asíncronos cuestan memoria, no velocidad, y solo en máquinas grandes.** Unos 85 MB por worker que ha
  trabajado: con 32 hilos `auto` son 30 workers y 3,1 GB, con 4 workers 0,85 GB, sin ticks más lentos; la generación a
  10 bloques/s fue igual con 2, 4, 8 o 30 workers. Con 1–4 núcleos `auto` da 1 o 2, así que un tope de 4 no cambia nada ahí.
  Un servidor vacío usa 153 MB porque los workers solo arrancan cuando hacen falta.
- **Entidades:** ≈0,02 ms por mob en movimiento y ≈0,002 ms por objeto tirado en cada tick. Ningún ajuste existente las
  limita.
- **La distancia de visión cambia la memoria y los datos enviados, no el tick aquí.** De 16 a 6 se cargaron un 55%
  menos de chunks y se generó un 30% menos de terreno nuevo; la memoria del hilo principal bajó ≈0,02 MB por chunk. El
  tick medio no se movió más allá del ruido. La ganancia real (ancho de banda, carga del cliente) necesita clientes
  reales para medirse.
- **Tres versiones de cliente a la vez:** +410 MB y +6% de CPU (cada chunk se codifica una vez por protocolo), mismo
  tiempo de tick.
- **Dentro del ruido:** `chunk-sending.per-tick` 4/8 (con 16 el tick del percentil 95 subió de 13,5 a 17,4 ms),
  `network.compression-level` 1/6/7 para el tiempo de tick, `auto-save` activado/desactivado, `ticks-per.autosave`,
  `memory.garbage-collection.period`, `chunk-generation.population-queue-size` 8/32/128. Guardar cada 30 s o recolectar
  basura cada minuto solo alargó el peor tick (102 y 190 ms).
- **Qué hacen los perfiles con 4 CPU:** `lobby` y `minigames` reducen el tick más o menos a la mitad y la
  memoria alrededor de un 40%; `low-resources` −36% de tick y −18% de memoria sin que dejen de crecer los cultivos;
  `survival` mantiene las granjas creciendo, así que su tick no cambia y solo ahorra la memoria de la distancia de visión
  menor.

#### Valores por defecto de upstream en revisión ("Operational defaults for small self-hosted servers")

| Cambio en `next` | Medido | Veredicto |
|---|---|---|
| `network.compression-level` 6 → 4 | Chunks reales: el nivel 4 cuesta 0,025 ms y deja 999 bytes por chunk, el nivel 6 0,035 ms y 926 bytes. Los 0,01 ms de más corren en un worker asíncrono; a 160 chunks/s son 1,6 ms de worker por segundo. Sin efecto en el tiempo de tick (1/6/7 dentro del ruido). | **No compensa la diferencia con upstream.** El nivel 6 envía un 7% menos de datos por un coste que nadie notará; volver al 6 de upstream quita una diferencia. El comentario antiguo ("95% de la compresión con el 60% de la CPU") es más o menos cierto (93% / 71%), pero el coste absoluto es mínimo. |
| `network.async-compression` false → true | No se puede medir aquí: solo afecta a paquetes enviados a sesiones de red reales, y el benchmark no tiene (los chunks siempre se comprimen en los workers). `async-compression=false` quedó dentro del ruido, como era de esperar. | **Sin pruebas en ningún sentido.** Que quede fuera salvo que alguien lo mida con clientes reales. |
| `chunk-sending.per-tick` 4 → 8 | Sin cambio en el tick medio (7,07 frente a 7,00 ms); percentil 95 de 11,8 frente a 13,5 ms, dentro del ruido; con 16 subió a 17,4 ms. La ventaja (el doble de chunks por segundo al entrar un jugador) necesita clientes reales para medirse. | **Sin coste medido, ventaja sin medir.** Inofensivo; mantenerlo solo si se valora que el mundo cargue antes al entrar. |
| Reutilización de buffers en `NetworkSession` / `StandardPacketBroadcaster` | No se ejercita: la codificación de paquetes por jugador necesita sesiones reales. | **Sin pruebas.** Queda fuera. |
| Nivel de log de `GarbageCollectorManager` | Solo cambia el log; el GC es el mismo. `gc-period=1200` mostró pausas de GC de hasta 190 ms, así que ver los GC lentos en el log es útil, pero no es un cambio de rendimiento. | **No es un cambio de rendimiento.** Decide el dueño. |

#### Ajustes nuevos

Se añadió un ajuste, para un cierre por memoria y no por velocidad: `memory.chunk-memory-guard` (ver "Moverse rápido
sobre terreno nuevo" más arriba). Dos costes reales no tienen arreglo completo con un perfil:

1. **`settings.async-workers: auto` en máquinas grandes.** "Hilos de CPU − 2" da a un PC de 32 hilos 30 workers y
   ~3,1 GB en cuanto todos han trabajado, sin ganancia medida frente a 4. Los perfiles lo limitan a 4, pero quien no elige
   perfil sigue con el valor caro. Propuesta (sin implementar: necesita un enganche en `Server.php` y una clave nueva en
   `pocketmine.yml`): limitar el propio `auto` a 8. No cambia nada en máquinas de 10 núcleos o menos y ahorra ~1,9 GB en
   esta.
2. **Las entidades** no tienen límite en el núcleo. Un límite o un tiempo de desaparición más corto cambian la
   jugabilidad, así que corresponden a un plugin (tipo clear-lag); `/perf check` muestra los recuentos por mundo y nombra
   el tipo de entidad dominante.

Los resultados en bruto de cada ejecución están en `tools/fenix-bench/results/` (`php tools/fenix-bench/table.php <archivo>`
los imprime).

### Para desarrolladores

- Código: `src/fenix/performance/` (perfiles, lista permitida, overlay, archivo de selección, comando, diagnóstico).
  Datos: `resources/fenix/performance-profiles/*.yml`. Textos: `resources/fenix-translations/{eng,spa}.ini`
  (`pocketmine.fenix.performance.*`). Tests: `tests/phpunit/fenix/performance/`. Benchmark: `tools/fenix-bench/`.
- Enganches en archivos de upstream, una línea cada uno marcada con `//PocketMine-Fenix:`, para volver a aplicar tras
  fusionar upstream:
  - `src/ServerConfigGroup.php`: `getProperty()`, `getConfigString()`, `getConfigInt()`, `getConfigBool()` piden el
    valor a `ProfileOverlay` (4 líneas).
  - `src/command/defaults/TimingsCommand.php`: `TimingsHost::filterMode()` en el modo (1 línea): no se sube nada si
    `timings.host` está vacío o es un host retirado.
  - El comando y su permiso se registran en `src/fenix/FenixCommands.php` y la revisión avanza desde
    `FenixHooks::onTick()`, ambos archivos propios de Fenix.
- API que usa el asistente del primer arranque (`src/fenix/wizard/FenixSetupWizard.php`, `askPerformanceProfile()`: `isLowResourceMachine()`, `selectInFile()`, `ProfileOverlay::preview()`) y que pueden usar los plugins, `pocketmine\fenix\performance\PerformanceProfiles`:
  `getAll()`, `get($nombre)`, `recommend(GameMode $gameMode, int $maxPlayers, ?int $totalRamMb, ?int $cores)` (memoria y
  núcleos se detectan si son null; la memoria solo en Linux), `select(Config $serverProperties, ?string $nombre)` para un
  servidor nuevo (quien llama guarda), `selectInFile($ruta, $nombre)` para cambiar solo esa línea del archivo con el
  servidor apagado (`/perf profile` además actualiza la copia en memoria del servidor encendido), `getSelected()`.
  `ProfileOverlay::preview($dataPath, $nombre)` dice qué cambiaría un perfil sin escribir nada.
- Ejecutar el benchmark: `php tools/fenix-bench/run.php --work=<carpeta nueva fuera del repo> --suite=small --cores=4 --interleave`
  (suites: `settings`, `generation`, `profiles`, `small`, `extra`, `fastgen`, `compression`, `idle`, y para el guardián de memoria `oom`, `oom-matrix`, `oom-wall`, `oom-long`, `oom-before`, `oom-steady`; `--movement=wall|tick`; `--list` muestra
  las variantes). `php tools/fenix-bench/table.php <results.json>` imprime una tabla. Los datos en bruto de esta página
  están en `tools/fenix-bench/results/`.
