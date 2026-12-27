# Post-install: rewrite XAMPP paths for the chosen directory and apply POS php.ini settings.
param(
    [Parameter(Mandatory = $true)][string]$InstallRoot,
    [string]$OldXamppRoot,
    [switch]$InstallApacheService,
    [switch]$StartApacheNow
)

$ErrorActionPreference = 'Stop'
$InstallRoot = [System.IO.Path]::GetFullPath($InstallRoot)
$XamppRoot = Join-Path $InstallRoot 'xampp'
$MetaFile = Join-Path $InstallRoot 'pos-install\build-xampp-root.txt'

if (-not (Test-Path -LiteralPath $XamppRoot)) {
    throw "XAMPP folder not found: $XamppRoot"
}

$installerLib = Join-Path $InstallRoot 'pos-install\lib'
. (Join-Path $installerLib 'XamppPathConfig.ps1')
. (Join-Path $installerLib 'PhpPosConfig.ps1')

if (-not $OldXamppRoot -and (Test-Path -LiteralPath $MetaFile)) {
    $OldXamppRoot = (Get-Content -LiteralPath $MetaFile -Raw).Trim()
}
if (-not $OldXamppRoot) {
    $OldXamppRoot = 'C:\xampp'
}

Write-Host "Configuring XAMPP at: $XamppRoot"
Write-Host "Replacing paths from: $OldXamppRoot"

$touched = Update-XamppConfigurationPaths -XamppRoot $XamppRoot -OldRoot $OldXamppRoot
Write-Host "Updated $touched configuration file(s)."

Update-PosPhpIni -XamppRoot $XamppRoot
Write-Host "PHP extensions and POS overrides applied."

$phpExe = Join-Path $XamppRoot 'php\php.exe'
if (Test-Path -LiteralPath $phpExe) {
    $extCheck = & $phpExe -r "echo extension_loaded('pdo_sqlite') && extension_loaded('gd') && extension_loaded('mbstring') ? 'ok' : 'fail';"
    if ($extCheck -ne 'ok') {
        Write-Warning "PHP extension self-check failed. Open pos-install\verify-php.ps1 for details."
    }
    else {
        Write-Host "PHP extension self-check: OK"
    }
}

if ($InstallApacheService) {
    $svcBat = Join-Path $XamppRoot 'apache\apache_installservice.bat'
    if (Test-Path -LiteralPath $svcBat) {
        Write-Host "Installing Apache as a Windows service..."
        Push-Location $XamppRoot
        try {
            & cmd.exe /c "`"$svcBat`""
        }
        finally {
            Pop-Location
        }
    }
}

if ($StartApacheNow) {
    $apacheStart = Join-Path $XamppRoot 'apache_start.bat'
    if (Test-Path -LiteralPath $apacheStart) {
        Write-Host "Starting Apache..."
        Start-Process -FilePath $apacheStart -WorkingDirectory $XamppRoot -WindowStyle Minimized
    }
}

Write-Host "XAMPP configuration finished."