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
use pocketmine\utils\Utils;
use Symfony\Component\Filesystem\Path;
use function bin2hex;
use function dirname;
use function file_put_contents;
use function is_dir;
use function min;
use function mkdir;
use function random_bytes;
use function rmdir;
use function scandir;
use function sys_get_temp_dir;
use function unlink;

/**
 * A 1-CPU Docker/Pterodactyl container on a big host must count as a small machine: the core count of the host
 * (/proc/cpuinfo) is lowered to the container's CPU limit from cgroup v2 cpu.max or cgroup v1 cpu.cfs_quota_us.
 */
class CpuLimitTest extends TestCase{
	private string $root;

	protected function setUp() : void{
		$this->root = Path::join(sys_get_temp_dir(), "fenix-cgroup-test-" . bin2hex(random_bytes(4)));
		mkdir($this->root);
	}

	protected function tearDown() : void{
		self::remove($this->root);
	}

	private static function remove(string $dir) : void{
		$entries = scandir($dir);
		foreach($entries !== false ? $entries : [] as $entry){
			if($entry === "." || $entry === ".."){
				continue;
			}
			$path = Path::join($dir, $entry);
			is_dir($path) ? self::remove($path) : unlink($path);
		}
		rmdir($dir);
	}

	private function write(string $relative, string $content) : void{
		$file = Path::join($this->root, $relative);
		if(!is_dir(dirname($file))){
			mkdir(dirname($file), 0777, true);
		}
		file_put_contents($file, $content);
	}

	public function testNoCgroupFilesMeansNoLimit() : void{
		self::assertNull(PerformanceProfiles::detectCpuLimit($this->root));
		self::assertNull(PerformanceProfiles::detectCpuLimit(Path::join($this->root, "missing")));
		self::assertSame(Utils::getCoreCount(), PerformanceProfiles::detectCores($this->root));
	}

	public function testCgroupV2() : void{
		$this->write("cpu.max", "100000 100000\n");
		self::assertSame(1.0, PerformanceProfiles::detectCpuLimit($this->root));

		$this->write("cpu.max", "150000 100000\n");
		self::assertSame(1.5, PerformanceProfiles::detectCpuLimit($this->root));

		$this->write("cpu.max", "max 100000\n");
		self::assertNull(PerformanceProfiles::detectCpuLimit($this->root));

		$this->write("cpu.max", "garbage");
		self::assertNull(PerformanceProfiles::detectCpuLimit($this->root));

		$this->write("cpu.max", "0 100000");
		self::assertNull(PerformanceProfiles::detectCpuLimit($this->root));
	}

	public function testCgroupV1() : void{
		$this->write("cpu,cpuacct/cpu.cfs_quota_us", "50000\n");
		$this->write("cpu,cpuacct/cpu.cfs_period_us", "100000\n");
		self::assertSame(0.5, PerformanceProfiles::detectCpuLimit($this->root));

		$this->write("cpu,cpuacct/cpu.cfs_quota_us", "-1\n");
		self::assertNull(PerformanceProfiles::detectCpuLimit($this->root));
	}

	public function testCgroupV1PlainController() : void{
		$this->write("cpu/cpu.cfs_quota_us", "200000");
		$this->write("cpu/cpu.cfs_period_us", "100000");
		self::assertSame(2.0, PerformanceProfiles::detectCpuLimit($this->root));
	}

	public function testLimitLowersTheCoreCount() : void{
		$machine = Utils::getCoreCount();

		$this->write("cpu.max", "100000 100000");
		self::assertSame(1, PerformanceProfiles::detectCores($this->root));

		//1.5 CPUs can keep 2 cores busy
		$this->write("cpu.max", "150000 100000");
		self::assertSame($machine > 0 ? min($machine, 2) : 2, PerformanceProfiles::detectCores($this->root));

		//a limit above the machine's cores changes nothing
		$this->write("cpu.max", "100000000 100000");
		self::assertSame($machine > 0 ? $machine : 1000, PerformanceProfiles::detectCores($this->root));
	}

	/**
	 * Some runtimes write a huge quota for "no limit". quota / period near 9.2e18 does not fit in an int; casting its
	 * ceil() wrapped to PHP_INT_MIN, and the count became 1.
	 */
	public function testHugeLimitDoesNotOverflow() : void{
		$machine = Utils::getCoreCount();

		$this->write("cpu.max", "9223372036854775807 1");
		self::assertSame($machine, PerformanceProfiles::detectCores($this->root));

		$this->write("cpu.max", "9223372036854775807 100000");
		self::assertSame($machine > 0 ? $machine : 92233720368548, PerformanceProfiles::detectCores($this->root));
	}
}
