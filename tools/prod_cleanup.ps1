#Requires -Version 5.1
<#
.SYNOPSIS
    Removes dev, debug, duplicate, and optional legacy files from Easy Stock POS (htdocs).

.DESCRIPTION
    Default is DRY-RUN only (lists what would be removed). Pass -Execute to delete.
    Always back up pos.db / user.db / info.db / active.db before running with -Execute.

.PARAMETER Root
    Web root (default: parent of this script's folder = htdocs).

.PARAMETER Execute
    Actually delete files and folders. Without this flag, nothing is removed.

.PARAMETER Tier
    Quick  — copies, debug logs/tests, duplicate DB folders, escpos dev tree, empty stubs
    Standard — Quick + one-off scripts, dev tooling on web root, fpdf samples, test folder
    Aggressive — Standard + legacy pages, dead endpoints, APKs/DB copies/archives (review list first)

.PARAMETER ArchiveRemoved
    When -Execute is set, zip removed items to backups/prod_cleanup_<timestamp>.zip first.

.EXAMPLE
    .\prod_cleanup.ps1
    Dry-run Standard tier.

.EXAMPLE
    .\prod_cleanup.ps1 -Tier Quick -Execute
    Remove safest clutter only.

.EXAMPLE
    .\prod_cleanup.ps1 -Tier Aggressive -Execute -ArchiveRemoved
#>

[CmdletBinding(SupportsShouldProcess = $true)]
param(
    [string] $Root = (Split-Path -Parent $PSScriptRoot),
    [switch] $Execute,
    [ValidateSet('Quick', 'Standard', 'Aggressive')]
    [string] $Tier = 'Standard',
    [switch] $ArchiveRemoved,
    [switch] $Force
)

Set-StrictMode -Version Latest
$ErrorActionPreference = 'Stop'

function Write-Banner($text, $color = 'Cyan') {
    Write-Host ''
    Write-Host ('=' * 60) -ForegroundColor $color
    Write-Host " $text" -ForegroundColor $color
    Write-Host ('=' * 60) -ForegroundColor $color
}

function Resolve-UnderRoot([string]$relative) {
    $full = [System.IO.Path]::GetFullPath((Join-Path $Root $relative))
    $rootFull = [System.IO.Path]::GetFullPath($Root)
    if (-not $full.StartsWith($rootFull, [StringComparison]::OrdinalIgnoreCase)) {
        throw "Path escapes root: $relative"
    }
    return $full
}

function Get-Rel([string]$fullPath) {
  return $fullPath.Substring($Root.Length).TrimStart('\', '/')
}

# --- Path lists (relative to $Root) -----------------------------------------

$QuickDirs = @(
    'includes - Copy',
    'escpos-php-development',
    'bigfash',
    'database'
)

$QuickFiles = @(
    'start.php',
    'test.php',
    'customers.php',
    'reverse_transaction.php',
    'inventory.js',
    'products.db',
    'users.db',
    'git',
    'cashup_pdf.php',
    'sw.js'
)

$StandardDirs = @(
    'fpdf\tutorial',
    'fpdf\doc',
    'test'
)

$StandardFiles = @(
    'applications.html',
    'bitnami.css',
    'composer.phar',
    'cashup-test.json',
    'tmp_cashup_body.json',
    'user.sqbpro',
    'pwa-test.html',
    'sunmi_printer_test.html',
    'create-icons.html',
    'generate-icons.php',
    'build_update_zip.bat',
    'updater_dashboard.bat',
    '_ARCHITECTURE_DIAGRAM.txt',
    '_CUSTOMER_DISPLAY_FIX_SUMMARY.txt',
    'admin\add_user - Copy.php',
    'admin\edit_user - Copy.php',
    'debug_db.php',
    'debug_sessions.php',
    'debug_activation.php',
    'admin\debug_employee_stats.php',
    'manager\debug_employee_stats.php',
    'manager\cashup_debug.php',
    'test_cash_table.php',
    'test_com_port_cleanup.php',
    'test_eft_breakdown.php',
    'test_invoice_eft.php',
    'test_shift_helper.php',
    'test_user_log.php',
    'tools\fp_verify_test.php',
    'admin\_test_cashup_run.php',
    'admin\_peek_cashups.php',
    '_test_admin_home_cards.php',
    '_analyze_unknown_terminals.php',
    '_backfill_cash_transaction_terminals.php',
    '_backfill_order_terminals.php',
    '_backfill_tab_hist_order_items.php',
    '_backfill_tab_hist_order_items - Copy.php',
    '_debug_all_voids.php',
    '_debug_order6.php',
    '_debug_orders_schema.php',
    '_debug_tab_lo.php',
    '_fix_tab_lo.php',
    '_inspect_voids.py',
    '_reconcile_tabs_history_reports.php',
    'admin\_reconcile_tabs_history_reports.php',
    'manager\_reconcile_tabs_history_reports.php',
    '_run_tab_snapshot_backfill.php',
    '_sync_view_tab_terminal_tracking.php',
    'fix_activation.php',
    'fix_tab_payment_tips_migration.php',
    'fix_transaction_dates.php',
    'check_user_log_schema.php',
    'create_mixed_payments_table.php',
    'backfill_reversed_void_source.php'
)

$StandardGlobs = @(
    'debug-*.log',
    '*.md'
)

$AggressiveFiles = @(
    'breports.php',
    'cashrefrence.php',
    'tableref.php',
    'bale.php',
    'dashboard.php',
    'profit_loss_ajax.php',
    'img\original.php',
    'waitress\wit.php',
    'sidebars.php',
    'side.php',
    'printkeep.php',
    'ncr.php',
    'form_submission_guard.php',
    'process_credit_return.php',
    'create_medical_aid_session.php',
    'session_check.php',
    'get_business_info.php',
    'generate_quotation_pdf.php',
    'kitchen_ticket.php',
    'pos.db.sql',
    'pooos.db.sql',
    'api\pos.db',
    'remo.db',
    'sunremo.db',
    'htdocss.rar',
    'okab.rar',
    'app.apk',
    'pos.apk',
    'posapp.apk',
    'scan.apk',
    'stable.apk',
    'villa.apk'
)

$ProtectedRootFiles = @(
    'pos.db',
    'user.db',
    'info.db',
    'active.db',
    '.env',
    'config.php',
    'index.php',
    'home.php'
)

# --- Collect targets -----------------------------------------------------------

$targetDirs = @()
$targetFiles = @()

$targetDirs += $QuickDirs
$targetFiles += $QuickFiles

if ($Tier -eq 'Standard' -or $Tier -eq 'Aggressive') {
    $targetDirs += $StandardDirs
    $targetFiles += $StandardFiles
    foreach ($pattern in $StandardGlobs) {
        $globPath = Join-Path $Root $pattern
        if ($pattern -eq '*.md') {
            Get-ChildItem -Path $Root -Filter '*.md' -File -ErrorAction SilentlyContinue | ForEach-Object {
                $targetFiles += (Get-Rel $_.FullName)
            }
        } else {
            Get-ChildItem -Path $globPath -ErrorAction SilentlyContinue | ForEach-Object {
                $targetFiles += (Get-Rel $_.FullName)
            }
        }
    }
}

$AggressiveDirs = @(
    'tools\python',
    'Android',
    'xampp'
)

$AggressiveExtraFiles = @(
    'COM_PORT_QUICK_GUIDE.txt',
    '3.4.16',
    'tailwind.16',
    'init_database.php',
    'init_time_setting.php',
    'rebuild_database_schema.php',
    'test_time_setting.php',
    'admin\test.php',
    'manager\test.php',
    'admin\credit-transactionsb.php',
    'ref.php',
    'pl.php',
    'tail.php',
    'all.php',
    'load.php',
    'run.php',
    'prev.php',
    'key.php',
    'props\sidebarexample.php'
)

$AggressiveExtraDirs = @(
    'databse',
    '.cursor',
    'items prodcut images',
    'public',
    'sizes',
    'reportdocuments'
)

if ($Tier -eq 'Aggressive') {
    $targetDirs += $AggressiveDirs
    $targetDirs += $AggressiveExtraDirs
    $targetFiles += $AggressiveFiles
    $targetFiles += $AggressiveExtraFiles
}

# De-dupe and drop missing; never touch protected
$seen = @{}
$resolved = [System.Collections.Generic.List[object]]::new()

foreach ($rel in ($targetDirs | Select-Object -Unique)) {
    $full = Resolve-UnderRoot $rel
    if (-not (Test-Path -LiteralPath $full)) { continue }
    $key = "D:$full"
    if ($seen.ContainsKey($key)) { continue }
    $seen[$key] = $true
    $item = Get-Item -LiteralPath $full
    $resolved.Add([PSCustomObject]@{
        Kind = if ($item.PSIsContainer) { 'Directory' } else { 'File' }
        Rel  = $rel
        Full = $full
        Bytes = if ($item.PSIsContainer) {
            $dirSum = 0.0
            Get-ChildItem -LiteralPath $full -Recurse -File -ErrorAction SilentlyContinue | ForEach-Object {
                $dirSum += [double]$_.Length
            }
            $dirSum
        } else { $item.Length }
    })
}

foreach ($rel in ($targetFiles | Select-Object -Unique)) {
    $base = Split-Path -Leaf $rel
    if ($ProtectedRootFiles -contains $base) { continue }
    $full = Resolve-UnderRoot $rel
    if (-not (Test-Path -LiteralPath $full)) { continue }
    $key = "F:$full"
    if ($seen.ContainsKey($key)) { continue }
    $seen[$key] = $true
    $item = Get-Item -LiteralPath $full
    $resolved.Add([PSCustomObject]@{
        Kind = 'File'
        Rel  = $rel
        Full = $full
        Bytes = $item.Length
    })
}

$bytesSum = 0.0
foreach ($r in $resolved) {
    $bytesSum += [double]$r.Bytes
}
$totalMb = [math]::Round($bytesSum / 1MB, 2)

Write-Banner "Easy Stock POS — production cleanup ($Tier)"
Write-Host "Root:      $Root"
Write-Host "Mode:      $(if ($Execute) { 'EXECUTE (deleting)' } else { 'DRY-RUN (no changes)' })"
Write-Host "Items:     $($resolved.Count)"
Write-Host "Size:      ~$totalMb MB"
Write-Host ''

if ($resolved.Count -eq 0) {
    Write-Host 'Nothing to clean — targets may already be removed.' -ForegroundColor Green
    exit 0
}

if ($Tier -eq 'Aggressive') {
    Write-Host 'WARNING: Aggressive tier removes legacy pages, APKs, and extra .db copies.' -ForegroundColor Yellow
    Write-Host '         Confirm no bookmarks or mobile builds rely on those URLs/files.' -ForegroundColor Yellow
    Write-Host ''
}

$resolved | Sort-Object Kind, Rel | ForEach-Object {
    $flag = if ($_.Kind -eq 'Directory') { '[DIR]' } else { '[FILE]' }
    $kb = [math]::Round($_.Bytes / 1KB, 1)
    Write-Host "$flag $($_.Rel) ($kb KB)"
}

if (-not $Execute) {
    Write-Host ''
    Write-Host 'Dry-run complete. Re-run with -Execute to remove the items above.' -ForegroundColor Yellow
    Write-Host '  Example:  .\tools\prod_cleanup.ps1 -Tier Standard -Execute' -ForegroundColor Gray
    exit 0
}

Write-Host ''
if (-not $Force) {
    $confirm = Read-Host "Type YES to delete $($resolved.Count) item(s)"
    if ($confirm -ne 'YES') {
        Write-Host 'Cancelled.' -ForegroundColor Yellow
        exit 1
    }
} else {
    Write-Host 'Force mode: skipping confirmation prompt.' -ForegroundColor Yellow
}

$logDir = Join-Path $Root 'backups'
if (-not (Test-Path -LiteralPath $logDir)) {
    New-Item -ItemType Directory -Path $logDir -Force | Out-Null
}
$stamp = Get-Date -Format 'yyyyMMdd_HHmmss'
$logFile = Join-Path $logDir "prod_cleanup_$stamp.log"

if ($ArchiveRemoved) {
    $zipPath = Join-Path $logDir "prod_cleanup_removed_$stamp.zip"
    Write-Host "Archiving to $zipPath ..." -ForegroundColor Cyan
    $exists = $resolved.Full | Where-Object { Test-Path -LiteralPath $_ }
    if ($exists.Count -gt 0) {
        Compress-Archive -Path $exists -DestinationPath $zipPath -CompressionLevel Optimal -Force
    }
}

$removed = 0
$failed = 0

foreach ($item in $resolved) {
    try {
        if (-not (Test-Path -LiteralPath $item.Full)) { continue }
        if ($item.Kind -eq 'Directory') {
            Remove-Item -LiteralPath $item.Full -Recurse -Force
        } else {
            Remove-Item -LiteralPath $item.Full -Force
        }
        "$(Get-Date -Format o) REMOVED $($item.Kind) $($item.Rel)" | Out-File -FilePath $logFile -Append -Encoding utf8
        $removed++
    } catch {
        "$(Get-Date -Format o) FAILED $($item.Rel) $($_.Exception.Message)" | Out-File -FilePath $logFile -Append -Encoding utf8
        Write-Host "FAILED: $($item.Rel) — $($_.Exception.Message)" -ForegroundColor Red
        $failed++
    }
}

Write-Banner "Done: removed $removed, failed $failed" 'Green'
Write-Host "Log: $logFile"

if ($Tier -ne 'Aggressive') {
    Write-Host ''
    Write-Host 'Optional: remove bundled Python (~20 MB) manually if not used:' -ForegroundColor Gray
    Write-Host '  Remove-Item -Recurse -Force (Join-Path $Root ''tools\python'')' -ForegroundColor Gray
}

exit $(if ($failed -gt 0) { 1 } else { 0 })