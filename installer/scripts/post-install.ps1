param(
    [Parameter(Mandatory = $true)][string]$InstallRoot,
    [switch]$InstallApacheService,
    [switch]$StartApacheNow
)

$configure = Join-Path $PSScriptRoot 'configure-xampp.ps1'
$params = @{ InstallRoot = $InstallRoot }
if ($InstallApacheService) { $params.InstallApacheService = $true }
if ($StartApacheNow) { $params.StartApacheNow = $true }
& $configure @params