param([string]$InstallRoot = (Split-Path -Parent $PSScriptRoot | Split-Path -Parent))

$ErrorActionPreference = 'Stop'
$XamppRoot = Join-Path ([System.IO.Path]::GetFullPath($InstallRoot)) 'xampp'
$phpExe = Join-Path $XamppRoot 'php\php.exe'

if (-not (Test-Path -LiteralPath $phpExe)) {
    throw "php.exe not found: $phpExe"
}

. (Join-Path (Join-Path $InstallRoot 'pos-install\lib') 'PhpPosConfig.ps1')
$required = Get-PosRequiredPhpExtensions

Write-Host "PHP version:"
& $phpExe -v
Write-Host ''

$script = @'
$required = @EXTENSIONS@;
$missing = @();
foreach ($e in $required) {
    if ($e -eq 'openssl') {
        if (-not (extension_loaded('openssl'))) { $missing += $e }
        continue
    }
    if (-not extension_loaded($e)) { $missing += $e }
}
if ($missing.Count -eq 0) { echo "ALL_OK"; exit 0 }
echo "MISSING: " . implode(', ', $missing);
exit 1
'@
$phpList = ($required | ForEach-Object { "'$_'" }) -join ','
$script = $script.Replace('@EXTENSIONS@', "@($phpList)")

$result = & $phpExe -r $script
Write-Host $result
if ($result -ne 'ALL_OK') { exit 1 }