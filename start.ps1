[CmdletBinding(PositionalBinding=$false)]
param (
	[string]$php = "",
	[switch]$Loop = $false,
	[string]$file = "",
	[string][Parameter(ValueFromRemainingArguments)]$extraPocketMineArgs
)

# Work from the server folder (like start.cmd and start.sh), and give the caller its own folder back afterwards.
$callerLocation = Get-Location
Set-Location -LiteralPath $PSScriptRoot

$installHelp = "https://github.com/PocketMine-Fenix/PocketMine-Fenix/blob/HEAD/INSTALL.md"
$installCmd = "irm https://raw.githubusercontent.com/PocketMine-Fenix/PocketMine-Fenix/HEAD/install.ps1 | iex"

function Stop-WithHelp([string[]]$lines, [switch]$NoInstallHint){
	echo ""
	foreach($line in $lines){
		Write-Host $line -ForegroundColor Red
	}
	if(-not $NoInstallHint){
		echo ""
		echo "        To download everything automatically, open PowerShell in this folder and run:"
		Write-Host "            $installCmd" -ForegroundColor Yellow
		echo "        Step-by-step instructions: $installHelp"
	}
	echo ""
	pause
	Set-Location -LiteralPath $callerLocation
	exit 1
}

try{
	# PocketMine-Fenix: an update moves the running phar aside and then moves the new one in; if the server stopped in
	# between, put a phar back in place (the verified new one, or else the one that was moved aside). Runs before every
	# start, so that -Loop recovers too.
	function Repair-InterruptedUpdate([string]$name){
		if(Test-Path -LiteralPath $name){
			return
		}
		$pattern = '^' + [regex]::Escape($name) + '\.replaced-[0-9a-f]{8}$'
		$replaced = Get-ChildItem -LiteralPath . -File -ErrorAction SilentlyContinue |
			Where-Object { $_.Name -cmatch $pattern } |
			Sort-Object LastWriteTime -Descending | Select-Object -First 1
		if($null -eq $replaced){
			return
		}
		try{
			if(Test-Path -LiteralPath "$name.new"){
				Move-Item -LiteralPath "$name.new" -Destination $name -ErrorAction Stop
				Write-Host "[NOTICE] Finished an interrupted update: $name.new is now $name." -ForegroundColor Yellow
			}else{
				Move-Item -LiteralPath $replaced.Name -Destination $name -ErrorAction Stop
				Write-Host "[NOTICE] Restored $name from $($replaced.Name) after an interrupted update." -ForegroundColor Yellow
			}
		}catch{
			Write-Host "[WARNING] Could not restore $name after an interrupted update: $($_.Exception.Message)" -ForegroundColor Yellow
		}
	}

	$customFile = $file -ne ""
	function Repair-InterruptedUpdates{
		if(-not $customFile){
			Repair-InterruptedUpdate "PocketMine-Fenix.phar"
			Repair-InterruptedUpdate "PocketMine-MP.phar"
		}
	}
	Repair-InterruptedUpdates

	$fromPath = $false
	if($php -ne ""){
		$binary = $php
	}elseif(Test-Path "bin\php\php.exe"){
		$env:PHPRC = ""
		$binary = "bin\php\php.exe"
	}elseif((Get-Command php -ErrorAction SilentlyContinue)){
		$binary = "php"
		$fromPath = $true
	}else{
		Stop-WithHelp @(
			"[ERROR] PHP was not found.",
			"        PocketMine-Fenix needs its own PHP build in $pwd\bin\php."
		)
	}

	if($file -eq ""){
		if(Test-Path "PocketMine-Fenix.phar"){
			$file = "PocketMine-Fenix.phar"
		}elseif(Test-Path "PocketMine-MP.phar"){
			$file = "PocketMine-MP.phar"
			Write-Host "[NOTICE] Using PocketMine-MP.phar (old file name). New releases are called PocketMine-Fenix.phar; the installer downloads it." -ForegroundColor Yellow
		}else{
			Stop-WithHelp @("[ERROR] PocketMine-Fenix.phar was not found in $pwd.")
		}
	}

	# Make sure PHP starts at all. A missing Visual C++ runtime makes php.exe fail with 0xC0000135 (-1073741515).
	try{
		& $binary -r "exit(0);" *> $null
		$phpStartCode = $LASTEXITCODE
	}catch{
		$phpStartCode = -1
	}
	if($phpStartCode -eq -1073741515){
		Stop-WithHelp -NoInstallHint @(
			"[ERROR] PHP could not start because the Microsoft Visual C++ Redistributable is missing.",
			"        Install it from https://aka.ms/vs/17/release/vc_redist.x64.exe and run start.ps1 again."
		)
	}elseif($phpStartCode -ne 0){
		Stop-WithHelp @("[ERROR] The PHP program at '$binary' does not work on this computer.")
	}

	& $binary -r "exit(version_compare(PHP_VERSION, '8.1.0') >= 0 ? 0 : 3);" *> $null
	if($LASTEXITCODE -eq 3){
		$version = & $binary -r "echo PHP_VERSION;"
		Stop-WithHelp @("[ERROR] PocketMine-Fenix needs PHP 8.1 or newer, but '$binary' is PHP $version.")
	}

	& $binary -r "exit(extension_loaded('pmmpthread') && extension_loaded('chunkutils2') && extension_loaded('leveldb') ? 0 : 4);" *> $null
	if($LASTEXITCODE -eq 4){
		$lines = @("[ERROR] The PHP at '$binary' is missing extensions that PocketMine-Fenix needs (pmmpthread, chunkutils2, leveldb...).")
		if($fromPath){
			$lines += "        It was found in your PATH and looks like a regular PHP install. PocketMine-Fenix needs its own PHP build."
		}
		Stop-WithHelp $lines
	}

	# webrtc is needed for NetherNet, the connection current Minecraft clients use; warn but keep starting
	& $binary -r "exit(extension_loaded('webrtc') ? 0 : 5);" *> $null
	if($LASTEXITCODE -eq 5){
		echo ""
		Write-Host "[WARNING] The PHP at '$binary' has no 'webrtc' extension." -ForegroundColor Yellow
		Write-Host "          Players on current Minecraft versions will NOT be able to join: they connect through NetherNet," -ForegroundColor Yellow
		Write-Host "          which needs this extension. Only older Minecraft versions can still join (over RakNet)." -ForegroundColor Yellow
		echo "          To update PHP, open PowerShell in this folder and run:"
		Write-Host "              $installCmd" -ForegroundColor Yellow
		echo ""
	}

	function StartServer{
		Repair-InterruptedUpdates
		$command = "powershell -NoProfile " + $binary + " " + $file + " " + $extraPocketMineArgs
		iex $command
	}

	$loops = 0

	StartServer

	while($Loop){
		if($loops -ne 0){
			echo ("Restarted " + $loops + " times")
		}
		$loops++
		echo "To escape the loop, press CTRL+C now. Otherwise, wait 5 seconds for the server to restart."
		echo ""
		Start-Sleep 5
		StartServer
	}
}finally{
	Set-Location -LiteralPath $callerLocation
}
