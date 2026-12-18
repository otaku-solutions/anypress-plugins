#!/usr/bin/env bash
# AnyPress Client's branch merges on a real Dolt database (scripts/dolt/compose.yml): a preview edits pages and
# settings while live takes orders, gains a user and edits the same page elsewhere; the review changes nothing; the
# merge keeps both sides' work; a field both sides changed waits for a decision; live's orders come down into a
# preview. Needs Docker and the client's vendor/ (composer install in packages/anypress-client).
# Prints one line per check; exits 1 when one fails.
set -euo pipefail
cd "$(dirname "$0")"
export COMPOSE_PROJECT_NAME=anypress-branches-check
FAILED=0
ok() { echo "ok   $*"; }
fail() { echo "FAIL $*"; FAILED=1; }
check() { local name=$1 got=$2 want=$3; if grep -qF -- "$want" <<< "$got"; then ok "$name"; else fail "$name: wanted $want, got $got"; fi; }
cleanup() { docker compose down -v >/dev/null 2>&1 || true; }
trap cleanup EXIT

docker compose up -d --wait --wait-timeout 300 >/dev/null 2>&1 || { docker compose ps -a; docker compose logs --tail 60; exit 1; }
# wp on live; on="<branch>" wp ... runs on a branch (the database name carries it, as Dolt reads it).
wp() { docker compose exec -T -e WORDPRESS_DB_NAME="wordpress${on:+/$on}" cli wp --path=/var/www/html "$@"; }
sql() { wp db query "$1" --skip-column-names; }
field() { wp post get "$(wp post list --post_type=page --name="$1" --field=ID)" --field="$2"; }
setting() { wp option get anypress_check --format=json; }
orders() { sql "SELECT COUNT(*) FROM wp_check_orders"; }

wp core install --url=http://localhost --title='Branches Check' --admin_user=admin --admin_password=check-admin-password \
    --admin_email=admin+branches-check@otakusolutions.io --skip-email >/dev/null
wp plugin activate anypress-client >/dev/null
sql "CREATE TABLE wp_check_orders (id INT AUTO_INCREMENT PRIMARY KEY, total INT NOT NULL)" >/dev/null
wp option add anypress_check '{"currency":"USD","tax":{"on":false,"rate":0}}' --format=json >/dev/null
wp post create --post_type=page --post_name=about --post_title=About --post_excerpt='' \
    --post_content='<!-- wp:paragraph --><p>Old words</p><!-- /wp:paragraph -->' --post_status=publish --user=admin >/dev/null
sql "CALL DOLT_COMMIT('-Am', 'Store moved to History'); CALL DOLT_BRANCH('spring')" >/dev/null

# The preview: new words on About, a new page, the currency.
on=spring wp post update "$(on=spring wp post list --post_type=page --name=about --field=ID)" --post_content='<!-- wp:paragraph --><p>New words</p><!-- /wp:paragraph -->' --user=admin >/dev/null
on=spring wp post create --post_type=page --post_name=spring --post_title='Spring Sale' --post_status=publish --user=admin >/dev/null
on=spring wp option update anypress_check '{"currency":"EUR","tax":{"on":false,"rate":0}}' --format=json >/dev/null
# Live meanwhile: three orders, a customer, a summary on About, tax turned on.
sql "INSERT INTO wp_check_orders (total) VALUES (10), (20), (30)" >/dev/null
wp user create shopper shopper@anypress.example --role=subscriber >/dev/null
wp post update "$(wp post list --post_type=page --name=about --field=ID)" --post_excerpt='Who we are' --user=admin >/dev/null
wp option update anypress_check '{"currency":"USD","tax":{"on":true,"rate":0}}' --format=json >/dev/null

review=$(wp anypress branches review --from=spring)
check "the review lists what comes in" "$review" '"table": "posts"'
check "the review needs no decision" "$review" '"decisions": []'
check "the review settles About and the setting by the rules" "$review" 'both kept'
check "the review changes nothing on live" "$(field about post_content)" 'Old words'
pin=$(jq -r '.pinned.into + ":" + .pinned.from' <<< "$review")

sql "INSERT INTO wp_check_orders (total) VALUES (40)" >/dev/null
check "a merge pinned to an older review is refused" "$(wp anypress branches merge --from=spring --pin="$pin" 2>&1 || true)" 'A branch changed since the review'

check "the merge goes through" "$(wp anypress branches merge --from=spring --message='Spring pages' 2>&1)" 'Success: Merged as'
check "About has the preview's words" "$(field about post_content)" 'New words'
check "and live's summary" "$(field about post_excerpt)" 'Who we are'
check "the new page is live" "$(field spring post_title)" 'Spring Sale'
check "the setting has the preview's currency and live's tax" "$(setting)" '"currency":"EUR","tax":{"on":true'
check "every order is kept" "$(orders)" '4'
check "the customer is kept" "$(wp user get shopper --field=user_email)" 'shopper@anypress.example'
check "the merge is in History" "$(sql "SELECT message FROM dolt_log ORDER BY commit_order DESC LIMIT 1")" 'Spring pages'

# Both sides change About's title: a decision, with live's title in the suggested version.
sql "CALL DOLT_BRANCH('title')" >/dev/null
on=title wp post update "$(on=title wp post list --post_type=page --name=about --field=ID)" --post_title='Our Story' --user=admin >/dev/null
wp post update "$(wp post list --post_type=page --name=about --field=ID)" --post_title='About Us' --user=admin >/dev/null
review=$(wp anypress branches review --from=title)
check "the same field changed on both sides waits for a person" "$review" 'Both sides changed the same field.'
key=$(jq -r '.decisions[0].key' <<< "$review")
check "a merge with the decision unanswered is refused" "$(wp anypress branches merge --from=title 2>&1 || true)" "Needs a decision: $key"
check "and changes nothing" "$(field about post_title)" 'About Us'
check "answered, it goes through" "$(wp anypress branches merge --from=title --resolve="$key=theirs" 2>&1)" 'Success: Merged as'
check "with the chosen title" "$(field about post_title)" 'Our Story'

# Live into a preview: the orders and the customer come down, the preview's work stays.
sql "CALL DOLT_BRANCH('autumn', 'spring')" >/dev/null
on=autumn wp option update blogdescription 'Autumn is coming' >/dev/null
check "a preview starts without live's new orders" "$(on=autumn orders)" '0'
wp anypress branches review --into=autumn --from=main >/dev/null
before=$(sql "SELECT HASHOF('autumn')")
wp anypress branches review --into=autumn --from=main >/dev/null
check "reviewing a merge with nothing to settle moves nothing" "$(sql "SELECT HASHOF('autumn')")" "$before"
check "bringing live into a preview goes through" "$(wp anypress branches merge --into=autumn --from=main --message='Brought in live' 2>&1)" 'Success: Merged as'
check "live's orders are in the preview" "$(on=autumn orders)" '4'
check "the preview keeps its own work" "$(on=autumn wp option get blogdescription)" 'Autumn is coming'

[ "$FAILED" = 0 ] && echo "Branches check passed"
exit "$FAILED"
