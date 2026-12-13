<?php

/*
 *
 * This file is part of PocketMine-Fenix.
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU Lesser General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * @author PocketMine-Fenix contributors
 * @link https://github.com/PocketMine-Fenix/PocketMine-Fenix
 *
 *
 */

declare(strict_types=1);

namespace pocketmine\fenix\privacy;

use PHPUnit\Framework\TestCase;
use pocketmine\fenix\lang\FenixLanguage;
use pocketmine\fenix\performance\ProfileOverlay;
use pocketmine\ServerConfigGroup;
use pocketmine\utils\Config;
use pocketmine\utils\Utils;
use pocketmine\YmlServerProperties as Yml;
use Symfony\Component\Filesystem\Path;
use function bin2hex;
use function copy;
use function fclose;
use function file_get_contents;
use function glob;
use function is_array;
use function is_dir;
use function json_decode;
use function mkdir;
use function preg_match_all;
use function proc_close;
use function proc_open;
use function random_bytes;
use function rmdir;
use function stream_get_contents;
use function sys_get_temp_dir;
use function unlink;
use const PHP_BINARY;

final class ExternalReportsTest extends TestCase{
	private string $dir;

	protected function setUp() : void{
		ProfileOverlay::reset();
		ExternalReports::reset();
		$this->dir = Path::join(sys_get_temp_dir(), "fenix-external-reports-test-" . bin2hex(random_bytes(4)));
		mkdir($this->dir);
		copy(Path::join(\pocketmine\RESOURCE_PATH, "pocketmine.yml"), Path::join($this->dir, "pocketmine.yml"));
	}

	protected function tearDown() : void{
		ProfileOverlay::reset();
		ExternalReports::reset();
		self::removeDir($this->dir);
	}

	private static function removeDir(string $dir) : void{
		$files = glob(Path::join($dir, "*"));
		foreach($files === false ? [] : $files as $file){
			is_dir($file) ? self::removeDir($file) : unlink($file);
		}
		rmdir($dir);
	}

	/**
	 * Writes the operator's pocketmine.yml (starting from the shipped one) and returns the server's view of it.
	 *
	 * @phpstan-param array<string, mixed> $set
	 * @phpstan-param list<string>         $remove
	 */
	private function group(array $set, array $remove = []) : ServerConfigGroup{
		$file = Path::join($this->dir, "pocketmine.yml");
		$yml = new Config($file, Config::YAML);
		foreach(Utils::stringifyKeys($set) as $key => $value){
			$yml->setNested($key, $value);
		}
		foreach($remove as $key){
			$yml->remove($key);
		}
		$yml->save();
		$props = new Config(Path::join($this->dir, "server.properties"), Config::PROPERTIES, []);
		return new ServerConfigGroup(new Config($file, Config::YAML), $props);
	}

	public function testShippedConfigurationKeepsEverythingOff() : void{
		$shipped = new Config(Path::join(\pocketmine\RESOURCE_PATH, "pocketmine.yml"), Config::YAML);
		self::assertFalse($shipped->getNested(Yml::ANONYMOUS_STATISTICS_ENABLED));
		self::assertFalse($shipped->getNested(Yml::AUTO_REPORT_ENABLED));
		self::assertFalse($shipped->getNested(Yml::FENIX_ALLOW_EXTERNAL_REPORTS));
	}

	public function testServerCodeDefaultsAreOff() : void{
		$source = file_get_contents(Path::join(__DIR__, "..", "..", "..", "..", "src", "Server.php"));
		self::assertIsString($source);
		// every read of the two switches in Server.php, and the default each one uses
		preg_match_all('/Yml::ANONYMOUS_STATISTICS_ENABLED\s*,\s*(\w+)\s*\)/', $source, $statistics);
		preg_match_all('/Yml::AUTO_REPORT_ENABLED\s*,\s*(\w+)\s*\)/', $source, $autoReport);
		self::assertSame(["false", "false"], $statistics[1]);
		self::assertSame(["false"], $autoReport[1]);
		self::assertSame(2, preg_match_all('/ANONYMOUS_STATISTICS_ENABLED/', $source));
		self::assertSame(1, preg_match_all('/AUTO_REPORT_ENABLED/', $source));
	}

