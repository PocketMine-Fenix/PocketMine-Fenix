# Performance / Rendimiento

[English](#english) · [Español](#español)

---

## English

PocketMine-Fenix ships with **performance profiles** (ready-made sets of settings for common kinds of servers) and a
**built-in performance check** that tells you, in plain words, where your server spends its time and what to change.
Everything here was decided by measuring, not by guessing: the benchmark method and numbers are at the end.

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
| `/perf profile <name>` | Selects a profile (saved in `server.properties`, applied at the next start). |
| `/perf profile none` | Stops using a profile. |

`/performance` is the long name of `/perf`. Permission: `pocketmine.command.performance` (operators).

### The profiles

| Profile | For | Setting | Value | Why |
|---|---|---|---|---|
| **`lobby`** | Hub or lobby: a small pre-built map where players wait, chat and pick a game. Nothing needs to grow. | `server.properties` `view-distance` | `6` | 6 chunks are enough to see a lobby: 55% fewer loaded chunks than 16 (2034 vs 4543 in the benchmark), so less memory and less data sent to each player. |
|  |  | `pocketmine.yml` `chunk-ticking.tick-radius` | `0` | Turns off random block ticking (crops, grass, leaves, ice): the biggest cost measured, -59% tick time (7.0 -> 2.9 ms). |
|  |  | `pocketmine.yml` `settings.async-workers` | `4` | A lobby does not generate terrain, so 4 background workers are plenty; each worker uses about 85 MB (30 workers: 3.1 GB, 4 workers: 0.85 GB). |
| **`minigames`** | Arenas and minigames (BedWars, SkyWars, duels, parkour): pre-built maps that are reset after each round. | `server.properties` `view-distance` | `8` | 8 chunks still show a whole arena; 44% fewer loaded chunks than 16 (2562 vs 4543), so less memory and less data per player. |
|  |  | `pocketmine.yml` `chunk-ticking.tick-radius` | `0` | Arenas do not need crops to grow or leaves to decay; turning random block ticking off cut tick time by 59% (7.0 -> 2.9 ms). |
|  |  | `pocketmine.yml` `settings.async-workers` | `4` | Pre-built arenas need no terrain generation, so 4 background workers are plenty; each worker uses about 85 MB of memory. |
| **`survival`** | Open-world survival or creative: farms grow, players explore and new terrain keeps being generated. | `server.properties` `view-distance` | `10` | 10 chunks still give a wide view with about a third fewer loaded chunks than 16 (3079 vs 4543), so less memory and less data per player. |
|  |  | `pocketmine.yml` `settings.async-workers` | `8` | 8 background workers instead of one per CPU thread: generating new terrain at 10 blocks/s ran just as fast as with 30 (6042 vs 6044 chunks), using 1.7 GB of memory instead of 3.3 GB. |
| **`low-resources`** | Small VPS, Raspberry Pi, old PC or free host (1-2 CPU cores, 1-2 GB RAM): any game mode, as light as possible. | `server.properties` `view-distance` | `6` | 55% fewer loaded chunks than 16 (2034 vs 4543 in the benchmark): less memory and much less data to send on a slow connection. |
|  |  | `pocketmine.yml` `chunk-ticking.tick-radius` | `2` | Crops and grass still grow near players, but in 158 instead of 358 chunks: -34% tick time (7.0 -> 4.6 ms). |
|  |  | `pocketmine.yml` `settings.async-workers` | `2` | 2 background workers instead of one per core: each worker uses about 85 MB, and 2 workers measured no slower ticks (680 MB total vs 3.1 GB with 30). |

Settings a profile does not list keep your own value or the Fenix default. `survival` keeps random block ticking at the default on purpose: farms must keep growing.

### How a profile is applied (and why it is safe)

- The choice is one line in `server.properties`: `performance-profile=survival`. You can also start the server with
  `--performance-profile=survival`. The first-run wizard can set it for you.
- The profile's values are applied **in memory** when the server starts. Fenix never writes them into your
  `pocketmine.yml` or `server.properties`.
- **Your own values always win.** If a setting in your files is different from the value Fenix ships, the profile
  leaves it alone, and the console says so at startup:
  `Kept your own values (the profile never overrides values you changed by hand): view-distance=12`.
  A value given on the command line (`--view-distance=12`) also wins.
- **Updates:** profiles are part of Fenix, so an update can bring better-tuned profiles without touching your files.
- **Undo:** `/perf profile none` (or delete the line) and restart. Nothing else needs to be restored.
- A profile changes only settings that already exist; every one of them is documented in `pocketmine.yml` or
  `server.properties`, so you can always tune them by hand instead.

### Reading `/perf check`

Real output of `/perf check` on `next` under the benchmark load with 300 mobs and 1,200 dropped items, no profile (the simulated players are not real players, so the report shows 0 players):

```
=== Performance report (30 s, 600 ticks) ===
TPS 20.0/20 | average tick 15.3 ms of 50 ms (31% busy) | slowest tick 49.1 ms | 0 ticks over 50 ms
Verdict: healthy. The server has plenty of spare time each tick.
Performance profile: none

Where the tick time goes (ms per tick, share of the tick):
10.6 ms   69%  Entities (mobs, items, projectiles)
3.14 ms   20%  Random block ticking (crops, grass, leaves)
0.86 ms    6%  Loading chunks from disk
0.24 ms    2%  Plugins (tasks and events)
0.14 ms    1%  Network (packets, compression)
0.12 ms    1%  Collecting async results
0.11 ms    1%  PHP garbage collector
0.08 ms    1%  Preparing chunks for players
0.07 ms    0%  Other server work

Worlds (memory is an estimate based on loaded chunks):
world: 4207 chunks loaded (360 ticking), 1660 entities (1206 dropped items), 0 players, ~84 MB
Memory: main thread 374 MB of 1024 MB hard limit; 30 async workers (each worker is a separate thread with its own memory)

Plugins (ms per tick):
0.24 ms  FenixBench v1.0.0

Suggestions:
- Random block ticking takes 3.14 ms per tick. Lower chunk-ticking.tick-radius in pocketmine.yml (now 3) or chunk-ticking.blocks-per-subchunk-per-tick (now 3); on lobbies and minigames use the "lobby" or "minigames" profile, which turn it off.
- Entities take 10.6 ms per tick and 1206 of them are dropped items in world "world" (each item costs about 0.002 ms per tick). Clear them with a clear-lag plugin or find the farm or machine that creates them.
Full report saved to timings/performance_2026-11-28_12.28.38.txt
```

- **TPS / average tick**: a Minecraft server does its work 20 times per second, so each "tick" has 50 ms. The report
  shows how much of those 50 ms is used. Below 60% is comfortable.
- **Where the tick time goes**: the built-in timings, grouped into a few plain categories. They add up to the whole tick.
- **Worlds**: loaded chunks, entities (dropped items separately) and players per world. Memory per world is an
  estimate (loaded chunks × the memory per chunk measured by the benchmark).
- **Plugins**: time spent in each plugin's tasks and event handlers.
- **Suggestions**: each one names the exact setting or profile to change and why. When nothing stands out it says so.

Cost: when no check is running, nothing is added to the server. During a check the built-in timings are switched on
(unless you already had them on, in which case they are left on and the report covers the time since you switched them
on); timings cost a few percent of tick time while active.

### Timings and timings.pmmp.io

`/timings on`, `/timings report` and `/timings paste` work as in upstream. Checked on 2026-11-28:

| Host | State |
|---|---|
| `timings.pmmp.io` (old default, still in `pocketmine.yml` of servers created with PocketMine-MP or Fenix 5.45-5.48) | **Dead.** The PocketMine-MP project is archived; the host only answers `301` to the viewer's archived source code, so uploads fail. |
| `timings.axolotl-pm.org` (current default) | **Works.** A real report uploaded as private returned an id and access token, and the viewer page rendered it. |

When `timings.host` is `timings.pmmp.io` (or empty), Fenix uploads to `timings.axolotl-pm.org` instead and says so,
so old configuration files do not need to be edited. `/perf check` gives a readable summary without uploading
anything, and `/timings report` always saves the full report locally in the `timings` folder.

Hosting: nothing to do now. The default viewer is run by Axolotl-PM, the project Fenix's upstream follows. If it ever
goes away, the viewer (`pmmp/aikar-timings`, MIT, plain PHP) can be self-hosted on any small PHP host; then add the old
host to `TimingsHost::RETIRED_HOSTS` and point `DEFAULT_HOST` and `timings.host` at the new one.

### Benchmark: how the numbers were measured

**Where and what.** Branch `next` (NetherGames `stable` + Fenix, PocketMine 5.51.2-dev, Bedrock 26.60), run from
source with the axolotl-pm PHP 8.4.28 build (with `ext-webrtc`, NetherNet on), on a Ryzen 9 9950X (16 cores / 32 threads,
32 GB RAM, Windows 11). `settings.async-workers: auto` therefore means 30 workers on this machine.

**Load.** `tools/fenix-bench/FenixBench.php` is a script plugin that simulates players without a Minecraft client:
each simulated player owns a chunk loader and a chunk ticker exactly like a real `Player`, requests chunks at
`chunk-sending.per-tick` in the same spiral order, sends every chunk through the real `ChunkCache` (serialisation and
compression on the async workers, once per protocol) and walks at 4.3 blocks/s, so chunks keep loading and unloading.
Default load: 10 players 160 blocks around spawn, client asking for 16 chunks, 60 mobs moved every half second, 300
dropped items, 1 protocol. The world is fixed: seed `20261128`, generated once (10,882 chunks) and copied fresh for every
run. Each run: 20 s warm-up, 45 s measured; every variant changes one thing and runs 3 times (generation: 2), the table
shows the median. Tick time is the server's own per-tick measurement, CPU is the whole process (all threads, 100% = one
core), RSS is the process working set, "main MB" is the main thread's PHP memory.

