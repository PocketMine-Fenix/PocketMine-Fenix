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

namespace pocketmine\fenix\multiversion\fixture;

use pocketmine\network\mcpe\protocol\DataPacket;
use pocketmine\utils\Utils;
use function array_keys;
use function class_exists;
use function count;
use function enum_exists;
use function file_get_contents;
use function implode;
use function in_array;
use function interface_exists;
use function is_a;
use function is_object;
use function ltrim;
use function preg_match;
use function preg_match_all;
use function preg_quote;
use function preg_split;
use function str_contains;
use function strlen;
use function strtolower;
use function substr;
use function trim;
use const PREG_SET_ORDER;

/**
 * Synthesizes values for typed properties and constructor parameters by reflection, so that packet
 * fixtures scale to every packet in the pool without hand-written builders.
 *
 * Three flavours (modes) exist:
 *  - MODE_ZERO:   the "smallest" value of every type (0, "", false, [], null, recursively minimal objects).
 *                 Catches fields that one side writes and the other does not read for a protocol.
 *  - MODE_SAMPLE: non-default scalars (1, "fenix", true, 1.5) and non-null optionals; arrays stay empty.
 *                 Catches width/sign mismatches (LInt vs VarInt, signed vs unsigned) and presence flags.
 *  - MODE_RICH:   like MODE_SAMPLE, but arrays get one element when their element type can be read from
 *                 PHPDoc (`list<Foo>`, `Foo[]`, `array<string, Foo>`). Reaches per-protocol branches inside
 *                 entry types (recipes, commands, attributes, ...).
 *
 * Polymorphic (abstract / interface) types are resolved through {@see registerImplementations()}; the
 * "variant" index selects which implementation is used, so a test can iterate all of them.
 */
final class ValueFactory{
	public const MODE_ZERO = 0;
	public const MODE_SAMPLE = 1;
	public const MODE_RICH = 2;

	private const MAX_DEPTH = 10;

	/**
	 * @var \Closure[]
	 * @phpstan-var array<string, \Closure(int $mode, ValueFactory $factory) : object>
	 */
	private array $classFactories = [];

	/**
	 * @var string[][]
	 * @phpstan-var array<string, list<class-string>>
	 */
	private array $implementations = [];

	/**
	 * Overrides keyed by "ShortClassName::name" (property or constructor/factory parameter) or "*::name".
	 *
	 * @var \Closure[]
	 * @phpstan-var array<string, \Closure(int $mode, ValueFactory $factory) : mixed>
	 */
	private array $valueOverrides = [];

	/** @phpstan-var array<string, array<string, string>> */
	private array $useMapCache = [];

	private int $variant = 0;

	/** @phpstan-var array<string, true> */
	private array $touchedAbstracts = [];

	/** @phpstan-var array<class-string, true> */
	private array $chosenImplementations = [];

	public function resetTouchedAbstracts() : void{
		$this->touchedAbstracts = [];
		$this->chosenImplementations = [];
	}

	/**
	 * Implementations picked for polymorphic types since the last reset.
	 *
	 * @return string[]
	 * @phpstan-return list<class-string>
	 */
	public function getChosenImplementations() : array{
		return array_keys($this->chosenImplementations);
	}

	/**
	 * Polymorphic types resolved since the last reset.
	 *
	 * @return string[]
	 */
	public function getTouchedAbstracts() : array{
		return array_keys($this->touchedAbstracts);
	}

	public function setVariant(int $variant) : void{
		$this->variant = $variant;
	}

	public function getVariant() : int{
		return $this->variant;
	}

	/**
	 * @phpstan-param \Closure(int $mode, ValueFactory $factory) : object $factory
	 */
	public function registerClassFactory(string $class, \Closure $factory) : void{
		$this->classFactories[$class] = $factory;
	}

	/**
	 * @phpstan-param list<class-string> $implementations
	 */
	public function registerImplementations(string $abstract, array $implementations) : void{
		$this->implementations[$abstract] = $implementations;
	}

	/**
	 * @phpstan-return list<class-string>
	 */
	public function getImplementations(string $abstract) : array{
		return $this->implementations[$abstract] ?? [];
	}

	/**
	 * @param string $key "ShortClassName::name" or "*::name"
	 * @phpstan-param \Closure(int $mode, ValueFactory $factory) : mixed $override
	 */
	public function registerValueOverride(string $key, \Closure $override) : void{
		$this->valueOverrides[$key] = $override;
	}

