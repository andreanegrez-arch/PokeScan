# Prepares the Cardoscope backup copy on this PC, once:
#  - the restic archive in %USERPROFILE%\Cardoscope-backup\restic, encrypted
#    with a random password saved next to it (restic-password.txt);
#  - the Windows scheduled task "Cardoscope backup": every day at 10:00, and
#    as soon as the PC is on again if it was off at that time.
# Running it again changes nothing that already exists, except the task.
#   powershell -ExecutionPolicy Bypass -File deploy\windows\install-backup-task.ps1

$ErrorActionPreference = 'Stop'

$Dir          = Join-Path $env:USERPROFILE 'Cardoscope-backup'
$Repo         = Join-Path $Dir 'restic'
$PasswordFile = Join-Path $Dir 'restic-password.txt'

function Find-Restic {
    # On the PATH, or where winget puts it (for this user, or for everyone
    # when installed from an administrator window).
    $found = Get-Command restic -ErrorAction SilentlyContinue
    if ($found) { return $found.Source }
    $places = @(
        (Join-Path $env:LOCALAPPDATA 'Microsoft\WinGet\Links\restic.exe'),
        (Join-Path $env:ProgramFiles 'WinGet\Links\restic.exe')
    )
    foreach ($place in $places) { if (Test-Path $place) { return $place } }
    foreach ($root in @((Join-Path $env:LOCALAPPDATA 'Microsoft\WinGet\Packages'), (Join-Path $env:ProgramFiles 'WinGet\Packages'))) {
        if (Test-Path $root) {
            $exe = Get-ChildItem -Path $root -Filter 'restic*.exe' -Recurse -ErrorAction SilentlyContinue | Select-Object -First 1
            if ($exe) { return $exe.FullName }
        }
    }
    throw 'restic not found: install it with "winget install restic.restic", then open a new PowerShell window'
}
$Restic = Find-Restic

New-Item -ItemType Directory -Force -Path $Dir | Out-Null

if (-not (Test-Path $PasswordFile)) {
    $bytes = New-Object byte[] 32
    [System.Security.Cryptography.RandomNumberGenerator]::Create().GetBytes($bytes)
    Set-Content -Path $PasswordFile -Value ([Convert]::ToBase64String($bytes)) -NoNewline
    Write-Host "Archive password created: $PasswordFile"
    Write-Host 'Copy it into your password manager: without it the backups cannot be opened.'
}

if (-not (Test-Path (Join-Path $Repo 'config'))) {
    # Version 2: the archive can be compressed.
    & $Restic init --repo $Repo --password-file $PasswordFile --repository-version 2
    if ($LASTEXITCODE -ne 0) { throw "restic init failed (code $LASTEXITCODE)" }
}

$Script = Join-Path $PSScriptRoot 'pull-backup.ps1'
$Action = New-ScheduledTaskAction -Execute 'powershell.exe' `
    -Argument "-NoProfile -ExecutionPolicy Bypass -WindowStyle Hidden -File `"$Script`""
$Trigger = New-ScheduledTaskTrigger -Daily -At '10:00'
$Settings = New-ScheduledTaskSettingsSet -StartWhenAvailable -AllowStartIfOnBatteries `
    -DontStopIfGoingOnBatteries -ExecutionTimeLimit (New-TimeSpan -Minutes 30)
Register-ScheduledTask -TaskName 'Cardoscope backup' -Action $Action -Trigger $Trigger `
    -Settings $Settings -Force `
    -Description 'Copies the Cardoscope database backup from the server into a local restic archive (30 days).' |
    Out-Null

Write-Host "Scheduled task 'Cardoscope backup' ready: every day at 10:00."
Write-Host "Archive: $Repo"
