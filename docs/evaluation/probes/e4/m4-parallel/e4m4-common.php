<?php
/**
 * E4/M4 evaluation probe helper (not part of the product, never commit).
 * Builds the M4 application services exactly like tests/Integration/M4RegistrationTest::fixture().
 */
use UOP\Application\Event\EventService;
use UOP\Application\Form\FormService;
use UOP\Application\Policy\PolicyService;
use UOP\Application\Registration\{RegistrationService, RegistrationConfigurationService, RegistrationTransitionService, CapacityAllocationService, CapacityLifecycleService, EventCancellationService, RegistrationFactsService, RegistrationEligibilityService, EmailVerificationService};
use UOP\Core\TransactionManager;
use UOP\Domain\Registrations\RegistrationStateMachine;
use UOP\Infrastructure\Database\{AssignmentRepository, AuditWriter, CapacityRepository, DelegationRepository, EventRepository, FormRepository, OccurrenceRepository, OutboxRepository, PersonRepository, RegistrationRepository, WaitlistRepository, EventCancellationRepository, RegistrationFactsRepository, WpdbConnection};

/**
 * @param callable(int,string):bool $caps Capability resolver.
 * @return array<string,mixed>
 */
function e4m4_services( WpdbConnection $db, string $prefix, callable $caps ): array {
	$people = new PersonRepository( $db, $prefix );
	$deleg  = new DelegationRepository( $db, $prefix );
	$assign = new AssignmentRepository( $db, $prefix );
	$policy = new PolicyService( $people, $deleg, $assign, $caps );
	$tx     = new TransactionManager( $db, static function ( int $n ): void { usleep( $n ); }, static function ( \Throwable $e ): void {} );
	$audit  = new AuditWriter( $db, $prefix );
	$outbox = new OutboxRepository( $db, $prefix );
	$elig   = static fn () => new RegistrationEligibilityService( new RegistrationRepository( $db, $prefix ), new RegistrationFactsService( new RegistrationFactsRepository( $db, $prefix ), $policy ) );
	return array(
		'people'       => $people,
		'delegations'  => $deleg,
		'assignments'  => $assign,
		'policy'       => $policy,
		'tx'           => $tx,
		'audit'        => $audit,
		'outbox'       => $outbox,
		'form'         => new FormService( new FormRepository( $db, $prefix ), $policy, $tx, $audit, $outbox ),
		'event'        => new EventService( new EventRepository( $db, $prefix ), new OccurrenceRepository( $db, $prefix ), $policy, $tx, $audit, $outbox ),
		'config'       => new RegistrationConfigurationService( $db, $prefix, $policy, $tx, $audit, $outbox ),
		'submit'       => new RegistrationService( new RegistrationRepository( $db, $prefix ), $policy, $tx, $audit, $outbox, new RegistrationFactsService( new RegistrationFactsRepository( $db, $prefix ), $policy ), $people ),
		'verification' => new EmailVerificationService( new RegistrationRepository( $db, $prefix ), $policy, $tx, $audit, $outbox ),
		'lifecycle'    => new CapacityLifecycleService( new WaitlistRepository( $db, $prefix ), new CapacityRepository( $db, $prefix ), new RegistrationStateMachine(), $policy, $tx, $audit, $outbox, $elig() ),
		'cancel_event' => new EventCancellationService( new EventCancellationRepository( $db, $prefix ), new RegistrationStateMachine(), $policy, $tx, $audit, $outbox ),
		'capacity'     => new CapacityAllocationService( new CapacityRepository( $db, $prefix ), new RegistrationRepository( $db, $prefix ), new RegistrationStateMachine(), $policy, $tx, $audit, $outbox, $elig() ),
		'transition'   => new RegistrationTransitionService( new RegistrationRepository( $db, $prefix ), new RegistrationStateMachine(), $policy, $tx, $audit, $outbox ),
	);
}