	/**
	 * @phpstan-return (\Closure(int $mode, ValueFactory $factory) : mixed)|null
	 */
	private function findOverride(string $shortClass, string $name) : ?\Closure{
		return $this->valueOverrides["$shortClass::$name"] ?? $this->valueOverrides["*::$name"] ?? null;
	}

	/**
	 * @phpstan-param \ReflectionClass<object> $owner
	 * @throws UnsupportedTypeException
	 */
	public function forType(?\ReflectionType $type, int $mode, \ReflectionClass $owner, string $name, ?string $docType, int $depth) : mixed{
		$override = $this->findOverride($owner->getShortName(), $name);
		if($override !== null){
			return $override($mode, $this);
		}
		$context = $owner->getShortName() . "::\$$name";
		if($type === null){
			throw new UnsupportedTypeException("$context: untyped");
		}
		if($depth > self::MAX_DEPTH){
			throw new UnsupportedTypeException("$context: recursion too deep");
		}
		if($type instanceof \ReflectionUnionType){
			$errors = [];
			$hasNull = false;
			foreach($type->getTypes() as $sub){
				if($sub instanceof \ReflectionNamedType && $sub->getName() === "null"){
					$hasNull = true;
					continue;
				}
				try{
					if($hasNull && $mode === self::MODE_ZERO){
						return null;
					}
					return $this->forNamedType($sub instanceof \ReflectionNamedType ? $sub->getName() : (string) $sub, $mode, $owner, $context, $docType, $depth);
				}catch(UnsupportedTypeException $e){
					$errors[] = $e->getMessage();
				}
			}
			if($hasNull || $type->allowsNull()){
				return null;
			}
			throw new UnsupportedTypeException(implode("; ", $errors));
		}
		if(!$type instanceof \ReflectionNamedType){
			throw new UnsupportedTypeException("$context: intersection types not supported");
		}
		if($type->allowsNull() && $type->getName() !== "null" && $type->getName() !== "mixed"){
			if($mode === self::MODE_ZERO){
				return null;
			}
			try{
				return $this->forNamedType($type->getName(), $mode, $owner, $context, $docType, $depth);
			}catch(UnsupportedTypeException){
				return null;
			}
		}
		return $this->forNamedType($type->getName(), $mode, $owner, $context, $docType, $depth);
	}

	/**
	 * @phpstan-param \ReflectionClass<object> $owner
	 * @throws UnsupportedTypeException
	 */
	private function forNamedType(string $name, int $mode, \ReflectionClass $owner, string $context, ?string $docType, int $depth) : mixed{
		$sample = $mode !== self::MODE_ZERO;
		return match($name){
			"int" => $sample ? 1 : 0,
			"float" => $sample ? 1.5 : 0.0,
			"string" => $sample ? "fenix" : "",
			"bool" => $sample,
			"false" => false,
			"true" => true,
			"array", "iterable" => $mode === self::MODE_RICH ? $this->richArray($docType, $owner, $context, $depth) : [],
			"null" => null,
			"self", "static" => $this->forClass($owner->getName(), $mode, $context, $depth + 1),
			"mixed" => $sample ? 1 : 0,
			default => $this->forClass($name, $mode, $context, $depth + 1)
		};
	}

	/**
	 * Builds a one-element array from a PHPDoc type such as `list<Foo>`, `Foo[]`, `array<int, Foo>` or
	 * `array<string, Foo>`. Falls back to an empty array when the element type cannot be resolved.
	 *
	 * @phpstan-param \ReflectionClass<object> $owner
	 * @return mixed[]
	 */
	private function richArray(?string $docType, \ReflectionClass $owner, string $context, int $depth) : array{
		if($docType === null){
			return [];
		}
		$docType = trim($docType);
		if(str_contains($docType, "|")){
			//e.g. "Foo[]|null": take the first array-ish alternative
			$alternatives = preg_split('/\|(?![^<]*>)/', $docType);
			foreach($alternatives !== false ? $alternatives : [] as $alt){
				$alt = trim($alt);
				if($alt !== "null"){
					$docType = $alt;
					break;
				}
			}
		}
		$stringKey = false;
		if(preg_match('/^(?:list|non-empty-list)<(.+)>$/', $docType, $m) === 1){
			$element = $m[1];
		}elseif(preg_match('/^(?:non-empty-)?array<\s*(int|string|array-key)\s*,\s*(.+)>$/', $docType, $m) === 1){
			$stringKey = $m[1] === "string";
			$element = $m[2];
		}elseif(preg_match('/^(?:non-empty-)?array<([^,]+)>$/', $docType, $m) === 1){
			$element = $m[1];
		}elseif(preg_match('/^([\\\\A-Za-z0-9_]+)\[\]$/', $docType, $m) === 1){
			$element = $m[1];
		}else{
			return [];
		}
		$element = trim($element);
		if(preg_match('/^(?:(?:non-empty-)?(?:list|array)<.+>|[\\\\A-Za-z0-9_]+\[\]|array)$/', $element) === 1){
			//nested list, e.g. list<list<RecipeIngredient>> for a crafting grid
			$inner = $element === "array" ? [] : $this->richArray($element, $owner, $context, $depth + 1);
			return count($inner) === 0 ? [] : ($stringKey ? ["fenix" => $inner] : [$inner]);
		}
		try{
			$value = match(strtolower($element)){
				"int", "positive-int", "non-negative-int" => 1,
				"string", "non-empty-string" => "fenix",
				"float" => 1.5,
				"bool" => true,
				default => preg_match('/^[\\\\A-Za-z0-9_]+$/', $element) === 1 ?
					$this->forClass($this->resolveClassName($element, $owner), self::MODE_RICH, $context, $depth + 1) :
					throw new UnsupportedTypeException("$context: unsupported element type $element")
			};
		}catch(UnsupportedTypeException){
			return [];
		}
		return $stringKey ? ["fenix" => $value] : [$value];
	}

