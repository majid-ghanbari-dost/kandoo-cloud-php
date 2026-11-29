# Windows-only synthetic smoke: actual listener inspection, no XAMPP, database or customer data.
$ErrorActionPreference = 'Stop'
. (Join-Path $PSScriptRoot '../../bin/demo-windows.ps1') -TestLibraryOnly
if ($env:OS -ne 'Windows_NT') { throw 'This test requires a Windows runner.' }
$listener = New-Object System.Net.Sockets.TcpListener ([System.Net.IPAddress]::Loopback), 0
try {
    $listener.Start()
    $port = $listener.LocalEndpoint.Port
    $rejected = $false
    try { Assert-DemoWebPortAvailable -Port $port }
    catch {
        if ($_.Exception.Message -notlike "Port $port is already listening*") { throw }
        $rejected = $true
    }
    if (!$rejected) { throw 'Real synthetic ephemeral listener was not rejected.' }
} finally { $listener.Stop() }
Assert-DemoWebPortAvailable -Port $port
Write-Output 'PASS: Windows listener guard observed and released a synthetic loopback listener; no XAMPP process was started.'
