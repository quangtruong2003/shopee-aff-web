param([Parameter(Mandatory=$true)][ValidatePattern('^[0-9a-f]{64}$')][string]$Ticket)
$ErrorActionPreference = 'Stop'
Set-Location (Split-Path (Split-Path $PSScriptRoot -Parent) -Parent)
$root = Join-Path $env:LOCALAPPDATA 'shopee-affiliate-worker'
$mutex = [Threading.Mutex]::new($false, 'Local\ShopeeAffiliateBrowserWorker')
$locked = $mutex.WaitOne(0)
if (!$locked) { exit }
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
    $env:SHOPEE_WORKER_PAIR_TICKET = $Ticket
    $env:SHOPEE_WORKER_AUTHORIZED = '1'
    $tunnel = Start-Process ssh.exe -ArgumentList @('-N','-T','-o','BatchMode=yes','-o','ExitOnForwardFailure=yes','-o','ServerAliveInterval=20','-o','ServerAliveCountMax=3','-R','127.0.0.1:8766:127.0.0.1:8766','lg-termux') -PassThru -WindowStyle Hidden
    Start-Sleep -Seconds 1
    if ($tunnel.HasExited) { throw 'Tunnel failed' }
    & node scripts/shopee-browser-worker/uia-worker.mjs --auto *>> (Join-Path $root 'worker.log')
    if ($LASTEXITCODE -ne 0) { throw 'Worker startup failed' }
} catch {
    Add-Content (Join-Path $root 'worker.log') 'Worker startup failed; check connection or previous session.'
    try {
        Add-Type -AssemblyName System.Windows.Forms
        [void][System.Windows.Forms.MessageBox]::Show('Không thể kết nối Shopee. Đóng cửa sổ worker cũ nếu đang mở, sau đó chọn Kết nối lại trong Admin.', 'Shopee Browser Worker', 'OK', 'Warning')
    } catch {}
} finally {
    if ($tunnel -and !$tunnel.HasExited) { Stop-Process -Id $tunnel.Id -ErrorAction SilentlyContinue }
    Remove-Item Env:SHOPEE_WORKER_TOKEN,Env:SHOPEE_WORKER_PAIR_TICKET -ErrorAction SilentlyContinue
    $mutex.ReleaseMutex()
    $mutex.Dispose()
}
