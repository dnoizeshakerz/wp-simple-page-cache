<#
.SYNOPSIS
    Deploy Simple Page Cache as an MU-plugin to any local or remote WordPress site via WP-CLI.

.EXAMPLE
    .\deploy.ps1 -WpArgs "--path=C:\sites\mywp"
.EXAMPLE
    .\deploy.ps1 -WpArgs "@production" -Preload
.EXAMPLE
    .\deploy.ps1 -WpArgs "--ssh=user@example.com/var/www/html" -NoDropin
.EXAMPLE
    .\deploy.ps1 -WpArgs "--path=C:\sites\mywp" -Htaccess -Preload
#>
param(
    [string[]]$WpArgs = @(),
    [switch]$NoDropin,
    [switch]$Htaccess,
    [switch]$Preload
)

$ErrorActionPreference = "Stop"

$PluginFile = Join-Path $PSScriptRoot "simple-page-cache.php"
if (-not (Test-Path $PluginFile)) {
    throw "Plugin file not found: $PluginFile"
}

Write-Host "==> Checking WordPress installation via WP-CLI..."
& wp @WpArgs core is-installed
if ($LASTEXITCODE -ne 0) { throw "WordPress check failed." }

Write-Host "==> Installing simple-page-cache.php into wp-content/mu-plugins/..."
$Content = (Get-Content -Path $PluginFile -Raw) -replace "`r`n", "`n"

$PhpCode = @'
$mu_dir = defined("WPMU_PLUGIN_DIR") ? WPMU_PLUGIN_DIR : WP_CONTENT_DIR . "/mu-plugins";
if ( ! is_dir( $mu_dir ) && ! mkdir( $mu_dir, 0755, true ) ) {
    WP_CLI::error( "Could not create mu-plugins directory: " . $mu_dir );
}
$target = rtrim( $mu_dir, "/\\" ) . "/simple-page-cache.php";
$data   = file_get_contents( "php://stdin" );
if ( ! is_string( $data ) || strlen( $data ) < 100 ) {
    WP_CLI::error( "Failed to read plugin contents from stdin." );
}
if ( false === file_put_contents( $target, $data ) ) {
    WP_CLI::error( "Could not write " . $target );
}
WP_CLI::success( "Installed MU-plugin at " . $target );
'@

$Content | & wp @WpArgs eval $PhpCode
if ($LASTEXITCODE -ne 0) { throw "Failed to install MU-plugin." }

if (-not $NoDropin) {
    Write-Host "==> Enabling advanced-cache.php drop-in & WP_CACHE=true..."
    & wp @WpArgs simple-cache enable-dropin
}

if ($Htaccess) {
    Write-Host "==> Enabling .htaccess static cache rules..."
    & wp @WpArgs simple-cache enable-htaccess
}

if ($Preload) {
    Write-Host "==> Preloading cache..."
    & wp @WpArgs simple-cache preload
}

Write-Host "==> Final cache status:"
& wp @WpArgs simple-cache status
