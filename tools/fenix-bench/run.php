<?php

/*
 *
 *  ____            _        _   __  __ _                  __  __ ____
 * |  _ \ ___   ___| | _____| |_|  \/  (_)_ __   ___      |  \/  |  _ \
 * | |_) / _ \ / __| |/ / _ \ __| |\/| | | '_ \ / _ \_____| |\/| | |_) |
 * |  __/ (_) | (__|   <  __/ |_| |  | | | | | |  __/_____| |  | |  __/
 * |_|   \___/ \___|_|\_\___|\__|_|  |_|_|_| |_|\___|     |_|  |_|_|
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU Lesser General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * @author PocketMine Team
 * @link http://www.pocketmine.net/
 *
 *
 */

declare(strict_types=1);

/**
 * PocketMine-Fenix benchmark driver.
 *
 * Usage:
 *   php tools/fenix-bench/run.php --work=<dir> [--suite=settings] [--only=a,b] [--repeat=3] [--warmup=20] [--measure=60] [--port=19182]
 *       [--movement=wall|tick]
 *
 * --movement=wall (default): simulated players move `speed` x 20 blocks per second of real time whatever the TPS, and
 * --warmup / --measure are seconds of real time. --movement=tick: the mode used before 2026-12-13, `speed` blocks per
 * tick and durations in ticks, so players slow down when the server does (a "40 blocks/s" run at 8 TPS really moved
 * at 16 blocks/s). Every result has speed_set_bps and speed_effective_bps.
 *
 * For every variant of the chosen suite it creates a fresh server folder under <work>, copies the fixed benchmark world
 * into it (generated once, seed 20261128), writes pocketmine.yml / server.properties with the variant's overrides,
 * starts the server from source with the FenixBench script plugin and collects the JSON result. A Markdown table with
 * the median of every metric is printed at the end and written to <work>/results.md (raw runs in results.json).
 *
 * Variants with "expect" are regression checks: the run must finish (no crash) and, when traced, the main thread's
 * memory must stay below expect.max_mem_mb for the whole run. Any failed check makes the script exit with code 2.
 * Example: php tools/fenix-bench/run.php --work=<dir> --suite=oom-long --repeat=1 (5 minutes per variant).
 */

$root = dirname(__DIR__, 2);
$opts = getopt("", ["work:", "suite::", "only::", "repeat::", "warmup::", "measure::", "cores::", "port::", "movement::", "interleave", "list"]);

/**
 * @param array<string, mixed> $opts
 */
function option(array $opts, string $key, string $default) : string{
	$value = $opts[$key] ?? null;
	return is_string($value) ? $value : $default;
}

$work = option($opts, "work", "");
$suiteName = option($opts, "suite", "settings");
$repeat = (int) option($opts, "repeat", "3");
$warmup = option($opts, "warmup", "20");
$measure = option($opts, "measure", "60");
$only = isset($opts["only"]) ? explode(",", option($opts, "only", ""), 256) : null;
// --cores=N: behave like a machine with N cores: the process may only use the first N CPUs, and every variant gets
// settings.async-workers = what `auto` gives on N cores (PocketMine reads the real core count, which cannot be faked),
// which is also exactly what a profile's worker cap ends up with there.
$cores = (int) option($opts, "cores", "0");
// --interleave: run every variant once, then every variant again..., so slow drift hits all variants alike
$interleave = isset($opts["interleave"]);
// --port=N: server port of the benchmark servers (N and N+1 for IPv6), to run two benchmarks side by side
define("BENCH_PORT", (int) option($opts, "port", "19182"));
const WORK_MARKER = ".fenix-bench-work";
$movement = option($opts, "movement", "wall");
if($movement !== "wall" && $movement !== "tick"){
	fwrite(STDERR, "--movement must be wall or tick\n");
	exit(1);
}

const SEED = "20261128";

/*
 * Base load: 10 simulated players walking (4.3 blocks/s) 160 blocks around spawn, client asking for 16 chunks,
 * 60 wandering mobs and 300 dropped items, one protocol. Each variant changes exactly one thing.
 */
$base = ["players" => "10", "spread" => "160", "speed" => "0.2158", "client-radius" => "16", "entities" => "60", "items" => "300", "protocols" => "1", "fresh" => "0", "movement" => $movement];

