<?php

/*
 * Rebuilds the "supported versions" tables from the protocol library.
 *
 * Source of truth: libs/bedrock-protocol/src/ProtocolInfo.php (ACCEPTED_PROTOCOL).
 * Targets: README.md, README.es.md, website/index.html, website/es/index.html,
 * between the "BEGIN GENERATED: versions" / "END GENERATED: versions" markers,
 * plus small inline markers such as <!--v:latest-->26.44<!--/v-->.
 *
 *   php website/sync-versions.php           rewrite the files
 *   php website/sync-versions.php --check   exit 1 if any file is out of date
 *   php website/sync-versions.php --print   only print the table (add --from=FILE to preview another ProtocolInfo.php)
 *
 * When a new Minecraft version is added to ProtocolInfo.php, run this once and
 * commit the result. The Pages workflow also runs it before every deploy.
 */

declare(strict_types=1);

/*
 * Versions announced but not on stable yet. They are listed at the top of the
 * tables marked "coming" and never counted as supported. A row disappears on
 * its own once its protocol number shows up in ACCEPTED_PROTOCOL, so this list
 * only needs editing to announce something new.
 */
const UPCOMING = [
	['name' => '26.60 – 26.66', 'protocol' => 2225],
	['name' => '26.50 – 26.52', 'protocol' => 2193],
];

$root = dirname(__DIR__);
$protocolFile = $root . '/libs/bedrock-protocol/src/ProtocolInfo.php';
$check = in_array('--check', $argv, true);
$dryRun = in_array('--print', $argv, true); // print the English table instead of writing files
foreach($argv as $arg){
	if(str_starts_with($arg, '--from=')){
		$protocolFile = substr($arg, strlen('--from=')); // e.g. a ProtocolInfo.php from another branch
	}
}

/* ------------------------------------------------------------------ */
/* 1. Read ProtocolInfo.php                                            */
/* ------------------------------------------------------------------ */

$src = file_get_contents($protocolFile);
if($src === false){
	fwrite(STDERR, "Cannot read $protocolFile\n");
	exit(2);
}

preg_match_all('/const\s+(PROTOCOL_[0-9_]+)\s*=\s*(\d+)\s*;/', $src, $m, PREG_SET_ORDER);
$numbers = [];
foreach($m as [, $const, $value]){
	$numbers[$const] = (int) $value;
}
if(!preg_match('/const\s+CURRENT_PROTOCOL\s*=\s*self::(PROTOCOL_[0-9_]+)\s*;/', $src, $cm)){
	fwrite(STDERR, "CURRENT_PROTOCOL not found\n");
	exit(2);
}
if(!preg_match('/const\s+ACCEPTED_PROTOCOL\s*=\s*\[(.*?)\];/s', $src, $am)){
	fwrite(STDERR, "ACCEPTED_PROTOCOL not found\n");
	exit(2);
}
preg_match_all('/self::(\w+)/', $am[1], $refs);

$versions = [];
foreach($refs[1] as $ref){
	$const = $ref === 'CURRENT_PROTOCOL' ? $cm[1] : $ref;
	if(!isset($numbers[$const])){
		fwrite(STDERR, "Unknown constant $const in ACCEPTED_PROTOCOL\n");
		exit(2);
	}
	$parts = array_map('intval', explode('_', substr($const, strlen('PROTOCOL_'))));
	// PROTOCOL_1_26_44 is shown in game as 26.44 (year-based numbering since 26.0);
	// a constant named PROTOCOL_26_50 is understood the same way.
	if($parts[0] === 1 && ($parts[1] ?? 0) >= 26){
		$parts = [$parts[1], $parts[2] ?? 0];
	}
	$yearBased = $parts[0] >= 26;
	$versions[$const] = [
		'name' => implode('.', $parts),
		'protocol' => $numbers[$const],
		'yearBased' => $yearBased,
		// 1.21.x -> "1.21"; 26.44 -> "26.4" (26.40 to 26.49 form one row)
		'group' => $yearBased ? $parts[0] . '.' . intdiv($parts[1], 10) : $parts[0] . '.' . $parts[1],
	];
}
$versions = array_values($versions);
usort($versions, static fn(array $a, array $b) : int => $b['protocol'] <=> $a['protocol']);

$groups = [];
foreach($versions as $v){
	$groups[$v['group']][] = $v;
}
$groups = array_values($groups);

