$ErrorActionPreference = 'Stop'
Set-Location -LiteralPath $PSScriptRoot

# Laravel's login route needs MySQL for both the database query and the
# database-backed rate limiter. Start the XAMPP MariaDB instance explicitly
# with its own config so a stale Windows working directory cannot make it
# recreate the broken replication files that caused login timeouts.
$mysqlBin = 'C:\xampp\mysql\bin'
$mysqlExe = Join-Path $mysqlBin 'mysqld.exe'
$mysqlAdmin = Join-Path $mysqlBin 'mysqladmin.exe'
$mysqlIni = Join-Path $mysqlBin 'my.ini'

function Test-MySqlReady {
    # mysqladmin writes a normal "server unavailable" message to stderr while
    # the server is starting. Do not let PowerShell's Stop preference abort the
    # startup script for that expected condition.
    $previousPreference = $ErrorActionPreference
    $ErrorActionPreference = 'Continue'
    & $mysqlAdmin --connect-timeout=2 -h 127.0.0.1 -P 3306 -u root ping 2>$null 1>$null
    $exitCode = $LASTEXITCODE
    $ErrorActionPreference = $previousPreference
    return $exitCode -eq 0
}

if (Test-Path -LiteralPath $mysqlExe) {
    $mysqlReady = $false
    if (Test-Path -LiteralPath $mysqlAdmin) {
        $mysqlReady = Test-MySqlReady
    }

    if (-not $mysqlReady) {
        Write-Host 'Starting XAMPP MariaDB on 127.0.0.1:3306...'
        Start-Process `
            -FilePath $mysqlExe `
            -WorkingDirectory $mysqlBin `
            -ArgumentList @('--defaults-file=' + $mysqlIni, '--standalone', '--skip-slave-start') `
            -WindowStyle Hidden | Out-Null

        for ($attempt = 1; $attempt -le 120; $attempt++) {
            Start-Sleep -Seconds 1
            if (Test-MySqlReady) {
                $mysqlReady = $true
                break
            }
        }
    }

    if (-not $mysqlReady) {
        throw 'MySQL did not become ready on port 3306. Open XAMPP and start MySQL, then run this script again.'
    }
    Write-Host 'MySQL is ready.'
} else {
    Write-Warning 'XAMPP MySQL was not found at C:\xampp\mysql. Laravel must be started with a running MySQL server.'
}

$portablePhp = Join-Path (Split-Path $PSScriptRoot -Parent) '.tools/php/php.exe'
$env:PHP_CLI_SERVER_WORKERS = if ($env:PHP_CLI_SERVER_WORKERS) { $env:PHP_CLI_SERVER_WORKERS } else { '4' }
if (Test-Path -LiteralPath $portablePhp) {
    & $portablePhp artisan serve --host=0.0.0.0 --port=8000
} else {
    & php artisan serve --host=0.0.0.0 --port=8000
}