/**
 * Suite name => variant name => what the variant changes against $base. Every part is optional:
 * - bench: --fenixbench.* options of the FenixBench plugin (strings, merged over $base)
 * - yml: pocketmine.yml overrides, nested keys written "a.b.c"
 * - props: server.properties overrides
 * - expect: makes the variant a regression check (see the top of this file)
 *
 * @return array<string, array<string, array{bench?: array<string, string>, yml?: array<string, mixed>, props?: array<string, string|int|float|bool>, expect?: array{max_mem_mb?: int}}>>
 */
function benchmarkSuites() : array{
	return [
		"settings" => [
			"defaults" => [],
			"view-distance=8" => ["props" => ["view-distance" => 8]],
			"view-distance=6" => ["props" => ["view-distance" => 6]],
			"view-distance=10" => ["props" => ["view-distance" => 10]],
			"view-distance=12" => ["props" => ["view-distance" => 12]],
			"tick-radius=2" => ["yml" => ["chunk-ticking.tick-radius" => 2]],
			"tick-radius=0" => ["yml" => ["chunk-ticking.tick-radius" => 0]],
			"tick-radius=6" => ["yml" => ["chunk-ticking.tick-radius" => 6]],
			"blocks-per-subchunk=1" => ["yml" => ["chunk-ticking.blocks-per-subchunk-per-tick" => 1]],
			"blocks-per-subchunk=10" => ["yml" => ["chunk-ticking.blocks-per-subchunk-per-tick" => 10]],
			"disable-ticking=grass,leaves" => ["yml" => ["chunk-ticking.disable-block-ticking" => ["grass", "oak_leaves", "birch_leaves", "spruce_leaves", "jungle_leaves", "acacia_leaves", "dark_oak_leaves"]]],
			"per-tick=4" => ["yml" => ["chunk-sending.per-tick" => 4]],
			"per-tick=16" => ["yml" => ["chunk-sending.per-tick" => 16]],
			"compression-level=1" => ["yml" => ["network.compression-level" => 1]],
			"compression-level=6" => ["yml" => ["network.compression-level" => 6]],
			"compression-level=7" => ["yml" => ["network.compression-level" => 7]],
			"async-compression=false" => ["yml" => ["network.async-compression" => false]],
			"async-workers=2" => ["yml" => ["settings.async-workers" => 2]],
			"async-workers=4" => ["yml" => ["settings.async-workers" => 4]],
			"async-workers=8" => ["yml" => ["settings.async-workers" => 8]],
			"autosave-every-30s" => ["yml" => ["ticks-per.autosave" => 600]],
			"auto-save=off" => ["props" => ["auto-save" => "off"]],
			"gc-period=1200" => ["yml" => ["memory.garbage-collection.period" => 1200]],
			"no-entities" => ["bench" => ["entities" => "0", "items" => "0"]],
			"mobs=300" => ["bench" => ["entities" => "300"]],
			"items=2000" => ["bench" => ["items" => "2000"]],
			"protocols=3" => ["bench" => ["protocols" => "3"]],
			"players-standing" => ["bench" => ["speed" => "0"]],
		],
		"generation" => [
			"gen-defaults" => ["bench" => ["fresh" => "1", "speed" => "0.5"]],
			"gen-population-queue=8" => ["bench" => ["fresh" => "1", "speed" => "0.5"], "yml" => ["chunk-generation.population-queue-size" => 8]],
			"gen-population-queue=128" => ["bench" => ["fresh" => "1", "speed" => "0.5"], "yml" => ["chunk-generation.population-queue-size" => 128]],
			"gen-async-workers=2" => ["bench" => ["fresh" => "1", "speed" => "0.5"], "yml" => ["settings.async-workers" => 2]],
			"gen-async-workers=4" => ["bench" => ["fresh" => "1", "speed" => "0.5"], "yml" => ["settings.async-workers" => 4]],
			"gen-async-workers=8" => ["bench" => ["fresh" => "1", "speed" => "0.5"], "yml" => ["settings.async-workers" => 8]],
			"gen-view-distance=8" => ["bench" => ["fresh" => "1", "speed" => "0.5"], "props" => ["view-distance" => 8]],
		],
		// Needs a Fenix build that has the profiles (src/fenix). Timings are on in this suite to get the breakdown.
		"profiles" => [
			"no-profile" => ["bench" => ["timings" => "1"]],
			"profile=lobby" => ["bench" => ["timings" => "1"], "props" => ["performance-profile" => "lobby"]],
			"profile=minigames" => ["bench" => ["timings" => "1"], "props" => ["performance-profile" => "minigames"]],
			"profile=survival" => ["bench" => ["timings" => "1"], "props" => ["performance-profile" => "survival"]],
			"profile=low-resources" => ["bench" => ["timings" => "1"], "props" => ["performance-profile" => "low-resources"]],
		],
		// Variants added after the first full run (also part of "settings").
		"extra" => [
			"view-distance=10" => ["props" => ["view-distance" => 10]],
			"compression-level=6" => ["yml" => ["network.compression-level" => 6]],
			"async-compression=false" => ["yml" => ["network.async-compression" => false]],
			"gen-fast-workers=2" => ["bench" => ["fresh" => "1", "speed" => "2.0"], "yml" => ["settings.async-workers" => 2]],
			"gen-fast-workers=8" => ["bench" => ["fresh" => "1", "speed" => "2.0"], "yml" => ["settings.async-workers" => 8]],
			"gen-fast-workers=auto" => ["bench" => ["fresh" => "1", "speed" => "2.0"]],
		],
		// Players flying at 40 blocks/s over new terrain, at the view distances the profiles use.
		"fastgen" => [
			"gen-fast-view=10-workers=8" => ["bench" => ["fresh" => "1", "speed" => "2.0"], "props" => ["view-distance" => 10], "yml" => ["settings.async-workers" => 8]],
			"gen-fast-view=6-workers=2" => ["bench" => ["fresh" => "1", "speed" => "2.0"], "props" => ["view-distance" => 6], "yml" => ["settings.async-workers" => 2]],
			"gen-fast-view=8-workers=4" => ["bench" => ["fresh" => "1", "speed" => "2.0"], "props" => ["view-distance" => 8], "yml" => ["settings.async-workers" => 4]],
		],
		// Out-of-memory investigation: players over an empty world, memory and World bookkeeping traced every second.
		// --fenixbench.* options given on the command line of run.php are not passed on; use the variants below.
		"oom" => [
			"fly40-p10" => ["bench" => ["fresh" => "1", "speed" => "2.0", "trace" => "1", "entities" => "0", "items" => "0"]],
		],
		// Regression check for the fast-travel crash (ChunkMemoryGuard): players flying apart over an empty world for
		// 5 minutes. Measured 2026-12-13 (peak memory PHP allocated, limit 1024 MB): p10-v40-long crashes after 21 s without
		// the guard and peaked at 868 MB with it; p5-v34-long survives without the guard but reaches 948 MB (93%), and
		// peaked at 800 MB with it. The bounds sit ~6-10% above the guarded peaks and below the unguarded ones.
		// These use the old per-tick movement (pinned below): players slow down with the server, so the guarded p10-v40 run
		// really moved at ~16 blocks/s (8 TPS) and p5-v34 at ~31. At real 40 blocks/s see "oom-wall". The bounds were set
		// with the 1-2 s grace of the first version and were not re-measured after the grace became 1-10 s.
		"oom-long" => [
			"p10-v40-long" => ["bench" => ["fresh" => "1", "players" => "10", "speed" => "2.0", "trace" => "1", "entities" => "0", "items" => "0", "measure" => "300", "movement" => "tick"], "expect" => ["max_mem_mb" => 920]],
			"p5-v34-long" => ["bench" => ["fresh" => "1", "players" => "5", "speed" => "1.675", "trace" => "1", "entities" => "0", "items" => "0", "measure" => "300", "movement" => "tick"], "expect" => ["max_mem_mb" => 880]],
		],
		// The fast-travel evidence (2026-12-13, second review): players move by real time, so "40 blocks/s" is 40 blocks per
		// second even when the server falls behind. Guard on (defaults) and off, 3 minutes for p10-v40, 5 for p5-v34.
		"oom-wall" => [
			"p10-v40-3min-on" => ["bench" => ["fresh" => "1", "players" => "10", "speed" => "2.0", "trace" => "1", "entities" => "0", "items" => "0", "measure" => "180"]],
			"p10-v40-3min-off" => ["bench" => ["fresh" => "1", "players" => "10", "speed" => "2.0", "trace" => "1", "entities" => "0", "items" => "0", "measure" => "180"], "yml" => ["memory.chunk-memory-guard.enabled" => false]],
			"p5-v34-5min-on" => ["bench" => ["fresh" => "1", "players" => "5", "speed" => "1.675", "trace" => "1", "entities" => "0", "items" => "0", "measure" => "300"]],
			"p5-v34-5min-off" => ["bench" => ["fresh" => "1", "players" => "5", "speed" => "1.675", "trace" => "1", "entities" => "0", "items" => "0", "measure" => "300"], "yml" => ["memory.chunk-memory-guard.enabled" => false]],
		],
		// "Before" of oom-long: the same cases with the guard switched off through its setting (per-tick movement too).
		"oom-before" => [
			"p10-v40-off" => ["bench" => ["fresh" => "1", "players" => "10", "speed" => "2", "trace" => "1", "entities" => "0", "items" => "0", "movement" => "tick"], "yml" => ["memory.chunk-memory-guard.enabled" => false]],
			"p5-v34-long-off" => ["bench" => ["fresh" => "1", "players" => "5", "speed" => "1.675", "trace" => "1", "entities" => "0", "items" => "0", "measure" => "300", "movement" => "tick"], "yml" => ["memory.chunk-memory-guard.enabled" => false]],
		],
		// A server that stays above the guard's threshold for good (start-percent 10): players on the fixed world walking
		// back and forth (turning every 5 s), so chunks leave and re-enter their view all the time. Compare with the guard off.
		"oom-steady" => [
			"steady-guard-off" => ["bench" => ["reverse-every" => "100", "trace" => "1"], "yml" => ["memory.chunk-memory-guard.enabled" => false]],
			"steady-guard-always-on" => ["bench" => ["reverse-every" => "100", "trace" => "1"], "yml" => ["memory.chunk-memory-guard.start-percent" => 10, "memory.chunk-memory-guard.stop-percent" => 5]],
		],
		// Crash threshold: N players flying apart at V blocks/s over an empty world.
		"oom-matrix" => [
			"p1-v10" => ["bench" => ["fresh" => "1", "players" => "1", "speed" => "0.5", "trace" => "1", "entities" => "0", "items" => "0"]],
			"p1-v20" => ["bench" => ["fresh" => "1", "players" => "1", "speed" => "1", "trace" => "1", "entities" => "0", "items" => "0"]],
			"p1-v30" => ["bench" => ["fresh" => "1", "players" => "1", "speed" => "1.5", "trace" => "1", "entities" => "0", "items" => "0"]],
			"p1-v40" => ["bench" => ["fresh" => "1", "players" => "1", "speed" => "2", "trace" => "1", "entities" => "0", "items" => "0"]],
			"p2-v10" => ["bench" => ["fresh" => "1", "players" => "2", "speed" => "0.5", "trace" => "1", "entities" => "0", "items" => "0"]],
			"p2-v20" => ["bench" => ["fresh" => "1", "players" => "2", "speed" => "1", "trace" => "1", "entities" => "0", "items" => "0"]],
			"p2-v30" => ["bench" => ["fresh" => "1", "players" => "2", "speed" => "1.5", "trace" => "1", "entities" => "0", "items" => "0"]],
			"p2-v40" => ["bench" => ["fresh" => "1", "players" => "2", "speed" => "2", "trace" => "1", "entities" => "0", "items" => "0"]],
			"p5-v10" => ["bench" => ["fresh" => "1", "players" => "5", "speed" => "0.5", "trace" => "1", "entities" => "0", "items" => "0"]],
			"p5-v20" => ["bench" => ["fresh" => "1", "players" => "5", "speed" => "1", "trace" => "1", "entities" => "0", "items" => "0"]],
			"p5-v30" => ["bench" => ["fresh" => "1", "players" => "5", "speed" => "1.5", "trace" => "1", "entities" => "0", "items" => "0"]],
			"p5-v40" => ["bench" => ["fresh" => "1", "players" => "5", "speed" => "2", "trace" => "1", "entities" => "0", "items" => "0"]],
			"p10-v10" => ["bench" => ["fresh" => "1", "players" => "10", "speed" => "0.5", "trace" => "1", "entities" => "0", "items" => "0"]],
			"p10-v20" => ["bench" => ["fresh" => "1", "players" => "10", "speed" => "1", "trace" => "1", "entities" => "0", "items" => "0"]],
			"p10-v30" => ["bench" => ["fresh" => "1", "players" => "10", "speed" => "1.5", "trace" => "1", "entities" => "0", "items" => "0"]],
			"p10-v40" => ["bench" => ["fresh" => "1", "players" => "10", "speed" => "2", "trace" => "1", "entities" => "0", "items" => "0"]],
		],
		"compression" => [
			"compression-microbench" => ["bench" => ["compressbench" => "1", "entities" => "0", "items" => "0"]],
		],
		// The profiles on a small machine: run with --cores=2 or --cores=4 (and --interleave). All with timings on.
		"small" => [
			"no-profile" => ["bench" => ["timings" => "1"]],
			"profile=lobby" => ["bench" => ["timings" => "1"], "props" => ["performance-profile" => "lobby"]],
			"profile=minigames" => ["bench" => ["timings" => "1"], "props" => ["performance-profile" => "minigames"]],
			"profile=survival" => ["bench" => ["timings" => "1"], "props" => ["performance-profile" => "survival"]],
			"profile=low-resources" => ["bench" => ["timings" => "1"], "props" => ["performance-profile" => "low-resources"]],
			"tick-radius=0" => ["bench" => ["timings" => "1"], "yml" => ["chunk-ticking.tick-radius" => 0]],
		],
		"idle" => [
			"idle-empty" => ["bench" => ["players" => "0", "entities" => "0", "items" => "0"]],
		],
	];
}

