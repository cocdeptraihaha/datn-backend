[CmdletBinding()]
param(
    [string]$SshHost = $env:DATN_DB_SSH_HOST,
    [string]$SshUser = $env:DATN_DB_SSH_USER,
    [int]$SshPort = 22,
    [string]$RemoteHost = "127.0.0.1",
    [int]$RemotePort = 5432,
    [int]$LocalPort = 5433
)

$ErrorActionPreference = "Stop"

if (-not $SshHost) { $SshHost = Read-Host "SSH host (vd db.example.com)" }
if (-not $SshUser) { $SshUser = Read-Host "SSH user" }

if (-not (Get-Command ssh -ErrorAction SilentlyContinue)) {
    throw "Không tìm thấy ssh. Bật OpenSSH Client trong Windows Features."
}

function Test-LocalPort {
    param([int]$Port)

    $client = New-Object System.Net.Sockets.TcpClient
    try {
        $result = $client.BeginConnect("127.0.0.1", $Port, $null, $null)
        if (-not $result.AsyncWaitHandle.WaitOne(500)) { return $false }
        $client.EndConnect($result)

        return $true
    } catch {
        return $false
    } finally {
        $client.Dispose()
    }
}

if (Test-LocalPort $LocalPort) {
    Write-Host "Port $LocalPort đang mở. Tunnel có thể đã chạy."
    Write-Host "DB_HOST=127.0.0.1"
    Write-Host "DB_PORT=$LocalPort"
    exit 0
}

$sshArgs = @(
    "-N",
    "-o", "ExitOnForwardFailure=yes",
    "-o", "ServerAliveInterval=30",
    "-o", "ServerAliveCountMax=3",
    "-p", $SshPort,
    "-L", "${LocalPort}:${RemoteHost}:${RemotePort}",
    "$SshUser@$SshHost"
)

Write-Host "Tunnel 127.0.0.1:$LocalPort -> ${RemoteHost}:${RemotePort} qua $SshUser@$SshHost`:$SshPort"
Write-Host "Dùng trong backend/.env: DB_HOST=127.0.0.1  DB_PORT=$LocalPort"
Write-Host "Ctrl+C để đóng tunnel."

& ssh @sshArgs
