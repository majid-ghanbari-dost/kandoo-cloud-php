# Synthetic, filesystem-only smoke for the one-script launch decision; no database process is started.
$ErrorActionPreference = 'Stop'
. (Join-Path $PSScriptRoot '../../bin/demo-windows.ps1') -TestLibraryOnly
$temp = Join-Path ([IO.Path]::GetTempPath()) ('kandoo-launch-' + [guid]::NewGuid().ToString('N'))
$mysql = Join-Path $temp 'mysql'
New-Item -ItemType Directory -Force -Path (Join-Path $mysql 'bin') | Out-Null
New-Item -ItemType File -Path (Join-Path $mysql 'bin/mysqld.exe') | Out-Null
New-Item -ItemType File -Path (Join-Path $mysql 'bin/my.ini') | Out-Null
$script:listenerPath = Join-Path $mysql 'bin/mysqld.exe'
$script:webBusy = $false; $script:webPort = 8080; $script:ambiguous = $false
function Get-NetTCPConnection {
    param($LocalPort, $State, $ErrorAction)
    if ($LocalPort -eq 3306) {
        [pscustomobject]@{ LocalAddress='127.0.0.1'; LocalPort=3306; OwningProcess=123 }
        if ($script:ambiguous) { [pscustomobject]@{ LocalAddress='0.0.0.0'; LocalPort=3306; OwningProcess=456 } }
    } elseif ($script:webBusy) { [pscustomobject]@{ LocalAddress='0.0.0.0'; LocalPort=$script:webPort; OwningProcess=456 } }
}
function Get-Process { param($Id, $ErrorAction) [pscustomobject]@{ Path=$script:listenerPath } }
$script:portCalls = 0; $script:startCalls = 0; $script:mode = 'running'
function Test-DemoDatabasePort {
    $script:portCalls++
    if ($script:mode -eq 'running') { return $true }
    if ($script:mode -eq 'starts') { return $script:portCalls -ge 3 }
    return $false
}
$script:promptMode = 'interrupt'; $script:setupExitCode = 0; $script:setupCalls = 0
function Read-Host {
    param($Prompt, [switch]$AsSecureString)
    if ($Prompt -like 'XAMPP MariaDB root password*') { return (ConvertTo-SecureString 'TEST-synthetic-root' -AsPlainText -Force) }
    if ($script:promptMode -eq 'interrupt') { throw 'TEST synthetic interrupted admin prompt' }
    return (ConvertTo-SecureString 'TEST-synthetic-admin' -AsPlainText -Force)
}
function Invoke-SyntheticPhp {
    param($Setup, $Command, $Ip, $Port)
    $script:setupCalls++
    if ($env:KANDOO_DEMO_DB_ROOT_PASSWORD -ne 'TEST-synthetic-root' -or $env:KANDOO_DEMO_ADMIN_PASSWORD -ne 'TEST-synthetic-admin') { throw 'Provisioning did not receive expected synthetic credentials' }
    if ($Setup -ne 'TEST-setup' -or $Command -ne 'setup' -or $Ip -ne '10.0.0.1' -or $Port -ne 8080) { throw 'Unexpected synthetic setup arguments' }
    $global:LASTEXITCODE = $script:setupExitCode
}

$script:webExitCode = 0; $script:webCalls = 0
function Invoke-SyntheticWebPhp {
    $script:webCalls++
    if ($args[0] -ne '-S' -or $args[1] -ne '192.168.1.10:8080' -or $args[2] -ne '-t') { throw 'Unexpected web server arguments' }
    $global:LASTEXITCODE = $script:webExitCode
}