**What it cannot measure.** There is no real client, so network sending (bandwidth, packet encoding per player,
encryption, `network.async-compression`, `network.batch-threshold`) is not exercised; compression is measured
separately on real chunk data (below). Other programs were running on the same PC: between repeats the mean tick time
moves by about ±15%, so differences smaller than that are noise. Memory, chunk counts and the large effects are stable. A first pass on the old `stable` branch (PHP 8.3, 23 runs) gave the same picture: defaults 7.2 ms, `tick-radius` 2 → 4.9 ms, 0 → 3.2 ms, 6 → 18.2 ms, view distance within noise.

#### Settings (load: walking players on an already generated world)

| Variant | Runs | ms/tick (mean) | vs default | p95 ms | worst ms | CPU % | RSS MB | main MB | loaded chunks | ticking chunks | generated |
|---|---|---|---|---|---|---|---|---|---|---|---|
| `defaults` | 3 | 7.00 | - | 13.5 | 69 | 20 | 3115 | 388 | 4543 | 358 | 0 |
| `view-distance=8` | 3 | 6.93 | -1% | 13.9 | 41 | 25 | 3061 | 360 | 2562 | 358 | 0 |
| `view-distance=6` | 3 | 6.14 | -12% | 11.9 | 38 | 21 | 3032 | 338 | 2034 | 358 | 0 |
| `view-distance=12` | 3 | 6.16 | -12% | 12.3 | 35 | 22 | 3090 | 376 | 3559 | 358 | 0 |
| `tick-radius=2` | 3 | 4.59 | -34% | 10.3 | 37 | 15 | 3066 | 342 | 4543 | 158 | 0 |
| `tick-radius=0` | 3 | 2.86 | -59% | 8.0 | 41 | 8 | 2872 | 156 | 4543 | 0 | 0 |
| `tick-radius=6` | 3 | 14.71 | +110% | 24.8 | 81 | 43 | 3214 | 492 | 4543 | 1317 | 0 |
| `blocks-per-subchunk=1` | 3 | 5.22 | -25% | 10.8 | 43 | 17 | 3114 | 388 | 4543 | 358 | 0 |
| `blocks-per-subchunk=10` | 3 | 10.00 | +43% | 17.1 | 57 | 27 | 3112 | 388 | 4543 | 358 | 0 |
| `per-tick=4` | 3 | 7.07 | +1% | 11.8 | 53 | 19 | 3111 | 386 | 4531 | 358 | 0 |
| `per-tick=16` | 3 | 7.57 | +8% | 17.4 | 62 | 27 | 3120 | 392 | 4543 | 358 | 0 |
| `compression-level=1` | 3 | 6.83 | -2% | 12.9 | 48 | 23 | 3116 | 388 | 4543 | 358 | 0 |
| `compression-level=7` | 3 | 6.55 | -6% | 11.7 | 48 | 21 | 3120 | 388 | 4543 | 358 | 0 |
| `async-workers=2` | 3 | 6.38 | -9% | 11.6 | 45 | 21 | 680 | 386 | 4543 | 358 | 0 |
| `async-workers=4` | 3 | 6.59 | -6% | 11.5 | 49 | 19 | 855 | 388 | 4543 | 358 | 0 |
| `async-workers=8` | 3 | 6.70 | -4% | 12.0 | 55 | 21 | 1203 | 388 | 4543 | 358 | 0 |
| `autosave-every-30s` | 3 | 6.73 | -4% | 12.0 | 102 | 20 | 3117 | 384 | 4543 | 358 | 0 |
| `auto-save=off` | 3 | 6.45 | -8% | 11.8 | 48 | 22 | 3119 | 388 | 4543 | 358 | 0 |
| `gc-period=1200` | 3 | 6.76 | -3% | 12.1 | 190 | 28 | 2980 | 368 | 4543 | 358 | 0 |
| `no-entities` | 3 | 4.91 | -30% | 10.2 | 41 | 19 | 3115 | 386 | 4543 | 358 | 0 |
| `mobs=300` | 3 | 12.06 | +72% | 19.4 | 58 | 34 | 3115 | 392 | 4543 | 358 | 0 |
| `items=2000` | 3 | 10.60 | +51% | 17.7 | 82 | 31 | 3122 | 396 | 4543 | 358 | 0 |
| `protocols=3` | 3 | 7.12 | +2% | 13.9 | 72 | 26 | 3525 | 416 | 4543 | 358 | 0 |
| `players-standing` | 3 | 6.44 | -8% | 8.1 | 33 | 13 | 2898 | 198 | 2179 | 343 | 0 |

#### New terrain (players at 10 blocks/s on an empty world with the same seed)

