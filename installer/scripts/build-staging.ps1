# Prepare installer\dist\win64 or win32 trees (XAMPP runtime + POS app + pos-install tools).
param(
    [Parameter(Mandatory = $true)]
    [ValidateSet('x64', 'x86')]
    [string]$Arch,

    [string]$AppRoot,
    [string]$XamppSource,
    [switch]$SkipComposer,
    [switch]$SkipNpmInterceptor,
    [switch]$FreshHtdocs
)

$ErrorActionPreference = 'Stop'

$InstallerDir = Split-Path -Parent $PSScriptRoot
if (-not $AppRoot) {
    $AppRoot = Split-Path -Parent $InstallerDir
}

$AppRoot = [System.IO.Path]::GetFullPath($AppRoot)
$archFolder = if ($Arch -eq 'x64') { 'win64' } else { 'win32' }
$runtimeDir = Join-Path $InstallerDir "runtime\$archFolder"
$distRoot = Join-Path $InstallerDir "dist\$archFolder"
$stagingXampp = Join-Path $distRoot 'xampp'
$posInstall = Join-Path $distRoot 'pos-install'

. (Join-Path $InstallerDir 'lib\PackageRules.ps1')
. (Join-Path $InstallerDir 'lib\PhpPosConfig.ps1')

function Resolve-XamppSourcePath {
    param([string]$Dir, [string]$Arch)

    $candidates = @(
        (Join-Path $Dir 'xampp'),
        $Dir
    )
    foreach ($c in $candidates) {
        if ((Test-Path -LiteralPath (Join-Path $c 'php\php.exe')) -and (Test-Path -LiteralPath (Join-Path $c 'apache\bin\httpd.exe'))) {
            return [System.IO.Path]::GetFullPath($c)
        }
    }
    throw @"
XAMPP runtime not found for $Arch.
Place an official XAMPP portable/extract under:
  $($runtimeDir)\xampp
or pass -XamppSource 'D:\path\to\xampp folder'
See installer\runtime\README.md
"@
}

if ($XamppSource) {
    $xamppSrc = Resolve-XamppSourcePath -Dir ([System.IO.Path]::GetFullPath($XamppSource)) -Arch $Arch
}
else {
    $xamppSrc = Resolve-XamppSourcePath -Dir $runtimeDir -Arch $Arch
}

Write-Host "== Easy Stock POS staging ($Arch) =="
Write-Host "App root:      $AppRoot"
Write-Host "XAMPP source:  $xamppSrc"
Write-Host "Dist folder:   $distRoot"

if (Test-Path -LiteralPath $distRoot) {
    Remove-Item -LiteralPath $distRoot -Recurse -Force
}
New-Item -ItemType Directory -Force -Path $stagingXampp, $posInstall | Out-Null

$xamppExcludeDirs = @(
    'apache\logs',
    'tmp',
    'htdocs',
    'htdocs - Copy',
    'FileZillaFTP',
    'MercuryMail',
    'webalizer',
    'anonymous',
    'mailoutput',
    'contrib\BabelSans'
)

function Test-SkipXamppRootItem {
    param([string]$Name)
    if ($xamppExcludeDirs -contains $Name) { return $true }
    # Never ship extra document roots (e.g. C:\xampp\htdocs - Copy backup folder).
    if ($Name -ilike 'htdocs*') { return $true }
    if ($Name -like '* - Copy') { return $true }
    return $false
}

Write-Host "Copying XAMPP runtime..."
Get-ChildItem -LiteralPath $xamppSrc -Force | ForEach-Object {
    $name = $_.Name
    if (Test-SkipXamppRootItem -Name $name) { return }

    $dest = Join-Path $stagingXampp $name
    if ($_.PSIsContainer) {
        Copy-Item -LiteralPath $_.FullName -Destination $dest -Recurse -Force
    }
    else {
        Copy-Item -LiteralPath $_.FullName -Destination $dest -Force
    }
}

foreach ($dir in @('apache\logs', 'tmp', 'mysql\data', 'htdocs')) {
    New-Item -ItemType Directory -Force -Path (Join-Path $stagingXampp $dir) | Out-Null
}

