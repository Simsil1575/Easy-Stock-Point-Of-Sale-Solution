# ========================================
# COM Port Advanced Cleanup Utility (PowerShell)
# Forces release of COM ports by any means necessary
# ========================================

Write-Host ""
Write-Host "========================================" -ForegroundColor Cyan
Write-Host " COM Port Advanced Cleanup" -ForegroundColor Cyan
Write-Host "========================================" -ForegroundColor Cyan
Write-Host ""

# Check for administrator privileges
$isAdmin = ([Security.Principal.WindowsPrincipal] [Security.Principal.WindowsIdentity]::GetCurrent()).IsInRole([Security.Principal.WindowsBuiltInRole]::Administrator)
if (-not $isAdmin) {
    Write-Host "[WARNING] Not running as administrator!" -ForegroundColor Yellow
    Write-Host "Some operations may fail. Right-click and 'Run as Administrator' for full functionality." -ForegroundColor Yellow
    Write-Host ""
}

# Function to kill process by name
function Kill-ProcessByName {
    param([string]$name)
    try {
        $processes = Get-Process -Name $name -ErrorAction SilentlyContinue
        if ($processes) {
            $processes | Stop-Process -Force -ErrorAction SilentlyContinue
            Write-Host "  [OK] Killed $($processes.Count) '$name' process(es)" -ForegroundColor Green
            return $true
        } else {
            Write-Host "  [INFO] No '$name' processes found" -ForegroundColor Gray
            return $false
        }
    } catch {
        Write-Host "  [ERROR] Failed to kill '$name': $($_.Exception.Message)" -ForegroundColor Red
        return $false
    }
}

# Function to close serial port
function Close-SerialPort {
    param([string]$portName)
    try {
        $port = New-Object System.IO.Ports.SerialPort $portName
        if ($port.IsOpen) {
            $port.Close()
            Write-Host "  [OK] Closed $portName" -ForegroundColor Green
        }
        $port.Dispose()
        return $true
    } catch {
        return $false
    }
}

# Function to reset COM port settings
function Reset-ComPort {
    param([int]$portNum)
    try {
        $portName = "COM$portNum"
        $result = & mode "$portName`:" baud=9600 parity=n data=8 stop=1 2>&1
        if ($LASTEXITCODE -eq 0) {
            Write-Host "  [OK] Reset $portName settings" -ForegroundColor Green
            return $true
        }
        return $false
    } catch {
        return $false
    }
}

Write-Host "[Step 1/6] Killing QZ Tray processes..." -ForegroundColor Yellow
Kill-ProcessByName "qz-tray"

Write-Host ""
Write-Host "[Step 2/6] Killing Java/JavaW processes..." -ForegroundColor Yellow
Kill-ProcessByName "java"
Kill-ProcessByName "javaw"

Write-Host ""
Write-Host "[Step 3/6] Killing common serial terminal applications..." -ForegroundColor Yellow
$terminalApps = @("putty", "teraterm", "realterm", "hypertrm", "serial", "SerialPortMonitor")
foreach ($app in $terminalApps) {
    Kill-ProcessByName $app
}

Write-Host ""
Write-Host "[Step 4/6] Finding and killing processes with serial port handles..." -ForegroundColor Yellow
try {
    # Use WMI to find processes that might be using serial ports
    $suspectProcesses = Get-WmiObject Win32_Process | Where-Object { 
        $_.Name -like "*serial*" -or 
        $_.CommandLine -like "*COM[0-9]*" -or
        $_.Name -like "*qz*"
    }
    
    if ($suspectProcesses) {
        foreach ($proc in $suspectProcesses) {
            try {
                $proc.Terminate() | Out-Null
                Write-Host "  [OK] Killed PID $($proc.ProcessId) ($($proc.Name))" -ForegroundColor Green
            } catch {
                Write-Host "  [WARN] Could not kill PID $($proc.ProcessId)" -ForegroundColor Yellow
            }
        }
    } else {
        Write-Host "  [INFO] No suspect processes found" -ForegroundColor Gray
    }
} catch {
    Write-Host "  [ERROR] WMI query failed: $($_.Exception.Message)" -ForegroundColor Red
}

Write-Host ""
Write-Host "[Step 5/6] Closing all COM port handles..." -ForegroundColor Yellow
$portsFound = 0
for ($i = 1; $i -le 20; $i++) {
    if (Close-SerialPort "COM$i") {
        $portsFound++
    }
}
if ($portsFound -eq 0) {
    Write-Host "  [INFO] No open COM ports found" -ForegroundColor Gray
}

Write-Host ""
Write-Host "[Step 6/6] Resetting COM port configurations..." -ForegroundColor Yellow
$portsReset = 0
for ($i = 1; $i -le 20; $i++) {
    if (Reset-ComPort $i) {
        $portsReset++
    }
}
if ($portsReset -eq 0) {
    Write-Host "  [INFO] No COM ports available to reset" -ForegroundColor Gray
}

Write-Host ""
Write-Host "========================================" -ForegroundColor Cyan
Write-Host " Cleanup Complete!" -ForegroundColor Green
Write-Host "========================================" -ForegroundColor Cyan
Write-Host ""

# List available COM ports
Write-Host "Available COM Ports:" -ForegroundColor Cyan
try {
    $ports = [System.IO.Ports.SerialPort]::GetPortNames()
    if ($ports) {
        foreach ($port in $ports | Sort-Object) {
            Write-Host "  - $port" -ForegroundColor White
        }
    } else {
        Write-Host "  [WARN] No COM ports detected!" -ForegroundColor Yellow
        Write-Host "  Check Device Manager -> Ports (COM & LPT)" -ForegroundColor Yellow
    }
} catch {
    Write-Host "  [ERROR] Could not enumerate COM ports" -ForegroundColor Red
}

Write-Host ""
Write-Host "Press any key to exit..." -ForegroundColor Gray
$null = $Host.UI.RawUI.ReadKey("NoEcho,IncludeKeyDown")
