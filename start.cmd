@echo off
TITLE PocketMine-Fenix server software for Minecraft: Bedrock Edition
rem PocketMine-Fenix: quoted, or a folder name with an ampersand splits the command and start.cmd stays in the folder it was started from
cd /d "%~dp0"

set "INSTALL_HELP=https://github.com/PocketMine-Fenix/PocketMine-Fenix/blob/HEAD/INSTALL.md"
rem the caret is stored as-is and escapes the pipe when the variable is echoed
set "INSTALL_CMD=irm https://raw.githubusercontent.com/PocketMine-Fenix/PocketMine-Fenix/HEAD/install.ps1 ^| iex"
rem PocketMine-Fenix: an update moves the running phar aside and then moves the new one in; if the server stopped
rem in between, put a phar back in place (the verified new one, or else the one that was moved aside)
call :recover_interrupted_update PocketMine-Fenix.phar
call :recover_interrupted_update PocketMine-MP.phar

set PHP_BINARY=
set PHP_FROM_PATH=

where /q php.exe
if %ERRORLEVEL%==0 (
	set PHP_BINARY=php
	set PHP_FROM_PATH=yes
)

if exist bin\php\php.exe (
	rem always use the local PHP binary if it exists
	set PHPRC=""
	set PHP_BINARY=bin\php\php.exe
	set PHP_FROM_PATH=
)

if "%PHP_BINARY%"=="" goto no_php

set POCKETMINE_FILE=
if exist PocketMine-MP.phar set POCKETMINE_FILE=PocketMine-MP.phar
if exist PocketMine-Fenix.phar set POCKETMINE_FILE=PocketMine-Fenix.phar
if "%POCKETMINE_FILE%"=="" goto no_phar
if "%POCKETMINE_FILE%"=="PocketMine-MP.phar" echo [NOTICE] Using PocketMine-MP.phar (old file name). New releases are called PocketMine-Fenix.phar; the installer downloads it.

rem make sure PHP actually starts (a missing Visual C++ runtime makes php.exe fail with 0xC0000135)
"%PHP_BINARY%" -r "exit(0);" >nul 2>&1
if %ERRORLEVEL%==-1073741515 goto no_vcredist
if not %ERRORLEVEL%==0 goto broken_php

"%PHP_BINARY%" -r "exit(version_compare(PHP_VERSION, '8.1.0') >= 0 ? 0 : 3);" >nul 2>&1
if %ERRORLEVEL%==3 goto old_php

"%PHP_BINARY%" -r "exit(extension_loaded('pmmpthread') && extension_loaded('chunkutils2') && extension_loaded('leveldb') ? 0 : 4);" >nul 2>&1
if %ERRORLEVEL%==4 goto missing_extensions

rem webrtc is needed for NetherNet, the connection current Minecraft clients use; warn but keep starting
"%PHP_BINARY%" -r "exit(extension_loaded('webrtc') ? 0 : 5);" >nul 2>&1
if %ERRORLEVEL%==5 call :warn_webrtc

if exist bin\mintty.exe (
	start "" bin\mintty.exe -o Columns=88 -o Rows=32 -o AllowBlinking=0 -o FontQuality=3 -o Font="Consolas" -o FontHeight=10 -o CursorType=0 -o CursorBlinks=1 -h error -t "PocketMine-Fenix" -i bin/pocketmine.ico -w max %PHP_BINARY% %POCKETMINE_FILE% --enable-ansi %*
) else (
	REM pause on exitcode != 0 so the user can see what went wrong
	%PHP_BINARY% %POCKETMINE_FILE% %* || pause
)
goto :eof

:recover_interrupted_update
if exist "%~1" goto :eof
set REPLACED_PHAR=
rem only NAME.replaced- followed by 8 lowercase hex digits; findstr ranges like [a-f] also match capitals, so the digits are listed
for /f "delims=" %%F in ('dir /b /a:-d /o:-d "%~1.replaced-*" 2^>nul ^| findstr /r /x /c:"%~1\.replaced-[0123456789abcdef][0123456789abcdef][0123456789abcdef][0123456789abcdef][0123456789abcdef][0123456789abcdef][0123456789abcdef][0123456789abcdef]"') do if not defined REPLACED_PHAR set "REPLACED_PHAR=%%F"
if not defined REPLACED_PHAR goto :eof
if exist "%~1.new" (
	move /y "%~1.new" "%~1" >nul && echo [NOTICE] Finished an interrupted update: %~1.new is now %~1.
) else (
	move /y "%REPLACED_PHAR%" "%~1" >nul && echo [NOTICE] Restored %~1 from %REPLACED_PHAR% after an interrupted update.
)
goto :eof

:no_php
echo.
echo [ERROR] PHP was not found.
echo         PocketMine-Fenix needs its own PHP build in "%~dp0bin\php".
call :how_to_install
goto fail

:no_phar
echo.
echo [ERROR] PocketMine-Fenix.phar was not found in "%~dp0".
call :how_to_install
goto fail

:no_vcredist
echo.
echo [ERROR] PHP could not start because the Microsoft Visual C++ Redistributable is missing.
echo         Install it from https://aka.ms/vs/17/release/vc_redist.x64.exe and run start.cmd again.
goto fail

:broken_php
echo.
echo [ERROR] The PHP program at "%PHP_BINARY%" does not work on this computer.
call :how_to_install
goto fail

:old_php
echo.
echo [ERROR] PocketMine-Fenix needs PHP 8.1 or newer, but "%PHP_BINARY%" is older:
"%PHP_BINARY%" -r "echo '        PHP ' . PHP_VERSION . PHP_EOL;"
call :how_to_install
goto fail

:missing_extensions
echo.
echo [ERROR] The PHP at "%PHP_BINARY%" is missing extensions that PocketMine-Fenix needs (pmmpthread, chunkutils2, leveldb...).
if "%PHP_FROM_PATH%"=="yes" echo         It was found in your PATH and looks like a regular PHP install. PocketMine-Fenix needs its own PHP build.
call :how_to_install
goto fail

:warn_webrtc
echo.
echo [WARNING] The PHP at "%PHP_BINARY%" has no "webrtc" extension.
echo           Players on current Minecraft versions will NOT be able to join: they connect through NetherNet,
echo           which needs this extension. Only older Minecraft versions can still join (over RakNet).
echo           To update PHP, open PowerShell in this folder and run:
echo               %INSTALL_CMD%
echo.
goto :eof

:how_to_install
echo.
echo         To download everything automatically, open PowerShell in this folder and run:
echo             %INSTALL_CMD%
echo         Step-by-step instructions: %INSTALL_HELP%
echo.
goto :eof

:fail
pause
exit /b 1
