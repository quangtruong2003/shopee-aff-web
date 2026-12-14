$ErrorActionPreference = 'Stop'
Set-Location (Split-Path (Split-Path $PSScriptRoot -Parent) -Parent)
$root = Join-Path $env:LOCALAPPDATA 'shopee-affiliate-worker'
$mutex = [Threading.Mutex]::new($false, 'Local\ShopeeAffiliateBrowserWorker')
$locked = $mutex.WaitOne(0)
if (!$locked) { Write-Host 'Worker already running. Return to its terminal.'; Read-Host 'Press Enter'; exit }
$tunnel = $null
try {
    $env:SHOPEE_WORKER_PORT = '8766'
    New-Item -ItemType Directory -Path $root -Force | Out-Null
    $tokenPath = Join-Path $root 'worker-token.dpapi'
    if (!(Test-Path $tokenPath)) {
        $bytes = New-Object byte[] 32
        $rng = [Security.Cryptography.RandomNumberGenerator]::Create()
        try { $rng.GetBytes($bytes) } finally { $rng.Dispose() }
        $token = ([BitConverter]::ToString($bytes)).Replace('-','').ToLowerInvariant()
        ConvertTo-SecureString $token -AsPlainText -Force | ConvertFrom-SecureString | Set-Content $tokenPath
        $token = $null
    }
    $secret = (Get-Content $tokenPath -Raw).Trim() | ConvertTo-SecureString
    $env:SHOPEE_WORKER_TOKEN = [Net.NetworkCredential]::new('', $secret).Password
    if ((Read-Host 'Copy private pairing code to clipboard for Admin? (Y/N)') -ceq 'Y') {
        Set-Clipboard -Value $env:SHOPEE_WORKER_TOKEN
        Read-Host 'Paste into Admin > Shopee Browser Worker > Pair worker, save, then press Enter'
        if ((Get-Clipboard -Raw) -ceq $env:SHOPEE_WORKER_TOKEN) { Set-Clipboard -Value '' }
    }
    if (!(Test-Path (Join-Path $root 'config.json'))) {
        & node scripts/shopee-browser-worker/worker.mjs --setup --calibrate
        if ($LASTEXITCODE -ne 0 -or !(Test-Path (Join-Path $root 'config.json'))) { throw 'Calibration not complete.' }
    }
    $answer = Read-Host 'Confirm you have permission to automate Shopee Custom Link (type YES)'
    if ($answer -cne 'YES') { throw 'Not authorized; stopping.' }
    $env:SHOPEE_WORKER_AUTHORIZED = '1'
    $tunnel = Start-Process ssh.exe -ArgumentList @('-N','-T','-o','BatchMode=yes','-o','ExitOnForwardFailure=yes','-o','ServerAliveInterval=20','-o','ServerAliveCountMax=3','-R','127.0.0.1:8766:127.0.0.1:8766','lg-termux') -PassThru -NoNewWindow
    Start-Sleep -Seconds 2
    if ($tunnel.HasExited) { throw 'Private SSH connection failed.' }
    Write-Host 'Keep this window open while the worker is in use.'
    & node scripts/shopee-browser-worker/worker.mjs
} catch {
    Write-Host $_.Exception.Message -ForegroundColor Red
    Read-Host 'Press Enter to close'
} finally {
    if ($tunnel -and !$tunnel.HasExited) { Stop-Process -Id $tunnel.Id -ErrorAction SilentlyContinue }
    Remove-Item Env:SHOPEE_WORKER_TOKEN -ErrorAction SilentlyContinue
    $mutex.ReleaseMutex()
    $mutex.Dispose()
}
