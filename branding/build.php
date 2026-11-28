<?php

/*
 * PocketMine-Fenix brand asset generator.
 *
 * The whole identity is pixel art drawn as plain-text grids in this file.
 * Running it regenerates every SVG in branding/ (and the copies the website
 * uses), so the artwork stays editable without any design software.
 *
 *   php branding/build.php
 *
 * No dependencies. PNG exports (social preview, avatar) are made from the
 * SVGs with any browser; see branding/README.md.
 */

declare(strict_types=1);

const OUT = __DIR__;
const SITE_ASSETS = __DIR__ . '/../website/assets';

/* ------------------------------------------------------------------ */
/* Palette: keep in sync with branding/README.md and website/style.css */
/* ------------------------------------------------------------------ */

const PALETTE = [
	'Y' => '#FFE7A3', // Spark
	'G' => '#FFB627', // Gold
	'O' => '#FF6B1A', // Flame
	'R' => '#D62E1F', // Ember
	'D' => '#8E1B1B', // Cinder
	'A' => '#8C7B72', // Ash
];

const INK = '#1A1411';   // text on light backgrounds
const PAPER = '#FFF6EC'; // text on dark backgrounds
const NIGHT = '#15100D'; // dark background
const MUTED_ON_LIGHT = '#6E5F57';
const MUTED_ON_DARK = '#B9A9A0';

const FONT_STACK = "'Segoe UI', 'Helvetica Neue', Helvetica, Arial, sans-serif";

/* ------------------------------------------------------------------ */
/* Artwork                                                             */
/* ------------------------------------------------------------------ */

/*
 * The mark: a phoenix with raised wings and its head turned forward,
 * rising out of a cradle of flame while the old ash falls away.
 * Letters map to PALETTE, "." is transparent. 24 x 24.
 */
const MARK = [
	'R.........Y............R',
	'RO........GY..........OR',
	'ROO........OGG.......OOR',
	'.ROO.......OGDG.....OOR.',
	'.ROGO.......GGGOO..OGOR.',
	'..ROGO......OGGO..OGOR..',
	'.RROGGO.....OG...OGGORR.',
	'..RROGGO...ROG..OGGORR..',
	'...RROGGO..OGY.OGGORR...',
	'....RROGGGGGYGGGGORR....',
	'....RROOGGYYYYGGOORR....',
	'.....RROOGGYYGGOORR.....',
	'......RROOGGGGOORR......',
	'........ROOGGOOR........',
	'.........ROOOOR.........',
	'....O....RROORR....O....',
	'....RR....RRRR....RR....',
	'....RRR..R.RR.R..RRR....',
	'.....RRRRR.DD.RRRRR.....',
	'......DRRRRDDRRRRD......',
	'........DDDDDDDD........',
	'......A..........A......',
	'...A.....A....A.....A...',
	'.......A.........A......',
];

/*
 * Favicon: the same bird redrawn for 16 x 16, without the ash so it stays
 * legible in a browser tab.
 */
const FAVICON = [
	'R......Y.......R',
	'RO.....GGG....OR',
	'ROO....GDGO..OOR',
	'.ROO...OGG..OOR.',
	'.ROGO..OG..OGOR.',
	'..ROGO.OG.OGOR..',
	'..RROGGGGGGORR..',
	'...RROGYYGORR...',
	'....RROGGORR....',
	'.....ROOOOR.....',
	'..O....RR....O..',
	'..RR..RRRR..RR..',
	'...RRR.DD.RRR...',
	'....DDDDDDDD....',
	'................',
	'................',
];

/*
 * Wordmark alphabet: a heavy, two-pixel-stroke face drawn for this project.
 * "#" takes the text colour; palette letters keep their own colour.
 * Every glyph is 8 rows tall.
 */
const GLYPHS = [
	'P' => ['#####.', '######', '##..##', '##..##', '######', '#####.', '##....', '##....'],
	'O' => ['.####.', '######', '##..##', '##..##', '##..##', '##..##', '######', '.####.'],
	'C' => ['.#####', '######', '##....', '##....', '##....', '##....', '######', '.#####'],
	'K' => ['##..##', '##.###', '#####.', '####..', '####..', '#####.', '##.###', '##..##'],
	'E' => ['######', '######', '##....', '#####.', '#####.', '##....', '######', '######'],
	'T' => ['######', '######', '..##..', '..##..', '..##..', '..##..', '..##..', '..##..'],
	'M' => ['##....##', '###..###', '########', '##.##.##', '##....##', '##....##', '##....##', '##....##'],
	'I' => ['##', '##', '##', '##', '##', '##', '##', '##'],
	'N' => ['##...##', '###..##', '####.##', '#######', '##.####', '##..###', '##...##', '##...##'],
	'F' => ['######', '######', '##....', '#####.', '#####.', '##....', '##....', '##....'],
	'X' => ['##..##', '##..##', '.####.', '..##..', '..##..', '.####.', '##..##', '##..##'],
	// the "I" of FENIX is a burning matchstick: the one spot of fire in the name
	'i' => ['YY', 'GG', 'GG', 'OO', 'OO', 'OO', 'RR', 'RR'],
];

