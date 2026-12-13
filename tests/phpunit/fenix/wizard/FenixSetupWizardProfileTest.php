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

namespace pocketmine\fenix\wizard;

use PHPUnit\Framework\TestCase;
use pocketmine\fenix\performance\PerformanceCommand;
use pocketmine\fenix\performance\PerformanceProfiles;
use pocketmine\fenix\performance\ProfileSelectionFile;
use pocketmine\utils\TextFormat;
use Symfony\Component\Filesystem\Path;
use function file_get_contents;
use function file_put_contents;
use function fopen;
use function fwrite;
use function is_dir;
use function mkdir;
use function ob_get_clean;
use function ob_start;
use function rewind;
use function rmdir;
use function scandir;
use function sys_get_temp_dir;
use function uniqid;
use function unlink;

final class FenixSetupWizardProfileTest extends TestCase{
	private const PROPERTIES = "motd=Test server\nserver-port=19132\nlanguage=eng\nview-distance=16\n";

	private string $dir;

	protected function setUp() : void{
		$this->dir = Path::join(sys_get_temp_dir(), "fenix-wizard-profile-" . uniqid());
		mkdir($this->dir);
		file_put_contents($this->propertiesFile(), self::PROPERTIES);
	}

	protected function tearDown() : void{
		self::removeDir($this->dir);
	}

	private static function removeDir(string $dir) : void{
		if(!is_dir($dir)){
			return;
		}
		foreach((array) scandir($dir) as $entry){
			if($entry === "." || $entry === ".." || $entry === false){
				continue;
			}
			$path = Path::join($dir, $entry);
			is_dir($path) ? self::removeDir($path) : unlink($path);
		}
		rmdir($dir);
	}

	private function propertiesFile() : string{
		return Path::join($this->dir, "server.properties");
	}

	/**
	 * Runs only the performance-profile step with the given typed answers.
	 *
	 * @return array{?string, string} selected profile, console output without colours
	 */
	private function runStep(string $answers, string $lang, bool $lowResourceMachine) : array{
		$input = fopen("php://memory", "r+");
		self::assertNotFalse($input);
		fwrite($input, $answers);
		rewind($input);
		$wizard = new FenixSetupWizard($this->dir, $input, $lowResourceMachine, $lang);
		ob_start();
		$selected = $wizard->askPerformanceProfile();
		$output = (string) ob_get_clean();
		return [$selected, TextFormat::clean($output)];
	}

	public function testAnswerMapping() : void{
		self::assertNull(FenixSetupWizard::profileForAnswer(0, false));
		self::assertNull(FenixSetupWizard::profileForAnswer(0, true));
		self::assertSame("survival", FenixSetupWizard::profileForAnswer(1, false));
		self::assertSame("minigames", FenixSetupWizard::profileForAnswer(2, false));
		self::assertSame("lobby", FenixSetupWizard::profileForAnswer(3, false));
		self::assertSame("low-resources", FenixSetupWizard::profileForAnswer(4, false));
		foreach(FenixSetupWizard::PROFILE_ANSWERS as $answer => $profile){
			self::assertNotNull(PerformanceProfiles::get($profile), "answer $answer maps to an unknown profile $profile");
		}
	}

	/**
	 * Same rule as "/perf check" (DiagnosisReport: sug.profileLow): a small machine is never pointed at survival.
	 */
	public function testSmallMachineNeverGetsSurvival() : void{
		foreach(FenixSetupWizard::PROFILE_ANSWERS as $answer => $_){
			self::assertNotSame("survival", FenixSetupWizard::profileForAnswer($answer, true));
		}
		self::assertSame("low-resources", FenixSetupWizard::profileForAnswer(1, true));
		self::assertSame("minigames", FenixSetupWizard::profileForAnswer(2, true));
		self::assertSame("lobby", FenixSetupWizard::profileForAnswer(3, true));
	}

	/**
	 * @phpstan-return \Generator<string, array{string, string, string}, void, void>
	 */
	public static function languageProvider() : \Generator{
		yield "English" => ["eng", "No performance profile selected", "It changes:"];
		yield "Spanish" => ["spa", "No se eligió perfil de rendimiento", "Cambia:"];
	}

	/**
	 * @dataProvider languageProvider
	 */
	public function testSkipLeavesEverythingAsItIs(string $lang, string $skippedText, string $changesText) : void{
		foreach(["\n", "0\n"] as $answer){
			[$selected, $output] = $this->runStep($answer, $lang, false);
			self::assertNull($selected);
			self::assertStringContainsString($skippedText, $output);
			self::assertSame(self::PROPERTIES, file_get_contents($this->propertiesFile()), "server.properties must not change");
		}
	}

	/**
	 * @dataProvider languageProvider
	 */
	public function testChoiceIsWrittenAndExplained(string $lang, string $skippedText, string $changesText) : void{
		[$selected, $output] = $this->runStep("2\n", $lang, false);
		self::assertSame("minigames", $selected);
		self::assertSame("minigames", ProfileSelectionFile::read($this->propertiesFile()));
		$minigames = PerformanceProfiles::get("minigames");
		self::assertNotNull($minigames);
		self::assertStringContainsString($minigames->getDescription($lang), $output);
		self::assertStringContainsString($changesText, $output);
		self::assertStringNotContainsString($skippedText, $output);
	}

	/**
	 * @dataProvider languageProvider
	 */
	public function testSmallMachineOpenWorldUsesLowResources(string $lang) : void{
		[$selected, $output] = $this->runStep("1\n", $lang, true);
		self::assertSame("low-resources", $selected);
		self::assertSame("low-resources", ProfileSelectionFile::read($this->propertiesFile()));
		self::assertStringContainsString("low-resources", $output);
	}

	public function testInvalidAnswerIsAskedAgain() : void{
		[$selected, $output] = $this->runStep("9\nabc\n3\n", "spa", false);
		self::assertSame("lobby", $selected);
		self::assertStringContainsString("Escribe un número del 0 al 4", $output);
	}

	public function testOwnValuesAreReportedAsKept() : void{
		file_put_contents($this->propertiesFile(), "motd=Test server\nview-distance=6\n");
		[$selected, $output] = $this->runStep("1\n", "eng", false);
		self::assertSame("survival", $selected);
		self::assertStringContainsString("Values you set yourself stay: view-distance", $output);
	}

	/**
	 * The wizard must write server.properties exactly like "/perf profile" does.
	 */
	public function testWritesTheSameWayAsPerfProfile() : void{
		$other = Path::join($this->dir, "other");
		mkdir($other);
		file_put_contents(Path::join($other, "server.properties"), self::PROPERTIES);

		$this->runStep("3\n", "eng", false);
		PerformanceCommand::applySelection($other, "lobby");

		self::assertSame(file_get_contents(Path::join($other, "server.properties")), file_get_contents($this->propertiesFile()));
	}
}
