#!/bin/sh
W="wp --allow-root --path=/wp"
echo "== T1 demonstration tests (expected RED)"
php vendor/bin/phpunit -c phpunit.integration.xml --filter ReviewProbeTest 2>&1 | grep -v "wp_update_\|wp_version_check" | tail -40
echo "== T2 Action Scheduler availability with plugin active"
$W plugin activate uop-core 2>&1 | grep -E "Success|Error"
$W eval 'echo "T2.as_enqueue_async_action=", var_export(function_exists("as_enqueue_async_action"), true), " ActionScheduler_class=", var_export(class_exists("ActionScheduler", false), true), " as_tables=", count($GLOBALS["wpdb"]->get_col("SHOW TABLES LIKE \"%actionscheduler%\"")), PHP_EOL;' 2>&1 | grep T2
echo "== T3 direct HTTP access to plugin files"
php -S 127.0.0.1:8099 -t /wp >/tmp/srv.log 2>&1 &
sleep 2
for p in uop-core.php src/Core/SystemClock.php src/Core/Bootstrap.php src/Infrastructure/Database/WpdbConnection.php schema/manifest.json composer.lock vendor/autoload.php vendor/woocommerce/action-scheduler/action-scheduler.php; do
  php -r '$c=stream_context_create(["http"=>["ignore_errors"=>true,"timeout"=>5]]); $b=@file_get_contents("http://127.0.0.1:8099/wp-content/plugins/uop-core/".$argv[1],false,$c); echo "T3 ", str_pad($argv[1],62), " ", ($http_response_header[0]??"no-response"), " bytes=", strlen((string)$b), " ", substr(preg_replace("/\s+/"," ",strip_tags((string)$b)),0,150), PHP_EOL;' "$p"
done
echo "== END"
