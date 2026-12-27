function ConvertTo-XamppForwardPath {
    param([string]$Path)
    if (-not $Path) { return $Path }
    $full = [System.IO.Path]::GetFullPath($Path)
    return ($full -replace '\\', '/')
}

function Get-XamppPathReplacementPairs {
    param(
        [Parameter(Mandatory = $true)][string]$OldRoot,
        [Parameter(Mandatory = $true)][string]$NewRoot
    )

    $oldFull = [System.IO.Path]::GetFullPath($OldRoot).TrimEnd('\')
    $newFull = [System.IO.Path]::GetFullPath($NewRoot).TrimEnd('\')

    $pairs = @(
        @{ Old = $oldFull; New = $newFull }
        @{ Old = ($oldFull -replace '\\', '/'); New = (ConvertTo-XamppForwardPath $newFull) }
        @{ Old = 'C:\xampp'; New = $newFull }
        @{ Old = 'C:/xampp'; New = (ConvertTo-XamppForwardPath $newFull) }
    )

    $seen = @{}
    $unique = @()
    foreach ($p in $pairs) {
        $key = $p.Old.ToLowerInvariant()
        if ($key -and -not $seen.ContainsKey($key)) {
            $seen[$key] = $true
            $unique += $p
        }
    }
    return $unique
}

function Update-XamppConfigurationPaths {
    param(
        [Parameter(Mandatory = $true)][string]$XamppRoot,
        [Parameter(Mandatory = $true)][string]$OldRoot,
        [switch]$WhatIf
    )

    $pairs = Get-XamppPathReplacementPairs -OldRoot $OldRoot -NewRoot $XamppRoot
    $configRoots = @(
        (Join-Path $XamppRoot 'apache\conf')
        (Join-Path $XamppRoot 'php')
        (Join-Path $XamppRoot 'mysql')
        (Join-Path $XamppRoot 'perl')
        (Join-Path $XamppRoot 'properties')
        (Join-Path $XamppRoot 'install')
    )

    $extensions = @('.ini', '.conf', '.bat', '.cmd', '.txt', '.sys', '.awk', '.properties')
    $filesTouched = 0

    foreach ($root in $configRoots) {
        if (-not (Test-Path -LiteralPath $root)) { continue }

        Get-ChildItem -LiteralPath $root -Recurse -File -Force | Where-Object {
            $extensions -contains $_.Extension.ToLowerInvariant()
        } | ForEach-Object {
            $original = Get-Content -LiteralPath $_.FullName -Raw -ErrorAction SilentlyContinue
            if (-not $original) { return }

            $updated = $original
            foreach ($pair in $pairs) {
                if ($pair.Old -and ($updated -like "*$($pair.Old)*")) {
                    $updated = $updated.Replace($pair.Old, $pair.New)
                }
            }

            if ($updated -ne $original) {
                $filesTouched++
                if (-not $WhatIf) {
                    Set-Content -LiteralPath $_.FullName -Value $updated -Encoding UTF8 -NoNewline
                }
            }
        }
    }

    return $filesTouched
}