$suites = benchmarkSuites();

if(isset($opts["list"])){
	foreach(array_keys($suites) as $name){
		echo $name . ": " . implode(", ", array_keys($suites[$name])) . "\n";
	}
	exit(0);
}
if($work === ""){
	fwrite(STDERR, "--work=<dir> is required (use a folder outside the repository)\n");
	exit(1);
}
$suite = $suites[$suiteName] ?? null;
if($suite === null){
	fwrite(STDERR, "Unknown suite $suiteName\n");
	exit(1);
}

// refuse to write into (and later delete inside) a folder this script did not create
if(is_dir($work) && count(entries($work)) > 0 && !is_file("$work/" . WORK_MARKER)){
	fwrite(STDERR, "$work is not empty and was not created by run.php; use a new, dedicated folder\n");
	exit(1);
}
@mkdir($work, 0777, true);
@touch("$work/" . WORK_MARKER);
$realWork = realpath($work);
if($realWork === false){
	fwrite(STDERR, "Cannot create $work\n");
	exit(1);
}
$work = $realWork;

/**
 * @return string[]
 * @phpstan-return list<string>
 */
function entries(string $dir) : array{
	$files = scandir($dir);
	return $files === false ? [] : array_values(array_filter($files, fn(string $f) : bool => $f !== "." && $f !== ".."));
}

