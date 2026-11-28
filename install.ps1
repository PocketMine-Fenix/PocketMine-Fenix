<#
.SYNOPSIS
    Installs or updates a PocketMine-Fenix server on Windows.

.DESCRIPTION
    One command, no admin rights needed:

        irm https://raw.githubusercontent.com/PocketMine-Fenix/PocketMine-Fenix/stable/install.ps1 | iex

    What it does:
      1. Picks the server folder: the current folder if it already contains a server, otherwise .\PocketMine-Fenix
      2. Downloads PocketMine-Fenix.phar, start.cmd and start.ps1 from the latest GitHub release
      3. Downloads a PHP build made for PocketMine (see "PHP binary source" below) into bin\php
      4. Checks the size and SHA-256 checksum of every download against what GitHub publishes
      5. Checks that PHP starts and has the extensions PocketMine-Fenix needs, then says how to start the server

    It is safe to run again: it only replaces PocketMine-Fenix.phar, the start scripts and bin\php.
    worlds\, players\, plugins\, plugin_data\, server.properties, pocketmine.yml and every other file are never touched.
    A replaced start script or phar is kept as <name>.bak.
    The only network traffic is to api.github.com (release information) and github.com (the downloads).

    Settings can be passed as parameters (when running the file) or as environment variables (when using irm | iex):
      -Dir / FENIX_DIR                  Server folder
      -Version / FENIX_VERSION          Release tag to install, e.g. 5.48.0 (default: latest release)
      -PhpSource / FENIX_PHP_SOURCE     PHP binaries release, "owner/repo@tag"
      -PhpVersion / FENIX_PHP_VERSION   PHP version, e.g. 8.4
      -SkipPhp                          Do not install or update PHP

.EXAMPLE
    .\install.ps1 -Dir C:\MinecraftServer

.EXAMPLE
    $env:FENIX_DIR = "C:\MinecraftServer"; irm https://raw.githubusercontent.com/PocketMine-Fenix/PocketMine-Fenix/stable/install.ps1 | iex
#>
[CmdletBinding()]
param(
	[string]$Dir = $env:FENIX_DIR,
	[string]$Version = $env:FENIX_VERSION,
	[string]$PhpSource = $env:FENIX_PHP_SOURCE,
	[string]$PhpVersion = $env:FENIX_PHP_VERSION,
	[switch]$SkipPhp
)

# ============================================================================================
#  PHP binary source -- the one setting to change when switching PHP providers.
#  Format: "<GitHub owner>/<repository>@<release tag>". The release must contain assets named
#  PHP-<version>-Windows-x64-PM5.zip / PHP-<version>-Linux-x86_64-PM5.tar.gz / PHP-<version>-MacOS-<arch>-PM5.tar.gz
#  (the naming used by pmmp/PHP-Binaries and its continuations). Keep install.sh in sync.
#  Pinned to an immutable build so every install gets the same, tested binary.
# ============================================================================================
$FenixDefaultPhpSource = "axolotl-pm/PHP-Binaries@php-build-42"
$FenixDefaultPhpVersion = "8.4"

$FenixRepo = "PocketMine-Fenix/PocketMine-Fenix"

