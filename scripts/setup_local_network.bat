@echo off
setlocal EnableExtensions EnableDelayedExpansion

REM ============================================================================
REM  BBMS - Local Network (LAN / Office Wi-Fi) Setup Script (Windows XAMPP)
REM  1. Auto-detects XAMPP Apache httpd.conf & active Listen port (default 80)
REM  2. Ensures Apache listens on all interfaces and htdocs allows LAN access
REM  3. Creates Windows Defender Firewall inbound rule restricted to Local Subnet
REM  4. Starts/restarts Apache + MySQL and creates a Desktop LAN Access shortcut
REM ============================================================================

set "NO_RESTART=0"
if /i "%~1"=="--no-restart" set "NO_RESTART=1"

set "SCRIPT_DIR=%~dp0"
if "%SCRIPT_DIR:~-1%"=="\" set "SCRIPT_DIR=%SCRIPT_DIR:~0,-1%"
for %%I in ("%SCRIPT_DIR%\..") do set "APP_ROOT=%%~fI"
for %%I in ("%APP_ROOT%") do set "APP_FOLDER=%%~nxI"

if "%NO_RESTART%"=="0" (
    net session >nul 2>&1
    if errorlevel 1 (
        echo Requesting Administrator privileges to configure Apache ^& Windows Firewall for LAN...
        powershell -NoProfile -ExecutionPolicy Bypass -Command "Start-Process -FilePath '%~f0' -ArgumentList '%*' -Verb RunAs"
        exit /b 0
    )
)

set "XAMPP_DIR="
if exist "%APP_ROOT%\..\..\apache\conf\httpd.conf" (
    for %%I in ("%APP_ROOT%\..\..") do set "XAMPP_DIR=%%~fI"
)
if not defined XAMPP_DIR if exist "C:\xampp\apache\conf\httpd.conf" set "XAMPP_DIR=C:\xampp"
if not defined XAMPP_DIR if exist "D:\xampp\apache\conf\httpd.conf" set "XAMPP_DIR=D:\xampp"
if not defined XAMPP_DIR if exist "E:\xampp\apache\conf\httpd.conf" set "XAMPP_DIR=E:\xampp"

if not defined XAMPP_DIR (
    echo [ERROR] Could not locate XAMPP Apache httpd.conf.
    if "%NO_RESTART%"=="0" pause
    exit /b 2
)

set "HTTPD_CONF=%XAMPP_DIR%\apache\conf\httpd.conf"
set "APACHE_EXE=%XAMPP_DIR%\apache\bin\httpd.exe"

echo ====================================================================
echo   Blood Bank Management System - Local Network (LAN) Setup
echo ====================================================================
echo   XAMPP Folder : %XAMPP_DIR%
echo   App Folder   : %APP_FOLDER%
echo   httpd.conf   : %HTTPD_CONF%
echo.

set "APACHE_PORT=80"
set "CONF_CHANGED=0"
for /f "usebackq tokens=1,2 delims=|" %%A in (`powershell -NoProfile -ExecutionPolicy Bypass -Command "$raw = [System.IO.File]::ReadAllText('%~f0'); $m = '###PS_HTTPD' + '###'; $e = '###PS_IPS' + '###'; $i1 = $raw.IndexOf($m); $i2 = $raw.IndexOf($e); $code = $raw.Substring($i1 + $m.Length, $i2 - $i1 - $m.Length); $env:BBMS_CONF = '%HTTPD_CONF%'; Invoke-Expression $code"`) do (
    set "APACHE_PORT=%%A"
    set "CONF_CHANGED=%%B"
)

echo [OK] Detected Apache HTTP Port : %APACHE_PORT%
if "%CONF_CHANGED%"=="1" (
    echo [OK] Updated httpd.conf for LAN access ^(backup created^).
) else (
    echo [OK] Apache httpd.conf already allows LAN access.
)

set "FW_RULE_PORT=BBMS Local Network HTTP (Port %APACHE_PORT%)"
set "FW_RULE_APP=BBMS Apache HTTP Server (LAN)"