/* Wordmark geometry, in pixel units */
const TOP_WORD = 'POCKETMINE';
const TOP_GAP = 2;
const MAIN_WORD = 'FENiX';
const MAIN_SCALE = 2;
const MAIN_GAP = 3; // in glyph pixels, scaled with MAIN_SCALE
const LINE_GAP = 3;

/* ------------------------------------------------------------------ */
/* Helpers                                                             */
/* ------------------------------------------------------------------ */

function num(float $n) : string{
	$s = rtrim(rtrim(sprintf('%.3f', $n), '0'), '.');
	return $s === '-0' ? '0' : $s;
}

/**
 * Converts a grid into one <path> per colour, merging horizontal runs.
 *
 * @param list<string>          $grid
 * @param array<string, string> $colors letter => fill
 * @param array<string, string> $runs   accumulated path data, by fill
 */
function addGrid(array &$runs, array $grid, array $colors, float $x0, float $y0, float $px) : void{
	foreach($grid as $y => $row){
		$len = strlen($row);
		for($x = 0; $x < $len;){
			$c = $row[$x];
			if(!isset($colors[$c])){
				$x++;
				continue;
			}
			$start = $x;
			while($x < $len && $row[$x] === $c){
				$x++;
			}
			$w = num(($x - $start) * $px);
			$runs[$colors[$c]] = ($runs[$colors[$c]] ?? '') . 'M' . num($x0 + $start * $px) . ' ' . num($y0 + $y * $px) . 'h' . $w . 'v' . num($px) . 'h-' . $w . 'z';
		}
	}
}

/** @param array<string, string> $runs */
function paths(array $runs) : string{
	$out = '';
	foreach($runs as $fill => $d){
		$out .= '<path fill="' . $fill . '" d="' . $d . '"/>';
	}
	return $out;
}

function textWidth(string $text, float $gap) : float{
	$w = 0;
	foreach(str_split($text) as $ch){
		$w += strlen(GLYPHS[$ch][0]);
	}
	return $w + $gap * (strlen($text) - 1);
}

/** @param array<string, string> $runs */
function addText(array &$runs, string $text, string $color, float $x, float $y, float $scale, float $gap) : void{
	$colors = PALETTE + ['#' => $color];
	foreach(str_split($text) as $ch){
		addGrid($runs, GLYPHS[$ch], $colors, $x, $y, $scale);
		$x += (strlen(GLYPHS[$ch][0]) + $gap) * $scale;
	}
}

function wordmarkWidth() : float{
	return max(textWidth(TOP_WORD, TOP_GAP), textWidth(MAIN_WORD, MAIN_GAP) * MAIN_SCALE);
}

function wordmarkHeight() : float{
	return 8 + LINE_GAP + 8 * MAIN_SCALE;
}

/**
 * Stacked wordmark: small POCKETMINE over a large FENIX.
 *
 * @param array<string, string> $runs
 */
function addWordmark(array &$runs, float $x, float $y, float $s, string $topColor, string $mainColor) : void{
	$w = wordmarkWidth();
	$topW = textWidth(TOP_WORD, TOP_GAP);
	$mainW = textWidth(MAIN_WORD, MAIN_GAP) * MAIN_SCALE;
	addText($runs, TOP_WORD, $topColor, $x + ($w - $topW) / 2 * $s, $y, $s, TOP_GAP);
	addText($runs, MAIN_WORD, $mainColor, $x + ($w - $mainW) / 2 * $s, $y + (8 + LINE_GAP) * $s, MAIN_SCALE * $s, MAIN_GAP);
}

const LOCKUP_GAP = 7;

function lockupWidth() : float{
	return wordmarkHeight() + LOCKUP_GAP + wordmarkWidth();
}

/**
 * Horizontal lockup: mark on the left, scaled to the wordmark height.
 *
 * @param array<string, string> $runs
 */