| Variant | Runs | ms/tick (mean) | vs default | p95 ms | worst ms | CPU % | RSS MB | main MB | loaded chunks | ticking chunks | generated |
|---|---|---|---|---|---|---|---|---|---|---|---|
| `gen-defaults` | 2 | 11.06 | - | 23.1 | 86 | 143 | 3291 | 691 | 9109 | 356 | 6044 |
| `gen-population-queue=8` | 2 | 9.98 | -10% | 19.5 | 81 | 149 | 3580 | 689 | 9109 | 356 | 6044 |
| `gen-population-queue=128` | 2 | 9.54 | -14% | 18.9 | 78 | 140 | 3623 | 689 | 9115 | 356 | 6044 |
| `gen-async-workers=2` | 2 | 9.41 | -15% | 13.9 | 85 | 122 | 1123 | 691 | 9086 | 344 | 6136 |
| `gen-async-workers=4` | 2 | 9.24 | -16% | 16.8 | 72 | 122 | 1304 | 688 | 9105 | 355 | 6037 |
| `gen-async-workers=8` | 2 | 9.14 | -17% | 17.5 | 79 | 122 | 1666 | 689 | 9113 | 356 | 6042 |
| `gen-view-distance=8` | 2 | 8.62 | -22% | 17.3 | 55 | 108 | 3442 | 588 | 5617 | 356 | 4204 |

#### Extra variants (same load as the settings table) / Variantes extra (misma carga que la tabla de ajustes)

| Variant | Runs | ms/tick (mean) | vs default | p95 ms | worst ms | CPU % | RSS MB | main MB | loaded chunks | ticking chunks | generated |
|---|---|---|---|---|---|---|---|---|---|---|---|
| `defaults` | 3 | 7.00 | - | 13.5 | 69 | 20 | 3115 | 388 | 4543 | 358 | 0 |
| `view-distance=10` | 2 | 6.24 | -11% | 11.5 | 41 | 20 | 3075 | 374 | 3079 | 358 | 0 |
| `compression-level=6` | 2 | 6.21 | -11% | 11.2 | 48 | 21 | 3107 | 389 | 4543 | 358 | 0 |
| `async-compression=false` | 2 | 6.23 | -11% | 11.6 | 51 | 25 | 3106 | 388 | 4543 | 358 | 0 |

These three ran an hour later, when the PC was quieter: all three are ~11% faster than `defaults` by the same amount, so that difference is drift, not an effect. / Estas tres se ejecutaron una hora después, con el PC más tranquilo: las tres salen ~11% más rápidas que `defaults` en la misma medida, así que esa diferencia es deriva, no un efecto.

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

#### The profiles on the same load (timings on, so all numbers are a little higher)

| Profile | ms/tick | vs no profile | p95 ms | worst ms | CPU % | RSS MB | vs no profile | loaded chunks | random ticking ms | entities ms | chunk loading ms |
|---|---|---|---|---|---|---|---|---|---|---|---|
| (none) | 6.67 | - | 11.7 | 47 | 25 | 3108 | - | 4543 | 3.13 | 2.07 | 0.85 |
| `lobby` | 2.83 | -58% | 7.1 | 30 | 6 | 560 | -82% | 2034 | 0.00 | 1.99 | 0.53 |
| `minigames` | 3.00 | -55% | 7.5 | 29 | 6 | 573 | -82% | 2562 | 0.00 | 2.05 | 0.62 |
| `survival` | 6.32 | -5% | 11.1 | 42 | 21 | 1165 | -63% | 3079 | 3.13 | 2.10 | 0.68 |
| `low-resources` | 4.62 | -31% | 9.1 | 37 | 14 | 558 | -82% | 2034 | 1.49 | 2.12 | 0.55 |

#### Flying over new terrain: a limit no setting fixes

With the 10 players moving at 40 blocks/s (elytra speed) over an empty world, the server ran out of main-thread
memory (`memory.main-hard-limit` 1024 MB, "Allowed memory size … exhausted" in `PopulationTask`) and crashed after
30-40 s in **every** configuration tried: 2, 8 and 30 workers at view distance 16, 8 workers at 10, 2 workers at 6,
4 workers at 8 (12 runs; the 6 crash dumps that were kept all show the same error). Generation requests arrive faster than any number of workers finishes
them and the pending chunks pile up in memory; neither the worker count, the view distance nor the population queue
size changes the outcome, so no profile can prevent it. The simulated players never slow down the way a real client
on a real connection does, so this should be confirmed with real clients before changing code; meanwhile the advice
for open worlds is the usual one: pre-generate the map or use a world border. This is listed as a follow-up in the PR.

#### Re-check on the final base

`next` moved while the benchmark ran (updater, workflows, wizard, start-up hooks). Five key variants were run again
(2 repeats each) on the exact code of this change; the results match the tables above within noise. The two profile
rows have timings on, the other three do not.

| Variant | Runs | ms/tick (mean) | vs default | p95 ms | worst ms | CPU % | RSS MB | main MB | loaded chunks | ticking chunks | generated |
|---|---|---|---|---|---|---|---|---|---|---|---|
| `defaults` | 2 | 6.09 | - | 11.1 | 51 | 22 | 3112 | 391 | 4543 | 358 | 0 |
| `tick-radius=0` | 2 | 2.68 | -56% | 7.1 | 37 | 6 | 2869 | 156 | 4543 | 0 | 0 |
| `async-workers=4` | 2 | 5.81 | -5% | 10.7 | 43 | 17 | 850 | 387 | 4543 | 358 | 0 |
| `profile=lobby` | 2 | 2.85 | -53% | 7.2 | 46 | 7 | 559 | 128 | 2034 | 0 | 0 |
| `profile=survival` | 2 | 6.28 | +3% | 11.0 | 41 | 20 | 1164 | 370 | 3079 | 358 | 0 |

#### What mattered and what did not

- **Random block ticking is the biggest cost.** `chunk-ticking.tick-radius` 3 → 0 cut tick time by 59% and the main
  thread's memory by 60%; 3 → 2 cut 34%; 6 more than doubled it. `blocks-per-subchunk-per-tick` 1 cut 25%, 10 added 43%.
  This is why `lobby` and `minigames` turn it off and `low-resources` lowers it. Turning it off only for grass and
  leaves (`disable-block-ticking`) moved less than the noise (−9%), so no profile uses it.
- **Async workers cost memory, not speed.** Each worker that has done work holds ~85 MB: 30 workers 3.1 GB, 8 workers
  1.2 GB, 4 workers 0.85 GB, 2 workers 0.68 GB, with no slower ticks. Even while generating new terrain for players
  moving at 10 blocks/s, 2 workers kept up (same chunks generated, same TPS). An idle server uses 153 MB because workers
  only start when needed.
- **Entities cost what you would expect.** 60 moving mobs + 300 items took ~2 ms per tick; 240 extra moving mobs +5 ms
  (≈0.02 ms per mob), 1,700 extra items +3.6 ms (≈0.002 ms per item). No existing setting limits them, so `/perf check`
  names them instead.
- **View distance changes memory and data sent, not tick time here.** 16 → 6 loaded 55% fewer chunks, used 50 MB less
  main-thread memory (≈0.02 MB per chunk, the figure `/perf check` uses for "memory per world") and generated 30% fewer
  new chunks, but the mean tick did not move beyond noise. The real gain is bandwidth and client load, which this
  benchmark cannot see, so profiles lower it moderately.
