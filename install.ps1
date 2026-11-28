<#
.SYNOPSIS
    Installs or updates a PocketMine-Fenix server on Windows.

.DESCRIPTION
    One command, no admin rights needed:

        irm https://raw.githubusercontent.com/PocketMine-Fenix/PocketMine-Fenix/HEAD/install.ps1 | iex

    What it does:
      1. Picks the server folder: the current folder if it already holds a PocketMine-Fenix server, otherwise .\PocketMine-Fenix
      2. Downloads PocketMine-Fenix.phar, start.cmd and start.ps1 from the latest GitHub release into a temporary folder
      3. Downloads a PHP build made for PocketMine (see "PHP binary source" below) into the same temporary folder
      4. Verifies every download, unpacks PHP there and checks that it starts with the required extensions
      5. Only then replaces the old files; if that fails half-way, the previous files are put back

    It is safe to run again: it only replaces PocketMine-Fenix.phar, the start scripts and bin\php.
    worlds\, players\, plugins\, plugin_data\, server.properties, pocketmine.yml and every other file are never touched.
    A replaced phar or start script is kept as <name>.bak. Replacing bin\php discards local edits to bin\php\php.ini;
    the previous php.ini is kept as bin\php.ini.bak.
    Network traffic: api.github.com (release information), github.com and *.githubusercontent.com (the downloads). Nothing else.

    Settings can be passed as parameters (when running the file) or as environment variables (when using irm | iex):
      -Dir / FENIX_DIR                  Server folder
      -Version / FENIX_VERSION          Release tag to install, e.g. 5.48.0 (default: latest release)
      -PhpSource / FENIX_PHP_SOURCE     PHP binaries release, "owner/repo@tag" (not checksum-pinned, see below)
      -PhpVersion / FENIX_PHP_VERSION   PHP version, e.g. 8.4 (not checksum-pinned unless it is the default)
      -SkipPhp / FENIX_SKIP_PHP=1       Do not install or update PHP

.EXAMPLE
    .\install.ps1 -Dir C:\MinecraftServer

.EXAMPLE
    $env:FENIX_DIR = "C:\MinecraftServer"; irm https://raw.githubusercontent.com/PocketMine-Fenix/PocketMine-Fenix/HEAD/install.ps1 | iex
#>
[CmdletBinding()]
param(
	[string]$Dir = $env:FENIX_DIR,
	[string]$Version = $env:FENIX_VERSION,
	[string]$PhpSource = $env:FENIX_PHP_SOURCE,
	[string]$PhpVersion = $env:FENIX_PHP_VERSION,
	[switch]$SkipPhp = ($env:FENIX_SKIP_PHP -eq "1")
)

# ============================================================================================
#  PHP binary source -- the one setting to change when switching PHP providers.
#  Format: "<GitHub owner>/<repository>@<release tag>". The release must contain assets named
#  PHP-<version>-Windows-x64-PM5.zip / PHP-<version>-Linux-x86_64-PM5.tar.gz / PHP-<version>-MacOS-<arch>-PM5.tar.gz
#  (the naming used by pmmp/PHP-Binaries and its continuations). Keep install.sh and INSTALL.md in sync.
#
#  The archive of the default source is pinned by SHA-256 below. GitHub releases are not immutable (assets can be
#  replaced under the same tag), so the installer refuses a default-source archive whose checksum differs, and it
#  does not trust checksums served by the release itself for PHP. When you change the source, update this value
#  (get it from the release page or with: gh api repos/OWNER/REPO/releases/tags/TAG --jq '.assets[]|.name+" "+.digest').
# ============================================================================================
$FenixDefaultPhpSource = "axolotl-pm/PHP-Binaries@php-build-42"
$FenixDefaultPhpVersion = "8.4"
$FenixPhpSha256Windows = "10d0a994b618282682aeeb3e15d4c8d4207910a9c9430e8e33de9e8726799d3a" # PHP-8.4-Windows-x64-PM5.zip
# Linux/macOS (used by install.sh): Linux-x86_64 603bb1178cdcb95de2fb70da5d9130db6e61d792b3c40be6d367bc983b80fb09,
# MacOS-arm64 b7935415c2edac3722d48ad269f9acaea25e80b6b765975b0aa139d50c71be3f, MacOS-x86_64 79e4dcf82c03ed919364282cc613f7533421222d0c16b152633bf0a3e379daee

