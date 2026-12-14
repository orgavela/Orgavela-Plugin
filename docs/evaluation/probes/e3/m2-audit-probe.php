<?php
require '/tmp/claude-0/s/740749799079/scratchpad/wt/e3b/vendor/autoload.php';
function wp_json_encode($v, $f = 0) { return json_encode($v, $f); }
use UOP\Application\Policy\{Actor, PolicyObject};
use UOP\Core\{CorrelationId, PublicId};
use UOP\Domain\Organization\OrgScope;
use UOP\Infrastructure\Database\{AuditWriter, OutboxRepository};
$db = new class implements UOP\Infrastructure\Database\Connection { public array $log = []; public function identity(): object { return $this; } public function apply_schema(string $ddl, string $lock_name): void {} public function execute(string $sql, array $args = []): int { $this->log[] = end($args); return 1; } public function rows(string $sql, array $args = []): array { return []; } };
$scope = new OrgScope(1); $obj = new PolicyObject(1,'person',40,40);
try { (new AuditWriter($db,'wp_uop_'))->append($scope,new Actor(5),'profile.updated',$obj,'success',CorrelationId::generate(),null,['status'=>['allergy'=>'Erdnuss, Notfallmedikament: Epipen']]); echo "AUDIT accepted nested payload: ", end($db->log), "\n"; }
catch (Throwable $e) { echo 'AUDIT rejected: ', get_class($e), "\n"; }
try { (new AuditWriter($db,'wp_uop_'))->append($scope,new Actor(5),'profile.updated',$obj,'success',CorrelationId::generate(),null,['status'=>'Erdnuss allergie']); echo "AUDIT accepted free text\n"; }
catch (Throwable $e) { echo 'AUDIT string control rejected: ', get_class($e), "\n"; }
try { (new OutboxRepository($db,'wp_uop_'))->append($scope,PublicId::generate(),'person',40,'profile.updated',CorrelationId::generate(),['status'=>['allergy'=>'x']]); echo "OUTBOX accepted nested payload\n"; }
catch (Throwable $e) { echo 'OUTBOX rejected: ', get_class($e), "\n"; }
