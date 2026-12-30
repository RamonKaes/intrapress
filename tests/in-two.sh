#!/bin/bash
#
# Runs all integration tests in two processes, each with a database of its own, as the CI does. The leak test takes most of the time, and longer with each content type,
# so it asks for info pages beside everything else. The second filter is the opposite of the first, so no test can be missing.
#
# Call it in the plugin folder inside of the test environment: bash tests/in-two.sh phpunit.xml.dist

config=${1:?Name the configuration.}
log=$(mktemp)

wp eval 'exit( $GLOBALS["wpdb"]->query( "CREATE DATABASE IF NOT EXISTS tests_beside" ) ? 0 : 1 );' || exit 1
WORDPRESS_DB_NAME=tests_beside vendor/bin/phpunit -c "$config" --do-not-cache-result --filter '/LeakTest.*"info pages/' > "$log" 2>&1 &
beside=$!
vendor/bin/phpunit -c "$config" --do-not-cache-result --filter '/^(?!.*LeakTest.*"info pages)/'
first=$?
wait "$beside"
second=$?

echo 'Info pages in the leak test:'
cat "$log"
exit $(( first || second ))