- **Serving three client versions at once** cost +410 MB and +6% CPU (every chunk is encoded once per protocol), with no
  change in tick time.
- **Did not matter (within noise):** `chunk-sending.per-tick` 4/8 (16 raised the 95th percentile tick from 13.5 to
  17.4 ms), `network.compression-level` 1/6/7 for tick time (compression runs on the workers), `auto-save` on/off,
  `ticks-per.autosave`, `memory.garbage-collection.period`, `chunk-generation.population-queue-size` 8/32/128.
  Saving every 30 s or collecting garbage every minute only made the worst tick longer (102 ms and 190 ms), so the
  defaults stay.

#### Upstream defaults under review ("Operational defaults for small self-hosted servers")

| Change on `next` | Measured | Verdict |
|---|---|---|
| `network.compression-level` 6 → 4 | Real chunks: level 4 costs 0.025 ms and gives 999 bytes per chunk, level 6 0.035 ms and 926 bytes. The extra 0.01 ms runs on an async worker; at 160 chunks/s that is 1.6 ms of worker time per second. No effect on tick time (1/6/7 all within noise). | **Not worth a diff.** Level 6 sends 7% less data for a cost nobody will notice; going back to upstream's 6 removes one difference. The old comment ("95% of the compression at 60% of the CPU") is roughly right (93% / 71%) but the absolute cost is tiny. |
| `network.async-compression` false → true | Not measurable here: it only affects packets sent to real network sessions, and the benchmark has none (chunks are always compressed on the workers). `async-compression=false` ran within noise of the default, as expected. | **No evidence either way.** Keep it out unless someone measures it with real clients. |
| `chunk-sending.per-tick` 4 → 8 | No change in mean tick time (7.07 vs 7.00 ms); 95th percentile 11.8 vs 13.5 ms, inside the noise; 16 raised it to 17.4 ms. The benefit (twice as many chunks per second to a joining player) needs real clients to measure. | **No measured cost, benefit not measured.** Harmless; keep only if you value faster world loading on join. |
| `NetworkSession` / `StandardPacketBroadcaster` buffer reuse | Not exercised: packet encoding per player needs real sessions. | **No evidence.** Stays out. |
| `GarbageCollectorManager` log level | Logging only; the GC itself is unchanged. `gc-period=1200` showed GC pauses up to 190 ms, so seeing slow GC runs in the log is useful, but that is not a performance change. | **Not a performance change.** Up to the owner. |

#### New toggles

No new setting was added. The two real costs the benchmark found that no profile can fully fix:

1. **`settings.async-workers: auto` on big machines.** Upstream's formula is "CPU threads − 2", so a 32-thread PC gets
   30 workers and ~3.1 GB of memory once they have all done work, while 2-8 workers kept up with everything measured
   (including generation at 10 blocks/s; at 40 blocks/s every worker count crashed, see above). A setting already exists, which is why the profiles use it, but
   the default stays expensive for owners who pick no profile. Proposal (not implemented, it needs a hook in
   `Server.php` and a new `pocketmine.yml` key): cap `auto` at 8 workers. Saving: ~1.9 GB on this machine.
2. **Entities.** ≈0.02 ms per moving mob and ≈0.002 ms per dropped item per tick, with no limit in core. A cap or a
   shorter item despawn time changes gameplay, so it belongs in a plugin (clear-lag style); `/perf check` reports the
   counts per world and names the dominant entity type instead.

### For developers

- Code: `src/fenix/performance/` (profiles, overlay, command, diagnosis). Data: `resources/fenix/performance-profiles/*.yml`.
  Texts: `resources/fenix-translations/{eng,spa}.ini` (`pocketmine.fenix.performance.*`).
  Tests: `tests/phpunit/fenix/performance/`. Benchmark: `tools/fenix-bench/`.
- Hooks into upstream-owned files (each one line, marked `//Fenix:`), to re-apply after merging upstream:
  - `src/ServerConfigGroup.php`: `getProperty()`, `getConfigString()`, `getConfigInt()`, `getConfigBool()` ask
    `ProfileOverlay` for the value (4 lines).
  - `src/command/defaults/TimingsCommand.php`: the upload host goes through `TimingsHost::resolve()` (1 line).
  - The command and its permission are registered in Fenix's own `src/fenix/FenixCommands.php`; no other upstream file
    is touched.
- The check gets its once-per-tick callback by registering itself as a `NetworkInterface` while it runs (public API,
  no edit in `src/network`).
- API for the first-run wizard (or plugins): `pocketmine\fenix\performance\PerformanceProfiles`:
  `getAll()`, `get($name)`, `recommend(GameMode $gameMode, int $maxPlayers, ?int $totalRamMb, ?int $cores)`,
  `select(Config $serverProperties, ?string $name)` (caller saves) and `getSelected(Config)`.
  `ProfileOverlay::preview($dataPath, $name)` tells what a profile would change without writing anything.
- Run the benchmark: `php tools/fenix-bench/run.php --work=<folder outside the repo> --suite=settings`
  (suites: `settings`, `generation`, `profiles`, `idle`; `--list` shows the variants).

---

## Español

PocketMine-Fenix incluye **perfiles de rendimiento** (conjuntos de ajustes listos para los tipos de servidor más
comunes) y una **revisión de rendimiento integrada** que te dice, con palabras sencillas, en qué gasta el tiempo tu
servidor y qué cambiar. Todo se decidió midiendo, no adivinando: el método y los números del benchmark están al final.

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
| `/perf profile <nombre>` | Elige un perfil (se guarda en `server.properties` y se aplica al siguiente arranque). |
| `/perf profile none` | Deja de usar un perfil. |

`/performance` es el nombre largo de `/perf`. Permiso: `pocketmine.command.performance` (operadores).

### Los perfiles