function addLockup(array &$runs, float $x, float $y, float $s, string $topColor, string $mainColor) : void{
	$h = wordmarkHeight();
	addGrid($runs, MARK, PALETTE, $x, $y, $h / 24 * $s);
	addWordmark($runs, $x + ($h + LOCKUP_GAP) * $s, $y, $s, $topColor, $mainColor);
}

/**
 * A handful of ember pixels for backgrounds. Deterministic.
 *
 * @return list<array{float, float, float, string, float}> x, y, size, colour, opacity
 */
function embers(int $count, float $w, float $h, int $seed, float $minSize, float $maxSize) : array{
	mt_srand($seed);
	$colors = [PALETTE['G'], PALETTE['O'], PALETTE['R'], PALETTE['Y'], PALETTE['A']];
	$out = [];
	for($i = 0; $i < $count; $i++){
		$size = round($minSize + (mt_rand() / mt_getrandmax()) * ($maxSize - $minSize));
		$out[] = [
			round(mt_rand(0, (int) ($w - $size)) / $size) * $size,
			round(mt_rand(0, (int) ($h - $size)) / $size) * $size,
			$size,
			$colors[mt_rand(0, count($colors) - 1)],
			round(0.25 + (mt_rand() / mt_getrandmax()) * 0.6, 2),
		];
	}
	return $out;
}

/** @param list<array{float, float, float, string, float}> $embers */
function emberRects(array $embers) : string{
	$out = '';
	foreach($embers as [$x, $y, $s, $c, $o]){
		$out .= '<rect x="' . num($x) . '" y="' . num($y) . '" width="' . num($s) . '" height="' . num($s) . '" fill="' . $c . '" opacity="' . num($o) . '"/>';
	}
	return $out;
}

function svg(float $w, float $h, float $displayW, string $body, string $title, bool $crisp = true) : string{
	return '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 ' . num($w) . ' ' . num($h) . '" width="' . num($displayW) . '" height="' . num($displayW / $w * $h) . '"'
		. ($crisp ? ' shape-rendering="crispEdges"' : '') . ' role="img" aria-label="' . htmlspecialchars($title) . '">'
		. '<title>' . htmlspecialchars($title) . '</title>' . $body . "</svg>\n";
}

function write(string $name, string $data, bool $alsoSite = false) : void{
	file_put_contents(OUT . '/' . $name, $data);
	echo "wrote branding/$name (" . strlen($data) . " bytes)\n";
	if($alsoSite){
		if(!is_dir(SITE_ASSETS)){
			mkdir(SITE_ASSETS, 0777, true);
		}
		file_put_contents(SITE_ASSETS . '/' . $name, $data);
		echo "wrote website/assets/$name\n";
	}
}

/* ------------------------------------------------------------------ */
/* Build                                                               */
/* ------------------------------------------------------------------ */

$name = 'PocketMine-Fenix';

// Mark (works on light and dark backgrounds as-is)
$r = [];
addGrid($r, MARK, PALETTE, 0, 0, 1);
write('mark.svg', svg(24, 24, 256, paths($r), $name), true);

// Favicon
$r = [];
addGrid($r, FAVICON, PALETTE, 0, 0, 1);
write('favicon.svg', svg(16, 16, 32, paths($r), $name), true);

// Avatar / app icon: mark on a night tile (for the GitHub organisation, Discord, etc.)
$r = [];
addGrid($r, MARK, PALETTE, 4, 4, 1);
write('avatar.svg', svg(32, 32, 512, '<rect width="32" height="32" fill="' . NIGHT . '"/>' . paths($r), $name));

// Wordmarks
foreach(['light' => [MUTED_ON_LIGHT, INK], 'dark' => [MUTED_ON_DARK, PAPER]] as $variant => [$top, $main]){
	$r = [];
	addWordmark($r, 0, 0, 1, $top, $main);
	write("wordmark-$variant.svg", svg(wordmarkWidth(), wordmarkHeight(), wordmarkWidth() * 4, paths($r), $name));

	$r = [];
	addLockup($r, 0, 0, 1, $top, $main);
	write("lockup-$variant.svg", svg(lockupWidth(), wordmarkHeight(), lockupWidth() * 4, paths($r), $name), true);
}

