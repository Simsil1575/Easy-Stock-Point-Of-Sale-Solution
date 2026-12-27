# Compile 64-bit setup after staging (installer\dist\win64 exists).
$ErrorActionPreference = 'Stop'
$root = $PSScriptRoot
$iscc = @(
    "$env:ProgramFiles\Inno Setup 7\ISCC.exe",
    "${env:ProgramFiles(x86)}\Inno Setup 6\ISCC.exe"
) | Where-Object { Test-Path $_ } | Select-Object -First 1

if (-not $iscc) { throw 'Install Inno Setup 6 or 7 first.' }
if (-not (Test-Path "$root\dist\win64\xampp\htdocs\index.php")) {
    throw "Missing staging. Run: scripts\build-staging.ps1 -Arch x64 -XamppSource C:\xampp"
}

& "$root\scripts\sync-inno-version.ps1"
if (-not (Test-Path "$root\assets\easystock.ico")) {
    $fav = Resolve-Path "$root\..\favicon.ico" -ErrorAction SilentlyContinue
    if ($fav) { Copy-Item -LiteralPath $fav.Path -Destination "$root\assets\easystock.ico" -Force }
}
& $iscc "$root\pos-setup-x64.iss"
Write-Host "Output: $root\output\EasyStockPOS-Setup-x64-*.exe"