| Perfil | Para qué | Ajuste | Valor | Por qué |
|---|---|---|---|---|
| **`lobby`** | Hub o lobby: un mapa pequeño ya construido donde los jugadores esperan, hablan y eligen juego. No hace falta que nada crezca. | `server.properties` `view-distance` | `6` | 6 chunks bastan para ver un lobby: un 55% menos de chunks cargados que con 16 (2034 frente a 4543 en el benchmark), así que menos memoria y menos datos enviados a cada jugador. |
|  |  | `pocketmine.yml` `chunk-ticking.tick-radius` | `0` | Apaga el tick aleatorio de bloques (cultivos, césped, hojas, hielo): el mayor coste medido, -59% de tiempo de tick (7,0 -> 2,9 ms). |
|  |  | `pocketmine.yml` `settings.async-workers` | `4` | Un lobby no genera terreno, así que 4 workers en segundo plano sobran; cada worker usa unos 85 MB (30 workers: 3,1 GB, 4 workers: 0,85 GB). |
| **`minigames`** | Arenas y minijuegos (BedWars, SkyWars, duelos, parkour): mapas ya construidos que se reinician tras cada ronda. | `server.properties` `view-distance` | `8` | 8 chunks siguen mostrando una arena entera; un 44% menos de chunks cargados que con 16 (2562 frente a 4543), así que menos memoria y menos datos por jugador. |
|  |  | `pocketmine.yml` `chunk-ticking.tick-radius` | `0` | Las arenas no necesitan que crezcan cultivos ni que caigan hojas; apagar el tick aleatorio de bloques bajó el tiempo de tick un 59% (7,0 -> 2,9 ms). |
|  |  | `pocketmine.yml` `settings.async-workers` | `4` | Las arenas ya construidas no generan terreno, así que 4 workers en segundo plano sobran; cada worker usa unos 85 MB de memoria. |
| **`survival`** | Supervivencia o creativo de mundo abierto: las granjas crecen, los jugadores exploran y se sigue generando terreno nuevo. | `server.properties` `view-distance` | `10` | 10 chunks siguen dando una vista amplia con un tercio menos de chunks cargados que con 16 (3079 frente a 4543), así que menos memoria y menos datos por jugador. |
|  |  | `pocketmine.yml` `settings.async-workers` | `8` | 8 workers en segundo plano en vez de uno por hilo de CPU: generar terreno nuevo a 10 bloques/s fue igual de rápido que con 30 (6042 frente a 6044 chunks), usando 1,7 GB de memoria en vez de 3,3 GB. |
| **`low-resources`** | VPS pequeño, Raspberry Pi, PC viejo o hosting gratis (1-2 núcleos, 1-2 GB de RAM): cualquier modo de juego, lo más ligero posible. | `server.properties` `view-distance` | `6` | Un 55% menos de chunks cargados que con 16 (2034 frente a 4543 en el benchmark): menos memoria y muchos menos datos que enviar por una conexión lenta. |
|  |  | `pocketmine.yml` `chunk-ticking.tick-radius` | `2` | Cultivos y césped siguen creciendo cerca de los jugadores, pero en 158 chunks en vez de 358: -34% de tiempo de tick (7,0 -> 4,6 ms). |
|  |  | `pocketmine.yml` `settings.async-workers` | `2` | 2 workers en segundo plano en vez de uno por núcleo: cada worker usa unos 85 MB, y con 2 los ticks no fueron más lentos (680 MB en total frente a 3,1 GB con 30). |

Los ajustes que un perfil no lista mantienen tu valor o el de Fenix. `survival` deja a propósito el tick aleatorio de bloques por defecto: las granjas tienen que seguir creciendo.

### Cómo se aplica un perfil (y por qué es seguro)

- La elección es una línea en `server.properties`: `performance-profile=survival`. También puedes arrancar con
  `--performance-profile=survival`. El asistente del primer arranque puede ponerla por ti.
- Los valores del perfil se aplican **en memoria** al arrancar. Fenix nunca los escribe en tu `pocketmine.yml` ni en tu
  `server.properties`.
- **Tus valores siempre ganan.** Si un ajuste de tus archivos es distinto del valor que trae Fenix, el perfil no lo
  toca, y la consola lo dice al arrancar:
  `Se mantienen tus propios valores (el perfil nunca cambia lo que editaste a mano): view-distance=12`.
  Un valor dado en la línea de comandos (`--view-distance=12`) también gana.
- **Actualizaciones:** los perfiles son parte de Fenix, así que una actualización puede traer perfiles mejor ajustados
  sin tocar tus archivos.
- **Deshacer:** `/perf profile none` (o borra la línea) y reinicia. No hay nada más que restaurar.
- Un perfil solo cambia ajustes que ya existen; todos están documentados en `pocketmine.yml` o `server.properties`, así
  que siempre puedes ajustarlos a mano.

### Cómo leer `/perf check`

Salida real de `/perf check` en `next` con la carga del benchmark, 300 mobs y 1.200 objetos tirados, sin perfil (los jugadores simulados no son jugadores reales, por eso el informe muestra 0 jugadores):

```
=== Informe de rendimiento (30 s, 600 ticks) ===
TPS 20.0/20 | tick medio 14.9 ms de 50 ms (30% ocupado) | tick más lento 46.9 ms | 0 ticks de más de 50 ms
Veredicto: sano. Al servidor le sobra tiempo en cada tick.
Perfil de rendimiento: ninguno

En qué se va el tiempo de cada tick (ms por tick, parte del tick):
10.2 ms   68%  Entidades (mobs, objetos, proyectiles)
3.10 ms   21%  Tick aleatorio de bloques (cultivos, césped, hojas)
0.86 ms    6%  Cargar chunks del disco
0.24 ms    2%  Plugins (tareas y eventos)
0.14 ms    1%  Red (paquetes, compresión)
0.12 ms    1%  Recoger resultados asíncronos
0.11 ms    1%  Recolector de basura de PHP
0.08 ms    1%  Preparar chunks para los jugadores
0.07 ms    0%  Otro trabajo del servidor

Mundos (la memoria es una estimación según los chunks cargados):
world: 4207 chunks cargados (360 con tick), 1655 entidades (1209 objetos tirados), 0 jugadores, ~84 MB
Memoria: hilo principal 374 MB de 1024 MB de límite; 30 workers asíncronos (cada worker es un hilo aparte con su propia memoria)

Plugins (ms por tick):
0.24 ms  FenixBench v1.0.0

Sugerencias:
- El tick aleatorio de bloques gasta 3.10 ms por tick. Baja chunk-ticking.tick-radius en pocketmine.yml (ahora 3) o chunk-ticking.blocks-per-subchunk-per-tick (ahora 3); en lobbies y minijuegos usa el perfil "lobby" o "minigames", que lo apagan.
- Las entidades gastan 10.2 ms por tick y 1209 de ellas son objetos tirados en el mundo "world" (cada objeto cuesta unos 0,002 ms por tick). Límpialos con un plugin de clear-lag o busca la granja o máquina que los genera.
Informe completo guardado en timings/performance_2026-11-28_12.29.45.txt
```

- **TPS / tick medio**: un servidor de Minecraft trabaja 20 veces por segundo, así que cada "tick" tiene 50 ms. El
  informe muestra cuánto de esos 50 ms se usa. Por debajo del 60% va holgado.
- **En qué se va el tiempo**: los timings integrados, agrupados en pocas categorías sencillas. Suman el tick completo.
- **Mundos**: chunks cargados, entidades (los objetos tirados aparte) y jugadores por mundo. La memoria por mundo es una
  estimación (chunks cargados × la memoria por chunk medida en el benchmark).
- **Plugins**: tiempo gastado en las tareas y eventos de cada plugin.
- **Sugerencias**: cada una nombra el ajuste o perfil exacto que cambiar y por qué. Si nada destaca, lo dice.

Coste: si no hay ninguna revisión en marcha, no se añade nada al servidor. Durante la revisión se encienden los timings
integrados (salvo que ya estuvieran encendidos: entonces se dejan así y el informe cubre desde que los encendiste); los
timings cuestan un pequeño porcentaje del tick mientras están activos.

### Timings y timings.pmmp.io

`/timings on`, `/timings report` y `/timings paste` funcionan como en upstream. Comprobado el 2026-11-28:

| Host | Estado |
|---|---|
| `timings.pmmp.io` (antiguo valor por defecto, sigue en el `pocketmine.yml` de servidores creados con PocketMine-MP o Fenix 5.45-5.48) | **Caído.** El proyecto PocketMine-MP está archivado; el host solo responde `301` hacia el código archivado del visor, así que las subidas fallan. |
| `timings.axolotl-pm.org` (valor por defecto actual) | **Funciona.** Un informe real subido como privado devolvió un id y un token de acceso, y la página del visor lo mostró. |

