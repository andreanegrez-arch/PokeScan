# Keeps a copy of the Cardoscope database on this PC, outside the server.
# Run every day by the Windows scheduled task "Cardoscope backup"
# (install-backup-task.ps1).
#
# 1. Asks the server whether tonight's backup was made and read back; if not,
#    nothing is downloaded (the log says why).
# 2. If its content is the same as the last copy kept here, it stops: no
#    useless copies.
# 3. Downloads it as SQL and checks it against the server's fingerprint.
# 4. Stores it in a restic archive: what repeats from day to day is stored
#    once, the rest compressed (zstd, maximum), all of it encrypted. 30 days kept.
#
# The key it uses can only ask for these two things (deploy/send-latest-backup.sh).
# The folder is outside OneDrive on purpose: the users' data stays on this PC.

$ErrorActionPreference = 'Stop'

$Server   = 'root@77.216.186.154'
$Key      = Join-Path $env:USERPROFILE '.ssh\cardoscope_backup'
$Dir      = Join-Path $env:USERPROFILE 'Cardoscope-backup'
$KeepDays = 30

$Log      = Join-Path $Dir 'backup.log'
$LastHash = Join-Path $Dir 'last-backup.sha256'
$Part     = Join-Path $env:TEMP 'cardoscope-backup.sql.part'
$env:RESTIC_REPOSITORY    = Join-Path $Dir 'restic'
$env:RESTIC_PASSWORD_FILE = Join-Path $Dir 'restic-password.txt'
$env:RESTIC_COMPRESSION   = 'max'

function Write-Log([string] $Text) {
    '{0:yyyy-MM-dd HH:mm:ss} {1}' -f (Get-Date), $Text | Add-Content -Path $Log
}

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

$SshOptions = "-i `"$Key`" -o BatchMode=yes -o ConnectTimeout=30"

try {
    New-Item -ItemType Directory -Force -Path $Dir | Out-Null
    $Restic = Find-Restic

    # 1. Tonight's backup: "OK <dump> <sha256> <bytes>" or "MISSING ...".
    $status = cmd /c "ssh $SshOptions $Server status"
    $status = "$status".Trim()
    $fields = $status -split ' '
    if ($LASTEXITCODE -ne 0 -or $fields[0] -ne 'OK' -or $fields.Count -lt 3) {
        Write-Log "SKIPPED server backup not ready: $status"
        exit 1
    }
    $name = $fields[1]
    $hash = $fields[2].ToUpper()

    # 2. Same content as the last copy: nothing to do.
    if ((Test-Path $LastHash) -and ((Get-Content $LastHash -Raw).Trim() -eq $hash)) {
        Write-Log "SKIPPED $name has the same data as the last copy"
        exit 0
    }

    # 3. Download (ssh -C compresses on the way) and check. cmd's ">" keeps the
    #    bytes as they arrive; PowerShell's would turn them into UTF-16 text.
    cmd /c "ssh -C $SshOptions $Server get > `"$Part`""
    if ($LASTEXITCODE -ne 0) { throw "download failed (ssh code $LASTEXITCODE)" }
    $got = (Get-FileHash -Algorithm SHA256 -Path $Part).Hash
    if ($got -ne $hash) { throw "download incomplete: its fingerprint is not the server's" }

    # 4. Into the archive, then only the last 30 days are kept.
    cmd /c "`"$Restic`" backup --stdin --stdin-filename pokescan.sql --host cardoscope --tag $name --quiet < `"$Part`""
    if ($LASTEXITCODE -ne 0) { throw "restic backup failed (code $LASTEXITCODE)" }
    & $Restic forget --host cardoscope --keep-within "${KeepDays}d" --prune --quiet
    if ($LASTEXITCODE -ne 0) { throw "restic forget failed (code $LASTEXITCODE)" }

    Set-Content -Path $LastHash -Value $hash
    $sql  = (Get-Item $Part).Length
    $repo = (Get-ChildItem -Path $env:RESTIC_REPOSITORY -Recurse -File | Measure-Object -Property Length -Sum).Sum
    Write-Log ('OK {0} saved ({1:N1} MB of SQL; archive with all the days kept: {2:N1} MB)' -f $name, ($sql / 1MB), ($repo / 1MB))
} catch {
    Write-Log "ERROR $($_.Exception.Message)"
    exit 1
} finally {
    if (Test-Path $Part) { Remove-Item -Force $Part }
}