function Install-PocketMineFenix{
	param([string]$Dir, [string]$Version, [string]$PhpSource, [string]$PhpVersion, [bool]$SkipPhp)

	$ErrorActionPreference = "Stop"
	$ProgressPreference = "SilentlyContinue" # the progress bar makes Invoke-WebRequest very slow on Windows PowerShell 5.1
	[Net.ServicePointManager]::SecurityProtocol = [Net.ServicePointManager]::SecurityProtocol -bor [Net.SecurityProtocolType]::Tls12

	if([string]::IsNullOrWhiteSpace($PhpSource)){ $PhpSource = $FenixDefaultPhpSource }
	if([string]::IsNullOrWhiteSpace($PhpVersion)){ $PhpVersion = $FenixDefaultPhpVersion }

	function Write-Step([string]$text){ Write-Host ""; Write-Host "==> $text" -ForegroundColor Cyan }
	function Write-Ok([string]$text){ Write-Host "    $text" -ForegroundColor Green }
	function Write-Info([string]$text){ Write-Host "    $text" }
	function Write-Problem([string[]]$lines){
		Write-Host ""
		foreach($line in $lines){ Write-Host $line -ForegroundColor Red }
		Write-Host ""
		Write-Host "Nothing in your worlds, players, plugins or settings was changed." -ForegroundColor Yellow
		Write-Host "Help: https://github.com/$FenixRepo/blob/stable/INSTALL.md" -ForegroundColor Yellow
	}

	$headers = @{ "User-Agent" = "PocketMine-Fenix-installer"; "Accept" = "application/vnd.github+json" }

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
				throw "GitHub refused the request (rate limit: 60 requests per hour without an account). Wait a few minutes and run the installer again."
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

	function Get-ExpectedHash($asset){
		if($asset.PSObject.Properties.Name -contains "digest" -and $asset.digest -is [string] -and $asset.digest.StartsWith("sha256:")){
			return $asset.digest.Substring(7).ToLowerInvariant()
		}
		return $null
	}

	function Get-Sha256([string]$path){
		return (Get-FileHash -LiteralPath $path -Algorithm SHA256).Hash.ToLowerInvariant()
	}

	# Downloads an asset to $destination and verifies it. Returns $true when the file was (re)downloaded.
	function Save-VerifiedAsset($asset, [string]$destination){
		$expectedHash = Get-ExpectedHash $asset
		$expectedSize = [long]$asset.size
		Invoke-WebRequest -Uri $asset.browser_download_url -OutFile $destination -Headers @{ "User-Agent" = "PocketMine-Fenix-installer" } -UseBasicParsing
		$actualSize = (Get-Item -LiteralPath $destination).Length
		if($actualSize -ne $expectedSize){
			throw "Download of $($asset.name) is incomplete ($actualSize of $expectedSize bytes). Run the installer again."
		}
		if($null -ne $expectedHash){
			$actualHash = Get-Sha256 $destination
			if($actualHash -ne $expectedHash){
				throw "Checksum mismatch for $($asset.name): expected $expectedHash, got $actualHash. The download was damaged or tampered with; nothing was installed."
			}
			Write-Ok "$($asset.name): $expectedSize bytes, SHA-256 $expectedHash verified"
		}else{
			Write-Ok "$($asset.name): $expectedSize bytes verified (this release publishes no checksum)"
		}
	}

	try{
		# ---------------------------------------------------------------- folder
		if([string]::IsNullOrWhiteSpace($Dir)){
			$here = (Get-Location).Path
			$looksLikeServer = $false
			foreach($marker in @("PocketMine-Fenix.phar", "server.properties", "pocketmine.yml", "start.cmd")){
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

		# ---------------------------------------------------------------- server files
		Write-Step "Downloading PocketMine-Fenix"
		$release = Get-Release $FenixRepo $Version
		Write-Info "Release $($release.tag_name)"
		foreach($name in @("PocketMine-Fenix.phar", "start.cmd", "start.ps1")){
			$asset = Get-Asset $release $name
			$target = Join-Path $Dir $name
			$expectedHash = Get-ExpectedHash $asset
			if($null -ne $expectedHash -and (Test-Path -LiteralPath $target) -and (Get-Sha256 $target) -eq $expectedHash){
				Write-Ok "$name is already up to date"
				continue
			}
			$downloaded = Join-Path $tmp $name
			Save-VerifiedAsset $asset $downloaded
			if(Test-Path -LiteralPath $target){
				try{
					Copy-Item -LiteralPath $target -Destination "$target.bak" -Force
					Move-Item -LiteralPath $downloaded -Destination $target -Force
				}catch{
					throw "Could not replace $name. If the server is running, stop it (type 'stop' in its window) and run the installer again."
				}
				Write-Info "Previous $name kept as $name.bak"
			}else{
				Move-Item -LiteralPath $downloaded -Destination $target
			}
		}

		# ---------------------------------------------------------------- PHP
		$phpDir = Join-Path $Dir "bin\php"
		$phpExe = Join-Path $phpDir "php.exe"
		$sourceFile = Join-Path $Dir "bin\.php-source"
		$parts = $PhpSource.Split("@")
		if($parts.Count -ne 2){ throw "Invalid PHP source '$PhpSource'. Expected owner/repo@tag." }
		$phpAssetName = "PHP-$PhpVersion-Windows-x64-PM5.zip"
		$wantedSource = "$PhpSource $phpAssetName"

		if($SkipPhp){
			Write-Step "Skipping PHP (-SkipPhp)"
		}else{
			Write-Step "Getting PHP $PhpVersion"
			$installedSource = $null
			if(Test-Path -LiteralPath $sourceFile){ $installedSource = (Get-Content -LiteralPath $sourceFile -Raw).Trim() }
			if((Test-Path -LiteralPath $phpExe) -and $installedSource -eq $wantedSource){
				Write-Ok "PHP from $PhpSource is already installed"
			}else{
				Write-Info "Source: https://github.com/$($parts[0])/releases/tag/$($parts[1])"
				$phpRelease = Get-Release $parts[0] $parts[1]
				$phpAsset = Get-Asset $phpRelease $phpAssetName
				$zip = Join-Path $tmp $phpAssetName
				Save-VerifiedAsset $phpAsset $zip

				$extracted = Join-Path $tmp "php-extracted"
				Expand-Archive -LiteralPath $zip -DestinationPath $extracted -Force
				$foundExe = Get-ChildItem -LiteralPath $extracted -Recurse -Filter "php.exe" | Select-Object -First 1
				if($null -eq $foundExe){ throw "$phpAssetName does not contain php.exe." }

				$binDir = Join-Path $Dir "bin"
				if(-not (Test-Path -LiteralPath $binDir)){ New-Item -ItemType Directory -Path $binDir | Out-Null }
				$oldPhp = Join-Path $tmp "php-old"
				if(Test-Path -LiteralPath $phpDir){
					try{
						Move-Item -LiteralPath $phpDir -Destination $oldPhp
					}catch{
						throw "Could not replace bin\php. If the server is running, stop it (type 'stop' in its window) and run the installer again."
					}
				}
				Move-Item -LiteralPath $foundExe.Directory.FullName -Destination $phpDir
				Set-Content -LiteralPath $sourceFile -Value $wantedSource -Encoding ASCII
				Write-Ok "PHP installed in bin\php"
			}
		}

		# ---------------------------------------------------------------- checks
		Write-Step "Checking that everything works"
		if(-not $SkipPhp){
			$previousPhprc = $env:PHPRC
			$env:PHPRC = "" # same as start.cmd: only use the php.ini next to php.exe
			$phpStartCode = 0
			try{
				$phpVersionText = & $phpExe -r "echo PHP_VERSION;" 2>$null
				$phpStartCode = $LASTEXITCODE
			}catch{
				$phpStartCode = -1
			}
			if($phpStartCode -eq -1073741515){
				Write-Problem @(
					"PHP is installed, but Windows is missing the Microsoft Visual C++ Redistributable it needs.",
					"Install it from https://aka.ms/vs/17/release/vc_redist.x64.exe, then start the server."
				)
				return
			}
			if($phpStartCode -ne 0){
				throw "The downloaded PHP does not start on this computer (exit code $phpStartCode)."
			}
			& $phpExe -r "exit(extension_loaded('pmmpthread') && extension_loaded('chunkutils2') && extension_loaded('leveldb') && extension_loaded('igbinary') ? 0 : 4);" 2>$null
			if($LASTEXITCODE -ne 0){
				throw "The downloaded PHP is missing extensions that PocketMine-Fenix needs. Try another PHP source (-PhpSource)."
			}
			Write-Ok "PHP $phpVersionText starts and has the required extensions"
			& $phpExe -r "exit(extension_loaded('webrtc') ? 0 : 5);" 2>$null
			if($LASTEXITCODE -eq 0){
				Write-Ok "webrtc extension loaded (needed for NetherNet, the connection current Minecraft versions use)"
			}else{
				Write-Host "    [WARNING] This PHP has no 'webrtc' extension. Current Minecraft versions connect through NetherNet," -ForegroundColor Yellow
				Write-Host "              which needs it. On a PocketMine-Fenix version that uses NetherNet, players on those" -ForegroundColor Yellow
				Write-Host "              Minecraft versions will not be able to join. Use the default PHP source (no -PhpSource)." -ForegroundColor Yellow
			}
			$serverVersion = & $phpExe (Join-Path $Dir "PocketMine-Fenix.phar") --version 2>$null | Select-Object -First 1
			if($LASTEXITCODE -eq 0 -and $serverVersion){
				Write-Ok $serverVersion
			}
			$env:PHPRC = $previousPhprc
		}

		if(Test-Path -LiteralPath $tmp){ Remove-Item -LiteralPath $tmp -Recurse -Force }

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
		Write-Problem @("[ERROR] $($_.Exception.Message)")
		if($tmp -and (Test-Path -LiteralPath $tmp)){ Remove-Item -LiteralPath $tmp -Recurse -Force -ErrorAction SilentlyContinue }
	}
}

Install-PocketMineFenix -Dir $Dir -Version $Version -PhpSource $PhpSource -PhpVersion $PhpVersion -SkipPhp:$SkipPhp
