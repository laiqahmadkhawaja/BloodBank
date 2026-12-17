@echo off
setlocal EnableExtensions EnableDelayedExpansion

REM ============================================================================
REM  BBMS - XAMPP ZIP Upload & PHP Limits Enabler (Windows)
REM  Flags:
REM    --from-updater   Silent non-interactive mode invoked once by BBMS Updater.
REM    --no-restart     Modify php.ini without restarting Apache (testing).
REM    --ini="<path>"   Target a specific php.ini path explicitly.
REM ============================================================================

set "FROM_UPDATER=0"
set "NO_RESTART=0"
set "CUSTOM_INI="
set "SELF_BAT=%~f0"
set "SCRIPT_DIR=%~dp0"
if "%SCRIPT_DIR:~-1%"=="\" set "SCRIPT_DIR=%SCRIPT_DIR:~0,-1%"
for %%I in ("%SCRIPT_DIR%\..") do set "APP_ROOT=%%~fI"

:parse_args
if "%~1"=="" goto after_args
set "ARG=%~1"
if /i "%ARG%"=="--from-updater" (
    set "FROM_UPDATER=1"
) else if /i "%ARG%"=="--no-restart" (
    set "NO_RESTART=1"
) else if /i "%ARG:~0,6%"=="--ini=" (
    set "CUSTOM_INI=%ARG:~6%"
) else if not "%ARG:~0,2%"=="--" (
    if exist "%ARG%" set "CUSTOM_INI=%ARG%"
)
shift
goto parse_args
:after_args

if "%FROM_UPDATER%"=="0" if "%NO_RESTART%"=="0" (
    net session >nul 2>&1
    if errorlevel 1 (
        echo Requesting Administrator privileges to configure XAMPP php.ini ^& restart Apache...
        powershell -NoProfile -ExecutionPolicy Bypass -Command "Start-Process -FilePath '%SELF_BAT%' -ArgumentList '%*' -Verb RunAs"
        exit /b 0
    )
)

set "PHP_INI="
if defined CUSTOM_INI if exist "%CUSTOM_INI%" set "PHP_INI=%CUSTOM_INI%"
if not defined PHP_INI if exist "%APP_ROOT%\..\..\php\php.ini" (
    for %%I in ("%APP_ROOT%\..\..\php\php.ini") do set "PHP_INI=%%~fI"
)
if not defined PHP_INI if exist "C:\xampp\php\php.ini" set "PHP_INI=C:\xampp\php\php.ini"
if not defined PHP_INI if exist "D:\xampp\php\php.ini" set "PHP_INI=D:\xampp\php\php.ini"
if not defined PHP_INI if exist "E:\xampp\php\php.ini" set "PHP_INI=E:\xampp\php\php.ini"
if not defined PHP_INI (
    for /f "delims=" %%P in ('where php.exe 2^>nul') do (
        if not defined PHP_INI if exist "%%~dpPphp.ini" set "PHP_INI=%%~dpPphp.ini"
    )
)

if not defined PHP_INI (
    echo [ERROR] Could not locate XAMPP php.ini.
    if "%FROM_UPDATER%"=="0" pause
    exit /b 2
)

for %%I in ("%PHP_INI%") do set "PHP_DIR=%%~dpI"
if "%PHP_DIR:~-1%"=="\" set "PHP_DIR=%PHP_DIR:~0,-1%"
for %%I in ("%PHP_DIR%\..") do set "XAMPP_DIR=%%~fI"
set "PHP_EXE=%PHP_DIR%\php.exe"
if not exist "%PHP_EXE%" set "PHP_EXE=php.exe"

set "LOG_DIR=%APP_ROOT%\storage\system_backups"
if not exist "%LOG_DIR%" mkdir "%LOG_DIR%" >nul 2>&1
set "LOG_FILE=%LOG_DIR%\once_scripts.log"

if "%FROM_UPDATER%"=="0" (
    echo ==============================================================
    echo   Blood Bank Management System - XAMPP ZIP Upload Enabler
    echo ==============================================================
    echo   Target php.ini : %PHP_INI%
    echo   XAMPP Folder   : %XAMPP_DIR%
    echo.
)

