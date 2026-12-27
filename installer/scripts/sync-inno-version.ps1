param(
    [string]$InstallerDir = (Split-Path -Parent $PSScriptRoot)
)

$ErrorActionPreference = 'Stop'
$versionPath = Join-Path $InstallerDir 'version.json'
$data = Get-Content -LiteralPath $versionPath -Raw | ConvertFrom-Json

$out = @"
; Generated from version.json — run sync-inno-version.ps1 before compiling installers.
#define MyAppName "$($data.productName)"
#define MyAppVersion "$($data.version)"
#define MyAppPublisher "$($data.publisher)"
#define MyAppURL "http://localhost/"
#define MyAppSupportURL "http://localhost/"
#define DefaultDirName64 "$($data.defaultInstallDir64)"
#define DefaultDirName32 "$($data.defaultInstallDir32)"
"@

$dest = Join-Path $InstallerDir 'includes\version.iss'
Set-Content -LiteralPath $dest -Value ($out.TrimEnd() + "`r`n") -Encoding UTF8
Write-Host "Wrote $dest"