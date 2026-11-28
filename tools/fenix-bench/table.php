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
 * Prints a Markdown table (median, with the min-max spread of the runs) from a results.json written by run.php.
 *
 * Usage: php tools/fenix-bench/table.php <results.json> [baseline-variant] ["variant|variant|..."]
 */

$file = $argv[1] ?? null;
if(!is_string($file) || !is_file($file)){
	fwrite(STDERR, "Usage: php table.php <results.json> [baseline-variant] [variant,variant,...]\n");
	exit(1);
}
$data = json_decode((string) file_get_contents($file), true);
if(!is_array($data)){
	fwrite(STDERR, "$file is not a results file\n");
	exit(1);
}

/** @var array<string, list<array<string, mixed>>> $all */
$all = [];
foreach(array_keys($data) as $name){
	$runs = $data[$name];
	$list = [];
	if(is_array($runs)){
		foreach($runs as $run){
			if(is_array($run)){
				$clean = [];
				foreach(array_keys($run) as $k){
					$clean[(string) $k] = $run[$k];
				}
				$list[] = $clean;
			}
		}
	}
	$all[(string) $name] = $list;
}

$baseName = $argv[2] ?? array_key_first($all) ?? "";
$names = isset($argv[3]) && $argv[3] !== "" ? explode("|", $argv[3], 256) : array_keys($all);
// "noratio": print no tick-time percentage (for runs too noisy to compare medians)
$noRatio = ($argv[4] ?? "") === "noratio";

/**
 * @param array<string, mixed>[] $runs
 * @phpstan-param list<array<string, mixed>> $runs
 * @return float[]
 * @phpstan-return list<float>
 */
function values(array $runs, string $key) : array{
	$result = [];
	foreach($runs as $run){
		$v = $run[$key] ?? null;
		if(is_int($v) || is_float($v)){
			$result[] = (float) $v;
		}
	}
	sort($result);
	return $result;
}

/**
 * @param float[] $values
 * @phpstan-param list<float> $values
 */
function median(array $values) : float{
	$n = count($values);
	if($n === 0){
		return 0.0;
	}
	$mid = intdiv($n, 2);
	return $n % 2 === 1 ? ($values[$mid] ?? 0.0) : (($values[$mid - 1] ?? 0.0) + ($values[$mid] ?? 0.0)) / 2;
}

/**
 * @param float[] $values
 * @phpstan-param list<float> $values
 */
function spread(array $values, int $decimals) : string{
	if(count($values) < 2){
		return number_format(median($values), $decimals, ".", "");
	}
	return number_format(median($values), $decimals, ".", "") . " (" . number_format($values[0], $decimals, ".", "") . "–" . number_format($values[count($values) - 1] ?? 0.0, $decimals, ".", "") . ")";
}

$base = median(values($all[$baseName] ?? [], "mspt_mean"));
$baseRss = median(values($all[$baseName] ?? [], "rss_mb"));
echo "| Variant | Runs | ms/tick median (min–max) | vs " . $baseName . " | p95 ms | worst ms | CPU % | RSS MB (min–max) | vs " . $baseName . " | main MB used | loaded chunks | ticking chunks |\n";
echo "|---|---|---|---|---|---|---|---|---|---|---|---|\n";
foreach($names as $name){
	$runs = $all[$name] ?? [];
	if(count($runs) === 0){
		continue;
	}
	$ms = values($runs, "mspt_mean");
	$rss = values($runs, "rss_mb");
	$used = values($runs, "mem_main_used_mb");
	printf("| `%s` | %d | %s | %s | %.1f | %.0f | %.0f | %s | %s | %s | %d | %d |\n",
		$name,
		count($runs),
		spread($ms, 2),
		$name === $baseName || $base <= 0 || $noRatio ? "-" : sprintf("%+d%%", round((median($ms) - $base) / $base * 100)),
		median(values($runs, "mspt_p95")),
		median(values($runs, "mspt_max")),
		median(values($runs, "cpu_pct")),
		spread($rss, 0),
		$name === $baseName || $baseRss <= 0 ? "-" : sprintf("%+d%%", round((median($rss) - $baseRss) / $baseRss * 100)),
		count($used) > 0 ? number_format(median($used), 0, ".", "") : "-",
		(int) median(values($runs, "chunks_loaded_now")),
		(int) median(values($runs, "ticking_chunks"))
	);
}