function rcopy(string $src, string $dst) : void{
	@mkdir($dst, 0777, true);
	foreach(entries($src) as $f){
		is_dir("$src/$f") ? rcopy("$src/$f", "$dst/$f") : copy("$src/$f", "$dst/$f");
	}
}

function rrmdir(string $dir) : void{
	if(!is_dir($dir)){
		return;
	}
	foreach(entries($dir) as $f){
		// never follow a link out of the folder: remove the link itself
		if(is_link("$dir/$f")){
			// Linux removes a link to a directory with unlink(), Windows needs rmdir() for a directory junction
			if(!@unlink("$dir/$f")){
				@rmdir("$dir/$f");
			}
			continue;
		}
		is_dir("$dir/$f") ? rrmdir("$dir/$f") : unlink("$dir/$f");
	}
	rmdir($dir);
}

/**
 * @param mixed[]  $data
 * @param string[] $path
 * @phpstan-param array<mixed> $data
 * @phpstan-param list<string> $path
 * @phpstan-return array<mixed>
 */
function setNested(array $data, array $path, mixed $value) : array{
	$key = array_shift($path);
	if($key === null){
		return $data;
	}
	if(count($path) === 0){
		$data[$key] = $value;
		return $data;
	}
	$child = $data[$key] ?? [];
	$data[$key] = setNested(is_array($child) ? $child : [], $path, $value);
	return $data;
}