$accepted = array_column($versions, 'protocol');
$upcoming = array_values(array_filter(UPCOMING, static fn(array $u) : bool => !in_array($u['protocol'], $accepted, true)));

/* ------------------------------------------------------------------ */
/* 2. Render                                                          */
/* ------------------------------------------------------------------ */

const TEXT = [
	'en' => [
		'version' => 'Game version', 'protocol' => 'Protocol', 'status' => 'Status',
		'latest' => 'Latest', 'supported' => 'Supported', 'oldest' => 'Oldest supported', 'coming' => 'Coming to Fenix',
		'versions' => '%d versions', 'all' => 'All %d versions and protocol numbers',
		'generated' => 'Generated from ProtocolInfo.php by website/sync-versions.php. Do not edit by hand.',
	],
	'es' => [
		'version' => 'Versión del juego', 'protocol' => 'Protocolo', 'status' => 'Estado',
		'latest' => 'Más reciente', 'supported' => 'Compatible', 'oldest' => 'Compatible (la más antigua)', 'coming' => 'Próximamente en Fenix',
		'versions' => '%d versiones', 'all' => 'Las %d versiones y sus números de protocolo',
		'generated' => 'Generado desde ProtocolInfo.php con website/sync-versions.php. No editar a mano.',
	],
];

/** @param list<array{name: string, protocol: int}> $g */
function range_of(array $g, string $key) : string{
	$first = end($g)[$key];
	$last = $g[0][$key];
	return $first === $last ? (string) $first : $first . ' – ' . $last;
}

function status(int $i, int $count, string $lang) : array{
	if($i === 0){
		return ['latest', TEXT[$lang]['latest']];
	}
	if($i === $count - 1){
		return ['oldest', TEXT[$lang]['oldest']];
	}
	return ['supported', TEXT[$lang]['supported']];
}

function markdown(array $groups, array $versions, array $upcoming, string $lang) : string{
	$t = TEXT[$lang];
	$icons = ['latest' => '🔥', 'supported' => '✅', 'oldest' => '✅'];
	$out = "<!-- {$t['generated']} -->\n\n";
	$out .= "| {$t['version']} | {$t['protocol']} | {$t['status']} |\n|---|---|---|\n";
	foreach($upcoming as $u){
		$out .= "| *{$u['name']}* | *{$u['protocol']}* | ⏳ *{$t['coming']}* |\n";
	}
	foreach($groups as $i => $g){
		[$key, $label] = status($i, count($groups), $lang);
		$name = range_of($g, 'name');
		if(count($g) > 2){
			$name .= ' (' . sprintf($t['versions'], count($g)) . ')';
		}
		$out .= ($i === 0 ? "| **$name** |" : "| $name |") . ' ' . range_of($g, 'protocol') . " | {$icons[$key]} $label |\n";
	}
	$out .= "\n<details>\n<summary>" . sprintf($t['all'], count($versions)) . "</summary>\n\n";
	$out .= "| {$t['version']} | {$t['protocol']} |\n|---|---|\n";
	foreach($versions as $v){
		$out .= "| {$v['name']} | {$v['protocol']} |\n";
	}
	return $out . "\n</details>\n";
}

function html(array $groups, array $versions, array $upcoming, string $lang, string $indent) : string{
	$t = TEXT[$lang];
	$e = static fn(string $s) : string => htmlspecialchars($s, ENT_QUOTES | ENT_HTML5);
	$lines = ["<!-- {$t['generated']} -->"];
	$lines[] = '<table class="versions">';
	$lines[] = "\t<thead><tr><th scope=\"col\">{$e($t['version'])}</th><th scope=\"col\">{$e($t['protocol'])}</th><th scope=\"col\">{$e($t['status'])}</th></tr></thead>";
	$lines[] = "\t<tbody>";
	foreach($upcoming as $u){
		$lines[] = "\t\t<tr class=\"is-coming\"><th scope=\"row\">" . $e($u['name']) . "</th><td>{$u['protocol']}</td><td><span class=\"pill pill-coming\">" . $e($t['coming']) . '</span></td></tr>';
	}
	foreach($groups as $i => $g){
		[$key, $label] = status($i, count($groups), $lang);
		$count = count($g) > 2 ? ' <span class="muted">(' . $e(sprintf($t['versions'], count($g))) . ')</span>' : '';
		$lines[] = "\t\t<tr class=\"is-$key\"><th scope=\"row\">" . $e(range_of($g, 'name')) . "$count</th><td>" . $e(range_of($g, 'protocol')) . "</td><td><span class=\"pill pill-$key\">" . $e($label) . '</span></td></tr>';
	}
	$lines[] = "\t</tbody>";
	$lines[] = '</table>';
	$lines[] = '<details class="all-versions">';
	$lines[] = "\t<summary>" . $e(sprintf($t['all'], count($versions))) . '</summary>';
	$lines[] = "\t<ul>";
	foreach($versions as $v){
		$lines[] = "\t\t<li><span>{$e($v['name'])}</span> <code>{$v['protocol']}</code></li>";
	}
	$lines[] = "\t</ul>";
	$lines[] = '</details>';
	return implode("\n", array_map(static fn(string $l) : string => $indent . $l, $lines));
}

