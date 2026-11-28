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

namespace pocketmine\fenix\performance;

use PHPUnit\Framework\TestCase;
use pocketmine\fenix\performance\diagnosis\DiagnosisReport;
use pocketmine\fenix\performance\diagnosis\DiagnosisSampler;
use pocketmine\fenix\performance\diagnosis\TimingsBreakdown;
use pocketmine\timings\TimingsHandler;

/**
 * Life cycle of a /perf check: it must always end, always restore timings and never keep running after an error.
 */
class DiagnosisSamplerTest extends TestCase{
	/** @var DiagnosisReport[] */
	private array $done = [];
	/** @var string[] */
	private array $failed = [];
	/** @var list<string> */
	private array $notes = [];

	protected function setUp() : void{
		DiagnosisSampler::reset();
		TimingsHandler::setEnabled(false);
		$this->done = [];
		$this->failed = [];
		$this->notes = [];
	}

	protected function tearDown() : void{
		DiagnosisSampler::reset();
		TimingsHandler::setEnabled(false);
	}

	private function sampler(bool $buildThrows = false) : DiagnosisSampler{
		return new DiagnosisSampler(
			DiagnosisSampler::MIN_SECONDS,
			fn() : float => 20.0,
			fn() : int => 0,
			function(TimingsBreakdown $b, array $tickMs, float $seconds, float $queued, array $notes) use ($buildThrows) : DiagnosisReport{
				if($buildThrows){
					throw new \RuntimeException("broken report");
				}
				$this->notes = $notes;
				return new DiagnosisReport($b, $tickMs, $seconds, [], ["main" => 1.0, "limit" => 0.0, "process" => null, "workers" => 1, "queued" => $queued], [], null);
			},
			function(DiagnosisReport $report) : void{ $this->done[] = $report; },
			function(string $reason) : void{ $this->failed[] = $reason; }
		);
	}

	private static function runTicks(int $ticks) : void{
		for($i = 0; $i < $ticks; $i++){
			DiagnosisSampler::tickRunning();
		}
	}

	public function testCompletesAndSwitchesTimingsOffAgain() : void{
		self::assertTrue($this->sampler()->start());
		self::assertTrue(TimingsHandler::isEnabled());
		self::assertTrue(DiagnosisSampler::isRunning());
		self::assertFalse($this->sampler()->start(), "only one check at a time");

		self::runTicks(DiagnosisSampler::MIN_SECONDS * 20 + 1);
		self::assertCount(1, $this->done);
		self::assertSame([], $this->failed);
		self::assertFalse(DiagnosisSampler::isRunning());
		self::assertFalse(TimingsHandler::isEnabled());

		self::runTicks(10);
		self::assertCount(1, $this->done, "a finished check does nothing on later ticks");
	}

	public function testTimingsThatWereOnStayOn() : void{
		TimingsHandler::setEnabled();
		self::assertTrue($this->sampler()->start());
		self::runTicks(DiagnosisSampler::MIN_SECONDS * 20 + 1);
		self::assertCount(1, $this->done);
		self::assertTrue(TimingsHandler::isEnabled());
		self::assertSame([DiagnosisSampler::NOTE_ALREADY_ON], $this->notes);
	}

	public function testErrorInReportStillEndsTheCheck() : void{
		self::assertTrue($this->sampler(true)->start());
		self::runTicks(DiagnosisSampler::MIN_SECONDS * 20 + 1);
		self::assertSame(["broken report"], $this->failed);
		self::assertSame([], $this->done);
		self::assertFalse(DiagnosisSampler::isRunning());
		self::assertFalse(TimingsHandler::isEnabled());
		self::runTicks(DiagnosisSampler::MIN_SECONDS * 20 + 1);
		self::assertCount(1, $this->failed, "it must not retry every tick");
	}

	public function testThrowingCallbackDoesNotReachTheServerTick() : void{
		$sampler = new DiagnosisSampler(
			DiagnosisSampler::MIN_SECONDS,
			fn() : float => 20.0,
			fn() : int => 0,
			fn(TimingsBreakdown $b, array $tickMs, float $seconds, float $queued, array $notes) : DiagnosisReport => new DiagnosisReport($b, $tickMs, $seconds, [], ["main" => 1.0, "limit" => 0.0, "process" => null, "workers" => 1, "queued" => $queued], [], null),
			function(DiagnosisReport $report) : void{ throw new \RuntimeException("sender went away"); },
			function(string $reason) : void{ throw new \RuntimeException("also broken"); }
		);
		self::assertTrue($sampler->start());
		self::runTicks(DiagnosisSampler::MIN_SECONDS * 20 + 1); // must not throw
		self::assertFalse(DiagnosisSampler::isRunning());
		self::assertFalse(TimingsHandler::isEnabled());
	}

	public function testTimingsSwitchedOffByAnOperatorCancelsTheCheck() : void{
		self::assertTrue($this->sampler()->start());
		self::runTicks(5);
		TimingsHandler::setEnabled(false);
		self::runTicks(1);
		self::assertSame(["diag.timingsOff"], $this->failed);
		self::assertFalse(DiagnosisSampler::isRunning());
		self::assertFalse(TimingsHandler::isEnabled());
	}

	public function testResetDuringTheCheckIsReported() : void{
		TimingsHandler::setEnabled();
		self::assertTrue($this->sampler()->start());
		self::runTicks(5);
		TimingsHandler::reload();
		self::runTicks(DiagnosisSampler::MIN_SECONDS * 20);
		self::assertCount(1, $this->done);
		self::assertSame([DiagnosisSampler::NOTE_RESET], $this->notes);
		self::assertCount(0, TimingsHandler::getToggleCallbacks()->toArray(), "callbacks are removed");
	}
}
