# The module supplies $root and $requirements before executing this script.
$ErrorActionPreference = 'Stop'
$ProgressPreference = 'SilentlyContinue'
$root = [IO.Path]::GetFullPath($root)
$destination = Join-Path $root 'runtime'
$status = Join-Path $root 'setup.json'
$staging = Join-Path $root ('setup-' + [guid]::NewGuid().ToString('N'))
$working = Join-Path $staging 'runtime'
$lock = $null
try {
    $lock = [IO.File]::Open((Join-Path $root 'setup.lock'), 'OpenOrCreate', 'ReadWrite', 'None')
} catch [IO.IOException] {
    # A previous attempt is still running.
    exit 0
}

$step = 'Download der Python-Laufzeit'
try {
    if (Test-Path -LiteralPath (Join-Path $destination 'ready')) { exit 0 }
    New-Item -ItemType Directory -Path $staging | Out-Null
    $archive = Join-Path $staging 'python.zip'
    $url = 'https://www.python.org/ftp/python/3.13.17/python-3.13.17-amd64.zip'
    $hash = 'b26ca4b4ee51e157836049934d2b8eabd55939be296f3130254251b6df96ec2f'
    Invoke-WebRequest -Uri $url -UseBasicParsing -TimeoutSec 60 -OutFile $archive
    if ((Get-FileHash -LiteralPath $archive -Algorithm SHA256).Hash -ne $hash) { throw 'Python-Pruefsumme stimmt nicht.' }
    $step = 'Entpacken der Python-Laufzeit'
    Expand-Archive -LiteralPath $archive -DestinationPath $working
    $pythonExe = Join-Path $working 'python.exe'
    $step = 'Installation der AirPlay-Pakete'
    $env:PIP_CONFIG_FILE = 'NUL'
    & $pythonExe -I -m pip --isolated --disable-pip-version-check install --quiet --no-input --no-cache-dir --no-warn-script-location `
        --no-index --no-deps --timeout 20 --retries 1 --only-binary=:all: --require-hashes -r $requirements
    if ($LASTEXITCODE -ne 0) { throw 'pip hat die Einrichtung abgebrochen.' }
    $step = 'Pruefung der AirPlay-Pakete'
    & $pythonExe -I -m pip --isolated --disable-pip-version-check check
    if ($LASTEXITCODE -ne 0) { throw 'Abhaengigkeiten sind unvollstaendig.' }
    & $pythonExe -I -c 'import pyatv, aiohttp; from PIL import Image; from srptools import SRPContext; SRPContext(chr(97), chr(98))'
    if ($LASTEXITCODE -ne 0) { throw 'Die installierten Pakete lassen sich nicht laden.' }
    [IO.File]::WriteAllText((Join-Path $working 'ready'), '1')
    $step = 'Speichern der Laufzeit'
    if ((Get-Item -LiteralPath $working).Parent.FullName -ne $staging -or (Split-Path -Parent $destination) -ne $root) {
        throw 'Ungueltiges Verzeichnis fuer AirPlay.'
    }
    [IO.Directory]::Move($working, $destination)
} catch {
    $message = "${step}: $($_.Exception.Message)"
    $failed = $status + '.tmp'
    [IO.File]::WriteAllText($failed, (@{error = $message} | ConvertTo-Json -Compress))
    [IO.File]::Replace($failed, $status, [NullString]::Value)
    exit 1
} finally {
    if ((Test-Path -LiteralPath $staging) -and (Get-Item -LiteralPath $staging).Parent.FullName -eq $root) {
        Remove-Item -LiteralPath $staging -Recurse -Force -ErrorAction SilentlyContinue
    }
    $lock.Dispose()
}