/**
 * @param array<string, mixed>                 $yml   nested pocketmine.yml keys ("a.b.c") => value
 * @param array<string, string|int|float|bool> $props server.properties overrides
 */
function writeServer(string $root, string $dir, array $yml, array $props) : void{
	@mkdir("$dir/plugins", 0777, true);
	copy(__DIR__ . "/FenixBench.php", "$dir/plugins/FenixBench.php");
	touch("$dir/fenix-bench.marker");
	$config = yaml_parse_file("$root/resources/pocketmine.yml");
	if(!is_array($config)){
		throw new RuntimeException("Cannot read resources/pocketmine.yml");
	}
	foreach(array_keys($yml) as $key){
		$config = setNested($config, explode(".", $key, 16), $yml[$key]);
	}
	file_put_contents("$dir/pocketmine.yml", yaml_emit($config));
	$properties = array_merge([
		"motd" => "FenixBench", "server-port" => BENCH_PORT, "server-portv6" => BENCH_PORT + 1, "enable-ipv6" => "off", "enable-query" => "off",
		"level-name" => "world", "level-seed" => SEED, "level-type" => "DEFAULT", "view-distance" => 16, "auto-save" => "on",
		"xbox-auth" => "off", "language" => "eng", "max-players" => 50,
	], $props);
	$lines = ["#Properties Config file"];
	foreach(array_keys($properties) as $k){
		$v = $properties[$k];
		$lines[] = "$k=" . (is_bool($v) ? ($v ? "on" : "off") : (string) $v);
	}
	file_put_contents("$dir/server.properties", implode("\n", $lines) . "\n");
}

