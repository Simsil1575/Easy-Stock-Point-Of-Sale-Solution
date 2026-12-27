# ========================================
# Windows Task Scheduler Setup
# Auto-cleanup COM ports on Windows startup
# ========================================

$taskName = "POS_COM_Port_Cleanup"
$scriptPath = Join-Path $PSScriptRoot "cleanup_com_ports.bat"

Write-Host "========================================" -ForegroundColor Cyan
Write-Host " COM Port Auto-Cleanup Task Setup" -ForegroundColor Cyan
Write-Host "========================================" -ForegroundColor Cyan
Write-Host ""

# Check for administrator privileges
$isAdmin = ([Security.Principal.WindowsPrincipal] [Security.Principal.WindowsIdentity]::GetCurrent()).IsInRole([Security.Principal.WindowsBuiltInRole]::Administrator)
if (-not $isAdmin) {
    Write-Host "[ERROR] This script must be run as Administrator!" -ForegroundColor Red
    Write-Host "Right-click and select 'Run as Administrator'" -ForegroundColor Yellow
    Write-Host ""
    pause
    exit 1
}

# Check if the cleanup script exists
if (-not (Test-Path $scriptPath)) {
    Write-Host "[ERROR] Cleanup script not found at: $scriptPath" -ForegroundColor Red
    Write-Host "Make sure cleanup_com_ports.bat is in the same folder as this script." -ForegroundColor Yellow
    Write-Host ""
    pause
    exit 1
}

Write-Host "Cleanup script found: $scriptPath" -ForegroundColor Green
Write-Host ""

# Check if task already exists
$existingTask = Get-ScheduledTask -TaskName $taskName -ErrorAction SilentlyContinue
if ($existingTask) {
    Write-Host "[INFO] Task '$taskName' already exists." -ForegroundColor Yellow
    $response = Read-Host "Do you want to remove and recreate it? (Y/N)"
    if ($response -eq 'Y' -or $response -eq 'y') {
        Unregister-ScheduledTask -TaskName $taskName -Confirm:$false
        Write-Host "[OK] Removed existing task" -ForegroundColor Green
    } else {
        Write-Host "[CANCELLED] Setup cancelled" -ForegroundColor Yellow
        pause
        exit 0
    }
}

Write-Host ""
Write-Host "Creating scheduled task..." -ForegroundColor Yellow

try {
    # Create action
    $action = New-ScheduledTaskAction `
        -Execute "cmd.exe" `
        -Argument "/c `"$scriptPath`""

    # Create trigger (at startup)
    $trigger = New-ScheduledTaskTrigger -AtStartup

    # Create settings
    $settings = New-ScheduledTaskSettingsSet `
        -AllowStartIfOnBatteries `
        -DontStopIfGoingOnBatteries `
        -StartWhenAvailable `
        -RunOnlyIfNetworkAvailable:$false `
        -Hidden

    # Create principal (run as SYSTEM with highest privileges)
    $principal = New-ScheduledTaskPrincipal `
        -UserId "SYSTEM" `
        -LogonType ServiceAccount `
        -RunLevel Highest

    # Register the task
    Register-ScheduledTask `
        -TaskName $taskName `
        -Action $action `
        -Trigger $trigger `
        -Settings $settings `
        -Principal $principal `
        -Description "Automatically cleans up COM ports on system startup for POS customer display" `
        -ErrorAction Stop

    Write-Host ""
    Write-Host "========================================" -ForegroundColor Green
    Write-Host " SUCCESS!" -ForegroundColor Green
    Write-Host "========================================" -ForegroundColor Green
    Write-Host ""
    Write-Host "Task '$taskName' has been created." -ForegroundColor White
    Write-Host ""
    Write-Host "Configuration:" -ForegroundColor Cyan
    Write-Host "  • Runs at: Windows Startup" -ForegroundColor White
    Write-Host "  • Runs as: SYSTEM (highest privileges)" -ForegroundColor White
    Write-Host "  • Script: $scriptPath" -ForegroundColor White
    Write-Host ""
    Write-Host "What this does:" -ForegroundColor Cyan
    Write-Host "  Every time Windows starts, it will automatically:" -ForegroundColor White
    Write-Host "  1. Kill any processes using COM ports" -ForegroundColor White
    Write-Host "  2. Reset COM port configurations" -ForegroundColor White
    Write-Host "  3. Ensure ports are free for your POS system" -ForegroundColor White
    Write-Host ""
    Write-Host "To test the task now:" -ForegroundColor Cyan
    Write-Host "  Start-ScheduledTask -TaskName '$taskName'" -ForegroundColor Yellow
    Write-Host ""
    Write-Host "To view task in Task Scheduler:" -ForegroundColor Cyan
    Write-Host "  1. Press Windows Key + R" -ForegroundColor White
    Write-Host "  2. Type: taskschd.msc" -ForegroundColor White
    Write-Host "  3. Look for: $taskName" -ForegroundColor White
    Write-Host ""
    Write-Host "To remove the task:" -ForegroundColor Cyan
    Write-Host "  Unregister-ScheduledTask -TaskName '$taskName' -Confirm:`$false" -ForegroundColor Yellow
    Write-Host ""

} catch {
    Write-Host ""
    Write-Host "========================================" -ForegroundColor Red
    Write-Host " ERROR!" -ForegroundColor Red
    Write-Host "========================================" -ForegroundColor Red
    Write-Host ""
    Write-Host $_.Exception.Message -ForegroundColor Red
    Write-Host ""
    pause
    exit 1
}

Write-Host "Press any key to exit..." -ForegroundColor Gray
$null = $Host.UI.RawUI.ReadKey("NoEcho,IncludeKeyDown")