if "%NO_RESTART%"=="0" (
    netsh advfirewall firewall delete rule name="%FW_RULE_PORT%" >nul 2>&1
    netsh advfirewall firewall add rule name="%FW_RULE_PORT%" dir=in action=allow protocol=TCP localport=%APACHE_PORT% remoteip=localsubnet profile=any description="Allow Blood Bank Management System LAN/Wi-Fi HTTP access on port %APACHE_PORT%" >nul 2>&1
    if errorlevel 1 (
        echo [WARN] Could not add Windows Firewall port rule ^(run as Administrator^).
    ) else (
        echo [OK] Windows Firewall rule enabled: "%FW_RULE_PORT%" ^(Local Subnet Only^)
    )

    if exist "%APACHE_EXE%" (
        netsh advfirewall firewall delete rule name="%FW_RULE_APP%" >nul 2>&1
        netsh advfirewall firewall add rule name="%FW_RULE_APP%" dir=in action=allow program="%APACHE_EXE%" remoteip=localsubnet profile=any description="Allow XAMPP Apache LAN traffic for Blood Bank" >nul 2>&1
    )

    if "%CONF_CHANGED%"=="1" (
        echo Restarting Apache to apply LAN configuration...
        sc query Apache2.4 >nul 2>&1
        if not errorlevel 1 (
            net stop Apache2.4 >nul 2>&1
            net start Apache2.4 >nul 2>&1
        ) else if exist "%APACHE_EXE%" (
            taskkill /F /IM httpd.exe >nul 2>&1
            timeout /t 2 /nobreak >nul
            powershell -NoProfile -ExecutionPolicy Bypass -Command "Start-Process -FilePath '%APACHE_EXE%' -WindowStyle Hidden"
        )
    ) else (
        tasklist /FI "IMAGENAME eq httpd.exe" 2>nul | find /I "httpd.exe" >nul
        if errorlevel 1 (
            echo Starting Apache...
            if exist "%APACHE_EXE%" powershell -NoProfile -ExecutionPolicy Bypass -Command "Start-Process -FilePath '%APACHE_EXE%' -WindowStyle Hidden"
        )
    )

    tasklist /FI "IMAGENAME eq mysqld.exe" 2>nul | find /I "mysqld.exe" >nul
    if errorlevel 1 (
        if exist "%XAMPP_DIR%\mysql\bin\mysqld.exe" (
            echo Starting MySQL...
            powershell -NoProfile -ExecutionPolicy Bypass -Command "Start-Process -FilePath '%XAMPP_DIR%\mysql\bin\mysqld.exe' -ArgumentList '--defaults-file=%XAMPP_DIR%\mysql\bin\my.ini' -WindowStyle Hidden"
        )
    )
) else (
    echo [--no-restart] Firewall rule ^& Apache restart skipped in dry-run check.
)

echo.
echo ====================================================================
echo   SHAREABLE LOCAL NETWORK (LAN / WI-FI) URLs
echo ====================================================================
set "PORT_SUFFIX="
if not "%APACHE_PORT%"=="80" set "PORT_SUFFIX=:%APACHE_PORT%"

set "PRIMARY_LAN_URL="
for /f "usebackq delims=" %%I in (`powershell -NoProfile -ExecutionPolicy Bypass -Command "$raw = [System.IO.File]::ReadAllText('%~f0'); $m = '###PS_IPS' + '###'; $i = $raw.IndexOf($m); $code = $raw.Substring($i + $m.Length); Invoke-Expression $code"`) do (
    if not defined PRIMARY_LAN_URL set "PRIMARY_LAN_URL=http://%%I%PORT_SUFFIX%/%APP_FOLDER%/"
    echo   * By IP Address : http://%%I%PORT_SUFFIX%/%APP_FOLDER%/
)
echo   * By PC Name    : http://%COMPUTERNAME%%PORT_SUFFIX%/%APP_FOLDER%/
echo   * Localhost     : http://localhost%PORT_SUFFIX%/%APP_FOLDER%/
echo.

