#!/usr/bin/env bash
# Use only an empty disposable database, never an existing WordPress site.
set -euo pipefail

cd "$(dirname "$0")/.."
repo="$PWD"
: "${SPOILER_WP_CORE_DIR:?Set the WordPress core directory}"
: "${SPOILER_DB_NAME:?Set the name of an empty disposable database}"
: "${SPOILER_DB_HOST:?Set the disposable database host}"
: "${SPOILER_DB_USER:?Set the disposable database user}"
test -f "$SPOILER_WP_CORE_DIR/wp-settings.php"
test ! -e "$SPOILER_WP_CORE_DIR/wp-config.php"

work="$(mktemp -d "${TMPDIR:-/tmp}/luna-spoiler-ci.XXXXXX")"
server=''
cleanup() {
  if [[ -n "$server" ]]; then kill "$server" 2>/dev/null || true; fi
  rm -rf -- "$work"
}
trap cleanup EXIT
mkdir "$work/site"
cp -R "$SPOILER_WP_CORE_DIR/." "$work/site/"
site="$work/site"
address="127.0.0.1:${SPOILER_TEST_PORT:-18782}"
export SPOILER_HTTP_ADDRESS="$address"
export SPOILER_FIXTURE_DIR="$repo/tests/fixtures/spoiler"

ln -s "$repo" "$site/wp-content/themes/luna-frontier"
ln -s "$repo/plugins-embedded/luminous-interactivity" "$site/wp-content/plugins/luminous-interactivity"
mkdir -p "$site/wp-content/uploads"
cp "$SPOILER_FIXTURE_DIR/preview2.png" "$site/wp-content/uploads/preview2.png"

cat > "$site/wp-config.php" <<'PHP'
<?php
define( 'DB_NAME', getenv( 'SPOILER_DB_NAME' ) );
define( 'DB_HOST', getenv( 'SPOILER_DB_HOST' ) );
define( 'DB_USER', getenv( 'SPOILER_DB_USER' ) );
define( 'DB_PASSWORD', (string) getenv( 'SPOILER_DB_PASSWORD' ) );
define( 'WP_HOME', 'http://' . getenv( 'SPOILER_HTTP_ADDRESS' ) );
define( 'WP_SITEURL', WP_HOME );
define( 'WP_ENVIRONMENT_TYPE', 'local' );
define( 'DISABLE_WP_CRON', true );
define( 'WP_HTTP_BLOCK_EXTERNAL', true );
$table_prefix = 'wp_';
require_once ABSPATH . 'wp-settings.php';
PHP
cat > "$work/bootstrap.php" <<'PHP'
<?php
define( 'WP_INSTALLING', true );
$_SERVER['HTTP_HOST'] = getenv( 'SPOILER_HTTP_ADDRESS' );
require __DIR__ . '/site/wp-load.php';
require_once ABSPATH . 'wp-admin/includes/upgrade.php';
require_once ABSPATH . 'wp-admin/includes/plugin.php';

// Keep the disposable installation offline; never attempt to deliver mail.
add_filter( 'pre_wp_mail', '__return_true' );

global $wpdb;
if ( $wpdb->get_col( 'SHOW TABLES' ) || $wpdb->last_error ) {
    throw new RuntimeException( 'Spoiler acceptance tests require an empty disposable WordPress database.' );
}

$install = wp_install( 'Spoiler acceptance', 'spoiler-ci', 'fixture@example.invalid', false, '', bin2hex( random_bytes( 24 ) ) );
switch_theme( 'luna-frontier' );
$activation = activate_plugin( 'luminous-interactivity/luminous-interactivity.php' );
if ( is_wp_error( $activation ) ) {
    throw new RuntimeException( $activation->get_error_message() );
}
$post_id = wp_insert_post(
    array(
        'post_title'   => 'Spoiler acceptance fixture',
        'post_status'  => 'publish',
        'post_author'  => $install['user_id'],
        'post_content' => file_get_contents( getenv( 'SPOILER_FIXTURE_DIR' ) . '/post.html' ),
    ),
    true
);
if ( ! is_int( $post_id ) || $post_id <= 0 ) {
    throw new RuntimeException( 'Could not create the spoiler fixture post.' );
}
file_put_contents( __DIR__ . '/post-id', (string) $post_id );
$empty_id = wp_insert_post(
    array(
        'post_title'   => 'Spoiler toc empty fixture',
        'post_status'  => 'publish',
        'post_author'  => $install['user_id'],
        'post_content' => "<h2>[spoiler]ONLY_HIDDEN_HEADING[/spoiler]</h2>\n"
            . '<details class="wp-block-node-spoiler"><summary>ネタバレ</summary><div class="node-spoiler-block__content"><h2>NESTED_HIDDEN_HEADING</h2></div></details>',
    ),
    true
);
if ( ! is_int( $empty_id ) || $empty_id <= 0 ) {
    throw new RuntimeException( 'Could not create the empty TOC fixture post.' );
}
file_put_contents( __DIR__ . '/empty-id', (string) $empty_id );
PHP

php "$work/bootstrap.php"
test -s "$work/post-id"
export SPOILER_TEST_URL="http://$address/?p=$(cat "$work/post-id")"
export SPOILER_EMPTY_TOC_URL="http://$address/?p=$(cat "$work/empty-id")"
php -S "$address" -t "$site" > "$work/server.log" 2>&1 &
server=$!

ready=false
for (( i=0; i<30; i++ )); do
  if kill -0 "$server" 2>/dev/null && curl -fsS "$SPOILER_TEST_URL" > "$work/page.html" 2>/dev/null &&
    grep -q 'Spoiler acceptance fixture' "$work/page.html" &&
    curl -fsS "http://$address/wp-content/uploads/preview2.png" > "$work/image.png" 2>/dev/null &&
    cmp -s "$work/image.png" "$SPOILER_FIXTURE_DIR/preview2.png"; then
    ready=true
    break
  fi
  sleep 1
done
if [[ "$ready" != true ]]; then
  cat "$work/server.log" >&2
  exit 1
fi

node --test --test-reporter=tap scripts/spoiler-browser.test.mjs | tee "$work/results.tap"
grep -qx '# pass 6' "$work/results.tap"
grep -qx '# fail 0' "$work/results.tap"
grep -qx '# skipped 0' "$work/results.tap"
