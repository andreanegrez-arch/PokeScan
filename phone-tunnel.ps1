<#
Opens PokeScan to a phone anywhere (mobile data too), through a temporary
Cloudflare tunnel: no account, no domain.

    .\phone-tunnel.ps1            (or double-click phone-tunnel.cmd)
    .\phone-tunnel.ps1 -NoBuild   serve the last build as it is

It starts the backend if it isn't running, builds the app, serves the build on
localhost and opens a tunnel to it. The https address (...trycloudflare.com)
changes at every start: the script prints it, copies it and opens it in the
browser, where Edge's "Create QR code for this page" (right-click on the page)
gets it onto the phone. It is https, so the live camera works in Safari too.

Anyone with the address can use the app while this runs. The PC stays awake
until Ctrl+C, which stops everything this script started.
Needs cloudflared: winget install Cloudflare.cloudflared
#>
param(
    [switch]$NoBuild,
    [int]$Port = 4173
)

$ErrorActionPreference = 'Stop'
$root = $PSScriptRoot
$frontend = Join-Path $root 'frontend'
$backend = Join-Path $root 'backend'
$logs = Join-Path $env:TEMP 'pokescan-phone-tunnel'
New-Item -ItemType Directory -Force $logs | Out-Null

function Test-Listening([int]$p) {
    [bool](Get-NetTCPConnection -State Listen -LocalPort $p -ErrorAction SilentlyContinue)
}

function Wait-Until([scriptblock]$ready, [int]$seconds, [string]$what) {
    $deadline = (Get-Date).AddSeconds($seconds)
    while (-not (& $ready)) {
        if ((Get-Date) -gt $deadline) { throw "$what did not start within $seconds s (logs: $logs)" }
        Start-Sleep -Milliseconds 500
    }
}

function Find-Cloudflared {
    $cmd = Get-Command cloudflared -ErrorAction SilentlyContinue
    if ($cmd) { return $cmd.Source }
    foreach ($dir in ${env:ProgramFiles(x86)}, $env:ProgramFiles) {
        $exe = Join-Path $dir 'cloudflared\cloudflared.exe'
        if (Test-Path $exe) { return $exe }
    }
    throw 'cloudflared not found. Install it with: winget install Cloudflare.cloudflared'
}

# Keeps the PC from sleeping while the tunnel is open (closing the lid can still).
Add-Type -Namespace PokeScan -Name Power -MemberDefinition @'
[DllImport("kernel32.dll")] public static extern uint SetThreadExecutionState(uint flags);
'@
$ES_CONTINUOUS = [uint32]'0x80000000'
$ES_SYSTEM_REQUIRED = [uint32]'0x00000001'

$started = @()
try {
    $cloudflared = Find-Cloudflared
    if (Test-Listening $Port) { throw "Port $Port is already in use. Close what uses it or pass -Port." }

    if (Test-Listening 8000) {
        Write-Host 'Backend: already running on port 8000.'
    } else {
        Write-Host 'Backend: starting...'
        $python = Join-Path $backend '.venv\Scripts\python.exe'
        $started += Start-Process $python -WorkingDirectory $backend -NoNewWindow -PassThru `
            -ArgumentList '-m', 'uvicorn', 'app.main:app', '--host', '127.0.0.1', '--port', '8000' `
            -RedirectStandardOutput "$logs\backend.out.log" -RedirectStandardError "$logs\backend.log"
        Wait-Until { Test-Listening 8000 } 120 'The backend'
    }

    if (-not $NoBuild) {
        Write-Host 'App: building...'
        # Through cmd: Windows PowerShell turns npm's notices on stderr into errors.
        Push-Location $frontend
        try { cmd /c "npm run build > `"$logs\build.log`" 2>&1" } finally { Pop-Location }
        if ($LASTEXITCODE -ne 0) { throw "The build failed, see $logs\build.log" }
    }

    Write-Host "App: serving the build on http://127.0.0.1:$Port"
    $started += Start-Process node -WorkingDirectory $frontend -NoNewWindow -PassThru `
        -ArgumentList 'node_modules/vite/bin/vite.js', 'preview', '--host', '127.0.0.1', '--port', $Port, '--strictPort' `
        -RedirectStandardOutput "$logs\preview.out.log" -RedirectStandardError "$logs\preview.log"
    Wait-Until { Test-Listening $Port } 30 'The app'

    Write-Host 'Tunnel: opening...'
    $tunnelLog = "$logs\tunnel.log"
    Remove-Item $tunnelLog -ErrorAction SilentlyContinue
    $tunnel = Start-Process $cloudflared -NoNewWindow -PassThru `
        -ArgumentList 'tunnel', '--no-autoupdate', '--url', "http://127.0.0.1:$Port" `
        -RedirectStandardOutput "$logs\tunnel.out.log" -RedirectStandardError $tunnelLog
    $started += $tunnel

    $script:url = $null
    Wait-Until {
        $text = Get-Content $tunnelLog -Raw -ErrorAction SilentlyContinue
        if ($text -match 'https://[a-z0-9-]+\.trycloudflare\.com') { $script:url = $Matches[0] }
        [bool]$script:url
    } 60 'The tunnel'
    Wait-Until {
        try { (Invoke-WebRequest $script:url -UseBasicParsing -TimeoutSec 5).StatusCode -eq 200 } catch { $false }
    } 60 'The tunnel address'
    $url = $script:url

    [PokeScan.Power]::SetThreadExecutionState($ES_CONTINUOUS -bor $ES_SYSTEM_REQUIRED) | Out-Null
    Set-Clipboard $url
    Start-Process $url

    Write-Host ''
    Write-Host "  PokeScan is online at:  $url" -ForegroundColor Green
    Write-Host ''
    Write-Host '  Copied. On the page just opened: right-click > Create QR code for this page,'
    Write-Host '  then point the iPhone camera at it. The address changes at every start.'
    Write-Host '  Anyone with it can use the app. Ctrl+C stops everything.'
    Write-Host ''

    while (-not $tunnel.HasExited) {
        foreach ($p in $started) {
            if ($p.HasExited) { throw "A process stopped (exit $($p.ExitCode)). Logs: $logs" }
        }
        Start-Sleep -Seconds 2
    }
    throw "The tunnel closed. Logs: $logs"
} finally {
    [PokeScan.Power]::SetThreadExecutionState($ES_CONTINUOUS) | Out-Null
    foreach ($p in $started) {
        if (-not $p.HasExited) { Stop-Process -Id $p.Id -Force -ErrorAction SilentlyContinue }
    }
    Write-Host 'Stopped: the tunnel and everything this script started are closed.'
}