$FenixRepo = "PocketMine-Fenix/PocketMine-Fenix"
# Running a saved file (.\install.ps1) can report failure through the exit code; "irm | iex" must not close the window.
$FenixRunAsFile = -not [string]::IsNullOrEmpty($MyInvocation.MyCommand.Path)

function Install-PocketMineFenix{
	param([string]$Dir, [string]$Version, [string]$PhpSource, [string]$PhpVersion, [bool]$SkipPhp)

	$ErrorActionPreference = "Stop"
	$ProgressPreference = "SilentlyContinue" # the progress bar makes Invoke-WebRequest very slow on Windows PowerShell 5.1
	[Net.ServicePointManager]::SecurityProtocol = [Net.ServicePointManager]::SecurityProtocol -bor [Net.SecurityProtocolType]::Tls12

	if([string]::IsNullOrWhiteSpace($PhpSource)){ $PhpSource = $FenixDefaultPhpSource }
	if([string]::IsNullOrWhiteSpace($PhpVersion)){ $PhpVersion = $FenixDefaultPhpVersion }
	$phpPinned = ($PhpSource -eq $FenixDefaultPhpSource) -and ($PhpVersion -eq $FenixDefaultPhpVersion)

	function Write-Step([string]$text){ Write-Host ""; Write-Host "==> $text" -ForegroundColor Cyan }
	function Write-Ok([string]$text){ Write-Host "    $text" -ForegroundColor Green }
	function Write-Info([string]$text){ Write-Host "    $text" }
	function Write-Warn([string]$text){ Write-Host "    [WARNING] $text" -ForegroundColor Yellow }

	$headers = @{ "User-Agent" = "PocketMine-Fenix-installer"; "Accept" = "application/vnd.github+json" }

	# Runs PHP without letting its stderr turn into a terminating error (Windows PowerShell 5.1 does that when
	# $ErrorActionPreference is Stop). Returns the exit code and everything PHP printed (stdout and stderr).
	function Invoke-Php([string]$exe, [string[]]$arguments){
		$previous = $ErrorActionPreference
		$ErrorActionPreference = "Continue"
		try{
			$output = & $exe @arguments 2>&1 | ForEach-Object { "$_" } | Out-String
			$code = $LASTEXITCODE
		}catch{
			$output = ""
			$code = -1
		}finally{
			$ErrorActionPreference = $previous
		}
		return [pscustomobject]@{ Code = $code; Output = $output.Trim() }
	}

	function Get-Release([string]$repo, [string]$tag){
		if([string]::IsNullOrWhiteSpace($tag)){
			$url = "https://api.github.com/repos/$repo/releases/latest"
		}else{
			$url = "https://api.github.com/repos/$repo/releases/tags/$tag"
		}
		try{
			return Invoke-RestMethod -Uri $url -Headers $headers -UseBasicParsing
		}catch{
			$status = $null
			if($_.Exception.Response){ $status = [int]$_.Exception.Response.StatusCode }
			if($status -eq 403 -or $status -eq 429){
				throw "GitHub refused the request because of its rate limit (60 requests per hour per IP address without an account). Wait an hour, or try from another network, and run the installer again."
			}
			if($status -eq 404){
				throw "Release not found: $url"
			}
			throw "Could not contact GitHub ($url): $($_.Exception.Message). Check your internet connection."
		}
	}

	function Get-Asset($release, [string]$name){
		foreach($asset in $release.assets){
			if($asset.name -eq $name){ return $asset }
		}
		throw "The release '$($release.tag_name)' has no file named $name."
	}

	function Get-ReleaseHash($asset){
		if($asset.PSObject.Properties.Name -contains "digest" -and $asset.digest -is [string] -and $asset.digest.StartsWith("sha256:")){
			return $asset.digest.Substring(7).ToLowerInvariant()
		}
		return $null
	}

	function Get-Sha256([string]$path){
		return (Get-FileHash -LiteralPath $path -Algorithm SHA256).Hash.ToLowerInvariant()
	}

	function Save-Download([string]$url, [string]$destination, [string]$name){
		try{
			Invoke-WebRequest -Uri $url -OutFile $destination -Headers @{ "User-Agent" = "PocketMine-Fenix-installer" } -UseBasicParsing
		}catch{
			throw "Download of $name failed: $($_.Exception.Message). Nothing was changed; run the installer again."
		}
	}

	# Release files (phar, start scripts): the checksum comes from the same GitHub release, so it detects a damaged
	# download, not a compromised release.
	function Save-ReleaseAsset($asset, [string]$destination){
		Save-Download $asset.browser_download_url $destination $asset.name
		$expectedSize = [long]$asset.size
		$actualSize = (Get-Item -LiteralPath $destination).Length
		if($actualSize -ne $expectedSize){
			throw "Download of $($asset.name) is incomplete ($actualSize of $expectedSize bytes). Nothing was changed; run the installer again."
		}
		$expectedHash = Get-ReleaseHash $asset
		if($null -ne $expectedHash){
			$actualHash = Get-Sha256 $destination
			if($actualHash -ne $expectedHash){
				throw "Checksum mismatch for $($asset.name): expected $expectedHash, got $actualHash. The download is damaged; nothing was changed."
			}
			Write-Ok "$($asset.name): $expectedSize bytes, SHA-256 matches the release"
		}else{
			Write-Warn "$($asset.name): the release publishes no checksum; only the size ($expectedSize bytes) was checked."
		}
	}

	function Test-ServerRunning([string]$dir){
		$lock = Join-Path $dir "server.lock"
		if(-not (Test-Path -LiteralPath $lock)){ return $false }
		$text = (Get-Content -LiteralPath $lock -Raw -ErrorAction SilentlyContinue)
		if($null -eq $text){ return $false }
		$digits = ($text -replace "[^0-9]", "")
		if($digits -eq ""){ return $false }
		$process = Get-Process -Id ([int]$digits) -ErrorAction SilentlyContinue
		return ($null -ne $process -and $process.ProcessName -like "php*")
	}

	$tmp = $null
	$previousPhprc = $env:PHPRC
	$failed = $false
	try{
		# ---------------------------------------------------------------- folder
		if([string]::IsNullOrWhiteSpace($Dir)){
			$here = (Get-Location).Path
			$looksLikeServer = $false
			foreach($marker in @("PocketMine-Fenix.phar", "pocketmine.yml", "bin\.php-source")){
				if(Test-Path -LiteralPath (Join-Path $here $marker)){ $looksLikeServer = $true }
			}
			if($looksLikeServer){ $Dir = $here }else{ $Dir = Join-Path $here "PocketMine-Fenix" }
		}
		if(-not (Test-Path -LiteralPath $Dir)){
			New-Item -ItemType Directory -Path $Dir | Out-Null
		}
		$Dir = (Resolve-Path -LiteralPath $Dir).Path
		$tmp = Join-Path $Dir ".fenix-installer-tmp"
		if(Test-Path -LiteralPath $tmp){ Remove-Item -LiteralPath $tmp -Recurse -Force }
		New-Item -ItemType Directory -Path $tmp | Out-Null

		Write-Host ""
		Write-Host "PocketMine-Fenix installer" -ForegroundColor Yellow
		Write-Info "Server folder: $Dir"

		if(-not [Environment]::Is64BitOperatingSystem){
			throw "PocketMine-Fenix needs a 64-bit version of Windows."
		}
		$interruptedPhp = Join-Path $Dir "bin\php.bak"
		if(-not (Test-Path -LiteralPath (Join-Path $Dir "bin\php")) -and (Test-Path -LiteralPath $interruptedPhp)){
			Move-Item -LiteralPath $interruptedPhp -Destination (Join-Path $Dir "bin\php")
			Write-Info "Restored bin\php from an interrupted earlier run"
		}
		if(Test-ServerRunning $Dir){
			throw "The server in $Dir is running. Stop it first (type 'stop' in its window), then run the installer again."
		}

		# ---------------------------------------------------------------- 1. download and verify into the temporary folder
		Write-Step "Downloading PocketMine-Fenix"
		$release = Get-Release $FenixRepo $Version
		Write-Info "Release $($release.tag_name)"
		$staged = @()
		foreach($name in @("PocketMine-Fenix.phar", "start.cmd", "start.ps1")){
			$asset = Get-Asset $release $name
			$target = Join-Path $Dir $name
			$releaseHash = Get-ReleaseHash $asset
			if($null -ne $releaseHash -and (Test-Path -LiteralPath $target) -and (Get-Sha256 $target) -eq $releaseHash){
				Write-Ok "$name is already up to date"
				continue
			}
			Save-ReleaseAsset $asset (Join-Path $tmp $name)
			$staged += $name
		}

		$phpDir = Join-Path $Dir "bin\php"
		$phpExe = Join-Path $phpDir "php.exe"
		$sourceFile = Join-Path $Dir "bin\.php-source"
		$parts = $PhpSource.Split("@")
		if($parts.Count -ne 2 -or $parts[1] -eq ""){ throw "Invalid PHP source '$PhpSource'. Expected owner/repo@tag." }
		$phpAssetName = "PHP-$PhpVersion-Windows-x64-PM5.zip"
		$wantedSource = "$PhpSource $phpAssetName"
		$stagedPhpDir = $null

		# Runs a PHP copy exactly the way start.cmd does: PHPRC empty (only the php.ini next to php.exe), no extra
		# arguments, from the folder that contains bin\php. One call reports the version and the loaded extensions.
		function Test-PhpCopy([string]$dir){
			$exe = Join-Path $dir "php.exe"
			$env:PHPRC = ""
			$probe = "echo 'FENIX-CHECK|', PHP_VERSION, '|', implode(',', array_filter(['pmmpthread', 'chunkutils2', 'leveldb', 'igbinary', 'webrtc'], 'extension_loaded')), PHP_EOL;"
			Push-Location -LiteralPath (Split-Path -Parent (Split-Path -Parent $dir))
			try{
				$result = Invoke-Php $exe @("-r", $probe)
			}finally{
				Pop-Location
			}
			$report = $null
			foreach($line in ($result.Output -split "`r?`n")){
				if($line.StartsWith("FENIX-CHECK|")){ $report = $line.Trim().Split("|") }
			}
			$said = @($result.Output -split "`r?`n" | Where-Object { -not $_.StartsWith("FENIX-CHECK|") -and $_.Trim() -ne "" } | Select-Object -First 5)
			$phpSaid = ""
			if($said.Count -gt 0){ $phpSaid = " PHP said: " + ($said -join " / ") }
			$check = [pscustomobject]@{ Ok = $false; Message = ""; Version = ""; Loaded = @() }
			if($result.Code -eq -1073741515){
				$check.Message = "PHP needs the Microsoft Visual C++ Redistributable, which is not installed. Install it from https://aka.ms/vs/17/release/vc_redist.x64.exe and run the installer again."
				return $check
			}
			if($result.Code -ne 0 -or $null -eq $report -or $report.Count -lt 3){
				$check.Message = "This PHP does not start on this computer (exit code $($result.Code)).$phpSaid"
				return $check
			}
			$check.Version = $report[1]
			$check.Loaded = @($report[2].Split(",", [StringSplitOptions]::RemoveEmptyEntries))
			$missing = @(@("pmmpthread", "chunkutils2", "leveldb", "igbinary") | Where-Object { $check.Loaded -notcontains $_ })
			if($missing.Count -gt 0){
				$check.Message = "This PHP is missing extensions that PocketMine-Fenix needs: $($missing -join ', ').$phpSaid"
				return $check
			}
			$check.Ok = $true
			return $check
		}

		if($SkipPhp){
			Write-Step "Skipping PHP (-SkipPhp)"
		}else{
			Write-Step "Getting PHP $PhpVersion"
			$installedSource = $null
			if(Test-Path -LiteralPath $sourceFile){ $installedSource = (Get-Content -LiteralPath $sourceFile -Raw).Trim() }
			$needPhp = $true
			if((Test-Path -LiteralPath $phpExe) -and $installedSource -eq $wantedSource){
				$installedCheck = Test-PhpCopy $phpDir
				if($installedCheck.Ok){
					Write-Ok "PHP from $PhpSource is already installed"
					$needPhp = $false
				}else{
					Write-Warn "The installed PHP does not pass the checks, so it will be downloaded again. $($installedCheck.Message)"
				}
			}
			if($needPhp){
				Write-Info "Source: https://github.com/$($parts[0])/releases/tag/$($parts[1])"
				$zip = Join-Path $tmp $phpAssetName
				if($phpPinned){
					if([string]::IsNullOrWhiteSpace($FenixPhpSha256Windows)){ throw "No pinned checksum for $phpAssetName. Refusing to install an unverified PHP." }
					Save-Download "https://github.com/$($parts[0])/releases/download/$($parts[1])/$phpAssetName" $zip $phpAssetName
					$actualHash = Get-Sha256 $zip
					if($actualHash -ne $FenixPhpSha256Windows){
						throw "Checksum mismatch for ${phpAssetName}: this installer expects $FenixPhpSha256Windows, the download is $actualHash. Either the download is damaged or the file on GitHub was replaced. Nothing was changed. Run the installer again; if this keeps happening, please report it."
					}
					Write-Ok "${phpAssetName}: SHA-256 $FenixPhpSha256Windows (pinned in this installer)"
				}else{
					Write-Warn "PHP source or version changed from the default: this PHP is NOT pinned by checksum."
					Write-Warn "It is only checked against the checksum published by that release itself."
					$phpRelease = Get-Release $parts[0] $parts[1]
					$phpAsset = Get-Asset $phpRelease $phpAssetName
					if($null -eq (Get-ReleaseHash $phpAsset)){ throw "$phpAssetName has no published checksum. Refusing to install an unverified PHP." }
					Save-ReleaseAsset $phpAsset $zip
				}

				$extracted = Join-Path $tmp "php-extracted"
				Expand-Archive -LiteralPath $zip -DestinationPath $extracted -Force
				$foundExe = Get-ChildItem -LiteralPath $extracted -Recurse -Filter "php.exe" | Select-Object -First 1
				if($null -eq $foundExe){ throw "$phpAssetName does not contain php.exe. Nothing was changed." }
				$stagedPhpDir = $foundExe.Directory.FullName
			}
		}

		# ---------------------------------------------------------------- 2. test the new PHP before anything is replaced
		Write-Step "Checking that everything works"
		if(-not $SkipPhp){
			# The new copy is checked where it was unpacked, the installed one where it is.
			$checkDir = $phpDir
			if($null -ne $stagedPhpDir){ $checkDir = $stagedPhpDir }
			$check = Test-PhpCopy $checkDir
			if(-not $check.Ok){
				throw "$($check.Message) Nothing was changed. Use the default PHP source."
			}
			Write-Ok "PHP $($check.Version) starts and has the required extensions"
			if($check.Loaded -contains "webrtc"){
				Write-Ok "webrtc extension loaded (needed for NetherNet, the connection current Minecraft versions use)"
			}else{
				Write-Warn "This PHP has no 'webrtc' extension. Players on current Minecraft versions will NOT be able to join:"
				Write-Warn "they connect through NetherNet, which needs it. Only older versions can join over RakNet."
			}
		}

		# ---------------------------------------------------------------- 3. swap, with rollback
		# Safety copies of everything that will be replaced go into the temporary folder first. Files are replaced in
		# one move each; the old PHP folder is renamed to bin\php.bak (outside the temporary folder, so an interruption
		# never loses it). The .bak copies and bin\.php-source are only written once every replacement succeeded.
		Write-Step "Installing"
		$binDir = Join-Path $Dir "bin"
		$phpBackup = Join-Path $binDir "php.bak"
		$previous = Join-Path $tmp "previous"
		New-Item -ItemType Directory -Path $previous | Out-Null
		foreach($name in $staged){
			$target = Join-Path $Dir $name
			if(Test-Path -LiteralPath $target){ Copy-Item -LiteralPath $target -Destination (Join-Path $previous $name) }
		}
		$oldIni = Join-Path $phpDir "php.ini"
		if($null -ne $stagedPhpDir -and (Test-Path -LiteralPath $oldIni)){ Copy-Item -LiteralPath $oldIni -Destination (Join-Path $previous "php.ini") }

		$hadOldPhp = $false
		$phpSwapped = $false
		$installed = @()
		try{
			if($null -ne $stagedPhpDir){
				if(-not (Test-Path -LiteralPath $binDir)){ New-Item -ItemType Directory -Path $binDir | Out-Null }
				if(Test-Path -LiteralPath $phpBackup){ Remove-Item -LiteralPath $phpBackup -Recurse -Force }
				if(Test-Path -LiteralPath $phpDir){
					Move-Item -LiteralPath $phpDir -Destination $phpBackup
					$hadOldPhp = $true
				}
				$phpSwapped = $true
				Move-Item -LiteralPath $stagedPhpDir -Destination $phpDir
			}
			foreach($name in $staged){
				Move-Item -LiteralPath (Join-Path $tmp $name) -Destination (Join-Path $Dir $name) -Force
				$installed += $name
			}
		}catch{
			$reason = $_.Exception.Message
			foreach($name in $installed){
				$target = Join-Path $Dir $name
				$saved = Join-Path $previous $name
				if(Test-Path -LiteralPath $saved){
					Copy-Item -LiteralPath $saved -Destination $target -Force -ErrorAction SilentlyContinue
				}else{
					Remove-Item -LiteralPath $target -Force -ErrorAction SilentlyContinue # did not exist before this run
				}
			}
			if($phpSwapped){
				if(Test-Path -LiteralPath $phpDir){ Remove-Item -LiteralPath $phpDir -Recurse -Force -ErrorAction SilentlyContinue }
				if($hadOldPhp){ Move-Item -LiteralPath $phpBackup -Destination $phpDir -ErrorAction SilentlyContinue }
			}
			throw "Could not replace the old files ($reason). The previous files were put back; nothing was changed. If the server is running, stop it; an antivirus still scanning the new files can also cause this, so wait a minute and run the installer again."
		}

		# everything is in place: keep the previous versions as .bak and record the PHP source
		foreach($name in $installed){
			$saved = Join-Path $previous $name
			if(Test-Path -LiteralPath $saved){
				Copy-Item -LiteralPath $saved -Destination (Join-Path $Dir "$name.bak") -Force
				Write-Info "Previous $name kept as $name.bak"
			}
			Write-Ok "$name installed"
		}
		if($null -ne $stagedPhpDir){
			$savedIni = Join-Path $previous "php.ini"
			if(Test-Path -LiteralPath $savedIni){
				Copy-Item -LiteralPath $savedIni -Destination (Join-Path $binDir "php.ini.bak") -Force
				Write-Info "Previous php.ini kept as bin\php.ini.bak (local edits to php.ini are not carried over)"
			}
			Set-Content -LiteralPath $sourceFile -Value $wantedSource -Encoding ASCII
			if(Test-Path -LiteralPath $phpBackup){ Remove-Item -LiteralPath $phpBackup -Recurse -Force -ErrorAction SilentlyContinue }
			Write-Ok "PHP installed in bin\php"
		}

		# The phar itself is not run here: running it would unpack a phar cache in the temp folder (and clean up
		# other, unused ones) just to print a version that the release tag above already shows.

		Write-Host ""
		Write-Host "PocketMine-Fenix is ready in $Dir" -ForegroundColor Green
		Write-Host ""
		Write-Host "To start the server, double-click start.cmd in that folder, or run:"
		Write-Host "    cd `"$Dir`"" -ForegroundColor Yellow
		Write-Host "    .\start.cmd" -ForegroundColor Yellow
		Write-Host ""
		Write-Host "The first start asks a few questions (language, server name, ports...)."
		Write-Host "To update later, run this installer again in the same folder."
		Write-Host ""
	}catch{
		$failed = $true
		Write-Host ""
		Write-Host "[ERROR] $($_.Exception.Message)" -ForegroundColor Red
		Write-Host ""
		Write-Host "Your worlds, players, plugins and settings were not touched." -ForegroundColor Yellow
		Write-Host "Help: https://github.com/$FenixRepo/blob/HEAD/INSTALL.md" -ForegroundColor Yellow
	}finally{
		$env:PHPRC = $previousPhprc
		if($null -ne $tmp -and (Test-Path -LiteralPath $tmp)){ Remove-Item -LiteralPath $tmp -Recurse -Force -ErrorAction SilentlyContinue }
	}
	return (-not $failed)
}

$fenixInstallOk = @(Install-PocketMineFenix -Dir $Dir -Version $Version -PhpSource $PhpSource -PhpVersion $PhpVersion -SkipPhp:$SkipPhp)[-1] -eq $true
if(-not $fenixInstallOk -and $FenixRunAsFile){
	exit 1
}
