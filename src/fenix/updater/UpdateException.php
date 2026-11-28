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

namespace pocketmine\fenix\updater;

/**
 * PocketMine-Fenix: an update check, download or verification failed. The message is shown to the user.
 */
final class UpdateException extends \RuntimeException{

	/**
	 * Turns a PHP warning from a file operation (an ErrorException under PocketMine's error handler) into a message
	 * that says what to check.
	 */
	public static function fromIoError(\ErrorException $e) : self{
		return new self("A file operation failed (" . $e->getMessage() . "). Check that the server folder is writable and the disk has free space, then try again.", 0, $e);
	}
}