/** One pixel per supported version, oldest first, for the website hero. */
function strip(array $groups, string $indent) : string{
	$lines = [];
	$n = count($groups);
	foreach(array_reverse($groups, true) as $i => $g){
		$era = $i === 0 ? 'latest' : ($g[0]['yearBased'] ? 'new' : ($i === $n - 1 ? 'old' : 'mid'));
		foreach(array_reverse($g) as $v){
			$lines[] = $indent . '<li class="px px-' . $era . '" title="' . $v['name'] . ' · ' . $v['protocol'] . '"></li>';
		}
	}
	return implode("\n", $lines);
}

/* ------------------------------------------------------------------ */
/* 3. Write                                                            */
/* ------------------------------------------------------------------ */

$inline = [
	'latest' => $versions[0]['name'],
	'oldest' => end($versions)['name'],
	'count' => (string) count($versions),
	'latest-protocol' => (string) $versions[0]['protocol'],
];

if($dryRun){
	echo markdown($groups, $versions, $upcoming, 'en');
	exit(0);
}

$targets = [
	'README.md' => ['md', 'en'],
	'README.es.md' => ['md', 'es'],
	'website/index.html' => ['html', 'en'],
	'website/es/index.html' => ['html', 'es'],
];

$stale = [];
foreach($targets as $file => [$kind, $lang]){
	$path = $root . '/' . $file;
	if(!is_file($path)){
		echo "skip $file (missing)\n";
		continue;
	}
	$raw = (string) file_get_contents($path);
	// Work on LF and write back with the file's own line endings (Windows checkouts may use CRLF).
	$crlf = str_contains($raw, "\r\n");
	$old = str_replace("\r\n", "\n", $raw);
	$new = preg_replace_callback(
		'/(<!-- BEGIN GENERATED: versions -->)(.*?)(\n[ \t]*<!-- END GENERATED: versions -->)/s',
		static function(array $mm) use ($kind, $lang, $groups, $versions, $upcoming) : string{
			if($kind === 'md'){
				return $mm[1] . "\n" . markdown($groups, $versions, $upcoming, $lang) . $mm[3];
			}
			preg_match('/\n([ \t]*)<!-- END/', $mm[3], $im);
			return $mm[1] . "\n" . html($groups, $versions, $upcoming, $lang, $im[1] ?? '') . $mm[3];
		},
		$old
	);
	if($kind === 'html'){
		$new = preg_replace_callback(
			'/(<!-- BEGIN GENERATED: strip -->)(.*?)(\n([ \t]*)<!-- END GENERATED: strip -->)/s',
			static fn(array $mm) : string => $mm[1] . "\n" . strip($groups, $mm[4]) . $mm[3],
			(string) $new
		);
	}
	$new = preg_replace_callback(
		'/<!--v:([a-z-]+)-->.*?<!--\/v-->/',
		static fn(array $mm) : string => isset($inline[$mm[1]]) ? "<!--v:{$mm[1]}-->{$inline[$mm[1]]}<!--/v-->" : $mm[0],
		(string) $new
	);
	if($crlf){
		$new = str_replace("\n", "\r\n", (string) $new);
	}
	if($new !== $raw){
		$stale[] = $file;
		if(!$check){
			file_put_contents($path, $new);
		}
	}
}

printf("%d versions, %s (%d) to %s (%d)\n", count($versions), $inline['oldest'], end($versions)['protocol'], $inline['latest'], $versions[0]['protocol']);
if($stale === []){
	echo "Everything is up to date.\n";
}elseif($check){
	echo "Out of date: " . implode(', ', $stale) . "\nRun: php website/sync-versions.php\n";
	exit(1);
}else{
	echo "Updated: " . implode(', ', $stale) . "\n";
}
