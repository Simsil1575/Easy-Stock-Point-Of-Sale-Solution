# PHP settings and extensions required by Easy Stock POS (matches production XAMPP tuning).

function Get-PosRequiredPhpExtensions {
    return @(
        'bz2',
        'curl',
        'ftp',
        'fileinfo',
        'gd',
        'gettext',
        'intl',
        'mbstring',
        'exif',
        'mysqli',
        'pdo_mysql',
        'pdo_sqlite',
        'sqlite3',
        'zip',
        'openssl'
    )
}

function Get-PosPhpIniOverrides {
    param([string]$XamppRoot)

    $tmp = Join-Path $XamppRoot 'tmp'
    $phpLogs = Join-Path $XamppRoot 'php\logs'
    $caBundle = Join-Path $XamppRoot 'apache\bin\curl-ca-bundle.crt'
    $extDir = Join-Path $XamppRoot 'php\ext'

    $lines = @(
        ''
        '; --- Easy Stock POS installer overrides (do not remove marker) ---'
        'display_errors=Off'
        'display_startup_errors=Off'
        'log_errors=On'
        'error_reporting=E_ALL & ~E_DEPRECATED & ~E_STRICT'
        'max_execution_time=120'
        'memory_limit=512M'
        'post_max_size=40M'
        'upload_max_filesize=40M'
        "upload_tmp_dir=`"$tmp`""
        'date.timezone=Africa/Harare'
        "extension_dir=`"$extDir`""
        "session.save_path=`"$tmp`""
        "error_log=`"$phpLogs\php_error_log`""
        "curl.cainfo=`"$caBundle`""
        "openssl.cafile=`"$caBundle`""
        '; POS required extensions'
    )

    foreach ($ext in (Get-PosRequiredPhpExtensions)) {
        $lines += "extension=$ext"
    }

    return $lines -join "`r`n"
}

function Enable-PosPhpExtensionsInIni {
    param(
        [Parameter(Mandatory = $true)][string]$PhpIniPath
    )

    if (-not (Test-Path -LiteralPath $PhpIniPath)) {
        throw "php.ini not found: $PhpIniPath"
    }

    $content = Get-Content -LiteralPath $PhpIniPath -Raw
    $required = Get-PosRequiredPhpExtensions

    foreach ($ext in $required) {
        $escaped = [regex]::Escape($ext)
        $dllForm = "php_$ext.dll"

        # extension=extname
        $content = [regex]::Replace(
            $content,
            "(?m)^\s*;\s*extension\s*=\s*$escaped\s*$",
            "extension=$ext"
        )
        if ($content -notmatch "(?m)^\s*extension\s*=\s*$escaped\s*$") {
            $content = $content.TrimEnd() + "`r`nextension=$ext`r`n"
        }

        # extension=php_ext.dll (legacy XAMPP lines)
        $content = [regex]::Replace(
            $content,
            "(?m)^\s*;\s*extension\s*=\s*$([regex]::Escape($dllForm))\s*$",
            "extension=$dllForm"
        )
    }

    Set-Content -LiteralPath $PhpIniPath -Value $content -Encoding UTF8
}

function Update-PosPhpIni {
    param(
        [Parameter(Mandatory = $true)][string]$XamppRoot
    )

    $phpIni = Join-Path $XamppRoot 'php\php.ini'
    Enable-PosPhpExtensionsInIni -PhpIniPath $phpIni

    $content = Get-Content -LiteralPath $phpIni -Raw
    $newBlock = Get-PosPhpIniOverrides -XamppRoot $XamppRoot
    if ($content -match '(?s)\r?\n; --- Easy Stock POS installer overrides.*$') {
        $content = [regex]::Replace(
            $content,
            '(?s)\r?\n; --- Easy Stock POS installer overrides.*$',
            "`r`n$newBlock"
        )
    }
    else {
        $content = $content.TrimEnd() + "`r`n$newBlock`r`n"
    }
    Set-Content -LiteralPath $phpIni -Value $content -Encoding UTF8

    $logsDir = Join-Path $XamppRoot 'php\logs'
    New-Item -ItemType Directory -Force -Path $logsDir | Out-Null
    New-Item -ItemType Directory -Force -Path (Join-Path $XamppRoot 'tmp') | Out-Null
}