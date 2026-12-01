# Kandoo local demo, Windows PowerShell 5.1+. Never stops an existing database.
param([switch]$TestLibraryOnly)
$ErrorActionPreference = 'Stop'

function Test-DemoDatabasePort {
    $client = New-Object System.Net.Sockets.TcpClient
    try {
        $pending = $client.BeginConnect('127.0.0.1', 3306, $null, $null)
        if (!$pending.AsyncWaitHandle.WaitOne(500)) { return $false }
        $client.EndConnect($pending)
        return $true
    } catch { return $false } finally {
        if ($pending) { $pending.AsyncWaitHandle.Close() }
        $client.Dispose()
    }
}

# A TCP accept alone is not proof of the database identity. Fail closed before asking for credentials.
function Assert-DemoDatabaseOwner([string]$XamppRoot) {
    $expected = [IO.Path]::GetFullPath((Join-Path $XamppRoot 'mysql\bin\mysqld.exe'))
    try {
        $listeners = @(Get-NetTCPConnection -LocalPort 3306 -State Listen -ErrorAction Stop | Where-Object { $_.LocalAddress -in @('127.0.0.1', '0.0.0.0') })
        if ($listeners.Count -ne 1) { throw 'Ambiguous database listener' }
        $actual = (Get-Process -Id $listeners[0].OwningProcess -ErrorAction Stop).Path
        if (!$actual -or ![string]::Equals([IO.Path]::GetFullPath($actual), $expected, [StringComparison]::OrdinalIgnoreCase)) { throw 'Unexpected database process' }
    } catch {
        throw 'Cannot verify port 3306 belongs to C:\xampp\mysql\bin\mysqld.exe; stop and inspect the listener before entering credentials.'
    }
}

function Assert-DemoWebPortAvailable([int]$Port = 8080) {
    # Query all local listeners, not just loopback: PHP binds the selected LAN address.
    $listeners = @(Get-NetTCPConnection -State Listen -ErrorAction Stop | Where-Object { $_.LocalPort -eq $Port })
    if ($listeners.Count -gt 0) { throw "Port $Port is already listening; stop the conflicting server before starting this demo." }
}

function Start-DemoMariaDbIfNeeded([string]$XamppRoot) {
    if (Test-DemoDatabasePort) { Assert-DemoDatabaseOwner $XamppRoot; return }
    $mysqlRoot = Join-Path $XamppRoot 'mysql'
    $binary = Join-Path $mysqlRoot 'bin\mysqld.exe'
    $ini = Join-Path $mysqlRoot 'bin\my.ini'
    if (!(Test-Path -LiteralPath $binary -PathType Leaf) -or !(Test-Path -LiteralPath $ini -PathType Leaf)) {
        throw 'MariaDB is not listening and the XAMPP server executable or my.ini was not found.'
    }
    Write-Host 'Starting the XAMPP MariaDB server; an existing instance is never stopped.'
    Start-Process -FilePath $binary -ArgumentList @("--defaults-file=`"$ini`"", '--standalone') -WorkingDirectory $mysqlRoot -WindowStyle Hidden | Out-Null
    for ($attempt = 0; $attempt -lt 120; $attempt++) {
        if (Test-DemoDatabasePort) { Assert-DemoDatabaseOwner $XamppRoot; return }
        Start-Sleep -Milliseconds 500
    }
    throw 'MariaDB did not start on 127.0.0.1:3306; inspect C:\xampp\mysql\data\*.err. No database was deleted.'
}

# Keep plaintext credentials scoped to provisioning even if either prompt is interrupted.
function Invoke-DemoProvision([string]$Php, [string]$Setup, [string]$Ip) {
    try {
        $env:KANDOO_DEMO_DB_ROOT_PASSWORD = Read-Host 'XAMPP MariaDB root password (input hidden)' -AsSecureString | ForEach-Object {
            $ptr=[Runtime.InteropServices.Marshal]::SecureStringToBSTR($_)
            try { [Runtime.InteropServices.Marshal]::PtrToStringBSTR($ptr) } finally { [Runtime.InteropServices.Marshal]::ZeroFreeBSTR($ptr) }
        }
        $env:KANDOO_DEMO_ADMIN_PASSWORD = Read-Host 'New admin password, 12+ characters (input hidden)' -AsSecureString | ForEach-Object {
            $ptr=[Runtime.InteropServices.Marshal]::SecureStringToBSTR($_)
            try { [Runtime.InteropServices.Marshal]::PtrToStringBSTR($ptr) } finally { [Runtime.InteropServices.Marshal]::ZeroFreeBSTR($ptr) }
        }
        & $Php $Setup setup $Ip 8080
        if ($LASTEXITCODE -ne 0) { throw 'Setup failed; see guide. No database was deleted.' }
    } finally {
        Remove-Item Env:KANDOO_DEMO_DB_ROOT_PASSWORD, Env:KANDOO_DEMO_ADMIN_PASSWORD -ErrorAction SilentlyContinue
    }
}

# The built-in server stays in the foreground. Its stderr is discarded because access logs
# contain invoice tokens; do not claim the listener is running before PHP actually binds.
function Invoke-DemoWebServer([string]$Php, [string]$Address, [string]$Root) {
    Write-Host "Starting local demo at http://$Address/ (Ctrl+C to stop). Admin is owner computer only."
    Write-Host ('After startup, phone check: http://' + $Address + '/health should show {"status":"ok"} (customer app base URL: http://' + $Address + ', no path).')
    & $Php -S $Address -t (Join-Path $Root 'public') (Join-Path $Root 'public\index.php') 2>$null
    if ($LASTEXITCODE -ne 0) { throw 'PHP web server exited with an error; check the selected local IP, port 8080, and PHP prerequisites. No request log was saved.' }
}

if ($TestLibraryOnly) { return }
$root = Split-Path -Parent $PSScriptRoot
$xampp = 'C:\xampp'
$php = Join-Path $xampp 'php\php.exe'
if (!(Test-Path -LiteralPath $php -PathType Leaf)) { throw 'PHP XAMPP not found at C:\xampp\php\php.exe.' }
Assert-DemoWebPortAvailable
Start-DemoMariaDbIfNeeded $xampp
$demo = Join-Path $root '.kandoo-demo'
$config = Join-Path $demo 'config.php'
$setup = Join-Path $PSScriptRoot 'demo-setup.php'
if (!(Test-Path -LiteralPath $config)) {
    if (Test-Path -LiteralPath $demo) { throw 'Incomplete demo directory exists. Do not overwrite it; consult the guide.' }
    New-Item -ItemType Directory -Path $demo | Out-Null
    $sid = [System.Security.Principal.WindowsIdentity]::GetCurrent().User.Value
    & icacls.exe $demo /inheritance:r /grant:r "*${sid}:(OI)(CI)F" | Out-Null
    if ($LASTEXITCODE -ne 0) { throw 'Cannot protect the demo directory; stopping.' }
    $ip = Read-Host 'Private IPv4 address of this computer (10.x / 172.16-31.x / 192.168.x)'
    Invoke-DemoProvision $php $setup $ip
}
& $php $setup check
if ($LASTEXITCODE -ne 0) { throw 'Self-test failed; server not started.' }
$address = & $php $setup address
if ($LASTEXITCODE -ne 0 -or !$address) { throw 'Cannot determine demo address.' }
$env:KANDOO_CONFIG = $config
$env:KANDOO_BLOCK_REAL_SMS = '1'
try { Invoke-DemoWebServer $php $address $root }
finally { Remove-Item Env:KANDOO_CONFIG, Env:KANDOO_BLOCK_REAL_SMS -ErrorAction SilentlyContinue }
