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

namespace pocketmine\fenix\distribution;

use PHPUnit\Framework\TestCase;
use pocketmine\utils\Utils;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Filesystem\Path;
use function array_filter;
use function array_merge;
use function array_values;
use function bin2hex;
use function chmod;
use function dirname;
use function explode;
use function fclose;
use function file_get_contents;
use function file_put_contents;
use function getenv;
use function implode;
use function is_array;
use function is_file;
use function is_string;
use function mkdir;
use function preg_match;
use function proc_close;
use function proc_open;
use function random_bytes;
use function realpath;
use function str_contains;
use function str_replace;
use function str_starts_with;
use function stream_get_contents;
use function substr;
use function sys_get_temp_dir;
use function trim;
use function yaml_parse_file;
use const DIRECTORY_SEPARATOR;
use const PHP_INT_MAX;

/**
 * Runs the shell steps of .github/workflows/upstream-sync.yml as they are written there, against local git
 * repositories and a stand-in for gh. Nothing leaves the machine: the push to github.com is redirected to a folder.
 *
 * The workflow only ever runs on Linux, where these tests take seconds. With Git Bash on Windows they take minutes, so
 * there they only run when FENIX_TEST_WORKFLOWS is set.
 */
final class UpstreamSyncWorkflowTest extends TestCase{
	private const WORKFLOW = __DIR__ . "/../../../../.github/workflows/upstream-sync.yml";
	private const REPOSITORY = "fenix-test/repo";

	private const GH = <<<'SH'
#!/usr/bin/env bash
printf '%s|%s\n' "$GH_TOKEN" "$*" >> "$GH_STATE/calls"
args=("$@")
title=""
head=""
state=""
for ((i = 0; i < $#; i++)); do
	case "${args[i]}" in
		--title) title="${args[i + 1]}" ;;
		--head) head="${args[i + 1]}" ;;
		--state) state="${args[i + 1]}" ;;
		--body-file) cp "${args[i + 1]}" "$GH_STATE/body" ;;
	esac
done
#prints the number if the recorded pull request or issue is one that the --jq filter asks for
open() { # $1 file holding "head title", $2 number, $3 filter
	[ -e "$1" ] || return 0
	read -r itsHead itsTitle < "$1"
	sha=$(printf '%s' "$3" | sed -n 's/.*contains("\([0-9a-f]*\)").*/\1/p')
	if [[ ( "$3" == *startswith* && "$itsTitle" == "Upstream sync waiting: "* ) || "$3" == *".title == \"$itsTitle\""* || "$3" == *"\"$itsHead\""* || ( -n "$sha" && "$itsTitle" == *"$sha"* ) ]]; then
		echo "$2"
	fi
}
case "$1 $2" in
	"pr list")
		if [ "$state" = merged ]; then
			if [ "$(cat "$GH_STATE/merged" 2> /dev/null)" = "$head" ]; then echo 5; fi
			exit
		fi
		open "$GH_STATE/pr" 7 "${args[$# - 1]}" ;;
	"api "*) open "$GH_STATE/issue" 12 "${args[$# - 1]}" ;;
	"pr create")
		if [ -e "$GH_STATE/refuse-pr" ]; then
			echo "GitHub Actions is not permitted to create or approve pull requests" >&2
			exit 1
		fi
		echo "$head $title" > "$GH_STATE/pr" ;;
	"issue create" | "issue edit") echo "- $title" > "$GH_STATE/issue" ;;
	"issue close") rm "$GH_STATE/issue" ;;
	"issue comment" | "workflow run") ;;
	*) echo "unexpected gh call: $*" >&2; exit 2 ;;
