# Mirrors cityrova-backend to XAMPP (http://localhost/cityrova) and applies DB migrations.
# Usage: powershell -ExecutionPolicy Bypass -File .\deploy-xampp.ps1
$ErrorActionPreference = 'Stop'

$source = Join-Path $PSScriptRoot 'cityrova-backend'
$target = 'C:\xampp\htdocs\cityrova'
$php = 'C:\xampp\php\php.exe'

# Mirror code; storage/ (logs, cache, uploads, mail) is runtime data and is never overwritten.
robocopy $source $target /MIR /XD "$source\storage" "$source\tests" /XF '.DS_Store' /NFL /NDL /NJH /NJS /NP | Out-Null
if ($LASTEXITCODE -ge 8) { throw "robocopy failed with exit code $LASTEXITCODE" }

foreach ($dir in 'logs', 'cache', 'mail', 'uploads', 'uploads/incoming', 'exports', 'push') {
    New-Item -ItemType Directory -Force (Join-Path $target "storage\$dir") | Out-Null
}

& $php (Join-Path $target 'bin\migrate.php')
if ($LASTEXITCODE -ne 0) { throw 'Migrations failed' }

Write-Host "Deployed to $target -> http://localhost/cityrova"