set "PS_RES="
for /f "usebackq delims=" %%R in (`powershell -NoProfile -ExecutionPolicy Bypass -Command "$raw = [System.IO.File]::ReadAllText('%SELF_BAT%'); $m = '###PS_START' + '###'; $idx = $raw.IndexOf($m); $code = $raw.Substring($idx + $m.Length); $env:BBMS_INI = '%PHP_INI%'; Invoke-Expression $code"`) do set "PS_RES=%%R"

if not defined PS_RES (
    echo [ERROR] Failed to update php.ini ^(check permissions^).
    >> "%LOG_FILE%" echo [%date% %time%] ERROR Failed updating %PHP_INI%
    if "%FROM_UPDATER%"=="0" pause
    exit /b 3
)

if /i "!PS_RES:~0,8!"=="CHANGED|" (
    set "WAS_CHANGED=1"
    set "BAK_PATH=!PS_RES:~8!"
    echo [OK] php.ini updated ^(backup saved: !BAK_PATH!^)
    >> "%LOG_FILE%" echo [%date% %time%] CHANGED %PHP_INI% backup=!BAK_PATH!
) else (
    set "WAS_CHANGED=0"
    echo [OK] php.ini already has ZIP extension ^& upload limits enabled.
    >> "%LOG_FILE%" echo [%date% %time%] UNCHANGED %PHP_INI%
)

"%PHP_EXE%" -c "%PHP_INI%" -r "exit(class_exists('ZipArchive') ? 0 : 1);" >nul 2>&1
if errorlevel 1 (
    echo [WARN] PHP CLI check could not verify ZipArchive ^(check extension_dir in %PHP_INI%^).
    >> "%LOG_FILE%" echo [%date% %time%] WARN ZipArchive CLI check failed
) else (
    echo [OK] Verified: PHP ZipArchive extension is ACTIVE.
)

if "%NO_RESTART%"=="1" (
    echo [--no-restart] Skipping Apache restart.
    exit /b 0
)

if "%WAS_CHANGED%"=="1" (
    if "%FROM_UPDATER%"=="1" (
        if exist "%XAMPP_DIR%\apache\bin\httpd.exe" (
            REM Completely detached process (Wait=$false / Redirected I/O) so PHP exec() returns immediately
            powershell -NoProfile -ExecutionPolicy Bypass -Command "Start-Process -FilePath 'cmd.exe' -ArgumentList '/c timeout /t 2 /nobreak >nul & (net stop Apache2.4 >nul 2>&1 & net start Apache2.4 >nul 2>&1) || (taskkill /F /IM httpd.exe >nul 2>&1 & timeout /t 1 /nobreak >nul & ""%XAMPP_DIR%\apache\bin\httpd.exe"")' -WindowStyle Hidden"
            >> "%LOG_FILE%" echo [%date% %time%] SCHEDULED detached Apache restart ^(from updater^)
        )
    ) else (
        echo.
        echo Restarting Apache so XAMPP applies the new php.ini immediately...
        sc query Apache2.4 >nul 2>&1
        if not errorlevel 1 (
            net stop Apache2.4 >nul 2>&1
            net start Apache2.4 >nul 2>&1
            echo [OK] Apache2.4 Windows service restarted.
        ) else if exist "%XAMPP_DIR%\apache\bin\httpd.exe" (
            taskkill /F /IM httpd.exe >nul 2>&1
            timeout /t 2 /nobreak >nul
            powershell -NoProfile -ExecutionPolicy Bypass -Command "Start-Process -FilePath '%XAMPP_DIR%\apache\bin\httpd.exe' -WindowStyle Hidden"
            timeout /t 2 /nobreak >nul
            echo [OK] XAMPP Apache restarted.
        ) else (
            echo [INFO] Please restart Apache in XAMPP Control Panel to apply changes.
        )
    )
) else (
    if "%FROM_UPDATER%"=="0" echo No Apache restart needed.
)