Si `timings.host` es `timings.pmmp.io` (o está vacío), Fenix sube a `timings.axolotl-pm.org` y lo avisa, así que no
hace falta editar los archivos de configuración antiguos. `/perf check` da un resumen legible sin subir nada, y
`/timings report` siempre guarda el informe completo en local, en la carpeta `timings`.

Alojamiento: no hace falta hacer nada ahora. El visor por defecto lo mantiene Axolotl-PM, el proyecto que sigue el
upstream de Fenix. Si algún día desaparece, el visor (`pmmp/aikar-timings`, MIT, PHP simple) se puede alojar en
cualquier hosting PHP pequeño; entonces añade el host viejo a `TimingsHost::RETIRED_HOSTS` y apunta `DEFAULT_HOST` y
`timings.host` al nuevo.

### Benchmark: cómo se midieron los números

**Dónde y qué.** Rama `next` (NetherGames `stable` + Fenix, PocketMine 5.51.2-dev, Bedrock 26.60), ejecutada desde el
código fuente con el PHP 8.4.28 de axolotl-pm (con `ext-webrtc`, NetherNet activo), en un Ryzen 9 9950X (16 núcleos /
32 hilos, 32 GB de RAM, Windows 11). Por eso `settings.async-workers: auto` significa 30 workers en esta máquina.

**Carga.** `tools/fenix-bench/FenixBench.php` es un plugin de script que simula jugadores sin cliente de Minecraft:
cada jugador simulado tiene un cargador y un ticker de chunks igual que un `Player` real, pide chunks a
`chunk-sending.per-tick` en el mismo orden en espiral, envía cada chunk por el `ChunkCache` real (serialización y
compresión en los workers asíncronos, una vez por protocolo) y camina a 4,3 bloques/s, así que los chunks se cargan y
descargan sin parar. Carga por defecto: 10 jugadores a 160 bloques del spawn, el cliente pide 16 chunks, 60 mobs que se
mueven cada medio segundo, 300 objetos tirados, 1 protocolo. El mundo es fijo: semilla `20261128`, generado una vez
(10.882 chunks) y copiado de nuevo en cada ejecución. Cada ejecución: 20 s de calentamiento y 45 s medidos; cada
variante cambia una sola cosa y se ejecuta 3 veces (generación: 2); la tabla muestra la mediana. El tiempo de tick es la
medición propia del servidor, la CPU es el proceso entero (todos los hilos, 100% = un núcleo), RSS es la memoria del
proceso y "main MB" la memoria PHP del hilo principal.

**Lo que no puede medir.** No hay cliente real, así que el envío por red (ancho de banda, codificación de paquetes por
jugador, cifrado, `network.async-compression`, `network.batch-threshold`) no se ejercita; la compresión se mide aparte
con datos reales de chunks (abajo). En el mismo PC había otros programas: entre repeticiones el tick medio varía
alrededor de ±15%, así que diferencias menores son ruido. La memoria, los recuentos de chunks y los efectos grandes son
estables. Una primera pasada en la antigua rama `stable` (PHP 8.3, 23 ejecuciones) dio el mismo resultado: por defecto 7,2 ms, `tick-radius` 2 → 4,9 ms, 0 → 3,2 ms, 6 → 18,2 ms, distancia de visión dentro del ruido.

#### Ajustes (carga: jugadores caminando por un mundo ya generado)

La tabla es la misma que en la sección en inglés (los nombres de las variantes son los de los ajustes).

| Variant | Runs | ms/tick (mean) | vs default | p95 ms | worst ms | CPU % | RSS MB | main MB | loaded chunks | ticking chunks | generated |
|---|---|---|---|---|---|---|---|---|---|---|---|
| `defaults` | 3 | 7.00 | - | 13.5 | 69 | 20 | 3115 | 388 | 4543 | 358 | 0 |
| `view-distance=8` | 3 | 6.93 | -1% | 13.9 | 41 | 25 | 3061 | 360 | 2562 | 358 | 0 |
| `view-distance=6` | 3 | 6.14 | -12% | 11.9 | 38 | 21 | 3032 | 338 | 2034 | 358 | 0 |
| `view-distance=12` | 3 | 6.16 | -12% | 12.3 | 35 | 22 | 3090 | 376 | 3559 | 358 | 0 |
| `tick-radius=2` | 3 | 4.59 | -34% | 10.3 | 37 | 15 | 3066 | 342 | 4543 | 158 | 0 |
| `tick-radius=0` | 3 | 2.86 | -59% | 8.0 | 41 | 8 | 2872 | 156 | 4543 | 0 | 0 |
| `tick-radius=6` | 3 | 14.71 | +110% | 24.8 | 81 | 43 | 3214 | 492 | 4543 | 1317 | 0 |
| `blocks-per-subchunk=1` | 3 | 5.22 | -25% | 10.8 | 43 | 17 | 3114 | 388 | 4543 | 358 | 0 |
| `blocks-per-subchunk=10` | 3 | 10.00 | +43% | 17.1 | 57 | 27 | 3112 | 388 | 4543 | 358 | 0 |
| `per-tick=4` | 3 | 7.07 | +1% | 11.8 | 53 | 19 | 3111 | 386 | 4531 | 358 | 0 |
| `per-tick=16` | 3 | 7.57 | +8% | 17.4 | 62 | 27 | 3120 | 392 | 4543 | 358 | 0 |
| `compression-level=1` | 3 | 6.83 | -2% | 12.9 | 48 | 23 | 3116 | 388 | 4543 | 358 | 0 |
| `compression-level=7` | 3 | 6.55 | -6% | 11.7 | 48 | 21 | 3120 | 388 | 4543 | 358 | 0 |
| `async-workers=2` | 3 | 6.38 | -9% | 11.6 | 45 | 21 | 680 | 386 | 4543 | 358 | 0 |
| `async-workers=4` | 3 | 6.59 | -6% | 11.5 | 49 | 19 | 855 | 388 | 4543 | 358 | 0 |
| `async-workers=8` | 3 | 6.70 | -4% | 12.0 | 55 | 21 | 1203 | 388 | 4543 | 358 | 0 |
| `autosave-every-30s` | 3 | 6.73 | -4% | 12.0 | 102 | 20 | 3117 | 384 | 4543 | 358 | 0 |
| `auto-save=off` | 3 | 6.45 | -8% | 11.8 | 48 | 22 | 3119 | 388 | 4543 | 358 | 0 |
| `gc-period=1200` | 3 | 6.76 | -3% | 12.1 | 190 | 28 | 2980 | 368 | 4543 | 358 | 0 |
| `no-entities` | 3 | 4.91 | -30% | 10.2 | 41 | 19 | 3115 | 386 | 4543 | 358 | 0 |
| `mobs=300` | 3 | 12.06 | +72% | 19.4 | 58 | 34 | 3115 | 392 | 4543 | 358 | 0 |
| `items=2000` | 3 | 10.60 | +51% | 17.7 | 82 | 31 | 3122 | 396 | 4543 | 358 | 0 |
| `protocols=3` | 3 | 7.12 | +2% | 13.9 | 72 | 26 | 3525 | 416 | 4543 | 358 | 0 |
| `players-standing` | 3 | 6.44 | -8% | 8.1 | 33 | 13 | 2898 | 198 | 2179 | 343 | 0 |

