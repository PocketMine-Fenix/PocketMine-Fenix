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

namespace pocketmine\fenix\crash;

use PHPUnit\Framework\TestCase;
use pocketmine\crash\CrashDump;
use pocketmine\crash\CrashDumpData;
use pocketmine\fenix\lang\FenixLanguage;
use pocketmine\lang\Language;
use pocketmine\Server;
use pocketmine\utils\MainLogger;
use function implode;
use function ob_get_clean;
use function ob_start;

final class PluginCrashNoticeTest extends TestCase{

	/**
	 * @param string[] $trace
	 */
	private static function data(string $involvement, string $plugin, string $file = "plugins/Shop.phar/src/shop/Main", array $trace = []) : CrashDumpData{
		$data = new CrashDumpData();
		$data->plugin_involvement = $involvement;
		$data->plugin = $plugin;
		$data->error = ["type" => "Error", "message" => 'Call to undefined method pocketmine\player\Player::addMoney()', "file" => $file, "line" => 42];
		$data->trace = $trace;
		return $data;
	}

	private static function text(CrashDumpData $data, string $language = "eng") : string{
		return implode("\n", PluginCrashNotice::lines($data, new FenixLanguage($language)));
	}

	public function testSaysWhichPluginWhatFailedAndWhatToDo() : void{
		$data = self::data(CrashDump::PLUGIN_INVOLVEMENT_DIRECT, "Shop");

		$english = self::text($data);
		self::assertStringContainsString('The plugin "Shop" stopped the server.', $english);
		self::assertStringContainsString('What failed: Call to undefined method pocketmine\player\Player::addMoney()', $english);
		self::assertStringContainsString("Where: plugins/Shop.phar/src/shop/Main, line 42", $english);
		self::assertStringContainsString('update "Shop"', $english);
		self::assertStringContainsString('"plugins" folder', $english);

		$spanish = self::text($data, "spa");
		self::assertStringContainsString('El plugin "Shop" detuvo el servidor.', $spanish);
		self::assertStringContainsString("línea 42", $spanish);
		self::assertStringContainsString('carpeta "plugins"', $spanish);
	}

	public function testAPluginFurtherUpTheCallStackIsNamedAsTheLikelyCause() : void{
		$text = self::text(self::data(CrashDump::PLUGIN_INVOLVEMENT_INDIRECT, "Shop", "pmsrc/src/world/World"));
		self::assertStringContainsString("most likely cause", $text);
		self::assertStringContainsString("Where: pmsrc/src/world/World, line 42", $text);
	}

	public function testAPluginThatFailsWhileLoadingIsNamedByItsFile() : void{
		//the plugin is not in the plugin list yet, so the crash dump has no name for it
		self::assertStringContainsString('"Shop.phar"', self::text(self::data(CrashDump::PLUGIN_INVOLVEMENT_DIRECT, "")));
		self::assertStringContainsString('"Old Shop (1).phar"', self::text(self::data(CrashDump::PLUGIN_INVOLVEMENT_INDIRECT, "", "pmsrc/src/plugin/PluginBase", [
			'#0 pmsrc/src/plugin/PluginBase(10): example()',
			'#1 plugins/Old Shop (1).phar/src/shop/Main(12): pocketmine\plugin\PluginBase->saveResource("plugins/other")'
		])));
		//a single-file script plugin
		self::assertStringContainsString('"Tiny"', self::text(self::data(CrashDump::PLUGIN_INVOLVEMENT_DIRECT, "", "plugins/Tiny")));
	}

	public function testACrashThatIsNotFromAPluginAddsNothing() : void{
		self::assertSame("", self::text(self::data(CrashDump::PLUGIN_INVOLVEMENT_NONE, "", "pmsrc/src/Server")));
		//code outside the server that is not in the plugins folder either: nothing that could be updated or moved
		self::assertSame("", self::text(self::data(CrashDump::PLUGIN_INVOLVEMENT_DIRECT, "", "somewhere/else")));
	}

	public function testRunningOutOfMemoryIsNotBlamedOnThePluginThatAskedLast() : void{
		foreach(['Allowed memory size of 1073741824 bytes exhausted (tried to allocate 20480 bytes)', 'Out of memory (allocated 2097152 bytes) (tried to allocate 20480 bytes)'] as $message){
			$data = self::data(CrashDump::PLUGIN_INVOLVEMENT_DIRECT, "Shop");
			$data->error["message"] = $message;
			self::assertSame("", self::text($data));
		}
	}

	public function testWritesInTheServerLanguage() : void{
		$server = $this->createMock(Server::class);
		$server->method("getLogger")->willReturn(new MainLogger(null, false, "Main", new \DateTimeZone("UTC")));
		$server->method("getLanguage")->willReturn(new Language("spa"));

		ob_start();
		try{
			PluginCrashNotice::log($server, self::data(CrashDump::PLUGIN_INVOLVEMENT_DIRECT, "Shop"));
		}finally{
			$console = (string) ob_get_clean();
		}

		self::assertStringContainsString('EMERGENCY]: El plugin "Shop" detuvo el servidor.', $console);
		self::assertStringContainsString("Qué hacer:", $console);
	}

	public function testNeverThrows() : void{
		$server = $this->createMock(Server::class);
		$server->expects(self::once())->method("getLanguage")->willThrowException(new \Error("half started server"));

		PluginCrashNotice::log($server, self::data(CrashDump::PLUGIN_INVOLVEMENT_DIRECT, "Shop"));
	}
}
