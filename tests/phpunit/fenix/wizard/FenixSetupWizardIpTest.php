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
use pocketmine\utils\TextFormat;
use Symfony\Component\Filesystem\Path;
use function fopen;
use function fwrite;
use function ob_get_clean;
use function ob_start;
use function rewind;
use function sys_get_temp_dir;

/**
 * The wizard looks up the public IP only when the operator says yes. The lookup is injected, so these tests never
 * touch the network.
 */
final class FenixSetupWizardIpTest extends TestCase{
	private const FAKE_IP = "203.0.113.7";

	/**
	 * @return array{int, string} lookups made, console output without colours
	 */
	private function answer(string $answers, string $lang, ?bool $interactive = null, string|false $lookupResult = self::FAKE_IP) : array{
		$input = fopen("php://memory", "r+");
		self::assertNotFalse($input);
		fwrite($input, $answers);
		rewind($input);
		$lookups = 0;
		$lookup = function() use (&$lookups, $lookupResult) : string|false{
			$lookups++;
			return $lookupResult;
		};
		$wizard = new FenixSetupWizard(Path::join(sys_get_temp_dir(), "fenix-wizard-ip-unused"), $input, false, $lang, $lookup, $interactive);
		ob_start();
		$wizard->printIpDetails();
		$output = TextFormat::clean((string) ob_get_clean());
		return [$lookups, $output];
	}

	/**
	 * @return string[][]
	 * @phpstan-return array<string, array{string, string, string}>
	 */
	public static function languages() : array{
		return [
			"English" => ["eng", "api.ipify.org", "what is my IP"],
			"Spanish" => ["spa", "api.ipify.org", "cuál es mi IP"],
		];
	}

	/**
	 * @dataProvider languages
	 */
	public function testDefaultAnswerContactsNobody(string $lang, string $askText, string $guidance) : void{
		[$lookups, $output] = $this->answer("\n\n", $lang);
		self::assertSame(0, $lookups);
		self::assertStringContainsString($askText, $output);
		self::assertStringContainsString($guidance, $output);
		self::assertStringContainsString("19132", $output);
		self::assertStringNotContainsString(self::FAKE_IP, $output);
	}

	/**
	 * @dataProvider languages
	 */
	public function testClosedInputContactsNobody(string $lang, string $askText, string $guidance) : void{
		[$lookups, $output] = $this->answer("", $lang);
		self::assertSame(0, $lookups);
		self::assertStringContainsString($guidance, $output);
	}

	public function testNoContactsNobody() : void{
		foreach(["n\n\n", "no\n\n", "maybe\n\n"] as $answers){
			[$lookups, $output] = $this->answer($answers, "eng");
			self::assertSame(0, $lookups, $answers);
			self::assertStringNotContainsString(self::FAKE_IP, $output);
		}
	}

	/**
	 * @dataProvider languages
	 */
	public function testYesPrintsTheLookedUpAddress(string $lang, string $askText, string $guidance) : void{
		[$lookups, $output] = $this->answer($lang === "spa" ? "s\n\n" : "y\n\n", $lang);
		self::assertSame(1, $lookups);
		self::assertStringContainsString(self::FAKE_IP, $output);
		self::assertStringNotContainsString($guidance, $output);
	}

	public function testYesFromAnInputNobodyTypesContactsNobody() : void{
		[$lookups, $output] = $this->answer("y\n\n", "eng", false);
		self::assertSame(0, $lookups);
		self::assertStringNotContainsString(self::FAKE_IP, $output);
		self::assertStringContainsString("what is my IP", $output);
	}

	/**
	 * @dataProvider languages
	 */
	public function testInputNobodyTypesIsNotAsked(string $lang, string $askText, string $guidance) : void{
		[$lookups, $output] = $this->answer("y\n\n", $lang, false);
		self::assertSame(0, $lookups);
		self::assertStringNotContainsString($askText, $output);
		self::assertStringContainsString($guidance, $output);
	}

	public function testFailedLookupSaysUnknown() : void{
		[$lookups, $output] = $this->answer("y\n\n", "eng", null, false);
		self::assertSame(1, $lookups);
		self::assertStringContainsString("public IP unknown", $output);
	}
}
