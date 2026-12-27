# Build staging folders and compile x64/x86 Inno Setup installers when ISCC is available.
param(
    [ValidateSet('x64', 'x86', 'both')]
    [string]$Arch = 'both',

    [string]$AppRoot,
    [string]$XamppSource64,
    [string]$XamppSource86,
    [switch]$UseLocalXampp,
    [switch]$SkipComposer,
    [switch]$SkipStaging,
    [switch]$SkipCompile
)

$ErrorActionPreference = 'Stop'
$InstallerDir = Split-Path -Parent $PSScriptRoot
$buildStaging = Join-Path $InstallerDir 'scripts\build-staging.ps1'

function Find-ISCC {
    $paths = @(
        "$env:ProgramFiles\Inno Setup 7\ISCC.exe",
        "${env:ProgramFiles(x86)}\Inno Setup 7\ISCC.exe",
        "${env:ProgramFiles(x86)}\Inno Setup 6\ISCC.exe",
        "$env:ProgramFiles\Inno Setup 6\ISCC.exe",
        "${env:ProgramFiles(x86)}\Inno Setup 5\ISCC.exe"
    )
    foreach ($p in $paths) {
        if (Test-Path -LiteralPath $p) { return $p }
    }
    return $null
}

function Invoke-Staging {
    param(
        [string]$A,
        [string]$XamppSrc
    )

    $args = @{
        Arch = if ($A -eq 'x64') { 'x64' } else { 'x86' }
    }
    if ($AppRoot) { $args.AppRoot = $AppRoot }
    if ($XamppSrc) { $args.XamppSource = $XamppSrc }
    if ($SkipComposer) { $args.SkipComposer = $true }

    & $buildStaging @args
}

$archList = if ($Arch -eq 'both') { @('x64', 'x86') } else { @($Arch) }

foreach ($a in $archList) {
    if ($SkipStaging) { continue }

    $src = $null
    if ($a -eq 'x64' -and $XamppSource64) { $src = $XamppSource64 }
    if ($a -eq 'x86' -and $XamppSource86) { $src = $XamppSource86 }
    if ($UseLocalXampp -and -not $src) {
        $local = 'C:\xampp'
        if (Test-Path -LiteralPath $local) {
            $src = $local
            if ($a -eq 'x86') {
                Write-Warning "Using C:\xampp for x86 build — ensure this PHP build is actually 32-bit."
            }
        }
    }

    Invoke-Staging -A $a -XamppSrc $src
}

if ($SkipCompile) {
    Write-Host "SkipCompile set; staging only."
    exit 0
}

$iscc = Find-ISCC
if (-not $iscc) {
    Write-Warning @"
Inno Setup compiler (ISCC.exe) not found.
Install Inno Setup 6 from https://jrsoftware.org/isinfo.php
Then run:
  `"${env:ProgramFiles(x86)}\Inno Setup 6\ISCC.exe`" `"$InstallerDir\pos-setup-x64.iss`"
  `"${env:ProgramFiles(x86)}\Inno Setup 6\ISCC.exe`" `"$InstallerDir\pos-setup-x86.iss`"
Staging output is ready under installer\dist\
"@
    exit 0
}

& (Join-Path $InstallerDir 'scripts\sync-inno-version.ps1') -InstallerDir $InstallerDir

$outDir = Join-Path $InstallerDir 'output'
New-Item -ItemType Directory -Force -Path $outDir | Out-Null

foreach ($a in $archList) {
    $iss = if ($a -eq 'x64') {
        Join-Path $InstallerDir 'pos-setup-x64.iss'
    }
    else {
        Join-Path $InstallerDir 'pos-setup-x86.iss'
    }
    Write-Host "Compiling $iss ..."
    & $iscc $iss
}

Write-Host "Installers written to: $outDir"