	public function testInheritedTrueIsIgnoredWithoutOptIn() : void{
		$group = $this->group([Yml::ANONYMOUS_STATISTICS_ENABLED => true, Yml::AUTO_REPORT_ENABLED => true], ["fenix"]);
		self::assertFalse($group->getPropertyBool(Yml::ANONYMOUS_STATISTICS_ENABLED, true));
		self::assertFalse($group->getPropertyBool(Yml::AUTO_REPORT_ENABLED, true));
		$section = $group->getProperty(Yml::AUTO_REPORT);
		self::assertTrue(is_array($section));
		self::assertFalse($section["enabled"]);
		self::assertSame("crash.axolotl-pm.org", $section["host"]);
		// unrelated settings are untouched
		self::assertSame("stats.axolotl-pm.org", $group->getPropertyString(Yml::ANONYMOUS_STATISTICS_HOST, ""));

		$guard = ExternalReports::getActive();
		self::assertNotNull($guard);
		self::assertFalse($guard->isOptedIn());
		self::assertSame([
			Yml::ANONYMOUS_STATISTICS_ENABLED => "stats.axolotl-pm.org",
			Yml::AUTO_REPORT_ENABLED => "crash.axolotl-pm.org",
		], $guard->getIgnored());
		$notice = $guard->getNotice(new FenixLanguage("eng"));
		self::assertNotNull($notice);
		self::assertStringContainsString("anonymous-statistics.enabled", $notice);
		self::assertStringContainsString("auto-report.enabled", $notice);
		self::assertStringContainsString("stats.axolotl-pm.org", $notice);
		self::assertStringContainsString(Yml::FENIX_ALLOW_EXTERNAL_REPORTS, $notice);
		self::assertStringNotContainsString("\n", $notice);
		$spanish = $guard->getNotice(new FenixLanguage("spa"));
		self::assertNotNull($spanish);
		self::assertStringContainsString("estadísticas anónimas", $spanish);
		self::assertStringContainsString(Yml::FENIX_ALLOW_EXTERNAL_REPORTS, $spanish);

		// in memory only: saving the configuration does not write the forced values
		$group->save();
		$onDisk = new Config(Path::join($this->dir, "pocketmine.yml"), Config::YAML);
		self::assertTrue($onDisk->getNested(Yml::ANONYMOUS_STATISTICS_ENABLED));
		self::assertTrue($onDisk->getNested(Yml::AUTO_REPORT_ENABLED));
	}

	public function testOnlyTheSwitchThatAskedIsReported() : void{
		$group = $this->group([Yml::ANONYMOUS_STATISTICS_ENABLED => true]);
		self::assertFalse($group->getPropertyBool(Yml::AUTO_REPORT_ENABLED, false));
		$guard = ExternalReports::getActive();
		self::assertNotNull($guard);
		self::assertSame([Yml::ANONYMOUS_STATISTICS_ENABLED => "stats.axolotl-pm.org"], $guard->getIgnored());
		$notice = $guard->getNotice(new FenixLanguage("eng"));
		self::assertNotNull($notice);
		self::assertStringNotContainsString("auto-report.enabled", $notice);
	}

	public function testOptInPassesUpstreamValuesThrough() : void{
		$group = $this->group([Yml::ANONYMOUS_STATISTICS_ENABLED => true, Yml::AUTO_REPORT_ENABLED => true, Yml::FENIX_ALLOW_EXTERNAL_REPORTS => true]);
		self::assertTrue($group->getPropertyBool(Yml::ANONYMOUS_STATISTICS_ENABLED, false));
		self::assertTrue($group->getPropertyBool(Yml::AUTO_REPORT_ENABLED, false));
		$guard = ExternalReports::getActive();
		self::assertNotNull($guard);
		self::assertTrue($guard->isOptedIn());
		self::assertSame([], $guard->getIgnored());
		self::assertNull($guard->getNotice(new FenixLanguage("eng")));
	}

	public function testOptInAloneTurnsNothingOn() : void{
		$group = $this->group([Yml::FENIX_ALLOW_EXTERNAL_REPORTS => true]);
		self::assertFalse($group->getPropertyBool(Yml::ANONYMOUS_STATISTICS_ENABLED, false));
		self::assertFalse($group->getPropertyBool(Yml::AUTO_REPORT_ENABLED, false));
	}

	public function testMissingKeysStaySilent() : void{
		$group = $this->group([], [Yml::ANONYMOUS_STATISTICS, Yml::AUTO_REPORT, "fenix"]);
		self::assertFalse($group->getPropertyBool(Yml::ANONYMOUS_STATISTICS_ENABLED, false));
		self::assertFalse($group->getPropertyBool(Yml::AUTO_REPORT_ENABLED, false));
		$guard = ExternalReports::getActive();
		self::assertNotNull($guard);
		self::assertSame([], $guard->getIgnored());
		self::assertNull($guard->getNotice(new FenixLanguage("eng")));
	}