function Start-Process {
    param($FilePath, $ArgumentList, $WorkingDirectory, $WindowStyle)
    $script:startCalls++
    if ($FilePath -ne (Join-Path $mysql 'bin/mysqld.exe') -or $WorkingDirectory -ne $mysql) { throw 'Unexpected executable or working directory' }
    if ($ArgumentList.Count -ne 2 -or $ArgumentList[0] -notmatch '^--defaults-file=' -or $ArgumentList[1] -ne '--standalone') { throw 'Unexpected MariaDB arguments' }
}
function Start-Sleep { param($Milliseconds) }
try {
    try { Invoke-DemoProvision 'unused' 'unused' '10.0.0.1'; throw 'Expected prompt interruption' }
    catch { if ($_.Exception.Message -ne 'TEST synthetic interrupted admin prompt') { throw } }
    if (Test-Path Env:KANDOO_DEMO_DB_ROOT_PASSWORD) { throw 'Root password survived interrupted prompt' }
    if (Test-Path Env:KANDOO_DEMO_ADMIN_PASSWORD) { throw 'Admin password survived interrupted prompt' }
    if ($script:setupCalls -ne 0) { throw 'Interrupted prompt must not launch setup' }
    $script:promptMode = 'complete'; $script:setupExitCode = 1
    try { Invoke-DemoProvision 'Invoke-SyntheticPhp' 'TEST-setup' '10.0.0.1'; throw 'Expected setup failure' }
    catch { if ($_.Exception.Message -notlike 'Setup failed*') { throw } }
    if ((Test-Path Env:KANDOO_DEMO_DB_ROOT_PASSWORD) -or (Test-Path Env:KANDOO_DEMO_ADMIN_PASSWORD)) { throw 'Credentials survived failed setup' }
    $script:setupExitCode = 0
    Invoke-DemoProvision 'Invoke-SyntheticPhp' 'TEST-setup' '10.0.0.1'
    if ($script:setupCalls -ne 2) { throw 'Expected synthetic setup attempts' }
    if ((Test-Path Env:KANDOO_DEMO_DB_ROOT_PASSWORD) -or (Test-Path Env:KANDOO_DEMO_ADMIN_PASSWORD)) { throw 'Credentials survived successful setup' }
    Invoke-DemoWebServer 'Invoke-SyntheticWebPhp' '192.168.1.10:8080' $temp
    $script:webExitCode = 1
    try { Invoke-DemoWebServer 'Invoke-SyntheticWebPhp' '192.168.1.10:8080' $temp; throw 'Expected web startup failure' }
    catch { if ($_.Exception.Message -notlike 'PHP web server exited with an error*') { throw } }
    # The intentionally failed fake sets the native-process exit code; reset it so the
    # pwsh CI shell does not report a successful smoke as exit 1 on Linux.
    $global:LASTEXITCODE = 0
    if ($script:webCalls -ne 2) { throw 'Expected two synthetic web server calls' }
    Assert-DemoWebPortAvailable
    $script:webBusy = $true
    try { Assert-DemoWebPortAvailable; throw 'Expected busy web port failure' }
    catch { if ($_.Exception.Message -notlike 'Port 8080 is already listening*') { throw } }
    $script:webPort = 32123
    Assert-DemoWebPortAvailable # default still checks 8080, not the synthetic other port
    try { Assert-DemoWebPortAvailable -Port 32123; throw 'Expected alternate port failure' }
    catch { if ($_.Exception.Message -notlike 'Port 32123 is already listening*') { throw } }
    $script:webPort = 8080; $script:webBusy = $false
    $script:listenerPath = Join-Path $temp 'other.exe'
    try { Start-DemoMariaDbIfNeeded $temp; throw 'Expected wrong database owner failure' }
    catch { if ($_.Exception.Message -notlike 'Cannot verify port 3306*') { throw } }
    $script:listenerPath = Join-Path $mysql 'bin/mysqld.exe'
    $script:ambiguous = $true
    try { Start-DemoMariaDbIfNeeded $temp; throw 'Expected ambiguous listener failure' }
    catch { if ($_.Exception.Message -notlike 'Cannot verify port 3306*') { throw } }
    $script:ambiguous = $false
    Start-DemoMariaDbIfNeeded $temp
    if ($script:startCalls -ne 0) { throw 'Running instance must not be restarted' }
    $script:mode = 'starts'; $script:portCalls = 0
    Start-DemoMariaDbIfNeeded $temp
    if ($script:startCalls -ne 1) { throw 'Expected one startup attempt' }
    $script:mode = 'never'; $script:portCalls = 0
    try { Start-DemoMariaDbIfNeeded $temp; throw 'Expected bounded startup failure' }
    catch { if ($_.Exception.Message -notlike 'MariaDB did not start*') { throw } }
    Remove-Item -LiteralPath (Join-Path $mysql 'bin/my.ini')
    try { Start-DemoMariaDbIfNeeded $temp; throw 'Expected missing config failure' }
    catch { if ($_.Exception.Message -notlike 'MariaDB is not listening*') { throw } }
    if ($script:startCalls -ne 2) { throw 'Missing config must not start a process' }
    Write-Output 'PASS: synthetic local kit decision smoke; no MariaDB process was launched.'
} catch {
    Write-Output ('::error title=Local kit synthetic smoke::' + $_.Exception.Message)
    throw
} finally { Remove-Item -LiteralPath $temp -Recurse -Force -ErrorAction SilentlyContinue }