	/**
	 * @phpstan-param \ReflectionClass<object> $owner
	 */
	private function resolveClassName(string $name, \ReflectionClass $owner) : string{
		if($name[0] === "\\"){
			return ltrim($name, "\\");
		}
		$file = $owner->getFileName();
		if($file !== false){
			if(!isset($this->useMapCache[$file])){
				$map = [];
				$source = file_get_contents($file);
				if($source !== false && preg_match_all('/^use\s+([\\\\A-Za-z0-9_]+)(?:\s+as\s+([A-Za-z0-9_]+))?\s*;/m', $source, $matches, PREG_SET_ORDER) > 0){
					foreach($matches as $match){
						$alias = isset($match[2]) ? $match[2] : (preg_match('/([A-Za-z0-9_]+)$/', $match[1], $mm) === 1 ? $mm[1] : $match[1]);
						$map[$alias] = $match[1];
					}
				}
				$this->useMapCache[$file] = $map;
			}
			$first = preg_match('/^([A-Za-z0-9_]+)/', $name, $m) === 1 ? $m[1] : $name;
			if(isset($this->useMapCache[$file][$first])){
				return $this->useMapCache[$file][$first] . (str_contains($name, "\\") ? "\\" . ltrim(substr($name, strlen($first)), "\\") : "");
			}
		}
		return $owner->getNamespaceName() . "\\" . $name;
	}

	/**
	 * @throws UnsupportedTypeException
	 */
	public function forClass(string $class, int $mode, string $context, int $depth = 0) : object{
		if($depth > self::MAX_DEPTH){
			throw new UnsupportedTypeException("$context: recursion too deep at $class");
		}
		if(isset($this->classFactories[$class])){
			return ($this->classFactories[$class])($mode, $this);
		}
		if(isset($this->implementations[$class]) && count($this->implementations[$class]) > 0){
			$impls = $this->implementations[$class];
			$this->touchedAbstracts[$class] = true;
			$implementation = $impls[$this->variant % count($impls)];
			$this->chosenImplementations[$implementation] = true;
			return $this->forClass($implementation, $mode, $context, $depth + 1);
		}
		foreach(Utils::stringifyKeys($this->classFactories) as $known => $factory){
			//a factory for a concrete subtype satisfies a request for an abstract parent / interface
			if(is_a($known, $class, true)){
				return $factory($mode, $this);
			}
		}
		if(enum_exists($class)){
			$cases = [];
			foreach((new \ReflectionEnum($class))->getCases() as $reflectCase){
				$case = $reflectCase->getValue();
				if(!in_array($case->name, ["INVALID", "UNKNOWN"], true)){
					$cases[] = $case;
				}
			}
			if(count($cases) === 0){
				throw new UnsupportedTypeException("$context: enum $class has no usable cases");
			}
			return $cases[$mode !== self::MODE_ZERO && count($cases) > 1 ? 1 : 0];
		}
		if(interface_exists($class)){
			throw new UnsupportedTypeException("$context: no factory for interface $class");
		}
		try{
			if(!class_exists($class)){
				throw new \ReflectionException("Class $class does not exist");
			}
			$reflect = new \ReflectionClass($class);
		}catch(\ReflectionException){
			throw new UnsupportedTypeException("$context: unknown class $class");
		}
		if($reflect->isAbstract()){
			throw new UnsupportedTypeException("$context: no factory for abstract class $class");
		}
		$constructor = $reflect->getConstructor();
		if($constructor !== null && !$constructor->isPublic()){
			//value types with private constructors usually expose a static named constructor
			foreach(["create", "new"] as $staticName){
				if($reflect->hasMethod($staticName)){
					$method = $reflect->getMethod($staticName);
					if($method->isStatic() && $method->isPublic()){
						$args = $this->buildArgs($method, $reflect, $mode, $depth);
						return self::guard($context, $class, fn() => $method->invokeArgs(null, $args));
					}
				}
			}
			throw new UnsupportedTypeException("$context: $class has a non-public constructor and no static create()/new()");
		}
		if($constructor === null || $constructor->getNumberOfParameters() === 0){
			$object = $reflect->newInstance();
			$this->fillProperties($object, $mode, $depth, false);
			return $object;
		}
		$args = $this->buildArgs($constructor, $reflect, $mode, $depth);
		return self::guard($context, $class, fn() => $reflect->newInstanceArgs($args));
	}

