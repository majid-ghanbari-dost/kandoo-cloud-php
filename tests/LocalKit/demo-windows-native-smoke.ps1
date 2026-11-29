# Windows-only synthetic smoke: actual listener inspection, no XAMPP, database or customer data.
$ErrorActionPreference = 'Stop'
. (Join-Path $PSScriptRoot '../../bin/demo-windows.ps1') -TestLibraryOnly
if ($env:OS -ne 'Windows_NT') { throw 'This test requires a Windows runner.' }
Assert-DemoWebPortAvailable
$listener = New-Object System.Net.Sockets.TcpListener ([System.Net.IPAddress]::Loopback), 8080
try {
    $listener.Start()
    $rejected = $false
    try { Assert-DemoWebPortAvailable }
    catch {
        if ($_.Exception.Message -notlike 'Port 8080 is already listening*') { throw }
        $rejected = $true
    }
    if (!$rejected) { throw 'Real listener on port 8080 was not rejected.' }
} finally { $listener.Stop() }
Assert-DemoWebPortAvailable
Write-Output 'PASS: Windows listener guard observed and released a synthetic loopback listener; no XAMPP process was started.'