/**
 * @param array<string, string> $bench
 * @return array<string, mixed>|null
 */
function runServer(string $root, string $dir, array $bench, string $label, int $cores = 0) : ?array{
	$out = "$dir/result.json";
	@unlink($out);
	$cmd = [PHP_BINARY, "$root/src/PocketMine.php", "--no-wizard", "--disable-ansi", "--disable-readline",
		"--data=$dir", "--plugins=$dir/plugins", "--console.enable-input=0", "--console.title-tick=0",
		"--anonymous-statistics.enabled=0", "--settings.enable-dev-builds=1", "--auto-report.enabled=0", "--auto-updater.enabled=0", "--fenixbench.out=$out"];
	foreach(array_keys($bench) as $k){
		$cmd[] = "--fenixbench.$k=" . $bench[$k];
	}
	$env = null;
	if($cores > 0){
		if(PHP_OS_FAMILY !== "Windows"){
			$cmd = array_merge(["taskset", "-c", "0-" . ($cores - 1)], $cmd);
		}
	}
	$start = microtime(true);
	$proc = proc_open($cmd, [0 => ["pipe", "r"], 1 => ["file", "$dir/stdout.log", "w"], 2 => ["file", "$dir/stderr.log", "w"]], $pipes, $root, $env);
	if(!is_resource($proc)){
		return null;
	}
	fclose($pipes[0]);
	if($cores > 0 && PHP_OS_FAMILY === "Windows"){
		// Windows: restrict the whole process (every thread, including async workers started later) to the first N CPUs
		$pid = proc_get_status($proc)["pid"];
		$mask = (1 << $cores) - 1;
		shell_exec("powershell -NoProfile -Command \"(Get-Process -Id $pid).ProcessorAffinity = $mask\"");
	}
	// the measurement counts ticks, so an overloaded server needs longer than the nominal seconds: allow 3x
	$limit = ((float) ($bench["warmup"] ?? "0") + (float) ($bench["measure"] ?? "0")) * 3 + 240;
	while(proc_get_status($proc)["running"]){
		if(microtime(true) - $start > $limit){
			fwrite(STDERR, "  [$label] timeout, killing\n");
			proc_terminate($proc);
			break;
		}
		usleep(250_000);
	}
	proc_close($proc);
	$traceMax = traceMaxMemory("$dir/trace.csv");
	if(is_file("$dir/trace.csv")){
		@mkdir(dirname($dir) . "/traces", 0777, true);
		@copy("$dir/trace.csv", dirname($dir) . "/traces/" . preg_replace('/[^a-z0-9=.-]+/i', "_", $label) . "-" . date("His") . ".csv");
	}
	if(!is_file($out)){
		// keep the log and any crash dump: the run folder is recreated for the next run
		$keep = dirname($dir) . "/failed/" . preg_replace('/[^a-z0-9=.-]+/i', "_", $label) . "-" . date("His");
		@mkdir($keep, 0777, true);
		@copy("$dir/stdout.log", "$keep/stdout.log");
		$dumps = glob("$dir/crashdumps/*");
		foreach($dumps === false ? [] : $dumps as $dump){
			@copy($dump, "$keep/" . basename($dump));
		}
		fwrite(STDERR, "  [$label] no result, log kept in $keep\n");
		return null;
	}
	$decoded = json_decode((string) file_get_contents($out), true);
	if(!is_array($decoded)){
		return null;
	}
	$result = [];
	foreach(array_keys($decoded) as $key){
		$result[(string) $key] = $decoded[$key];
	}
	if($traceMax !== null){
		$result["trace_mem_max_mb"] = $traceMax;
	}
	return $result;
}

