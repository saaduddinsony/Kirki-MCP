#!/usr/bin/env bash
# Install WordPress, Kirki 6.4.4, Kirki eCommerce, WooCommerce, the Bridge, and Kirki MCP, then boot them together.
set -euo pipefail

ROOT="$(cd "$(dirname "$0")/../.." && pwd)"
WORK="${KIRKI_MCP_BOOT_DIR:-/tmp/kirki-mcp-boot}"
WP="$WORK/wordpress"
DB_HOST="${KIRKI_MCP_DB_HOST:-127.0.0.1}"
DB_NAME="${KIRKI_MCP_DB_NAME:-kirki_mcp_boot}"
DB_USER="${KIRKI_MCP_DB_USER:-kirki_mcp}"
DB_PASS="${KIRKI_MCP_DB_PASS:-kirki_mcp}"
WP_VERSION="${KIRKI_MCP_WP_VERSION:-7.1.5}"

mkdir -p "$WORK"
if [[ ! -x "$WORK/wp-cli.phar" ]]; then
	curl -fsSL -o "$WORK/wp-cli.phar" https://raw.githubusercontent.com/wp-cli/builds/gh-pages/phar/wp-cli.phar
	chmod +x "$WORK/wp-cli.phar"
fi
WPCLI=(php -d memory_limit=512M "$WORK/wp-cli.phar" --path="$WP")

if [[ ! -f "$WP/wp-load.php" ]]; then
	rm -rf "$WP"
	"${WPCLI[@]}" core download --version="$WP_VERSION" --force
fi

if [[ ! -f "$WP/wp-config.php" ]]; then
	"${WPCLI[@]}" config create \
		--dbname="$DB_NAME" \
		--dbuser="$DB_USER" \
		--dbpass="$DB_PASS" \
		--dbhost="$DB_HOST" \
		--skip-check
	"${WPCLI[@]}" config set WP_DEBUG true --raw
	"${WPCLI[@]}" config set WP_DEBUG_LOG true --raw
	"${WPCLI[@]}" config set WP_DEBUG_DISPLAY false --raw
fi

if ! "${WPCLI[@]}" core is-installed >/dev/null 2>&1; then
	"${WPCLI[@]}" core install \
		--url="http://localhost" \
		--title="Kirki MCP boot" \
		--admin_user="admin" \
		--admin_password="admin-boot-pass" \
		--admin_email="boot@example.com" \
		--skip-email
fi

PLUGINS="$WP/wp-content/plugins"
rm -rf "$PLUGINS/kirki" "$PLUGINS/kirki-ecommerce" "$PLUGINS/kirki-mcp" "$PLUGINS/mcp-adapter" "$PLUGINS/woocommerce" "$PLUGINS/kirki-woocommerce-bridge"
curl -fsSL -o "$WORK/kirki.zip" "https://downloads.wordpress.org/plugin/kirki.6.4.4.zip"
curl -fsSL -o "$WORK/ecommerce.zip" "https://downloads.wordpress.org/plugin/kirki-ecommerce.1.0.3.zip"
curl -fsSL -o "$WORK/adapter.zip" "https://downloads.wordpress.org/plugin/mcp-adapter.zip"
curl -fsSL -o "$WORK/woocommerce.zip" "https://downloads.wordpress.org/plugin/woocommerce.zip"
curl -fsSL -o "$WORK/bridge.tar.gz" "https://github.com/saaduddinsony/kirki-woocommerce-bridge/archive/refs/tags/v1.0.0.tar.gz"
unzip -q "$WORK/kirki.zip" -d "$PLUGINS"
unzip -q "$WORK/ecommerce.zip" -d "$PLUGINS"
unzip -q "$WORK/adapter.zip" -d "$PLUGINS"
unzip -q "$WORK/woocommerce.zip" -d "$PLUGINS"
tar -xzf "$WORK/bridge.tar.gz" -C "$WORK"
rm -rf "$PLUGINS/kirki-woocommerce-bridge"
mv "$WORK/kirki-woocommerce-bridge-1.0.0" "$PLUGINS/kirki-woocommerce-bridge"
mkdir -p "$PLUGINS/kirki-mcp"
rsync -a --delete \
	--exclude '.git' \
	--exclude 'vendor' \
	--exclude 'node_modules' \
	"$ROOT/" "$PLUGINS/kirki-mcp/"

rm -f "$WP/wp-content/debug.log"
for plugin in mcp-adapter kirki kirki-ecommerce woocommerce kirki-woocommerce-bridge kirki-mcp; do
	"${WPCLI[@]}" plugin activate "$plugin"
done

"${WPCLI[@]}" eval-file "$ROOT/tests/integration/assert-boot.php"
echo "boot-kirki.sh: plugins loaded together without a fatal conflict."
