<?php
use UOP\Core\{CorrelationId, PublicId};
use UOP\Domain\Organization\OrgScope;
use UOP\Infrastructure\Database\{OutboxRepository, WpdbConnection};
use UOP\Infrastructure\Queue\OutboxDispatcher;
global $wpdb;
echo 'plugin active: ' . var_export(is_plugin_active('uop-core/uop-core.php'), true) . "\n";
echo 'uop_outbox_sweep handler registered (kernel booted): ' . var_export((bool) has_action('uop_outbox_sweep'), true) . "\n";
echo 'as_enqueue_async_action exists: ' . var_export(function_exists('as_enqueue_async_action'), true) . "\n";
echo 'as_schedule_recurring_action exists: ' . var_export(function_exists('as_schedule_recurring_action'), true) . "\n";
$db = new WpdbConnection($wpdb); $prefix = $wpdb->prefix . 'uop_';
$outbox = new OutboxRepository($db, $prefix);
$scope = new OrgScope((int) get_option('uop_default_organization_id'));
for ($i = 1; $i <= 3; ++$i) {
    $outbox->append($scope, PublicId::generate(), 'person', $i, 'person.created', CorrelationId::generate(), array('public_id' => PublicId::generate()->to_string()));
}
echo 'pending outbox events before sweep: ' . count($outbox->pending($scope)) . "\n";
do_action('uop_outbox_sweep');
if (function_exists('as_get_scheduled_actions')) {
    echo 'recurring sweep scheduled: ' . var_export(as_next_scheduled_action('uop_outbox_sweep', array(), 'uop'), true) . "\n";
    $ids = as_get_scheduled_actions(array('hook' => 'uop_outbox_consume', 'status' => 'pending', 'per_page' => 100), 'ids');
    echo 'uop_outbox_consume actions queued for ' . count($outbox->pending($scope)) . ' pending events: ' . count($ids) . "\n";
} else {
    echo "no queue engine present -> sweep returned without doing anything\n";
}
echo 'pending outbox events after sweep: ' . count($outbox->pending($scope)) . "\n";
