# Builds an update zip from the POS install root (parent of updater/).
# Includes ALL files by default (new .php / assets are picked up automatically).
# Only paths on the exclude lists below are left out.
# Output: updater\updates\pos-update-YYYYMMDD-HHMMSS.zip
#         (+ pos-update.zip copy for upload/apply)

$ErrorActionPreference = 'Stop'

$UpdaterDir = if ($PSScriptRoot) { $PSScriptRoot } else { (Get-Location).Path }
$Root = Split-Path -Parent $UpdaterDir

# Top-level folder names never packaged (site data, bulky deps, tooling).
$ExcludeFolders = @(
    '.git',
    '.cursor',
    '.update_tmp',
    'updates',
    'products',
    'uploads',
    'vendor',
    'Android',
    'backups',
    'bigfash',
    'database',
    'databse',
    'xampp',
    'src',
    'tools',
    'node_modules'
)

# Exact root file names never packaged (local DBs, secrets).
$ExcludeRootFiles = @(
    'pos.db',
    'active.db',
    'user.db',
    'info.db',
    '.env'
)

# Relative path prefixes never packaged (any depth).
$ExcludePathPrefixes = @(
    'receipt-interceptor/node_modules/',
    'fpdf/doc/',
    'fpdf/tutorial/',
    'updater/updates/',
    'updater/.update_tmp/',
    'updater/app_updater_settings.json'
)

# Filename patterns never packaged (anywhere).
$ExcludeNamePatterns = @(
    '*.db',
    '*.db-wal',
    '*.db-shm',
    '*.rar',
    '*.zip',
    '*.log',
    'debug-*.log',
    'Thumbs.db',
    'desktop.ini',
    '.DS_Store'
)

function Get-RelativePath {
    param([string]$FullPath, [string]$BasePath)
    $base = [System.IO.Path]::GetFullPath($BasePath)
    if (-not $base.EndsWith([System.IO.Path]::DirectorySeparatorChar)) {
        $base += [System.IO.Path]::DirectorySeparatorChar
    }
    $full = [System.IO.Path]::GetFullPath($FullPath)
    if (-not $full.StartsWith($base, [StringComparison]::OrdinalIgnoreCase)) {
        return $null
    }
    return $full.Substring($base.Length).Replace('\', '/')
}

function Test-ZipExcludeRelativePath {
    param([string]$Relative)
    $norm = ($Relative -replace '\\', '/').TrimStart('/')
    if ($norm -eq '' -or $norm -eq '.') { return $true }

    $parts = $norm -split '/'
    $top = $parts[0]
    $leaf = $parts[-1]

    foreach ($dir in $ExcludeFolders) {
        if ($top -ieq $dir) { return $true }
        if ($norm -match "(^|/)$([regex]::Escape($dir))(/|$)") { return $true }
    }

    if ($parts.Count -eq 1) {
        foreach ($name in $ExcludeRootFiles) {
            if ($leaf -ieq $name) { return $true }
        }
    }

    foreach ($prefix in $ExcludePathPrefixes) {
        $p = $prefix.TrimEnd('/').Replace('\', '/')
        if ($norm -ieq $p -or $norm.StartsWith($p + '/', [StringComparison]::OrdinalIgnoreCase)) {
            return $true
        }
    }

    if ($norm -match '(^|/)\.git(/|$)') { return $true }
    if ($norm -match '(^|/)node_modules(/|$)') { return $true }
    if ($norm -match '(^|/)\.update_tmp(/|$)') { return $true }

    foreach ($pat in $ExcludeNamePatterns) {
        if ($leaf -like $pat) { return $true }
    }

    return $false
}

Add-Type -AssemblyName System.IO.Compression
Add-Type -AssemblyName System.IO.Compression.FileSystem

$updatesDir = Join-Path $UpdaterDir 'updates'
New-Item -ItemType Directory -Force -Path $updatesDir | Out-Null

$stamp = Get-Date -Format 'yyyyMMdd-HHmmss'
$zipStamped = Join-Path $updatesDir ("pos-update-$stamp.zip")
$zipLatest = Join-Path $updatesDir 'pos-update.zip'

if (Test-Path -LiteralPath $zipStamped) {
    Remove-Item -LiteralPath $zipStamped -Force
}
if (Test-Path -LiteralPath $zipLatest) {
    Remove-Item -LiteralPath $zipLatest -Force
}

$zip = [System.IO.Compression.ZipFile]::Open($zipStamped, [System.IO.Compression.ZipArchiveMode]::Create)

$added = 0
$skipped = 0
$seenEntries = @{}

try {
    Get-ChildItem -LiteralPath $Root -Recurse -File -Force | ForEach-Object {
        $rel = Get-RelativePath -FullPath $_.FullName -BasePath $Root
        if (-not $rel) { return }

        if (Test-ZipExcludeRelativePath -Relative $rel) {
            $script:skipped++
            return
        }

        if ($seenEntries.ContainsKey($rel)) { return }
        $seenEntries[$rel] = $true

        try {
            [void][System.IO.Compression.ZipFileExtensions]::CreateEntryFromFile(
                $zip,
                $_.FullName,
                $rel,
                [System.IO.Compression.CompressionLevel]::Optimal
            )
            $script:added++
        }
        catch {
            Write-Warning ("Skipped locked/unreadable file: {0} ({1})" -f $rel, $_.Exception.Message)
            $script:skipped++
        }
    }
}
finally {
    $zip.Dispose()
}

Copy-Item -LiteralPath $zipStamped -Destination $zipLatest -Force

Write-Host ''
Write-Host "Update zip created (exclude-list mode - new files included automatically):"
Write-Host "  $zipStamped"
Write-Host "  $zipLatest  (latest alias for upload)"
Write-Host "Install root scanned: $Root"
Write-Host "Files added: $added"
Write-Host "Files skipped (exclude list): $skipped"
Write-Host ''
Write-Host 'To keep something out of future packages, edit exclude lists in updater/build_update_zip.ps1.'
