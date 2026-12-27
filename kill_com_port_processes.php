<?php
/**
 * Kill any processes using a specific COM port
 * This ensures the customer display can always connect, even if other software is using the port
 */

header('Content-Type: application/json; charset=utf-8');

try {
    $data = json_decode((string) file_get_contents('php://input'), true);
    if (!is_array($data)) {
        $data = $_GET;
    }

    $port = isset($data['port']) ? strtoupper(trim((string) $data['port'])) : '';
    
    // Special command to kill all QZ Tray processes
    if ($port === 'QZ_TRAY_KILL_ALL') {
        $killCommand = 'taskkill /F /IM qz-tray.exe /T 2>&1';
        exec($killCommand, $killOutput, $killReturn);
        
        $killCommand2 = 'taskkill /F /IM java.exe /FI "WINDOWTITLE eq QZ*" /T 2>&1';
        exec($killCommand2, $killOutput2, $killReturn2);
        
        echo json_encode([
            'success' => true,
            'port' => 'ALL_QZ_TRAY',
            'killed_processes' => [],
            'message' => 'Attempted to kill all QZ Tray processes',
            'output' => array_merge($killOutput, $killOutput2)
        ]);
        exit;
    }
    
    // Validate COM port format
    if (!preg_match('/^COM(\d+)$/i', $port, $matches)) {
        echo json_encode([
            'success' => false,
            'error' => 'Invalid COM port format. Expected format: COM1, COM3, etc.',
            'port' => $port
        ]);
        exit;
    }

    $portNumber = (int) $matches[1];
    
    // Only run on Windows
    if (stripos(PHP_OS, 'WIN') === false) {
        echo json_encode([
            'success' => false,
            'error' => 'This script only runs on Windows',
            'os' => PHP_OS
        ]);
        exit;
    }

    $killedProcesses = [];
    $errors = [];

    // Method 1: Use PowerShell to find and kill processes using the COM port
    // Find processes with open handles to the COM port device
    $psCommand = sprintf(
        'Get-WmiObject Win32_SerialPort | Where-Object {$_.DeviceID -eq "%s"} | ForEach-Object { $device = $_; Get-WmiObject Win32_Process | Where-Object { $_.ProcessId -in (Get-Handle -Name "*%s*" -ErrorAction SilentlyContinue | Select-Object -ExpandProperty ProcessId) } | ForEach-Object { $_.ProcessId }}',
        $port,
        $port
    );

    // Simpler approach: Find any process that might be using serial ports
    // We'll look for common programs that use COM ports
    $processesToCheck = [
        'qz-tray.exe',
        'java.exe',      // QZ Tray uses Java
        'javaw.exe',
        'serial*',
        'com*',
        'HyperTerminal.exe',
        'putty.exe',
        'TeraTerm.exe',
        'RealTerm.exe',
        'SerialPortMonitor.exe',
        'mode.com'
    ];

    // First, try to close the port using mode.com (Windows built-in)
    $modeCommand = sprintf('mode %s: baud=9600 parity=n data=8 stop=1 2>&1', $port);
    exec($modeCommand, $modeOutput, $modeReturn);

    // Use handle.exe if available (from Sysinternals Suite)
    $handleExe = '';
    $possibleHandlePaths = [
        'C:\\Program Files\\SysInternals\\handle.exe',
        'C:\\Program Files (x86)\\SysInternals\\handle.exe',
        'C:\\Windows\\System32\\handle.exe',
        'C:\\xampp\\htdocs\\tools\\handle.exe',
        __DIR__ . '\\tools\\handle.exe'
    ];

    foreach ($possibleHandlePaths as $path) {
        if (file_exists($path)) {
            $handleExe = $path;
            break;
        }
    }

    if ($handleExe) {
        // Use handle.exe to find processes with handles to this COM port
        $handleCommand = sprintf('"%s" -a -p COM%d 2>&1', $handleExe, $portNumber);
        exec($handleCommand, $handleOutput, $handleReturn);
        
        // Parse handle.exe output to find PIDs
        foreach ($handleOutput as $line) {
            // Look for process IDs in handle.exe output
            // Format: "processname.exe  pid: 1234  type: File  handle-value"
            if (preg_match('/(\w+\.exe)\s+pid:\s*(\d+)/i', $line, $matches)) {
                $processName = $matches[1];
                $pid = (int) $matches[2];
                
                // Try to kill the process
                $killCommand = sprintf('taskkill /F /PID %d 2>&1', $pid);
                exec($killCommand, $killOutput, $killReturn);
                
                if ($killReturn === 0) {
                    $killedProcesses[] = [
                        'pid' => $pid,
                        'name' => $processName,
                        'method' => 'handle.exe'
                    ];
                } else {
                    $errors[] = sprintf('Failed to kill PID %d (%s): %s', $pid, $processName, implode(', ', $killOutput));
                }
            }
        }
    }

    // Method 2: Kill common processes that might be using COM ports
    // This is more aggressive but ensures the port is free
    $commonProblematicProcesses = [
        'qz-tray.exe',
        'java.exe',
        'javaw.exe'
    ];

    foreach ($commonProblematicProcesses as $processName) {
        // Use taskkill with force flag
        $killCommand = sprintf('taskkill /F /IM "%s" /T 2>&1', $processName);
        exec($killCommand, $taskKillOutput, $taskKillReturn);
        
        // Parse output to see if anything was killed
        foreach ($taskKillOutput as $line) {
            if (preg_match('/SUCCESS.*?PID\s+(\d+)/i', $line, $matches)) {
                $killedProcesses[] = [
                    'pid' => (int) $matches[1],
                    'name' => $processName,
                    'method' => 'taskkill forced'
                ];
            }
        }
    }

    // Method 3: Use PowerShell to force-close serial port handles
    $psCloseCommands = [
        // Close any .NET SerialPort objects
        sprintf(
            'powershell -Command "try { [System.IO.Ports.SerialPort]::GetPortNames() | Where-Object { $_ -eq \'%s\' } | ForEach-Object { $port = New-Object System.IO.Ports.SerialPort $_; try { $port.Close(); $port.Dispose() } catch {} } } catch {}"',
            $port
        ),
        // Kill any processes with open handles to the COM device
        sprintf(
            'powershell -Command "$port = \'%s\'; Get-Process | Where-Object { $_.Modules.FileName -like \'*serial*\' -or $_.Name -like \'*qz*\' -or $_.Name -eq \'java\' } | ForEach-Object { try { $_.Kill(); Write-Output $_.Id } catch {} }"',
            $port
        ),
        // Use WMI to find and terminate processes
        sprintf(
            'powershell -Command "Get-WmiObject Win32_Process | Where-Object { $_.Name -like \'*qz*\' -or $_.Name -like \'*java*\' -or $_.CommandLine -like \'*serial*\' -or $_.CommandLine -like \'*%s*\' } | ForEach-Object { try { $_.Terminate(); Write-Output $_.ProcessId } catch {} }"',
            $port
        )
    ];

    foreach ($psCloseCommands as $psCommand) {
        exec($psCommand, $psOutput, $psReturn);
        foreach ($psOutput as $line) {
            if (is_numeric(trim($line))) {
                $killedProcesses[] = [
                    'pid' => (int) trim($line),
                    'name' => 'PowerShell killed',
                    'method' => 'PowerShell WMI/Process'
                ];
            }
        }
    }

    // Method 4: Use mode.com to reset the port (Windows built-in)
    // This sometimes releases the port even if we can't kill the process
    $modeCommands = [
        sprintf('mode %s: baud=9600 parity=n data=8 stop=1 2>&1', $port),
        sprintf('mode %s: 2>&1', $port),
        sprintf('mode %s /STATUS 2>&1', $port)
    ];
    
    foreach ($modeCommands as $modeCommand) {
        exec($modeCommand, $modeOutput, $modeReturn);
    }

    // Method 5: Try to unbind the port using device manager commands
    $devconCommand = sprintf('devcon remove "*COM%d*" 2>&1', $portNumber);
    exec($devconCommand, $devconOutput, $devconReturn);
    
    $devconEnableCommand = sprintf('devcon enable "*COM%d*" 2>&1', $portNumber);
    exec($devconEnableCommand, $devconEnableOutput, $devconEnableReturn);

    // Final verification: Try to open the port with mode.com
    $verifyCommand = sprintf('mode %s: 2>&1', $port);
    exec($verifyCommand, $verifyOutput, $verifyReturn);
    $portAvailable = ($verifyReturn === 0);

    // Additional verification: Try to list all COM ports and check if ours is there
    $listPortsCommand = 'powershell -Command "[System.IO.Ports.SerialPort]::GetPortNames()" 2>&1';
    exec($listPortsCommand, $listPortsOutput, $listPortsReturn);
    $availablePorts = [];
    foreach ($listPortsOutput as $line) {
        $line = trim($line);
        if (preg_match('/^COM\d+$/i', $line)) {
            $availablePorts[] = strtoupper($line);
        }
    }
    $portExists = in_array($port, $availablePorts, true);

    // One final aggressive attempt if port still not available
    if (!$portAvailable && $portExists) {
        // Nuclear option: Kill ALL Java and QZ processes
        exec('taskkill /F /IM java.exe /T 2>&1', $nuclearOutput1);
        exec('taskkill /F /IM javaw.exe /T 2>&1', $nuclearOutput2);
        exec('taskkill /F /IM qz-tray.exe /T 2>&1', $nuclearOutput3);
        
        // Wait a bit and verify again
        sleep(1);
        exec($verifyCommand, $verifyOutput2, $verifyReturn2);
        $portAvailable = ($verifyReturn2 === 0);
    }

    $message = '';
    if (count($killedProcesses) > 0) {
        $message = sprintf('Killed %d process(es) using %s', count($killedProcesses), $port);
    } else {
        $message = sprintf('No processes found using %s (port may already be free)', $port);
    }

    if (count($errors) > 0) {
        $message .= '. Some errors occurred: ' . implode('; ', array_slice($errors, 0, 3));
    }

    echo json_encode([
        'success' => true,
        'port' => $port,
        'killed_processes' => $killedProcesses,
        'errors' => $errors,
        'port_available' => $portAvailable,
        'port_exists' => $portExists,
        'available_ports' => $availablePorts,
        'message' => $message,
        'debug' => [
            'handle_exe_found' => !empty($handleExe),
            'handle_exe_path' => $handleExe,
            'verify_return_code' => $verifyReturn,
            'mode_output' => implode(' | ', array_slice($verifyOutput, 0, 3))
        ]
    ]);

} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode([
        'success' => false,
        'error' => $e->getMessage(),
        'trace' => $e->getTraceAsString()
    ]);
}