if "%FROM_UPDATER%"=="0" (
    echo.
    echo Done! XAMPP is ready for large ZIP and Folder updates.
    pause
)
exit /b 0

###PS_START###
$ini = $env:BBMS_INI
$raw = [System.IO.File]::ReadAllText($ini)
$nl = if ($raw.Contains("`r`n")) { "`r`n" } else { "`n" }
$updated = $raw
$changed = $false

function Convert-IniBytes([string]$val) {
    $v = $val.Trim().ToUpper()
    if ($v -eq '-1' -or $v -eq '0') { return [int64]::MaxValue }
    if ($v -match '^(\d+)\s*([KMG])?$') {
        $n = [int64]$Matches[1]
        switch ($Matches[2]) {
            'K' { return $n * 1024 }
            'M' { return $n * 1048576 }
            'G' { return $n * 1073741824 }
            default { return $n }
        }
    }
    return 0
}

if ($updated -match '(?mi)^[ \t]*extension\s*=\s*(?:zip|php_zip\.dll)\b') {
    # already active
} elseif ($updated -match '(?mi)^[ \t]*;\s*extension\s*=\s*(?:zip|php_zip\.dll)\b') {
    $updated = [regex]::Replace($updated, '(?mi)^[ \t]*;\s*(extension\s*=\s*(?:zip|php_zip\.dll)\b)', '$1', 1)
    $changed = $true
} else {
    $updated = $updated.TrimEnd() + $nl + 'extension=zip' + $nl
    $changed = $true
}

if ($updated -match '(?mi)^[ \t]*;?\s*file_uploads\s*=') {
    $next = [regex]::Replace($updated, '(?mi)^[ \t]*;?\s*file_uploads\s*=\s*.*$', 'file_uploads = On', 1)
    if ($next -ne $updated) { $updated = $next; $changed = $true }
} else {
    $updated = $updated.TrimEnd() + $nl + 'file_uploads = On' + $nl
    $changed = $true
}

$mins = @(
    @{ Key='upload_max_filesize'; Target='128M'; MinBytes=134217728; IsTime=$false },
    @{ Key='post_max_size';       Target='128M'; MinBytes=134217728; IsTime=$false },
    @{ Key='memory_limit';        Target='512M'; MinBytes=536870912; IsTime=$false },
    @{ Key='max_file_uploads';    Target='500';  MinBytes=500;       IsTime=$true  },
    @{ Key='max_execution_time';  Target='300';  MinBytes=300;       IsTime=$true  }
)

foreach ($m in $mins) {
    $k = $m.Key
    $pat = '(?mi)^[ \t]*;?\s*' + $k + '\s*=\s*([^\r\n;#]+)'
    $match = [regex]::Match($updated, $pat)
    if ($match.Success) {
        $curVal = $match.Groups[1].Value.Trim()
        if ($m.IsTime) {
            $tmp = 0
            if ([int]::TryParse($curVal, [ref]$tmp)) {
                $curNum = if ($tmp -eq 0 -and $k -eq 'max_execution_time') { [int64]::MaxValue } else { [int64]$tmp }
            } else { $curNum = 0 }
        } else {
            $curNum = Convert-IniBytes $curVal
        }
        $isCommented = $match.Value.TrimStart().StartsWith(';')
        if ($isCommented -or $curNum -lt $m.MinBytes) {
            $updated = [regex]::Replace($updated, '(?mi)^[ \t]*;?\s*' + $k + '\s*=.*$', ($k + ' = ' + $m.Target), 1)
            $changed = $true
        }
    } else {
        $updated = $updated.TrimEnd() + $nl + $k + ' = ' + $m.Target + $nl
        $changed = $true
    }
}

if ($changed) {
    $bak = $ini + '.bbms_bak_' + (Get-Date -Format 'yyyyMMddHHmmss')
    [System.IO.File]::Copy($ini, $bak, $true)
    [System.IO.File]::WriteAllText($ini, $updated)
    Write-Output ('CHANGED|' + $bak)
} else {
    Write-Output 'UNCHANGED'
}