	public function testShippedConfigurationIsSilent() : void{
		$group = $this->group([]);
		self::assertFalse($group->getPropertyBool(Yml::ANONYMOUS_STATISTICS_ENABLED, false));
		self::assertFalse($group->getPropertyBool(Yml::AUTO_REPORT_ENABLED, false));
		self::assertNull(ExternalReports::getActive()?->getNotice(new FenixLanguage("eng")));
	}

	public function testCommandLineOffIsNotReportedAsIgnored() : void{
		$yml = [Yml::ANONYMOUS_STATISTICS_ENABLED => true, Yml::AUTO_REPORT_ENABLED => true];
		$guard = ExternalReports::evaluate(
			fn(string $key) : mixed => $yml[$key] ?? null,
			fn(string $key) : mixed => $key === Yml::AUTO_REPORT_ENABLED ? "0" : null
		);
		self::assertSame([Yml::ANONYMOUS_STATISTICS_ENABLED => "stats.pocketmine.net"], $guard->getIgnored());

		$optedIn = ExternalReports::evaluate(
			fn(string $key) : mixed => $yml[$key] ?? null,
			fn(string $key) : mixed => $key === Yml::FENIX_ALLOW_EXTERNAL_REPORTS ? "true" : null
		);
		self::assertTrue($optedIn->isOptedIn());
		self::assertSame([], $optedIn->getIgnored());
	}

	public function testCommandLineFalseWordsAreOff() : void{
		foreach(["false", "off", "no", "0", "", "FALSE", false] as $no){
			$cli = [Yml::ANONYMOUS_STATISTICS_ENABLED => $no, Yml::AUTO_REPORT_ENABLED => $no];
			$guard = ExternalReports::evaluate(fn(string $key) : mixed => null, fn(string $key) : mixed => $cli[$key] ?? null);
			self::assertSame([], $guard->getIgnored());
			self::assertNull($guard->getNotice(new FenixLanguage("eng")));
		}
	}

	public function testCommandLineOnNeedsTheOptIn() : void{
		$cli = [Yml::ANONYMOUS_STATISTICS_ENABLED => "true", Yml::ANONYMOUS_STATISTICS_HOST => "127.0.0.1:9"];
		$guard = ExternalReports::evaluate(fn(string $key) : mixed => null, fn(string $key) : mixed => $cli[$key] ?? null);
		self::assertFalse($guard->isOptedIn());
		self::assertSame([Yml::ANONYMOUS_STATISTICS_ENABLED => "127.0.0.1:9"], $guard->getIgnored());
		$notice = $guard->getNotice(new FenixLanguage("eng"));
		self::assertNotNull($notice);
		self::assertStringContainsString("--anonymous-statistics.enabled on the command line", $notice);
		self::assertStringContainsString("--" . Yml::FENIX_ALLOW_EXTERNAL_REPORTS . "=true", $notice);
		$spanish = $guard->getNotice(new FenixLanguage("spa"));
		self::assertNotNull($spanish);
		self::assertStringContainsString("línea de comandos", $spanish);

		// a strict "yes" on the command line counts as opt-in, anything else does not
		foreach(["yes", "ON", "1"] as $yes){
			$cli = [Yml::FENIX_ALLOW_EXTERNAL_REPORTS => $yes];
			self::assertTrue(ExternalReports::evaluate(fn(string $key) : mixed => null, fn(string $key) : mixed => $cli[$key] ?? null)->isOptedIn());
		}
		foreach(["2", "y", false] as $no){
			$cli = [Yml::FENIX_ALLOW_EXTERNAL_REPORTS => $no];
			$yml = [Yml::FENIX_ALLOW_EXTERNAL_REPORTS => true];
			// the command line wins over the file, so "--fenix.allow-external-reports=y" is a no even when the file says yes
			self::assertFalse(ExternalReports::evaluate(fn(string $key) : mixed => $yml[$key] ?? null, fn(string $key) : mixed => $cli[$key] ?? null)->isOptedIn());
		}
	}

