<?php

//PocketMine-Fenix: code style for files written for PocketMine-Fenix (src/fenix, tests/phpunit/fenix and
//build/fenix-*.php). Same rules as .php-cs-fixer.php, but with the PocketMine-Fenix licence header.
//Run with: php-cs-fixer fix --config=.php-cs-fixer.fenix.php

/** @var PhpCsFixer\Config $upstream */
$upstream = require __DIR__ . '/.php-cs-fixer.php';

$rules = $upstream->getRules();
$rules['header_comment'] = [
	'comment_type' => 'comment',
	'header' => <<<BODY

This file is part of PocketMine-Fenix.

This program is free software: you can redistribute it and/or modify
it under the terms of the GNU Lesser General Public License as published by
the Free Software Foundation, either version 3 of the License, or
(at your option) any later version.

@author PocketMine-Fenix contributors
@link https://github.com/PocketMine-Fenix/PocketMine-Fenix


BODY,
	'location' => 'after_open'
];

$finder = PhpCsFixer\Finder::create()
	->in(__DIR__ . '/src/fenix')
	->in(__DIR__ . '/tests/phpunit/fenix')
	->append([__DIR__ . '/build/fenix-release.php', __DIR__ . '/build/fenix-java-mappings.php', __DIR__ . '/build/codegen/fenix-protocol-copies.php'])
	->append([__DIR__ . '/src/network/mcpe/protocol/types/command/CommandEnum.php']);

return (new PhpCsFixer\Config)
	->setRiskyAllowed(true)
	->setRules($rules)
	->setFinder($finder)
	->setIndent("\t")
	->setLineEnding("\n")
	->setCacheFile(__DIR__ . '/.php-cs-fixer.fenix.cache');