	/**
	 * @phpstan-param \ReflectionClass<object> $owner
	 * @return mixed[]
	 * @throws UnsupportedTypeException
	 */
	private function buildArgs(\ReflectionMethod $method, \ReflectionClass $owner, int $mode, int $depth) : array{
		$doc = $method->getDocComment();
		$args = [];
		foreach($method->getParameters() as $param){
			if($param->isVariadic()){
				break;
			}
			if($mode === self::MODE_ZERO && $param->isDefaultValueAvailable() && $this->findOverride($owner->getShortName(), $param->getName()) === null){
				$args[] = $param->getDefaultValue();
				continue;
			}
			$docType = $doc !== false ? self::extractDocType($doc, "param", $param->getName()) : null;
			$args[] = $this->forType($param->getType(), $mode, $owner, $param->getName(), $docType, $depth + 1);
		}
		return $args;
	}

	/**
	 * Value types validate their invariants in the constructor; generated arguments may violate them.
	 * Such rejections are reported as unsupported values instead of crashing the whole build.
	 *
	 * @phpstan-param \Closure() : mixed $create
	 * @throws UnsupportedTypeException
	 */
	private static function guard(string $context, string $class, \Closure $create) : object{
		try{
			$result = $create();
			if(!is_object($result)){
				throw new UnsupportedTypeException("$context: $class factory did not return an object");
			}
			return $result;
		}catch(\InvalidArgumentException | \LogicException | \TypeError | \ValueError $e){
			throw new UnsupportedTypeException("$context: $class rejected generated arguments: " . $e->getMessage(), 0, $e);
		}
	}

	private static function extractDocType(string $doc, string $tag, ?string $varName) : ?string{
		$nameRegex = $varName !== null ? '\s+\$' . preg_quote($varName, '/') . '\b' : '';
		//prefer the phpstan- prefixed tag, as it usually carries the precise generic type
		foreach(["@phpstan-$tag", "@$tag"] as $fullTag){
			if(preg_match('/' . preg_quote($fullTag, '/') . '\s+((?:[^\s<>]|<[^>]*(?:<[^>]*>[^>]*)*>)+)' . $nameRegex . '/', $doc, $m) === 1){
				return $m[1];
			}
		}
		return null;
	}

	/**
	 * Assigns a generated value to declared, non-static properties.
	 * Only uninitialized properties are touched unless $overwriteDefaults is set.
	 *
	 * @throws UnsupportedTypeException
	 */
	public function fillProperties(object $object, int $mode, int $depth = 0, bool $overwriteDefaults = false) : void{
		$reflect = new \ReflectionClass($object);
		foreach($reflect->getProperties() as $property){
			if($property->isStatic() || $property->getDeclaringClass()->getName() === DataPacket::class){
				continue;
			}
			if($property->isInitialized($object) && ($property->isReadOnly() || !$overwriteDefaults)){
				continue;
			}
			$doc = $property->getDocComment();
			$docType = $doc !== false ? self::extractDocType($doc, "var", null) : null;
			$property->setValue($object, $this->forType($property->getType(), $mode, $property->getDeclaringClass(), $property->getName(), $docType, $depth + 1));
		}
	}

	public static function setProperty(object $object, string $name, mixed $value) : void{
		$property = new \ReflectionProperty($object, $name);
		$property->setValue($object, $value);
	}

	public static function getProperty(object $object, string $name) : mixed{
		$property = new \ReflectionProperty($object, $name);
		return $property->isInitialized($object) ? $property->getValue($object) : null;
	}
}