/** Highest main-thread memory PHP had allocated (mem_mb column) in a FenixBench trace, or null without a trace. */
function traceMaxMemory(string $file) : ?float{
	$lines = is_file($file) ? file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) : false;
	if($lines === false || count($lines) < 2){
		return null;
	}
	$max = 0.0;
	foreach(array_slice($lines, 1) as $line){
		$max = max($max, (float) (explode(",", $line, 3)[1] ?? "0"));
	}
	return $max;
}

/**
 * @param array<string, mixed> $run
 */
function metric(array $run, string $key) : float{
	$v = $run[$key] ?? 0;
	return is_int($v) || is_float($v) ? (float) $v : 0.0;
}

/**
 * @return array<string, list<array<string, mixed>>>
 */
function loadResults(string $file) : array{
	$data = is_file($file) ? json_decode((string) file_get_contents($file), true) : null;
	$result = [];
	if(is_array($data)){
		foreach(array_keys($data) as $name){
			$runs = $data[$name];
			$list = [];
			if(is_array($runs)){
				foreach($runs as $run){
					if(is_array($run)){
						$entry = [];
						foreach(array_keys($run) as $key){
							$entry[(string) $key] = $run[$key]; //JSON object keys; numeric ones decode as int
						}
						$list[] = $entry;
					}
				}
			}
			$result[(string) $name] = $list;
		}
	}
	return $result;
}

$names = array_values(array_filter(array_keys($suite), fn(string $n) : bool => $only === null || in_array($n, $only, true)));

// 1. The fixed world: generated once with a fixed seed by standing players with a big radius (about 4 minutes), only
// when a variant runs on it (variants with fresh=1 start from an empty world).
$template = "$work/template-world";
$needsTemplate = false;
foreach($names as $name){
	$needsTemplate = $needsTemplate || (($suite[$name]["bench"]["fresh"] ?? $base["fresh"]) !== "1");
}
if($needsTemplate && !is_dir("$template/worlds/world/db")){
	echo "Generating fixed benchmark world (seed " . SEED . ")...\n";
	rrmdir($template);
	writeServer($root, $template, ["chunk-generation.population-queue-size" => 128, "memory.main-hard-limit" => 4096], ["view-distance" => 32]);
	$r = runServer($root, $template, array_merge($base, ["players" => "25", "spread" => "420", "speed" => "0", "client-radius" => "32", "entities" => "0", "items" => "0", "warmup" => "240", "measure" => "5"]), "template");
	if($r === null){
		exit(1);
	}
	echo "  generated, " . metric($r, "chunks_loaded_now") . " chunks loaded at end\n";
}

