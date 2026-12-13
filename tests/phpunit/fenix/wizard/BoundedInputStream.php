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

use function fopen;
use function in_array;
use function stream_get_wrappers;
use function stream_wrapper_register;
use function strlen;
use function substr;

/**
 * Typed input for wizard tests that cannot hang: after the given text it reads as end of input, and once something has
 * read past the end MAX_READS_AT_END times (a step asking again and again), the next read throws, so a test of a
 * regression fails at once instead of never finishing. Test only.
 *
 * stream_eof() stays false on purpose: PHP stops calling stream_read() on a stream it knows to be at its end, and the
 * guard would never run. fgets() still returns false at the end, as it does on a closed standard input.
 */
final class BoundedInputStream{
	public const MAX_READS_AT_END = 50;
	private const PROTOCOL = "fenix-bounded-input";

	private static string $nextText = "";

	/** @var resource|null set by PHP for stream wrappers */
	public $context;

	private string $text = "";
	private int $position = 0;
	private int $readsAtEnd = 0;

	/**
	 * @return resource
	 */
	public static function open(string $text){
		if(!in_array(self::PROTOCOL, stream_get_wrappers(), true)){
			stream_wrapper_register(self::PROTOCOL, self::class);
		}
		self::$nextText = $text;
		$stream = fopen(self::PROTOCOL . "://input", "r");
		if($stream === false){
			throw new \RuntimeException("could not open the bounded input stream");
		}
		return $stream;
	}

	public function stream_open(string $path, string $mode, int $options, ?string &$openedPath) : bool{
		$this->text = self::$nextText;
		return true;
	}

	public function stream_read(int $count) : string{
		if($this->position >= strlen($this->text)){
			if(++$this->readsAtEnd > self::MAX_READS_AT_END){
				throw new \RuntimeException("input was read past its end more than " . self::MAX_READS_AT_END . " times: something keeps asking");
			}
			return "";
		}
		$chunk = substr($this->text, $this->position, $count);
		$this->position += strlen($chunk);
		return $chunk;
	}

	public function stream_eof() : bool{
		return false;
	}

	/**
	 * @return array<int|string, int>
	 */
	public function stream_stat() : array{
		return [];
	}
}
