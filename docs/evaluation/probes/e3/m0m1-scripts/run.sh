#!/bin/sh
# Review probe runner (inside disposable container).
W="wp --allow-root --path=/wp"
tables() { $W eval 'global $wpdb; echo count($wpdb->get_col("SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME LIKE \"" . $argv_prefix . "%\"")), "\n";' 2>&1; }
count_tables() { $W eval "global \$wpdb; echo count(\$wpdb->get_col(\"SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND LEFT(TABLE_NAME, \" . strlen('$1') . \") = '$1'\")), PHP_EOL;" 2>&1; }

echo "== C1 CLI activation on unsupported environment (MyISAM options table)"
$W eval 'global $wpdb; $wpdb->query("ALTER TABLE {$wpdb->options} ENGINE=MyISAM");'
$W plugin activate uop-core; echo "C1.exit=$?"
$W plugin is-active uop-core; echo "C1.is_active_exit=$? (0=active)"
echo "C1.uop_tables=$(count_tables uop_ci_uop_)"
$W eval 'global $wpdb; echo "C1.uop_options=", count($wpdb->get_col("SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE \"uop\\_%\"")), PHP_EOL;'
$W eval 'global $wpdb; $wpdb->query("ALTER TABLE {$wpdb->options} ENGINE=InnoDB");'

echo "== C2 activation without vendor/"
mkdir -p /wp/wp-content/plugins/uop-novendor && cp uop-core.php /wp/wp-content/plugins/uop-novendor/uop-core.php
$W plugin activate uop-novendor; echo "C2.exit=$?"
$W plugin is-active uop-novendor; echo "C2.is_active_exit=$? (0=active)"
rm -rf /wp/wp-content/plugins/uop-novendor

echo "== C3 direct CLI execution of entry file"
php uop-core.php; echo "C3.exit=$? output-above-should-be-empty"

echo "== P probes"
$W eval-file tests/probe/probe.php 2>&1 | grep -v "^$" | tail -n 80

echo "== C4 activation, per-request query footprint, deactivation"
$W config set SAVEQUERIES true --raw >/dev/null
$W plugin activate uop-core; echo "C4.activate_exit=$?"
$W eval 'global $wpdb; $n=0; $info=0; foreach ($wpdb->queries as $q) { if (preg_match("/information_schema|VERSION\(\)|uop_/i", $q[0])) { $n++; } if (preg_match("/information_schema|VERSION\(\)/i", $q[0])) { $info++; } } echo "C4.uop_queries_per_cli_request=$n (env-gate=$info) of total ", count($wpdb->queries), PHP_EOL;'
$W eval 'global $wpdb; foreach ($wpdb->queries as $q) { if (preg_match("/information_schema|VERSION\(\)|uop_/i", $q[0])) { echo "  Q: ", substr(preg_replace("/\s+/", " ", $q[0]), 0, 110), PHP_EOL; } }' | head -30
$W plugin deactivate uop-core; echo "C4.deactivate_exit=$?"
echo "C4.tables_after_deactivate=$(count_tables uop_ci_uop_)"
$W eval 'global $wpdb; echo "C4.org_rows_after_deactivate=", $wpdb->get_var("SELECT COUNT(*) FROM {$wpdb->prefix}uop_organizations"), PHP_EOL;'
ls uninstall.php 2>&1 | head -1; grep -rn "register_uninstall_hook" uop-core.php src | head -2; echo "C4.uninstall_hook_grep_done"

echo "== C5 multisite network activation"
$W core multisite-convert --title=UOP-Network >/dev/null 2>&1; echo "C5.convert_exit=$?"
$W site create --slug=sub1 --porcelain; echo "C5.site_create_exit=$?"
$W plugin activate uop-core --network; echo "C5.network_activate_exit=$?"
echo "C5.subsite_tables_after_network_activation=$(count_tables uop_ci_2_uop_)"
$W --url=http://127.0.0.1:8080/sub1/ eval 'echo "C5.subsite_request blog=", get_current_blog_id(), PHP_EOL;'
echo "C5.subsite_tables_after_first_subsite_request=$(count_tables uop_ci_2_uop_)"
echo "== END"
