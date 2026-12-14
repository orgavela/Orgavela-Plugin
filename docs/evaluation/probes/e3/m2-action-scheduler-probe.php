<?php
// Reviewer probe (E3b): production sweep path with the bundled Action Scheduler 3.9.3 actually loaded.
use UOP\Core\{CorrelationId, PublicId};
use UOP\Domain\Organization\OrgScope;
use UOP\Infrastructure\Database\{OutboxRepository, WpdbConnection};
global $wpdb;
$db = new WpdbConnection($wpdb); $prefix = $wpdb->prefix . 'uop_';
$scope = new OrgScope((int) get_option('uop_default_organization_id'));
$outbox = new OutboxRepository($db, $prefix);
$db->execute('DELETE FROM %i WHERE organization_id = %d', [$prefix . 'domain_events', $scope->id]);
for ($i = 0; $i < 5; ++$i) $outbox->append($scope, PublicId::generate(), 'person', $i + 1, 'person.created', CorrelationId::generate(), ['status' => 'active']);
$queued = static fn(): int => count(as_get_scheduled_actions(['hook' => 'uop_outbox_consume', 'status' => ActionScheduler_Store::STATUS_PENDING, 'per_page' => 100], 'ids'));
$published = static fn(): int => (int) $db->rows('SELECT COUNT(id) AS c FROM %i WHERE organization_id = %d AND published_at IS NOT NULL', [$prefix . 'domain_events', $scope->id])[0]['c'];
echo 'AS store: ', get_class(ActionScheduler::store()), "\n";
echo 'recurring sweep scheduled: ', var_export(false !== as_next_scheduled_action('uop_outbox_sweep', [], 'uop'), true), "\n";
echo 'pending outbox events: ', count($outbox->pending($scope)), "\n";
for ($round = 1; $round <= 3; ++$round) {
    do_action('uop_outbox_sweep');
    echo "sweep $round: consume actions queued = ", $queued();
    do_action('uop_outbox_sweep');
    echo ', after immediate 2nd sweep = ', $queued();
    $processed = ActionScheduler::runner()->run();
    echo ", runner processed = $processed, events published total = ", $published(), "\n";
}
