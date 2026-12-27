#!/usr/bin/env bash
# Deploy Simple Page Cache as an MU-plugin to any local or remote WordPress site via WP-CLI.
#
# Usage:
#   ./deploy.sh --path=/var/www/html
#   ./deploy.sh @production
#   ./deploy.sh --ssh=user@example.com/var/www/html --no-dropin
#   ./deploy.sh --path=/var/www/html --preload
#   ./deploy.sh --path=/var/www/html --htaccess --preload
#   ./deploy.sh --php=/usr/local/bin/ea-php82 --path=/var/www/html --htaccess --preload

set -euo pipefail

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
PLUGIN_FILE="${SCRIPT_DIR}/simple-page-cache.php"

if [[ ! -f "${PLUGIN_FILE}" ]]; then
  echo "Error: ${PLUGIN_FILE} not found." >&2
  exit 1
fi

ENABLE_DROPIN=true
ENABLE_HTACCESS=false
PRELOAD=false
PHP_BIN="${WP_CLI_PHP:-}"
WP_ARGS=()

while [[ $# -gt 0 ]]; do
  arg="$1"
  case "$arg" in
    --no-dropin)
      ENABLE_DROPIN=false
      ;;
    --htaccess)
      ENABLE_HTACCESS=true
      ;;
    --preload)
      PRELOAD=true
      ;;
    --php=*)
      PHP_BIN="${arg#--php=}"
      ;;
    --php)
      shift
      if [[ $# -eq 0 ]]; then
        echo "Error: --php requires a path or binary name." >&2
        exit 1
      fi
      PHP_BIN="$1"
      ;;
    *)
      WP_ARGS+=("$arg")
      ;;
  esac
  shift
done

WP_BIN="$(command -v wp || true)"
if [[ -z "${WP_BIN}" ]]; then
  echo "Error: 'wp' (WP-CLI) not found in PATH." >&2
  exit 1
fi

if [[ -n "${PHP_BIN}" ]]; then
  RESOLVED_PHP="$(command -v "${PHP_BIN}" || true)"
  if [[ -z "${RESOLVED_PHP}" ]]; then
    echo "Error: PHP binary not found: ${PHP_BIN}" >&2
    exit 1
  fi
  PHP_BIN="${RESOLVED_PHP}"
fi

run_wp() {
  if [[ -n "${PHP_BIN}" ]]; then
    WP_CLI_PHP="${PHP_BIN}" "${PHP_BIN}" "${WP_BIN}" "${WP_ARGS[@]}" "$@"
  else
    "${WP_BIN}" "${WP_ARGS[@]}" "$@"
  fi
}

echo "==> Checking WordPress installation via WP-CLI..."
run_wp core is-installed

echo "==> Installing simple-page-cache.php into wp-content/mu-plugins/..."
run_wp eval '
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
' < "${PLUGIN_FILE}"

if [[ "${ENABLE_DROPIN}" == "true" ]]; then
  echo "==> Enabling advanced-cache.php drop-in & WP_CACHE=true..."
  run_wp simple-cache enable-dropin || true
fi

if [[ "${ENABLE_HTACCESS}" == "true" ]]; then
  echo "==> Enabling .htaccess static cache rules..."
  run_wp simple-cache enable-htaccess || true
fi

if [[ "${PRELOAD}" == "true" ]]; then
  echo "==> Preloading cache..."
  run_wp simple-cache preload
fi

echo "==> Final cache status:"
run_wp simple-cache status
