#!/bin/bash
#
# Runs all integration tests in three processes, each with a database of its own, as the CI does. The leak test takes most of the time, and as long again for each content type,
# so it asks for info pages and for news beside everything else. The last filter is the opposite of the two others, so no test can be missing.
#
# Call it in the plugin folder inside of the test environment: bash tests/in-parts.sh phpunit.xml.dist

config=${1:?Name the configuration.}
logs=$(mktemp -d)

wp eval 'foreach ( array( "tests_info_pages", "tests_news" ) as $name ) { $GLOBALS["wpdb"]->query( "CREATE DATABASE IF NOT EXISTS $name" ) || exit( 1 ); }' || exit 1

# Runs a part of the leak test and keeps what it says. PHPUnit is content if a filter fits nothing, such as after a new name for a content type.
beside() {
	WORDPRESS_DB_NAME="tests_$1" vendor/bin/phpunit -c "$config" --do-not-cache-result --filter "$2" > "$logs/$1" 2>&1 && grep -q '^OK' "$logs/$1"
}

beside info_pages '/LeakTest.*"info pages/' &
info_pages=$!
beside news '/LeakTest.*"news/' &
news=$!
vendor/bin/phpunit -c "$config" --do-not-cache-result --filter '/^(?!.*LeakTest.*"(info pages|news))/'
failed=$?
wait "$info_pages" || failed=1
wait "$news" || failed=1

for part in info_pages news; do
	echo "Leak test, $part:"
	cat "$logs/$part"
done
exit "$failed"