$all = loadResults("$work/results.json");
foreach($names as $name){
	$all[$name] = [];
}
// grouped: a1 a2 a3 b1 b2 b3; interleaved: a1 b1 a2 b2 a3 b3
$plan = [];
if($interleave){
	for($i = 1; $i <= $repeat; $i++){
		foreach($names as $name){
			$plan[] = [$name, $i];
		}
	}
}else{
	foreach($names as $name){
		for($i = 1; $i <= $repeat; $i++){
			$plan[] = [$name, $i];
		}
	}
}
$failures = [];
foreach($plan as [$name, $i]){
	$variant = $suite[$name] ?? [];
	// a variant may bring its own duration; --warmup / --measure given on the command line win
	$variantBench = $variant["bench"] ?? [];
	$bench = array_merge($base, ["warmup" => $warmup, "measure" => $measure], $variantBench);
	foreach(["warmup" => $warmup, "measure" => $measure] as $k => $v){
		if(isset($opts[$k])){
			$bench[$k] = $v;
		}
	}
	{
		$dir = "$work/run";
		rrmdir($dir);
		$yml = $variant["yml"] ?? [];
		if($cores > 0 && !isset($yml["settings.async-workers"])){
			$yml["settings.async-workers"] = $cores - 2 > 0 ? $cores - 2 : 2;
		}
		writeServer($root, $dir, $yml, $variant["props"] ?? []);
		if($bench["fresh"] !== "1"){
			rcopy("$template/worlds", "$dir/worlds");
		}
		echo "[$name] run $i/$repeat... ";
		$r = runServer($root, $dir, $bench, $name, $cores);
		if($r !== null){
			$all[$name][] = $r;
			printf("mspt mean %s p95 %s max %s tps %s cpu %s%% rss %s MB chunks %s gen %s\n",
				metric($r, "mspt_mean"), metric($r, "mspt_p95"), metric($r, "mspt_max"), metric($r, "tps"), metric($r, "cpu_pct"),
				metric($r, "rss_mb"), metric($r, "chunks_loaded_now"), metric($r, "chunk_generations"));
		}
		$expect = $variant["expect"] ?? null;
		if(is_array($expect)){
			if($r === null){
				$failures[] = "$name run $i: crashed or did not finish";
			}elseif(isset($expect["max_mem_mb"]) && metric($r, "trace_mem_max_mb") > (float) $expect["max_mem_mb"]){
				$failures[] = "$name run $i: main thread memory reached " . metric($r, "trace_mem_max_mb") . " MB (limit for this check " . $expect["max_mem_mb"] . " MB)";
			}
		}
	}
	file_put_contents("$work/results.json", json_encode($all, JSON_PRETTY_PRINT));
}

/**
 * @param float[] $values
 * @phpstan-param list<float> $values
 */
function median(array $values) : float{
	sort($values);
	$n = count($values);
	if($n === 0){
		return 0.0;
	}
	$mid = intdiv($n, 2);
	return $n % 2 === 1 ? ($values[$mid] ?? 0.0) : (($values[$mid - 1] ?? 0.0) + ($values[$mid] ?? 0.0)) / 2;
}

$cols = ["tps", "mspt_mean", "mspt_p95", "mspt_max", "cpu_pct", "rss_mb", "mem_main_mb", "chunks_loaded_now", "ticking_chunks", "chunk_generations", "entities"];
$md = "| variant | runs | " . implode(" | ", $cols) . " |\n|" . str_repeat("---|", count($cols) + 2) . "\n";
foreach(array_keys($all) as $name){
	$runs = $all[$name];
	if(count($runs) === 0){
		continue;
	}
	$row = [$name, (string) count($runs)];
	foreach($cols as $c){
		$row[] = (string) round(median(array_map(fn(array $r) : float => metric($r, $c), $runs)), 2);
	}
	$md .= "| " . implode(" | ", $row) . " |\n";
}
file_put_contents("$work/results.md", $md);
echo "\n" . $md;
if(count($failures) > 0){
	fwrite(STDERR, "\nREGRESSION CHECK FAILED:\n- " . implode("\n- ", $failures) . "\n");
	exit(2);
}
