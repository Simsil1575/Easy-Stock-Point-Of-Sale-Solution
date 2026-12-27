# Shared include/exclude rules for full installer staging and updater zips.
$script:PosPackageExcludeFolders = @(
    '.git',
    '.cursor',
    '.update_tmp',
    'updates',
    'products',
    'uploads',
    'Android',
    'backups',
    'bigfash',
    'database',
    'databse',
    'xampp',
    'src',
    'tools',
    'installer',
    'node_modules'
)

$script:PosPackageExcludeRootFiles = @(
    'pos.db',
    'active.db',
    'user.db',
    'info.db',
    '.env'
)

$script:PosPackageExcludePathPrefixes = @(
    'htdocs - Copy/',
    'receipt-interceptor/node_modules/',
    'fpdf/doc/',
    'fpdf/tutorial/',
    'updater/updates/',
    'updater/.update_tmp/',
    'updater/app_updater_settings.json'
)

$script:PosPackageExcludeNamePatterns = @(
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

# Full installer ships Composer vendor; updater zip builder omits vendor by default.
$script:PosPackageIncludeVendor = $true

function Get-PosRelativePath {
    param(
        [string]$FullPath,
        [string]$BasePath
    )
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

function Test-PosPackageExcludeRelativePath {
    param([string]$Relative)

    $excludeFolders = $script:PosPackageExcludeFolders
    if (-not $script:PosPackageIncludeVendor) {
        $excludeFolders = $excludeFolders + @('vendor')
    }

    $norm = ($Relative -replace '\\', '/').TrimStart('/')
    if ($norm -eq '' -or $norm -eq '.') { return $true }

    $parts = $norm -split '/'
    $top = $parts[0]
    $leaf = $parts[-1]

    foreach ($dir in $excludeFolders) {
        if ($top -ieq $dir) { return $true }
        if ($norm -match "(^|/)$([regex]::Escape($dir))(/|$)") { return $true }
    }

    if ($parts.Count -eq 1) {
        foreach ($name in $script:PosPackageExcludeRootFiles) {
            if ($leaf -ieq $name) { return $true }
        }
    }

    foreach ($prefix in $script:PosPackageExcludePathPrefixes) {
        $p = $prefix.TrimEnd('/').Replace('\', '/')
        if ($norm -ieq $p -or $norm.StartsWith($p + '/', [StringComparison]::OrdinalIgnoreCase)) {
            return $true
        }
    }

    if ($norm -match '(^|/)\.git(/|$)') { return $true }
    if ($norm -match '(^|/)node_modules(/|$)') { return $true }
    if ($norm -match '(^|/)\.update_tmp(/|$)') { return $true }

    foreach ($pat in $script:PosPackageExcludeNamePatterns) {
        if ($leaf -like $pat) { return $true }
    }

    return $false
}

function Copy-PosApplicationTree {
    param(
        [Parameter(Mandatory = $true)][string]$SourceRoot,
        [Parameter(Mandatory = $true)][string]$DestRoot,
        [switch]$IncludeVendor
    )

    $prev = $script:PosPackageIncludeVendor
  if ($PSBoundParameters.ContainsKey('IncludeVendor')) {
        $script:PosPackageIncludeVendor = [bool]$IncludeVendor
    }

    try {
        if (-not (Test-Path -LiteralPath $SourceRoot)) {
            throw "Application root not found: $SourceRoot"
        }
        New-Item -ItemType Directory -Force -Path $DestRoot | Out-Null

        $script:PosCopyAdded = 0
        $script:PosCopySkipped = 0

        Get-ChildItem -LiteralPath $SourceRoot -Recurse -File -Force | ForEach-Object {
            $rel = Get-PosRelativePath -FullPath $_.FullName -BasePath $SourceRoot
            if (-not $rel) { return }

            if (Test-PosPackageExcludeRelativePath -Relative $rel) {
                $script:PosCopySkipped++
                return
            }

            $destFile = Join-Path $DestRoot ($rel -replace '/', [System.IO.Path]::DirectorySeparatorChar)
            $destDir = Split-Path -Parent $destFile
            if (-not (Test-Path -LiteralPath $destDir)) {
                New-Item -ItemType Directory -Force -Path $destDir | Out-Null
            }
            Copy-Item -LiteralPath $_.FullName -Destination $destFile -Force
            $script:PosCopyAdded++
        }

        [pscustomobject]@{
            FilesCopied = $script:PosCopyAdded
            FilesSkipped = $script:PosCopySkipped
            DestRoot     = $DestRoot
        }
    }
    finally {
        $script:PosPackageIncludeVendor = $prev
    }
}