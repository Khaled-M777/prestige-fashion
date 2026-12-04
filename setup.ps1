# Step 1: install Laravel and core packages inside Docker (Windows PowerShell)
# Usage:  .\setup.ps1
# If scripts are blocked:  Set-ExecutionPolicy -Scope Process -ExecutionPolicy Bypass

$ErrorActionPreference = "Stop"
Set-Location $PSScriptRoot

function Run($cmd) {
    Write-Host "  > $cmd" -ForegroundColor DarkGray
    Invoke-Expression $cmd
    if ($LASTEXITCODE -ne 0) { throw "Command failed: $cmd" }
}

if (Test-Path "src\artisan") {
    Write-Host "A Laravel project already exists in src. Stopping so your work is not overwritten." -ForegroundColor Yellow
    exit 1
}

docker info *> $null
if ($LASTEXITCODE -ne 0) {
    Write-Host "Docker is not running. Open Docker Desktop, wait until it says Running, then try again." -ForegroundColor Red
    exit 1
}

Write-Host "1/6 Building Docker images..." -ForegroundColor Cyan
Run "docker compose build"

Write-Host "2/6 Starting PostgreSQL, Redis and Mailpit..." -ForegroundColor Cyan
Run "docker compose up -d postgres redis mailpit"

Write-Host "3/6 Creating the Laravel project (may take a few minutes)..." -ForegroundColor Cyan
New-Item -ItemType Directory -Force -Path "src" | Out-Null
Run "docker compose run --rm --no-deps app sh -c ""composer create-project laravel/laravel /tmp/laravel --prefer-dist --no-interaction && cp -a /tmp/laravel/. /var/www/html/"""

Write-Host "4/6 Copying environment file..." -ForegroundColor Cyan
Copy-Item ".env.example" "src\.env" -Force

Write-Host "5/6 Installing core packages..." -ForegroundColor Cyan
Run "docker compose run --rm app composer require stancl/tenancy spatie/laravel-permission spatie/laravel-activitylog laravel/sanctum predis/predis --no-interaction"

Write-Host "6/6 App key and first migration..." -ForegroundColor Cyan
Run "docker compose run --rm app php artisan key:generate"
Run "docker compose up -d"
Start-Sleep -Seconds 8
Run "docker compose exec app php artisan migrate --force"

Write-Host ""
Write-Host "Done." -ForegroundColor Green
Write-Host "  App:       http://localhost:8080"
Write-Host "  Mailpit:   http://localhost:8025"
Write-Host "  Postgres:  localhost:5432  (pos / secret)"