esac
SH;

	private string $dir;
	private string $bash = "bash";

	protected function setUp() : void{
		if(DIRECTORY_SEPARATOR === "\\"){
			if(getenv("FENIX_TEST_WORKFLOWS") === false){
				self::markTestSkipped("slow on Windows: set FENIX_TEST_WORKFLOWS=1 to run it");
			}
			//"bash" on Windows may be the one of WSL: use the one that comes with git
			$this->bash = dirname(trim($this->exec(["git", "--exec-path"], sys_get_temp_dir())), 3) . "/bin/bash.exe";
			if(!is_file($this->bash)){
				self::markTestSkipped("needs Git Bash");
			}
		}
		$dir = Path::join(sys_get_temp_dir(), "fenix-sync-test-" . bin2hex(random_bytes(6)));
		mkdir($dir);
		$this->dir = str_replace("\\", "/", (string) realpath($dir));

		file_put_contents("$this->dir/gitconfig", "[user]\n\tname = test\n\temail = test@localhost\n" .
			"[core]\n\tautocrlf = false\n" .
			"[url \"$this->dir/origin.git\"]\n\tinsteadOf = https://github.com/" . self::REPOSITORY . ".git\n" .
			"[protocol \"https\"]\n\tallow = never\n");
		mkdir("$this->dir/state");
		mkdir("$this->dir/bin");
		file_put_contents("$this->dir/bin/gh", self::GH);
		chmod("$this->dir/bin/gh", 0755);

		$upstream = "$this->dir/upstream";
		mkdir($upstream);
		$this->git($upstream, "init", "-q", "-b", "stable");
		$this->write($upstream, "src/VersionInfo.php", self::versionInfo("NG-PocketMine-MP", "5.0.0", "https://github.com/pmmp/PocketMine-MP"));
		$this->write($upstream, "file.txt", "one\n");
		$this->commit($upstream, "base");

		$this->git($this->dir, "clone", "-q", "--bare", "upstream", "origin.git");
		$this->git($this->dir, "clone", "-q", "origin.git", "fenix");
		$fenix = "$this->dir/fenix";
		$this->git($fenix, "switch", "-q", "-c", "next");
		$this->write($fenix, "src/VersionInfo.php", self::versionInfo("PocketMine-Fenix", "5.0.0", "https://github.com/PocketMine-Fenix/PocketMine-Fenix"));
		$this->write($fenix, ".github/workflows/main.yml", "name: CI\n");
		$this->commit($fenix, "fenix");
		$this->git($fenix, "push", "-q", "origin", "next");
	}

	protected function tearDown() : void{
		if(isset($this->dir)){
			//git marks its objects read-only, which stops Windows from deleting them
			(new Filesystem())->chmod($this->dir, 0700, 0, true);
			(new Filesystem())->remove($this->dir);
		}
	}

	public function testVersionInfoIsResolvedAndCiIsStarted() : void{
		$branch = $this->upstreamCommits("5.0.1");

		$check = $this->sync();

		self::assertSame(["needed" => "true", "exists" => "false"], ["needed" => $check["needed"], "exists" => $check["exists"]]);
		self::assertSame(
			trim(self::versionInfo("PocketMine-Fenix", "5.0.1", "https://github.com/PocketMine-Fenix/PocketMine-Fenix")),
			trim($this->git("$this->dir/origin.git", "show", "$branch:src/VersionInfo.php"))
		);
		self::assertSame("name: CI\n", $this->git("$this->dir/origin.git", "show", "$branch:.github/workflows/main.yml"), "upstream's workflows are never taken");
		self::assertStringStartsWith("$branch Merge upstream", $this->state("pr"));
		self::assertSame([
			"own-token|workflow run main.yml --repo " . self::REPOSITORY . " --ref $branch",
			"own-token|workflow run fenix-multiversion.yml --repo " . self::REPOSITORY . " --ref $branch"
		], $this->ghCalls("workflow run"));
		self::assertSame("false", $this->sync()["needed"], "the open pull request is enough");

		//once Fenix changes something else in that file, the script must not decide for the maintainer
		$fenix = "$this->dir/fenix";
		$this->write($fenix, "src/VersionInfo.php", self::versionInfo("PocketMine-Fenix", "5.0.0", "https://github.com/PocketMine-Fenix/PocketMine-Fenix", "fenix"));
		$this->commit($fenix, "a third change");
		$this->git($fenix, "push", "-q", "origin", "next");
		$this->upstreamCommits("5.0.2");

		$this->sync();

		self::assertStringContainsString("- `src/VersionInfo.php`", $this->state("body"));
	}

	public function testOtherConflictsAreListedAndCiWaits() : void{
		$fenix = "$this->dir/fenix";
		$this->write($fenix, "file.txt", "fenix\n");
		$this->commit($fenix, "fenix changes the file");
		$this->git($fenix, "push", "-q", "origin", "next");
		$branch = $this->upstreamCommits("5.0.1", "upstream\n");

		$this->sync();

		self::assertStringStartsWith("$branch [conflicts] Merge upstream", $this->state("pr"));
		self::assertStringContainsString("- `file.txt`", $this->state("body"));
		self::assertStringNotContainsString("VersionInfo.php`", $this->state("body"));
		self::assertSame([], $this->ghCalls("workflow run"));
	}

	public function testRefusedPullRequestIsReportedInOneIssue() : void{
		file_put_contents("$this->dir/state/refuse-pr", "");
		$this->upstreamCommits("5.0.1");

		$this->sync();

		self::assertStringStartsWith("- Upstream sync waiting: Merge upstream", $this->state("issue"));
		self::assertStringContainsString("could not be created", $this->state("body"));
		self::assertStringStartsWith("own-token|", $this->ghCalls("issue create")[0] ?? "");
		self::assertSame("false", $this->sync()["needed"], "the open issue is enough");

		$this->upstreamCommits("5.0.2");
		$this->sync();

		self::assertStringContainsString("(5.0.2)", $this->state("issue"));
		self::assertCount(1, $this->ghCalls("issue create"), "the open issue is updated, not doubled");
		self::assertCount(1, $this->ghCalls("issue edit 12"));
		self::assertCount(1, $this->ghCalls("issue comment 12"));

		//GitHub refuses workflow files pushed with its own token: that has to reach the issue too
		$this->write("$this->dir/origin.git", "hooks/pre-receive", "#!/bin/sh\nexit 1\n");
		chmod("$this->dir/origin.git/hooks/pre-receive", 0755);
		$this->upstreamCommits("5.0.3");
		$this->sync();

		self::assertStringContainsString("The branch could not be pushed", $this->state("body"));
		self::assertStringContainsString("(5.0.3)", $this->state("issue"));
		self::assertCount(4, $this->ghCalls("workflow run"), "no CI for a branch that is not there");
	}

	public function testPushedBranchThatNobodyWasToldAboutIsReportedAsItIs() : void{
		$branch = $this->upstreamCommits("5.0.1");
		$this->sync();
		//as if opening the pull request had failed, and somebody had then worked on the branch
		(new Filesystem())->remove(["$this->dir/state/pr", "$this->dir/state/calls"]);
		$fenix = "$this->dir/fenix";
		$this->git($fenix, "fetch", "-q", "origin");
		$this->git($fenix, "switch", "-q", "-c", "work", "origin/$branch");
		$this->write($fenix, "fix.txt", "by hand\n");
		$this->commit($fenix, "fix by hand");
		$this->git($fenix, "push", "-q", "origin", "work:$branch");
		$tip = $this->git("$this->dir/origin.git", "rev-parse", $branch);

		$check = $this->sync();

		self::assertSame(["needed" => "true", "exists" => "true"], ["needed" => $check["needed"], "exists" => $check["exists"]]);
		self::assertSame($tip, $this->git("$this->dir/origin.git", "rev-parse", $branch));
		self::assertStringStartsWith("$branch Merge upstream", $this->state("pr"));
		self::assertCount(2, $this->ghCalls("workflow run"));
	}

	public function testRefusedPushIsReportedWhateverTheCause() : void{
		$fenix = "$this->dir/fenix";
		$this->write($fenix, "file.txt", "fenix\n");
		$this->commit($fenix, "fenix changes the file");
		$this->git($fenix, "push", "-q", "origin", "next");
		$this->write("$this->dir/origin.git", "hooks/pre-receive", "#!/bin/sh\nexit 1\n");
		chmod("$this->dir/origin.git/hooks/pre-receive", 0755);
		$this->write("$this->dir/upstream", "file.txt", "upstream\n");
		$this->commit("$this->dir/upstream", "no workflow change");

		$this->sync();

		self::assertStringStartsWith("- Upstream sync waiting: [conflicts]", $this->state("issue"));
		$body = $this->state("body");
		self::assertStringContainsString("it may have expired", $body);
		self::assertStringContainsString("- `file.txt`", $body);
		self::assertStringContainsString("manual procedure", $body);
		self::assertStringNotContainsString("workflows permission", $body);
		self::assertStringNotContainsString("on this branch", $body, "there is no branch on GitHub");
		self::assertStringNotContainsString("Run workflow", $body);

		//a refused UPSTREAM_SYNC_TOKEN: the second attempt, with the run's own token, works
		$this->write("$this->dir/origin.git", "hooks/pre-receive", "#!/bin/sh\n[ -e refused ] && exit 0\ntouch refused\nexit 1\n");
		chmod("$this->dir/origin.git/hooks/pre-receive", 0755);
		$branch = $this->upstreamCommits("5.0.1");
		$this->sync();

		self::assertStringStartsWith("$branch [conflicts] Merge upstream", $this->state("pr"));
		self::assertStringStartsWith("own-token|", $this->ghCalls("pr create")[0] ?? "");
		self::assertSame("", $this->state("issue"), "the pull request replaces the waiting issue");
	}

	public function testSquashedPullRequestIsNotOpenedAgain() : void{
		$branch = $this->upstreamCommits("5.0.1");
		$this->sync();
		self::assertStringContainsString("Create a merge commit", $this->state("body"));

		(new Filesystem())->rename("$this->dir/state/pr", "$this->dir/state/squashed");
		file_put_contents("$this->dir/state/merged", $branch);

		self::assertSame("false", $this->sync()["needed"]);
		$this->upstreamCommits("5.0.2");
		self::assertSame("true", $this->sync()["needed"], "the next upstream commit is a new sync");
	}

	public function testFailedRunsAreReportedInOneIssueUntilOneWorks() : void{
		$report = self::arrayAt(self::arrayAt(self::arrayAt(yaml_parse_file(self::WORKFLOW))["jobs"] ?? null)["report"] ?? null);
		self::assertSame(["merge", "publish"], $report["needs"] ?? null);
		self::assertSame('${{ !cancelled() }}', $report["if"] ?? null, "without it the job is skipped when one before it fails");
		$step = self::arrayAt(self::arrayAt($report["steps"] ?? null)[0] ?? null);
		[$cwd, $temp] = $this->checkout();

		foreach(["false", "true", "true"] as $failed){
			$this->step($step, $cwd, $temp, [], ["report" => ["failed" => $failed]]);
		}
		self::assertCount(1, $this->ghCalls("issue create"));
		self::assertSame("- Upstream sync failed", $this->state("issue"));

		$this->step($step, $cwd, $temp, [], ["report" => ["failed" => "false"]]);
		self::assertSame("", $this->state("issue"));
	}

	public function testCiGetsNoSecrets() : void{
		$main = self::arrayAt(yaml_parse_file(dirname(self::WORKFLOW) . "/main.yml"));
		foreach(self::arrayAt($main["jobs"] ?? null) as $job){
			self::assertArrayNotHasKey("secrets", self::arrayAt($job), "CI also runs unreviewed upstream code");
		}
	}

	private static function versionInfo(string $name, string $version, string $url, string $channel = "stable") : string{
		return "<?php\nfinal class VersionInfo{\n\tpublic const NAME = \"$name\";\n\tpublic const BASE_VERSION = \"$version\";\n" .
			"\tpublic const IS_DEVELOPMENT_BUILD = true;\n\tpublic const BUILD_CHANNEL = \"$channel\";\n\tpublic const GITHUB_URL = \"$url\";\n}\n";
	}

	/**
	 * Adds a commit to upstream and returns the name of the branch the workflow will use for it.
	 */
	private function upstreamCommits(string $version, ?string $file = null) : string{
		$upstream = "$this->dir/upstream";
		$this->write($upstream, "src/VersionInfo.php", self::versionInfo("NG-PocketMine-MP", $version, "https://github.com/pmmp/PocketMine-MP"));
		$this->write($upstream, ".github/workflows/main.yml", "name: upstream $version\n");
		if($file !== null){
			$this->write($upstream, "file.txt", $file);
		}
		$this->commit($upstream, $version);
		return "upstream-sync/" . substr($this->git($upstream, "rev-parse", "HEAD"), 0, 12);
	}

	/**
	 * One run of the workflow. Returns the outputs of its "check" step.
	 *
	 * @return string[]
	 * @phpstan-return array<string, string>
	 */
	private function sync() : array{
		$workflow = self::arrayAt(yaml_parse_file(self::WORKFLOW));
		$jobs = self::arrayAt($workflow["jobs"] ?? null);
		$env = self::arrayAt($workflow["env"] ?? null);
		$env["UPSTREAM_REPO"] = "$this->dir/upstream";

		[$merge, $mergeTemp] = $this->checkout();
		$outputs = ["check" => [], "merge" => []];
		foreach(self::arrayAt(self::arrayAt($jobs["merge"] ?? null)["steps"] ?? null) as $step){
			$step = self::arrayAt($step);
			if(!isset($step["run"])){
				continue;
			}
			$id = is_string($step["id"] ?? null) ? $step["id"] : "";
			if($id === "merge" && ($outputs["check"]["needed"] ?? "") !== "true"){
				return $outputs["check"];
			}
			$outputs[$id] = $this->step($step, $merge, $mergeTemp, $env, $outputs);
		}

		$mergeJob = self::arrayAt($jobs["merge"] ?? null);
		$jobOutputs = [];
		foreach(self::arrayAt($mergeJob["outputs"] ?? null) as $name => $expression){
			$jobOutputs[$name] = $this->expression($expression, $outputs);
		}

		[$publish, $publishTemp] = $this->checkout();
		mkdir("$publishTemp/sync");
		foreach(["sync.bundle", "github-changes.txt"] as $artifact){
			if(is_file("$mergeTemp/$artifact")){
				(new Filesystem())->copy("$mergeTemp/$artifact", "$publishTemp/sync/$artifact");
			}
		}
		foreach(self::arrayAt(self::arrayAt($jobs["publish"] ?? null)["steps"] ?? null) as $step){
			$step = self::arrayAt($step);
			if(isset($step["run"])){
				$this->step($step, $publish, $publishTemp, $env, ["merge" => $jobOutputs]);
			}
		}
		return $outputs["check"];
	}

	/**
	 * What actions/checkout with fetch-depth 0 leaves behind, plus an empty $RUNNER_TEMP.
	 *
	 * @return string[]
	 * @phpstan-return array{string, string}
	 */
	private function checkout() : array{
		$run = "$this->dir/run-" . bin2hex(random_bytes(4));
		mkdir("$run/temp", 0777, true);
		$this->git($this->dir, "clone", "-q", "--branch", "next", "origin.git", "$run/checkout");
		return ["$run/checkout", "$run/temp"];
	}

	/**
	 * @param mixed[]   $step
	 * @param mixed[]   $env
	 * @param mixed[][] $outputs
	 * @phpstan-param array<int|string, mixed> $env
	 *
	 * @return string[] what the step wrote to $GITHUB_OUTPUT
	 * @phpstan-return array<string, string>
	 */
	private function step(array $step, string $cwd, string $temp, array $env, array $outputs) : array{
		/** @phpstan-var array<string, string> $variables */
		$variables = ["RUNNER_TEMP" => $temp, "GITHUB_OUTPUT" => "$temp/output", "GH_STATE" => "$this->dir/state"];
		foreach(Utils::promoteKeys(array_merge($env, self::arrayAt($step["env"] ?? []))) as $name => $value){
			$variables[$name] = $this->expression($value, $outputs);
		}
		self::assertIsString($step["run"]);
		//the variables are set in the script because proc_open() drops the empty ones, which Actions passes on
		$script = "export PATH=\"\$(cd '$this->dir/bin' && pwd):\$PATH\"\n";
		foreach(Utils::promoteKeys($variables) as $name => $value){
			$script .= "export $name='" . str_replace("'", "'\\''", $value) . "'\n";
		}
		file_put_contents("$temp/step.sh", $script . $step["run"]);
		file_put_contents("$temp/output", "");
		$this->exec([$this->bash, "--noprofile", "--norc", "-e", "$temp/step.sh"], $cwd);

		$result = [];
		foreach(explode("\n", trim((string) file_get_contents("$temp/output")), PHP_INT_MAX) as $line){
			if($line === ""){
				continue;
			}
			[$name, $value] = explode("=", $line, 2);
			$result[$name] = $value;
		}
		return $result;
	}

	/**
	 * The few GitHub expressions this workflow passes to its scripts.
	 *
	 * @param mixed[][] $outputs
	 */
	private function expression(mixed $value, array $outputs) : string{
		self::assertIsString($value);
		if(preg_match('/^\$\{\{ (.+) \}\}$/', $value, $m) !== 1){
			return $value;
		}
		if($m[1] === "contains(needs.*.result, 'failure')"){
			$failed = $outputs["report"]["failed"] ?? "";
			self::assertIsString($failed);
			return $failed;
		}
		if(str_starts_with($m[1], "github.server_url }}")){
			return "https://github.com/" . self::REPOSITORY . "/actions/runs/1";
		}
		if($m[1] === "github.token"){
			return "own-token";
		}
		if($m[1] === "secrets.UPSTREAM_SYNC_TOKEN || github.token"){
			return "sync-token";
		}
		if($m[1] === "github.repository"){
			return self::REPOSITORY;
		}
		self::assertSame(1, preg_match('/^(?:steps|needs)\.(\w+)\.outputs\.(\w+)$/', $m[1], $output), "unknown expression $m[1]");
		//a step that was skipped, or did not set it, gives an empty string
		$result = $outputs[$output[1]][$output[2]] ?? "";
		self::assertIsString($result);
		return $result;
	}

	/**
	 * @return mixed[]
	 * @phpstan-return array<int|string, mixed>
	 */
	private static function arrayAt(mixed $value) : array{
		self::assertTrue(is_array($value));
		return $value;
	}

	private function state(string $name) : string{
		return is_file("$this->dir/state/$name") ? trim((string) file_get_contents("$this->dir/state/$name")) : "";
	}

	/**
	 * @return string[]
	 */
	private function ghCalls(string $command) : array{
		return array_values(array_filter(
			explode("\n", $this->state("calls"), PHP_INT_MAX),
			fn(string $call) : bool => str_contains($call, "|") && str_starts_with(explode("|", $call, 2)[1], $command)
		));
	}

	private function write(string $repository, string $file, string $contents) : void{
		(new Filesystem())->dumpFile("$repository/$file", $contents);
	}

	private function commit(string $repository, string $message) : void{
		$this->git($repository, "add", "-A");
		$this->git($repository, "commit", "-q", "-m", $message);
	}

	private function git(string $cwd, string ...$arguments) : string{
		return $this->exec(["git", ...array_values($arguments)], $cwd);
	}

	/**
	 * @phpstan-param list<string> $command
	 */
	private function exec(array $command, string $cwd) : string{
		$env = getenv();
		//a git hook or a developer's own settings must not reach the scratch repositories
		unset($env["GIT_DIR"], $env["GIT_WORK_TREE"], $env["GIT_INDEX_FILE"]);
		if(isset($this->dir)){
			$env["GIT_CONFIG_GLOBAL"] = "$this->dir/gitconfig";
			$env["GIT_CONFIG_NOSYSTEM"] = "1";
		}
		//a file, not pipes: two of them could fill up and stall the process
		$log = sys_get_temp_dir() . "/fenix-sync-test-" . bin2hex(random_bytes(6)) . ".log";
		$process = proc_open($command, [1 => ["pipe", "w"], 2 => ["file", $log, "w"]], $pipes, $cwd, $env);
		self::assertNotFalse($process);
		$output = (string) stream_get_contents($pipes[1]);
		fclose($pipes[1]);
		$code = proc_close($process);
		$errors = (string) file_get_contents($log);
		(new Filesystem())->remove($log);
		self::assertSame(0, $code, implode(" ", $command) . "\n$output\n$errors");
		return $output;
	}
}