if ($FreshHtdocs) {
    $defaultIndex = Join-Path $stagingXampp 'htdocs\index.php'
    if (-not (Test-Path -LiteralPath $defaultIndex)) {
        Set-Content -LiteralPath $defaultIndex -Value "<?php header('Location: /');" -Encoding UTF8
    }
}

if (-not $SkipComposer) {
    $composerJson = Join-Path $AppRoot 'composer.json'
    $composerPhar = Join-Path $stagingXampp 'php\composer.phar'
    if ((Test-Path -LiteralPath $composerJson) -and (Test-Path -LiteralPath $composerPhar)) {
        Write-Host "Running composer install --no-dev..."
        $phpExe = Join-Path $stagingXampp 'php\php.exe'
        Push-Location $AppRoot
        try {
            & $phpExe $composerPhar install --no-dev --optimize-autoloader --no-interaction
        }
        finally {
            Pop-Location
        }
    }
}

if (-not $SkipNpmInterceptor) {
    $riDir = Join-Path $AppRoot 'receipt-interceptor'
    if (Test-Path -LiteralPath (Join-Path $riDir 'package.json')) {
        if (Get-Command npm -ErrorAction SilentlyContinue) {
            Write-Host "Installing receipt-interceptor production npm dependencies..."
            Push-Location $riDir
            try {
                if (Test-Path -LiteralPath 'node_modules') {
                    Remove-Item -LiteralPath 'node_modules' -Recurse -Force
                }
                & npm ci --omit=dev 2>$null
                if ($LASTEXITCODE -ne 0) {
                    & npm install --omit=dev
                }
            }
            finally {
                Pop-Location
            }
        }
        else {
            Write-Warning "npm not on PATH; skipping receipt-interceptor node_modules."
        }
    }
}

Write-Host "Copying POS application into htdocs..."
$htdocsDest = Join-Path $stagingXampp 'htdocs'
$copyResult = Copy-PosApplicationTree -SourceRoot $AppRoot -DestRoot $htdocsDest -IncludeVendor
Write-Host "App files copied: $($copyResult.FilesCopied) (skipped $($copyResult.FilesSkipped))"

$brandingIco = Join-Path $InstallerDir 'assets\easystock.ico'
$brandingPng = Join-Path $InstallerDir 'assets\easystock-512.png'
$faviconSrc = Join-Path $AppRoot 'favicon.ico'
$icon512Src = Join-Path $AppRoot 'icon512_rounded.png'
if (Test-Path -LiteralPath $faviconSrc) {
    Copy-Item -LiteralPath $faviconSrc -Destination $brandingIco -Force
    Write-Host "Branding: copied favicon.ico -> installer\assets\easystock.ico"
}
if (Test-Path -LiteralPath $icon512Src) {
    Copy-Item -LiteralPath $icon512Src -Destination $brandingPng -Force
}

Write-Host "Staging pos-install tools..."
$toolItems = @(
    @{ Src = Join-Path $InstallerDir 'lib'; Dest = Join-Path $posInstall 'lib' }
    @{ Src = Join-Path $InstallerDir 'scripts'; Dest = Join-Path $posInstall 'scripts' }
    @{ Src = Join-Path $InstallerDir 'assets'; Dest = Join-Path $posInstall 'assets' }
)
foreach ($item in $toolItems) {
    Copy-Item -LiteralPath $item.Src -Destination $item.Dest -Recurse -Force
}

$xamppSrc | Set-Content -LiteralPath (Join-Path $posInstall 'build-xampp-root.txt') -Encoding UTF8

Update-PosPhpIni -XamppRoot $stagingXampp
Write-Host "Applied PHP POS configuration to staged php.ini."

$versionJson = Get-Content -LiteralPath (Join-Path $InstallerDir 'version.json') -Raw | ConvertFrom-Json
Copy-Item -LiteralPath (Join-Path $InstallerDir 'version.json') -Destination (Join-Path $posInstall 'version.json') -Force

Write-Host ""
Write-Host "Staging complete: $distRoot"
Write-Host "Next: run build-installers.ps1 -Arch $Arch or compile Inno Setup .iss"