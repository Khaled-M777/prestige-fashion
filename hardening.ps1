# Hardening step: delete guards, token expiry + login lockout, Arabic validation messages,
# and a full test run against the REAL PostgreSQL (not just in-memory sqlite).
# Usage (from the project folder):  .\hardening.ps1
# If scripts are blocked:  Set-ExecutionPolicy -Scope Process -ExecutionPolicy Bypass

$ErrorActionPreference = "Stop"
Set-Location $PSScriptRoot

function Run($cmd) {
    Write-Host "  > $cmd" -ForegroundColor DarkGray
    Invoke-Expression $cmd
    if ($LASTEXITCODE -ne 0) { throw "Command failed: $cmd" }
}

if (-not (Test-Path "src\app\Services\SalesService.php")) { throw "Step 6 is not installed. Finish step 6 first." }
if (-not (Test-Path "src\app\Support\LocationGuard.php")) { throw "Hardening files not found. Extract the zip over the project first." }

Write-Host "1/4 Making sure containers are running..." -ForegroundColor Cyan
Run "docker compose up -d"

Write-Host "2/4 Clearing caches..." -ForegroundColor Cyan
Run "docker compose exec app php artisan optimize:clear"

Write-Host "3/4 Running tests (fast, in-memory sqlite)..." -ForegroundColor Cyan
Run "docker compose exec app php artisan test"

Write-Host "4/4 Running the same tests on real PostgreSQL (separate pos_test database)..." -ForegroundColor Cyan
# create the separate test database (ignore the error if it already exists)
cmd /c "docker compose exec -T postgres createdb -U pos pos_test 2>nul"
$global:LASTEXITCODE = 0
Run "docker compose exec -e DB_CONNECTION=pgsql -e DB_HOST=postgres -e DB_PORT=5432 -e DB_DATABASE=pos_test -e DB_USERNAME=pos -e DB_PASSWORD=secret app php artisan test"

Write-Host ""
Write-Host "Done." -ForegroundColor Green