// README banners, one per GitHub theme. Each carries its own panel so it stays
// readable even when the OS and GitHub themes disagree.
$bw = 240;
$bh = 64;
$ls = 1.4;
$panels = [
	'light' => '<rect x="0.25" y="0.25" width="239.5" height="63.5" rx="4" fill="' . PAPER . '" stroke="#EBDDD0" stroke-width="0.5"/>',
	'dark' => '<rect width="240" height="64" rx="4" fill="' . NIGHT . '"/>',
];
foreach(['light' => [MUTED_ON_LIGHT, INK], 'dark' => [MUTED_ON_DARK, PAPER]] as $variant => [$top, $main]){
	$r = [];
	$lx = ($bw - lockupWidth() * $ls) / 2;
	$ly = ($bh - wordmarkHeight() * $ls) / 2;
	addLockup($r, $lx, $ly, $ls, $top, $main);
	$sparks = array_filter(embers(46, $bw, $bh, 7, 1, 2), static fn(array $e) : bool => ($e[0] < $lx - 6 || $e[0] > $bw - $lx + 4) && $e[0] > 3 && $e[0] < $bw - 5 && $e[1] > 3 && $e[1] < $bh - 5);
	write("banner-$variant.svg", svg($bw, $bh, 960, $panels[$variant] . '<g shape-rendering="crispEdges">' . emberRects($sparks) . paths($r) . '</g>', $name, false));
}

// Social preview, 1280 x 640 (upload the PNG export in the repository settings)
$sw = 1280;
$sh = 640;
$ss = 7;
$ly = 120;
$r = [];
$lx = ($sw - lockupWidth() * $ss) / 2;
addLockup($r, $lx, $ly, $ss, MUTED_ON_DARK, PAPER);
$clear = [
	[$lx - 40, $ly - 30, $sw - $lx + 30, $ly + wordmarkHeight() * $ss + 30], // lockup
	[150, 360, 1130, 550], // text
];
$sparks = array_filter(embers(90, $sw, $sh, 11, 6, 14), static function(array $e) use ($clear) : bool{
	foreach($clear as [$x1, $y1, $x2, $y2]){
		if($e[0] + $e[2] > $x1 && $e[0] < $x2 && $e[1] + $e[2] > $y1 && $e[1] < $y2){
			return false;
		}
	}
	return true;
});
$text = '<g font-family="' . FONT_STACK . '" text-anchor="middle">'
	. '<text x="640" y="412" font-size="46" font-weight="700" fill="' . PAPER . '">Old clients. New clients. One server.</text>'
	. '<text x="640" y="466" font-size="27" fill="' . MUTED_ON_DARK . '">Bedrock server software · native multiversion · PocketMine-MP 5.x plugins</text>'
	. '<text x="640" y="528" font-size="22" font-family="Consolas, Menlo, monospace" fill="' . PALETTE['G'] . '">github.com/PocketMine-Fenix</text>'
	. '</g>';
write('social-preview.svg', svg($sw, $sh, $sw, '<rect width="1280" height="640" fill="' . NIGHT . '"/>' . emberRects($sparks) . '<g shape-rendering="crispEdges">' . paths($r) . '</g>' . $text, $name . ': old clients, new clients, one server', false));

// Palette swatches (for branding/README.md)
$swatches = [
	['Spark', PALETTE['Y']], ['Gold', PALETTE['G']], ['Flame', PALETTE['O']], ['Ember', PALETTE['R']], ['Cinder', PALETTE['D']],
	['Ash', PALETTE['A']], ['Ink', INK], ['Paper', PAPER], ['Night', NIGHT],
];
$body = '<rect width="' . (count($swatches) * 88 + 8) . '" height="112" rx="8" fill="#FFFFFF"/>';
foreach($swatches as $i => [$label, $hex]){
	$x = 8 + $i * 88;
	$body .= '<rect x="' . $x . '" y="8" width="80" height="64" rx="4" fill="' . $hex . '" stroke="#00000022"/>'
		. '<text x="' . ($x + 40) . '" y="88" text-anchor="middle" font-size="12" font-weight="700" fill="' . INK . '">' . $label . '</text>'
		. '<text x="' . ($x + 40) . '" y="104" text-anchor="middle" font-size="11" font-family="Consolas, Menlo, monospace" fill="' . MUTED_ON_LIGHT . '">' . $hex . '</text>';
}
write('palette.svg', svg(count($swatches) * 88 + 8, 112, count($swatches) * 88 + 8, '<g font-family="' . FONT_STACK . '">' . $body . '</g>', 'PocketMine-Fenix palette', false));

// The website also serves the PNG exports (Open Graph image, touch icon)
foreach(['social-preview.png', 'avatar.png'] as $png){
	if(is_file(OUT . '/' . $png)){
		copy(OUT . '/' . $png, SITE_ASSETS . '/' . $png);
		echo "copied $png to website/assets/
";
	}
}
