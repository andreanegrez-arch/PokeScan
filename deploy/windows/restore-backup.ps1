# Takes a copy of the database out of the PC's restic archive, as SQL, and
# lists the days available. Without an argument: the most recent copy.
#   powershell -ExecutionPolicy Bypass -File deploy\windows\restore-backup.ps1
#   powershell -ExecutionPolicy Bypass -File deploy\windows\restore-backup.ps1 -Day 2026-12-04
# Then, to put it back on the server, see deploy/README.md ("Copia dei backup sul PC").

param([string] $Day)

$ErrorActionPreference = 'Stop'

$Dir = Join-Path $env:USERPROFILE 'Cardoscope-backup'
$env:RESTIC_REPOSITORY    = Join-Path $Dir 'restic'
$env:RESTIC_PASSWORD_FILE = Join-Path $Dir 'restic-password.txt'

$restic = Get-Command restic -ErrorAction SilentlyContinue
$Restic = if ($restic) { $restic.Source } else { Join-Path $env:LOCALAPPDATA 'Microsoft\WinGet\Links\restic.exe' }

Write-Host 'Days in the archive:'
& $Restic snapshots --host cardoscope --compact

$snapshot = 'latest'
if ($Day) {
    $list = & $Restic snapshots --host cardoscope --tag "pokescan-$Day.dump" --json | ConvertFrom-Json
    if (-not $list) { throw "No copy of $Day in the archive" }
    $snapshot = $list[-1].short_id
}

$Out = Join-Path $env:USERPROFILE ('pokescan-{0}.sql' -f $(if ($Day) { $Day } else { 'latest' }))
# cmd's ">" keeps the bytes as they are.
cmd /c "`"$Restic`" dump $snapshot pokescan.sql > `"$Out`""
if ($LASTEXITCODE -ne 0) { throw "restic dump failed (code $LASTEXITCODE)" }
Write-Host "Copy taken out: $Out"