#### Terreno nuevo (jugadores a 10 bloques/s en un mundo vacío con la misma semilla)

| Variant | Runs | ms/tick (mean) | vs default | p95 ms | worst ms | CPU % | RSS MB | main MB | loaded chunks | ticking chunks | generated |
|---|---|---|---|---|---|---|---|---|---|---|---|
| `gen-defaults` | 2 | 11.06 | - | 23.1 | 86 | 143 | 3291 | 691 | 9109 | 356 | 6044 |
| `gen-population-queue=8` | 2 | 9.98 | -10% | 19.5 | 81 | 149 | 3580 | 689 | 9109 | 356 | 6044 |
| `gen-population-queue=128` | 2 | 9.54 | -14% | 18.9 | 78 | 140 | 3623 | 689 | 9115 | 356 | 6044 |
| `gen-async-workers=2` | 2 | 9.41 | -15% | 13.9 | 85 | 122 | 1123 | 691 | 9086 | 344 | 6136 |
| `gen-async-workers=4` | 2 | 9.24 | -16% | 16.8 | 72 | 122 | 1304 | 688 | 9105 | 355 | 6037 |
| `gen-async-workers=8` | 2 | 9.14 | -17% | 17.5 | 79 | 122 | 1666 | 689 | 9113 | 356 | 6042 |
| `gen-view-distance=8` | 2 | 8.62 | -22% | 17.3 | 55 | 108 | 3442 | 588 | 5617 | 356 | 4204 |

#### Extra variants (same load as the settings table) / Variantes extra (misma carga que la tabla de ajustes)

| Variant | Runs | ms/tick (mean) | vs default | p95 ms | worst ms | CPU % | RSS MB | main MB | loaded chunks | ticking chunks | generated |
|---|---|---|---|---|---|---|---|---|---|---|---|
| `defaults` | 3 | 7.00 | - | 13.5 | 69 | 20 | 3115 | 388 | 4543 | 358 | 0 |
| `view-distance=10` | 2 | 6.24 | -11% | 11.5 | 41 | 20 | 3075 | 374 | 3079 | 358 | 0 |
| `compression-level=6` | 2 | 6.21 | -11% | 11.2 | 48 | 21 | 3107 | 389 | 4543 | 358 | 0 |
| `async-compression=false` | 2 | 6.23 | -11% | 11.6 | 51 | 25 | 3106 | 388 | 4543 | 358 | 0 |

These three ran an hour later, when the PC was quieter: all three are ~11% faster than `defaults` by the same amount, so that difference is drift, not an effect. / Estas tres se ejecutaron una hora después, con el PC más tranquilo: las tres salen ~11% más rápidas que `defaults` en la misma medida, así que esa diferencia es deriva, no un efecto.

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

#### Los perfiles con la misma carga (con timings activos, así que todo sale un poco más alto)

| Profile | ms/tick | vs no profile | p95 ms | worst ms | CPU % | RSS MB | vs no profile | loaded chunks | random ticking ms | entities ms | chunk loading ms |
|---|---|---|---|---|---|---|---|---|---|---|---|
| (none) | 6.67 | - | 11.7 | 47 | 25 | 3108 | - | 4543 | 3.13 | 2.07 | 0.85 |
| `lobby` | 2.83 | -58% | 7.1 | 30 | 6 | 560 | -82% | 2034 | 0.00 | 1.99 | 0.53 |
| `minigames` | 3.00 | -55% | 7.5 | 29 | 6 | 573 | -82% | 2562 | 0.00 | 2.05 | 0.62 |
| `survival` | 6.32 | -5% | 11.1 | 42 | 21 | 1165 | -63% | 3079 | 3.13 | 2.10 | 0.68 |
| `low-resources` | 4.62 | -31% | 9.1 | 37 | 14 | 558 | -82% | 2034 | 1.49 | 2.12 | 0.55 |

#### Volar sobre terreno nuevo: un límite que ningún ajuste arregla

Con los 10 jugadores a 40 bloques/s (velocidad de élitros) sobre un mundo vacío, el servidor se quedó sin memoria en el
hilo principal (`memory.main-hard-limit` 1024 MB, "Allowed memory size … exhausted" en `PopulationTask`) y se cayó a los
30-40 s en **todas** las configuraciones probadas: 2, 8 y 30 workers con distancia 16, 8 workers con 10, 2 workers con 6
y 4 workers con 8 (12 ejecuciones; los 6 volcados de error que se guardaron muestran el mismo error). Las peticiones de generación llegan más rápido
de lo que cualquier número de workers las termina y los chunks pendientes se acumulan en memoria; ni el número de
workers, ni la distancia de visión, ni el tamaño de la cola de población cambian el resultado, así que ningún perfil
puede evitarlo. Los jugadores simulados nunca frenan como lo hace un cliente real con una conexión real, así que habría
que confirmarlo con clientes reales antes de cambiar código; mientras tanto, el consejo para mundos abiertos es el de
siempre: pre-generar el mapa o usar un borde de mundo. Queda como tarea pendiente en el PR.

#### Comprobación sobre la base final

`next` avanzó mientras corría el benchmark (actualizador, workflows, asistente, enganches de arranque). Se repitieron
cinco variantes clave (2 veces cada una) sobre el código exacto de este cambio; los resultados coinciden con las tablas
de arriba dentro del ruido. Las dos filas de perfiles tienen los timings activos, las otras tres no.

| Variant | Runs | ms/tick (mean) | vs default | p95 ms | worst ms | CPU % | RSS MB | main MB | loaded chunks | ticking chunks | generated |
|---|---|---|---|---|---|---|---|---|---|---|---|
| `defaults` | 2 | 6.09 | - | 11.1 | 51 | 22 | 3112 | 391 | 4543 | 358 | 0 |
| `tick-radius=0` | 2 | 2.68 | -56% | 7.1 | 37 | 6 | 2869 | 156 | 4543 | 0 | 0 |
| `async-workers=4` | 2 | 5.81 | -5% | 10.7 | 43 | 17 | 850 | 387 | 4543 | 358 | 0 |
| `profile=lobby` | 2 | 2.85 | -53% | 7.2 | 46 | 7 | 559 | 128 | 2034 | 0 | 0 |
| `profile=survival` | 2 | 6.28 | +3% | 11.0 | 41 | 20 | 1164 | 370 | 3079 | 358 | 0 |

#### Qué importó y qué no

- **El tick aleatorio de bloques es el mayor coste.** `chunk-ticking.tick-radius` de 3 a 0 bajó el tiempo de tick un
  59% y la memoria del hilo principal un 60%; de 3 a 2, un 34%; con 6 lo duplicó con creces.
  `blocks-per-subchunk-per-tick` en 1 bajó un 25%; en 10 subió un 43%. Por eso `lobby` y `minigames` lo apagan y
  `low-resources` lo reduce. Apagarlo solo para césped y hojas (`disable-block-ticking`) movió menos que el ruido (−9%),
  así que ningún perfil lo usa.