	public function testCommandLinePropertyHook() : void{
		$this->group([], ["fenix"]);
		$file = Path::join($this->dir, "pocketmine.yml");

		$yml = new Config($file, Config::YAML);
		foreach(["true", "1", "yes", "false", "off", false] as $value){
			self::assertFalse(ExternalReports::commandLineProperty($yml, Yml::ANONYMOUS_STATISTICS_ENABLED, $value));
			self::assertFalse(ExternalReports::commandLineProperty($yml, Yml::AUTO_REPORT_ENABLED, $value));
		}
		// unrelated keys are returned as given
		self::assertSame("off", ExternalReports::commandLineProperty($yml, Yml::ANONYMOUS_STATISTICS_HOST, "off"));
		self::assertSame("false", ExternalReports::commandLineProperty($yml, "settings.enable-dev-builds", "false"));
		self::assertNotNull(ExternalReports::getActive());

		ExternalReports::reset();
		$this->group([Yml::FENIX_ALLOW_EXTERNAL_REPORTS => true]);
		$optedIn = new Config($file, Config::YAML);
		self::assertTrue(ExternalReports::commandLineProperty($optedIn, Yml::ANONYMOUS_STATISTICS_ENABLED, "true"));
		self::assertTrue(ExternalReports::commandLineProperty($optedIn, Yml::AUTO_REPORT_ENABLED, "ON"));
		// upstream would read (bool) "false" as true; with the opt-in the command line is still read strictly
		self::assertFalse(ExternalReports::commandLineProperty($optedIn, Yml::ANONYMOUS_STATISTICS_ENABLED, "false"));
		self::assertFalse(ExternalReports::commandLineProperty($optedIn, Yml::AUTO_REPORT_ENABLED, "off"));
	}

	/**
	 * The real command-line path: ServerConfigGroup::getProperty() reads getopt(), which only sees the process's own
	 * arguments, so this runs a separate PHP process with the options under test.
	 *
	 * @return mixed[]
	 */
	private function runWithArguments(string ...$arguments) : array{
		$command = [PHP_BINARY, Path::join(__DIR__, "fixtures", "command-line-switches.php")];
		// options first: getopt() stops at the first argument that is not an option
		foreach($arguments as $argument){
			$command[] = $argument;
		}
		$command[] = Path::join(__DIR__, "..", "..", "..", "..", "vendor", "autoload.php");
		$command[] = $this->dir;
		$process = proc_open($command, [1 => ["pipe", "w"], 2 => ["pipe", "w"]], $pipes);
		self::assertIsResource($process);
		$stdout = stream_get_contents($pipes[1]);
		$stderr = stream_get_contents($pipes[2]);
		fclose($pipes[1]);
		fclose($pipes[2]);
		self::assertSame(0, proc_close($process), (string) $stderr);
		$result = json_decode((string) $stdout, true);
		self::assertIsArray($result, (string) $stdout . $stderr);
		return $result;
	}

	public function testCommandLineFalseIsOffWithoutOptIn() : void{
		$this->group([Yml::ANONYMOUS_STATISTICS_HOST => "127.0.0.1:9", Yml::AUTO_REPORT_HOST => "127.0.0.1:9"]);
		$result = $this->runWithArguments("--anonymous-statistics.enabled=false", "--auto-report.enabled=off");
		self::assertSame(["statistics" => false, "autoReport" => false, "active" => true, "notice" => null], $result);
	}

	public function testCommandLineTrueIsIgnoredWithoutOptIn() : void{
		$this->group([Yml::ANONYMOUS_STATISTICS_HOST => "127.0.0.1:9"]);
		$result = $this->runWithArguments("--anonymous-statistics.enabled=true");
		self::assertFalse($result["statistics"]);
		self::assertFalse($result["autoReport"]);
		self::assertIsString($result["notice"]);
		self::assertStringContainsString("--anonymous-statistics.enabled on the command line", $result["notice"]);
		self::assertStringContainsString("127.0.0.1:9", $result["notice"]);
		self::assertStringNotContainsString("auto-report", $result["notice"]);
	}

	public function testCommandLineWithOptInIsReadStrictly() : void{
		$this->group([]);
		$result = $this->runWithArguments("--fenix.allow-external-reports=true", "--anonymous-statistics.enabled=false", "--auto-report.enabled=yes");
		self::assertSame(["statistics" => false, "autoReport" => true, "active" => true, "notice" => null], $result);

		$this->group([Yml::FENIX_ALLOW_EXTERNAL_REPORTS => true]);
		$result = $this->runWithArguments("--anonymous-statistics.enabled=1", "--auto-report.enabled=false");
		self::assertSame(["statistics" => true, "autoReport" => false, "active" => true, "notice" => null], $result);
	}

	public function testOptInIsStrict() : void{
		foreach([true, 1, "1", "true", "TRUE", " yes ", "on"] as $yes){
			self::assertTrue(ExternalReports::isYes($yes));
		}
		foreach([false, null, 0, 2, "", "0", "false", "no", "off", "maybe", [], 1.0] as $no){
			self::assertFalse(ExternalReports::isYes($no));
		}
	}
}
