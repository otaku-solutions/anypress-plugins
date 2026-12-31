#!/usr/bin/env bash
# AnyPress Client's History and Undo on a real Dolt database (scripts/dolt/compose.yml): edits make named save points
# that leave orders out, Undo puts one back without touching orders, a conflicting undo is refused, an undo of a shop
# product's change is refused, the hourly save,
# the nightly clean-up, MariaDB-style defaults and the Tools > History page. Needs Docker and the client's vendor/
# (composer install in packages/anypress-client). Prints one line per check; exits 1 when one fails.
set -euo pipefail
cd "$(dirname "$0")"
export COMPOSE_PROJECT_NAME=anypress-history-check
FAILED=0
ok() { echo "ok   $*"; }
fail() { echo "FAIL $*"; FAILED=1; }
check() { local name=$1 got=$2 want=$3; if grep -qF -- "$want" <<< "$got"; then ok "$name"; else fail "$name: wanted $want, got $got"; fi; }
cleanup() { docker compose down -v >/dev/null 2>&1 || true; }
trap cleanup EXIT

docker compose up -d --wait --wait-timeout 300 >/dev/null 2>&1 || { docker compose ps -a; docker compose logs --tail 60; exit 1; }
wp() { docker compose exec -T cli wp --path=/var/www/html "$@"; }
step() { wp eval-file /check.php "$@"; }
sql() { wp db query "$1" --skip-column-names; }

wp core install --url=http://localhost --title='History Check' --admin_user=admin --admin_password=check-admin-password \
    --admin_email=admin+history-check@otakusolutions.io --skip-email >/dev/null
wp plugin activate anypress-client >/dev/null
sql "CREATE TABLE wp_check_orders (id INT AUTO_INCREMENT PRIMARY KEY, total INT NOT NULL); CALL DOLT_COMMIT('-Am', 'Store moved to History')" >/dev/null

# Edits by the admin, with a shopper's order between them.
id=$(wp post create --post_type=page --post_name=about --post_title=About --post_content='<!-- wp:paragraph --><p>One</p><!-- /wp:paragraph -->' --post_status=publish --user=admin --porcelain)
sql "INSERT INTO wp_check_orders (total) VALUES (10)" >/dev/null
wp post update "$id" --post_content='<!-- wp:paragraph --><p>Two</p><!-- /wp:paragraph -->' --user=admin >/dev/null
sql "INSERT INTO wp_check_orders (total) VALUES (20)" >/dev/null

check "each edit is a save point named after it, with who made it" "$(step points)" 'Edited the page “About” / admin'
tables=$(step tables 'Edited the page')
check "a save point holds the page" "$tables" 'wp_posts'
grep -q check_orders <<< "$tables" && fail "a save point holds orders: $tables" || ok "a save point leaves orders out"

# An unsaved change to the same table on another page (the editor's lock when a page is opened) doesn't block an undo.
other=$(wp post create --post_type=page --post_title=Other --post_status=publish --user=admin --porcelain)
sql "INSERT INTO wp_postmeta (post_id, meta_key, meta_value) VALUES ($other, '_edit_lock', '1:1')" >/dev/null
check "undo an edit" "$(step undo 'Edited the page “About”')" 'UNDO ok'
check "the page is back and both orders are kept" "$(step state)" '{"about":"One","orders":2}'
check "the undo is a save point too" "$(step points)" 'Revert'
check "undo the undo" "$(step undo 'Revert')" 'UNDO ok'
check "the edit is back" "$(step state)" '"about":"Two"'

wp post update "$id" --post_content='<!-- wp:paragraph --><p>Three</p><!-- /wp:paragraph -->' --user=admin >/dev/null
wp post update "$id" --post_title='About Us' --post_content='<!-- wp:paragraph --><p>Four</p><!-- /wp:paragraph -->' --user=admin >/dev/null
three=$(sql "SELECT commit_hash FROM dolt_log WHERE message LIKE 'Edited the page “About”%' ORDER BY commit_order DESC LIMIT 1")
check "an undo a later edit depends on is refused" "$(wp eval "echo 'UNDO ' . ((new AnyPressClient\Features\History())->undo('$three') ?? 'ok');")" 'a later change touched the same things'
check "and changes nothing" "$(step state)" '"about":"Four"'
check "hourly saves are not undone" "$(step undo 'Store moved')" 'not undone'

# A shop product's prices and stock live in FluentCart's own tables, outside the save points: an undo never splits one.
product=$(wp post create --post_type=fluent-products --post_title=Mug --post_status=publish --user=admin --porcelain)
wp post update "$product" --post_title='Big Mug' --user=admin >/dev/null
check "an undo of a change to a shop product is refused" "$(step undo 'Edited the fluent-products “Big Mug”')" 'shop product'
check "and the product stays as it is" "$(sql "SELECT post_title FROM wp_posts WHERE ID = $product")" 'Big Mug'
# A save point that changed only a product's meta, for a product deleted since: still the product's change.
sql "INSERT INTO wp_postmeta (post_id, meta_key, meta_value) VALUES ($product, '_check_price', '5'); CALL DOLT_COMMIT('-Am', 'Product meta check')" >/dev/null
meta_point=$(sql "SELECT commit_hash FROM dolt_log WHERE message = 'Product meta check'")
sql "DELETE FROM wp_postmeta WHERE post_id = $product AND meta_key <> '_check_price'; DELETE FROM wp_posts WHERE ID = $product; CALL DOLT_COMMIT('-Am', 'Product deleted')" >/dev/null
check "an undo of a deleted product's meta change is refused" "$(wp eval "echo 'UNDO ' . ((new AnyPressClient\Features\History())->undo('$meta_point') ?? 'ok');")" 'shop product'

check "the hourly save leaves nothing unsaved" "$(step hourly)" 'UNSAVED 0'
check "the nightly clean-up keeps the history" "$(step nightly)" 'KEPT ok'
check "MariaDB-style defaults let an insert leave a NOT NULL column out" "$(step defaults)" 'insert=ok'
check "Tools > History lists the save points with Undo" "$(step page)" 'PAGE ok'

[ "$FAILED" = 0 ] && echo "History check passed"
exit "$FAILED"
