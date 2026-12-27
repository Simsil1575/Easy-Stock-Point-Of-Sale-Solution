# Downloads official ApacheFriends XAMPP Windows zip into installer\runtime\win64 (manual URL update if links change).
param(
    [ValidateSet('x64', 'x86')]
    [string]$Arch = 'x64',

    [string]$Url,
    [string]$DestZip
)

$ErrorActionPreference = 'Stop'
$InstallerDir = Split-Path -Parent $PSScriptRoot
$archFolder = if ($Arch -eq 'x64') { 'win64' } else { 'win32' }
$runtimeDir = Join-Path $InstallerDir "runtime\$archFolder"
New-Item -ItemType Directory -Force -Path $runtimeDir | Out-Null

if (-not $Url) {
    if ($Arch -eq 'x64') {
        # Official XAMPP 8.2.12 VS16 x64 portable zip (update when you standardize on a new version).
        $Url = 'https://sourceforge.net/projects/xampp/files/XAMPP%20Windows/8.2.12/xampp-portable-windows-x64-8.2.12-0-VS16.zip/download'
    }
    else {
        Write-Warning @"
32-bit official XAMPP 8.2+ is often unavailable. For x86 builds, extract XAMPP-Lite / legacy 32-bit XAMPP manually to:
  $runtimeDir\xampp
Then re-run build-staging.ps1 -Arch x86
"@
        exit 1
    }
}

if (-not $DestZip) {
    $DestZip = Join-Path $runtimeDir 'xampp-download.zip'
}

Write-Host "Downloading $Url"
Write-Host "  -> $DestZip"
Invoke-WebRequest -Uri $Url -OutFile $DestZip -UseBasicParsing

$extractRoot = Join-Path $runtimeDir 'xampp'
if (Test-Path -LiteralPath $extractRoot) {
    Remove-Item -LiteralPath $extractRoot -Recurse -Force
}

Write-Host "Extracting..."
Expand-Archive -LiteralPath $DestZip -DestinationPath $runtimeDir -Force

# Portable zips usually contain a single top-level xampp folder.
$inner = Join-Path $runtimeDir 'xampp'
if (-not ((Test-Path -LiteralPath (Join-Path $inner 'php\php.exe')))) {
    Get-ChildItem -LiteralPath $runtimeDir -Directory | ForEach-Object {
        if (Test-Path -LiteralPath (Join-Path $_.FullName 'php\php.exe')) {
            if ($_.FullName -ne $inner) {
                if (Test-Path -LiteralPath $inner) { Remove-Item -LiteralPath $inner -Recurse -Force }
                Move-Item -LiteralPath $_.FullName -Destination $inner
            }
        }
    }
}

Write-Host "Runtime ready: $inner"