- **Los workers asíncronos cuestan memoria, no velocidad.** Cada worker que ha trabajado ocupa ~85 MB: 30 workers
  3,1 GB, 8 workers 1,2 GB, 4 workers 0,85 GB, 2 workers 0,68 GB, sin ticks más lentos. Incluso generando terreno nuevo
  para jugadores a 10 bloques/s, 2 workers bastaron (mismos chunks generados, mismos TPS). Un servidor vacío usa 153 MB
  porque los workers solo arrancan cuando hacen falta.
- **Las entidades cuestan lo esperable.** 60 mobs en movimiento + 300 objetos costaron ~2 ms por tick; 240 mobs más,
  +5 ms (≈0,02 ms por mob); 1.700 objetos más, +3,6 ms (≈0,002 ms por objeto). Ningún ajuste existente los limita, así
  que `/perf check` los señala.
- **La distancia de visión cambia la memoria y los datos enviados, no el tick aquí.** De 16 a 6 se cargaron un 55% menos
  de chunks, el hilo principal usó 50 MB menos (≈0,02 MB por chunk, la cifra que usa `/perf check` para "memoria por
  mundo") y se generó un 30% menos de terreno nuevo, pero el tick medio no se movió más allá del ruido. La ganancia real
  es ancho de banda y carga del cliente, que este benchmark no ve, así que los perfiles la bajan con moderación.
- **Servir tres versiones de cliente a la vez** costó +410 MB y +6% de CPU (cada chunk se codifica una vez por
  protocolo), sin cambio en el tiempo de tick.
- **No importó (dentro del ruido):** `chunk-sending.per-tick` 4/8 (con 16 el tick del percentil 95 subió de 13,5 a
  17,4 ms), `network.compression-level` 1/6/7 para el tiempo de tick (la compresión va en los workers), `auto-save`
  activado/desactivado, `ticks-per.autosave`, `memory.garbage-collection.period`,
  `chunk-generation.population-queue-size` 8/32/128. Guardar cada 30 s o recolectar basura cada minuto solo alargó el
  peor tick (102 ms y 190 ms), así que se mantienen los valores por defecto.

#### Valores por defecto de upstream en revisión ("Operational defaults for small self-hosted servers")

| Cambio en `next` | Medido | Veredicto |
|---|---|---|
| `network.compression-level` 6 → 4 | Chunks reales: el nivel 4 cuesta 0,025 ms y deja 999 bytes por chunk, el nivel 6 0,035 ms y 926 bytes. Los 0,01 ms de más corren en un worker asíncrono; a 160 chunks/s son 1,6 ms de worker por segundo. Sin efecto en el tiempo de tick (1/6/7 dentro del ruido). | **No compensa la diferencia con upstream.** El nivel 6 envía un 7% menos de datos por un coste que nadie notará; volver al 6 de upstream quita una diferencia. El comentario antiguo ("95% de la compresión con el 60% de la CPU") es más o menos cierto (93% / 71%), pero el coste absoluto es mínimo. |
| `network.async-compression` false → true | No se puede medir aquí: solo afecta a paquetes enviados a sesiones de red reales, y el benchmark no tiene (los chunks siempre se comprimen en los workers). `async-compression=false` quedó dentro del ruido, como era de esperar. | **Sin pruebas en ningún sentido.** Que quede fuera salvo que alguien lo mida con clientes reales. |
| `chunk-sending.per-tick` 4 → 8 | Sin cambio en el tick medio (7,07 frente a 7,00 ms); percentil 95 de 11,8 frente a 13,5 ms, dentro del ruido; con 16 subió a 17,4 ms. La ventaja (el doble de chunks por segundo al entrar un jugador) necesita clientes reales para medirse. | **Sin coste medido, ventaja sin medir.** Inofensivo; mantenerlo solo si se valora que el mundo cargue antes al entrar. |
| Reutilización de buffers en `NetworkSession` / `StandardPacketBroadcaster` | No se ejercita: la codificación de paquetes por jugador necesita sesiones reales. | **Sin pruebas.** Queda fuera. |
| Nivel de log de `GarbageCollectorManager` | Solo cambia el log; el GC es el mismo. `gc-period=1200` mostró pausas de GC de hasta 190 ms, así que ver los GC lentos en el log es útil, pero no es un cambio de rendimiento. | **No es un cambio de rendimiento.** Decide el dueño. |

#### Ajustes nuevos

No se añadió ningún ajuste nuevo. Los dos costes reales que encontró el benchmark y que ningún perfil arregla del todo:

1. **`settings.async-workers: auto` en máquinas grandes.** La fórmula de upstream es "hilos de CPU − 2", así que un PC de
   32 hilos recibe 30 workers y ~3,1 GB de memoria en cuanto todos han trabajado, mientras que con 2-8 workers bastó
   para todo lo medido (incluida la generación a 10 bloques/s; a 40 bloques/s todas las cantidades de workers se cayeron, ver arriba). El ajuste ya existe, por eso lo usan los
   perfiles, pero el valor por defecto sigue siendo caro para quien no elige perfil. Propuesta (sin implementar,
   necesita un enganche en `Server.php` y una clave nueva en `pocketmine.yml`): limitar `auto` a 8 workers. Ahorro:
   ~1,9 GB en esta máquina.
2. **Entidades.** ≈0,02 ms por mob en movimiento y ≈0,002 ms por objeto tirado en cada tick, sin límite en el núcleo.
   Un límite o un tiempo de desaparición más corto cambian la jugabilidad, así que corresponden a un plugin (tipo
   clear-lag); `/perf check` muestra los recuentos por mundo y nombra el tipo de entidad dominante.

### Para desarrolladores

- Código: `src/fenix/performance/` (perfiles, overlay, comando, diagnóstico). Datos:
  `resources/fenix/performance-profiles/*.yml`. Textos: `resources/fenix-translations/{eng,spa}.ini`
  (`pocketmine.fenix.performance.*`). Tests: `tests/phpunit/fenix/performance/`. Benchmark: `tools/fenix-bench/`.
- Enganches en archivos de upstream (una línea cada uno, marcados con `//Fenix:`), para volver a aplicar tras fusionar
  upstream:
  - `src/ServerConfigGroup.php`: `getProperty()`, `getConfigString()`, `getConfigInt()`, `getConfigBool()` piden el
    valor a `ProfileOverlay` (4 líneas).
  - `src/command/defaults/TimingsCommand.php`: el host de subida pasa por `TimingsHost::resolve()` (1 línea).
  - El comando y su permiso se registran en el archivo propio de Fenix `src/fenix/FenixCommands.php`; no se toca ningún
    otro archivo de upstream.
- La revisión obtiene su llamada en cada tick registrándose como `NetworkInterface` mientras dura (API pública, sin
  editar `src/network`).
- API para el asistente del primer arranque (o plugins): `pocketmine\fenix\performance\PerformanceProfiles`:
  `getAll()`, `get($nombre)`, `recommend(GameMode $gameMode, int $maxPlayers, ?int $totalRamMb, ?int $cores)`,
  `select(Config $serverProperties, ?string $nombre)` (quien llama guarda) y `getSelected(Config)`.
  `ProfileOverlay::preview($dataPath, $nombre)` dice qué cambiaría un perfil sin escribir nada.
- Ejecutar el benchmark: `php tools/fenix-bench/run.php --work=<carpeta fuera del repo> --suite=settings`
  (suites: `settings`, `generation`, `profiles`, `idle`; `--list` muestra las variantes).
