# Runs the PHPUnit suite with a PHP 8.3 binary.
#
# Why: this app is Laravel 13 / PHPUnit 12 (see composer.json), which needs
# PHP 8.3 or newer. Set $env:PHP83_BIN to override the auto-detected path.
#
# Usage:
#   ./scripts/run-tests.ps1                       # run everything
#   ./scripts/run-tests.ps1 --testsuite Unit       # just the Unit suite
#   ./scripts/run-tests.ps1 --filter TravelDayTotal
param(
    [Parameter(ValueFromRemainingArguments = $true)]
    [string[]]$PhpUnitArgs
)

$candidates = @(@(
    $env:PHP83_BIN,
    "C:\laragon\bin\php\php-8.3.16-Win32-vs16-x64\php.exe",
    "$env:USERPROFILE\scoop\apps\php74\current\php.exe"
) | Where-Object { $_ -and (Test-Path $_) })

if ($candidates.Count -eq 0) {
    Write-Error "Could not find a PHP 8.3 binary. Set `$env:PHP83_BIN to its full path and retry."
    exit 1
}

$php = $candidates[0]
$repoRoot = Split-Path -Parent $PSScriptRoot

if ($PhpUnitArgs.Count -eq 0) {
    $PhpUnitArgs = @("--testsuite", "Unit")
}

& $php "$repoRoot\vendor\bin\phpunit" @PhpUnitArgs
exit $LASTEXITCODE