if "%NO_RESTART%"=="0" if defined PRIMARY_LAN_URL (
    set "SHORTCUT=%USERPROFILE%\Desktop\BloodBank LAN URL.url"
    > "!SHORTCUT!" echo [InternetShortcut]
    >> "!SHORTCUT!" echo URL=!PRIMARY_LAN_URL!
    echo [OK] Desktop shortcut saved: !SHORTCUT!
)

echo.
echo Instructions for Other PCs / Laptops / Mobiles on the same Wi-Fi / LAN:
echo   1. Keep THIS computer turned on with XAMPP Apache + MySQL running.
echo   2. On any other PC or phone on the same Wi-Fi/Router, open Chrome/Edge.
echo   3. Enter one of the LAN URLs shown above ^(client PCs do NOT need XAMPP^).
echo   Tip: Reserve a static LAN IP for this PC in your Wi-Fi router DHCP settings
echo        so the IP address never changes after router reboots.
echo ====================================================================
if "%NO_RESTART%"=="0" pause
exit /b 0

###PS_HTTPD###
$conf = $env:BBMS_CONF
$raw = [System.IO.File]::ReadAllText($conf)
$updated = $raw
$changed = $false
$port = '80'

$mPort = [regex]::Match($updated, '(?mi)^[ \t]*Listen\s+(?:127\.0\.0\.1:|0\.0\.0\.0:)?(\d+)\b')
if ($mPort.Success) { $port = $mPort.Groups[1].Value }

if ($updated -match '(?mi)^[ \t]*Listen\s+127\.0\.0\.1:(\d+)\b') {
    $updated = [regex]::Replace($updated, '(?mi)^[ \t]*Listen\s+127\.0\.0\.1:(\d+)\b', 'Listen $1', 1)
    $changed = $true
}

$dirPat = '(?is)(<Directory\s+"[^"]*htdocs"[^>]*>)(.*?)(</Directory>)'
$dm = [regex]::Match($updated, $dirPat)
if ($dm.Success -and ($dm.Groups[2].Value -match '(?mi)^\s*Require\s+local\b')) {
    $newBody = [regex]::Replace($dm.Groups[2].Value, '(?mi)^\s*Require\s+local\b', '    Require all granted', 1)
    $updated = $updated.Substring(0, $dm.Index) + $dm.Groups[1].Value + $newBody + $dm.Groups[3].Value + $updated.Substring($dm.Index + $dm.Length)
    $changed = $true
}

if ($changed) {
    $bak = $conf + '.bbms_bak_' + (Get-Date -Format 'yyyyMMddHHmmss')
    [System.IO.File]::Copy($conf, $bak, $true)
    [System.IO.File]::WriteAllText($conf, $updated)
}
$flag = if ($changed) { '1' } else { '0' }
Write-Output ($port + '|' + $flag)
###PS_IPS###
$cfgs = Get-NetIPConfiguration -ErrorAction SilentlyContinue | Where-Object { $_.IPv4Address -ne $null }
$gwIps = @()
$otherIps = @()
foreach ($c in $cfgs) {
    foreach ($addr in $c.IPv4Address) {
        $ip = $addr.IPAddress
        if ($ip -eq '127.0.0.1' -or $ip -like '169.254.*' -or $ip -like '192.168.56.*') { continue }
        if ($c.IPv4DefaultGateway) { $gwIps += $ip } else { $otherIps += $ip }
    }
}
$all = ($gwIps + $otherIps) | Select-Object -Unique
if (-not $all) {
    $all = ipconfig | Select-String 'IPv4[^:]*:\s*([0-9]+\.[0-9]+\.[0-9]+\.[0-9]+)' | ForEach-Object { $_.Matches[0].Groups[1].Value } | Where-Object { $_ -ne '127.0.0.1' -and $_ -notlike '169.254.*' -and $_ -notlike '192.168.56.*' } | Select-Object -Unique
}
foreach ($ip in $all) { Write-Output $ip }
