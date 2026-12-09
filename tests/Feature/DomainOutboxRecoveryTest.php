<?php

use App\Console\Commands\DispatchBroadcasts;
use App\Domain\Events\AggregateEventNotReady;
use App\Domain\Events\DomainEventConsumers;
use App\Domain\Events\DomainEventRecovery;
use App\Domain\Events\ProcessDomainEvent;
use App\Domain\Inventory\IngredientNotificationConsumer;
use App\Domain\Inventory\InventoryEventConsumer;
use App\Domain\Orders\OrderEventConsumer;
use App\Domain\Orders\OrderNotificationConsumer;
use App\Domain\Orders\OrderProjectionConsumer;
use App\Domain\Orders\RecordCashPayment;
use App\Domain\Orders\SubmitOrder;
use App\Domain\Orders\TransitionOrder;
use App\Jobs\DeliverBroadcast;
use App\Jobs\DeliverDomainEvent;
use App\Models\InventoryItem;
use App\Models\Product;
use App\Models\User;
use Illuminate\Contracts\Queue\Factory;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

beforeEach(function () {
    Queue::fake();
    $this->freezeTime();
});

function recoveryEvent(int $version = 1, ?int $aggregateId = null): string
{
    $id = (string) Str::uuid();
    DB::table('domain_outbox')->insert([
        'id' => $id, 'event_name' => 'RecoveryProbe', 'schema_version' => 1,
        'aggregate_type' => 'recovery-probe', 'aggregate_id' => $aggregateId ?? random_int(1, 1000000000),
        'aggregate_version' => $version, 'correlation_id' => $id, 'payload' => '{}', 'occurred_at' => now(),
    ]);

    return $id;
}

function recoveryRow(string $id): object
{
    return DB::table('domain_outbox')->where('id', $id)->first();
}

function recoveryJob(string $id): DeliverDomainEvent
{
    Artisan::call('domain:dispatch-outbox');
    $deliveryId = recoveryRow($id)->active_delivery_id;
    expect($deliveryId)->not->toBeNull();

    return new DeliverDomainEvent($id, $deliveryId);
}

function runRecoveryJob(DeliverDomainEvent $job): void
{
    $job->handle(app(ProcessDomainEvent::class), app(DomainEventRecovery::class));
}

function recoveryReceipts(string $eventId, array $consumers = DomainEventConsumers::NAMES): void
{
    foreach ($consumers as $consumer) {
        DB::table('domain_event_receipts')->insert(['event_id' => $eventId, 'consumer' => $consumer, 'processed_at' => now()]);
    }
}

test('three exhausted cycles wait one then five minutes and quarantine without losing recovery history', function () {
    Log::spy();
    $id = recoveryEvent();
    $jobs = [];

    foreach ([60, 300, null] as $index => $delay) {
        $job = recoveryJob($id);
        $jobs[] = $job;
        $job->failed(new RuntimeException('Permanent consumer error'));
        $row = recoveryRow($id);
        expect($row->failed_cycles)->toBe($index + 1)
            ->and($row->active_delivery_id)->toBeNull()
            ->and($row->last_failed_consumer)->toBe(InventoryEventConsumer::class)
            ->and($row->last_error)->toBe('Permanent consumer error');

        // A duplicate job's terminal callback cannot consume a second cycle.
        $job->failed(new RuntimeException('Late duplicate error'));
        expect(recoveryRow($id)->failed_cycles)->toBe($index + 1)
            ->and(recoveryRow($id)->last_error)->toBe('Permanent consumer error');

        if ($delay !== null) {
            expect($row->next_attempt_at)->toBe(now()->addSeconds($delay)->toDateTimeString());
            $this->travel($delay - 1)->seconds();
            Artisan::call('domain:dispatch-outbox');
            runRecoveryJob($job);
            app(ProcessDomainEvent::class)->process($id);
            expect(recoveryRow($id)->attempts)->toBe($index + 1)
                ->and(DB::table('domain_event_receipts')->count())->toBe(0);
            $this->travel(1)->seconds();
        }
    }

    expect(recoveryRow($id)->quarantined_at)->not->toBeNull();
    $this->travel(2)->days();
    Artisan::call('domain:dispatch-outbox');
    foreach ($jobs as $job) {
        runRecoveryJob($job);
    }
    app(ProcessDomainEvent::class)->process($id);
    expect(recoveryRow($id)->attempts)->toBe(3)
        ->and(recoveryRow($id)->processed_at)->toBeNull()
        ->and(DB::table('domain_event_receipts')->count())->toBe(0);
    Log::shouldHaveReceived('warning')->times(3);
    Log::shouldHaveReceived('error')->once();
});

test('lost job redispatch reuses the delivery ID without consuming failure cycles', function () {
    $id = recoveryEvent();
    $first = recoveryJob($id);
    $this->travel(61)->seconds();
    $second = recoveryJob($id);
    expect($second->deliveryId)->toBe($first->deliveryId)
        ->and(recoveryRow($id)->attempts)->toBe(2)
        ->and(recoveryRow($id)->failed_cycles)->toBe(0);
    runRecoveryJob($second);
    runRecoveryJob($first);
    $first->failed(new RuntimeException('Stale failure after success'));
    expect(recoveryRow($id)->processed_at)->not->toBeNull()
        ->and(recoveryRow($id)->last_error)->toBeNull()
        ->and(DB::table('domain_event_receipts')->count())->toBe(5);
});

test('enqueue failure rolls back dispatch bookkeeping for both initial and lost deliveries', function (bool $redispatch) {
    $id = recoveryEvent();
    if ($redispatch) {
        recoveryJob($id);
        $this->travel(61)->seconds();
    }
    $before = recoveryRow($id);
    Queue::swap(Mockery::mock(Factory::class, function ($mock) {
        $mock->shouldReceive('connection')->with('redis')->andThrow(new RuntimeException('Redis unavailable'));
    }));

    expect(fn () => Artisan::call('domain:dispatch-outbox'))->toThrow(RuntimeException::class, 'Redis unavailable');
    expect(recoveryRow($id))->toEqual($before);
})->with([false, true]);

test('ordering dependencies do not consume cycles and unblock per consumer while other aggregates continue', function () {
    $previous = recoveryEvent(1, 123);
    $id = recoveryEvent(2, 123);
    $other = recoveryEvent();
    $job = recoveryJob($id);
    runRecoveryJob($job);
    expect(recoveryRow($id)->failed_cycles)->toBe(0)
        ->and(recoveryRow($id)->blocked_event_id)->toBe($previous)
        ->and(recoveryRow($id)->blocked_consumer)->toBe(InventoryEventConsumer::class)
        ->and(recoveryRow($id)->last_error)->toBeNull();
    $job->failed(new RuntimeException('Obsolete blocked delivery'));
    Artisan::call('domain:dispatch-outbox');
    expect(recoveryRow($id)->attempts)->toBe(1);
    runRecoveryJob(new DeliverDomainEvent($other, recoveryRow($other)->active_delivery_id));
    expect(recoveryRow($other)->processed_at)->not->toBeNull();

    recoveryReceipts($previous, [InventoryEventConsumer::class]);
    runRecoveryJob(recoveryJob($id));
    expect(recoveryRow($previous)->processed_at)->toBeNull()
        ->and(recoveryRow($id)->blocked_consumer)->toBe(OrderEventConsumer::class)
        ->and(DB::table('domain_event_receipts')->where('event_id', $id)->pluck('consumer')->all())->toBe([InventoryEventConsumer::class]);

    recoveryReceipts($previous, array_values(array_diff(DomainEventConsumers::NAMES, [InventoryEventConsumer::class])));
    runRecoveryJob(recoveryJob($id));
    expect(recoveryRow($id)->processed_at)->not->toBeNull()
        ->and(recoveryRow($id)->failed_cycles)->toBe(0)
        ->and(recoveryRow($id)->blocked_event_id)->toBeNull();
});

test('manual retry preserves receipts and error history and invalidates all earlier deliveries', function () {
    Log::spy();
    $id = recoveryEvent();
    $old = recoveryJob($id);
    recoveryReceipts($id, [InventoryEventConsumer::class]);
    DB::table('domain_outbox')->where('id', $id)->update([
        'failed_cycles' => 3, 'quarantined_at' => now(), 'last_error' => 'Repair required',
        'last_failed_at' => now(), 'last_failed_consumer' => OrderEventConsumer::class,
    ]);

    $this->artisan('domain:retry-event', ['eventId' => $id, '--reason' => 'Fixed payload handler'])->assertSuccessful();
    expect(recoveryRow($id)->failed_cycles)->toBe(0)
        ->and(recoveryRow($id)->last_error)->toBe('Repair required')
        ->and(DB::table('domain_event_receipts')->count())->toBe(1);
    runRecoveryJob($old);
    $old->failed(new RuntimeException('Stale callback'));
    $new = recoveryJob($id);
    expect($new->deliveryId)->not->toBe($old->deliveryId);
    $old->failed(new RuntimeException('Stale callback after new cycle'));
    runRecoveryJob($new);
    expect(recoveryRow($id)->processed_at)->not->toBeNull()
        ->and(recoveryRow($id)->last_error)->toBeNull()
        ->and(recoveryRow($id)->last_failed_at)->toBeNull()
        ->and(recoveryRow($id)->last_failed_consumer)->toBeNull()
        ->and(DB::table('domain_event_receipts')->count())->toBe(5);
    Log::shouldHaveReceived('notice')->once()->withArgs(fn ($message, $context) => $context['reason'] === 'Fixed payload handler');
});

test('terminal failure finalizes an event whose consumers already committed', function () {
    $id = recoveryEvent();
    $job = recoveryJob($id);
    recoveryReceipts($id);
    DB::table('domain_outbox')->where('id', $id)->update(['last_error' => 'Final marker failed']);
    $job->failed(new RuntimeException('Final marker failed'));
    expect(recoveryRow($id)->processed_at)->not->toBeNull()
        ->and(recoveryRow($id)->failed_cycles)->toBe(0)
        ->and(recoveryRow($id)->last_error)->toBeNull();
});

test('partial inventory effects survive quarantine and resume without duplicate stock or broadcast intents', function () {
    $product = Product::factory()->withRecipe(5)->create();
    $ingredient = $product->recipes()->first()->inventoryItem;
    $order = app(SubmitOrder::class)->handle([
        'order_type' => 'takeaway', 'customer_name' => 'Partial recovery', 'cart' => [['id' => $product->id, 'qty' => 1]],
    ], idempotencyKey: (string) Str::uuid(), deviceId: '11111111-1111-4111-8111-111111111111');
    $id = DB::table('domain_outbox')->where('event_name', 'OrderSubmitted')->value('id');
    // A projection insert fails after inventory and order consumers have committed.
    config(['broadcasting.default' => str_repeat('x', 51)]);
    foreach ([60, 300, null] as $delay) {
        $job = recoveryJob($id);
        expect(fn () => runRecoveryJob($job))->toThrow(QueryException::class);
        expect(recoveryRow($id)->last_failed_consumer)->toBe(OrderProjectionConsumer::class)
            ->and($ingredient->fresh()->reserved_stock)->toBe('1.00')
            ->and(DB::table('stock_reservations')->count())->toBe(1)
            ->and(DB::table('domain_outbox')->where('event_name', 'InventoryReserved')->count())->toBe(1);
        $job->failed(new RuntimeException('Projection insert failed'));
        if ($delay !== null) {
            $this->travel($delay)->seconds();
        }
    }
    expect(recoveryRow($id)->quarantined_at)->not->toBeNull()
        ->and(DB::table('domain_event_receipts')->where('event_id', $id)->count())->toBe(2)
        ->and(DB::table('broadcast_outbox')->count())->toBe(0);
    config(['broadcasting.default' => null]);
    $this->artisan('domain:retry-event', ['eventId' => $id, '--reason' => 'Corrected broadcaster configuration'])->assertSuccessful();
    $job = recoveryJob($id);
    runRecoveryJob($job);
    runRecoveryJob($job);
    expect(recoveryRow($id)->processed_at)->not->toBeNull()
        ->and($ingredient->fresh()->reserved_stock)->toBe('1.00')
        ->and(DB::table('stock_reservations')->count())->toBe(1)
        ->and(DB::table('cash_payments')->count())->toBe(0)
        ->and(DB::table('notifications')->count())->toBe(0)
        ->and(DB::table('broadcast_outbox')->count())->toBe(1);
});

test('manual retry rejects missing reasons and nonquarantined missing or processed events', function () {
    $id = recoveryEvent();
    foreach ([null, '', '   '] as $reason) {
        $this->artisan('domain:retry-event', ['eventId' => $id, '--reason' => $reason])->assertFailed();
    }
    $this->artisan('domain:retry-event', ['eventId' => $id, '--reason' => 'Repair'])->assertFailed();
    $this->artisan('domain:retry-event', ['eventId' => (string) Str::uuid(), '--reason' => 'Repair'])->assertFailed();
    runRecoveryJob(recoveryJob($id));
    $this->artisan('domain:retry-event', ['eventId' => $id, '--reason' => 'Repair'])->assertFailed();
});

test('a second operator retry is rejected after the first has scheduled recovery', function () {
    $id = recoveryEvent();
    DB::table('domain_outbox')->where('id', $id)->update(['quarantined_at' => now(), 'failed_cycles' => 3]);
    $this->artisan('domain:retry-event', ['eventId' => $id, '--reason' => 'Repair'])->assertSuccessful();
    $before = recoveryRow($id);
    $this->artisan('domain:retry-event', ['eventId' => $id, '--reason' => 'Duplicate request'])->assertFailed();
    expect(recoveryRow($id))->toEqual($before);
});

test('status JSON exposes filtered recovery details receipts and global summary ages', function () {
    $pending = recoveryEvent();
    $retrying = recoveryEvent();
    recoveryJob($retrying)->failed(new RuntimeException('Temporary error'));
    $quarantined = recoveryEvent();
    DB::table('domain_outbox')->where('id', $quarantined)->update(['quarantined_at' => now(), 'failed_cycles' => 3]);
    $blocked = recoveryEvent();
    DB::table('domain_outbox')->where('id', $blocked)->update([
        'blocked_event_id' => $quarantined, 'blocked_consumer' => InventoryEventConsumer::class,
    ]);
    $processed = recoveryEvent();
    runRecoveryJob(recoveryJob($processed));
    recoveryReceipts($quarantined, [InventoryEventConsumer::class]);
    $this->travel(120)->seconds();

    Artisan::call('domain:outbox-status', ['--status' => 'quarantined', '--json' => true]);
    $output = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);
    expect($output['summary']['counts'])->toBe(['pending' => 2, 'retrying' => 1, 'blocked' => 0, 'quarantined' => 1, 'processed' => 1])
        ->and($output['summary']['oldest_pending_age_seconds'])->toBe(120)
        ->and($output['summary']['oldest_quarantined_age_seconds'])->toBe(120)
        ->and($output['events'])->toHaveCount(1)
        ->and($output['events'][0]['id'])->toBe($quarantined)
        ->and($output['events'][0]['completed_consumers'])->toBe([InventoryEventConsumer::class])
        ->and($output['events'][0]['missing_consumers'])->toHaveCount(4);
    foreach (['pending', 'retrying', 'blocked', 'quarantined', 'processed'] as $state) {
        $this->artisan('domain:outbox-status', ['--status' => $state, '--json' => true])->assertSuccessful();
    }
    $this->artisan('domain:outbox-status', ['eventId' => $pending])->expectsOutputToContain('pending')->assertSuccessful();
});

test('status command validates filters limits and event identifiers', function () {
    $this->artisan('domain:outbox-status', ['--status' => 'invalid'])->assertFailed();
    foreach (['0', '-1', '1001', 'abc', '1.5'] as $limit) {
        $this->artisan('domain:outbox-status', ['--limit' => $limit])->assertFailed();
    }
    $this->artisan('domain:outbox-status', ['eventId' => (string) Str::uuid()])->assertFailed();
});

test('invalid retry configuration cannot silently disable recovery or create rapid loops', function (array $settings) {
    config($settings);
    expect(fn () => Artisan::call('domain:dispatch-outbox'))->toThrow(InvalidArgumentException::class);
})->with([
    [['pos.domain_max_delivery_cycles' => 0]],
    [['pos.domain_max_delivery_cycles' => '3']],
    [['pos.domain_recovery_delays' => [0, 300]]],
    [['pos.domain_recovery_delays' => [60]]],
    [['pos.domain_recovery_delays' => [300, 60]]],
    [['pos.domain_recovery_delays' => [60, 86401]]],
    [['queue.connections.redis.retry_after' => 30]],
]);

test('payment handoff recovers without duplicate cash payment stock use or kitchen notifications', function () {
    $product = Product::factory()->withRecipe(5)->create(['price' => 12000]);
    $ingredient = $product->recipes()->first()->inventoryItem;
    $cashier = User::factory()->create();
    Role::findOrCreate('kitchen', 'web');
    User::factory()->create()->assignRole('kitchen');
    $order = app(SubmitOrder::class)->handle([
        'order_type' => 'takeaway', 'customer_name' => 'Payment recovery', 'cart' => [['id' => $product->id, 'qty' => 1]],
    ], idempotencyKey: (string) Str::uuid(), deviceId: '11111111-1111-4111-8111-111111111111');
    for ($pass = 0; $pass < 5; $pass++) {
        foreach (DB::table('domain_outbox')->whereNull('processed_at')->orderBy('sequence')->pluck('id') as $eventId) {
            app(ProcessDomainEvent::class)->process($eventId);
        }
    }
    $drain = function (): void {
        for ($pass = 0; $pass < 10; $pass++) {
            foreach (DB::table('domain_outbox')->whereNull('processed_at')->orderBy('sequence')->pluck('id') as $eventId) {
                app(ProcessDomainEvent::class)->process($eventId);
            }
        }
    };
    $transitions = app(TransitionOrder::class);
    $transitions->verify($order->id);
    $drain();
    $transitions->startPreparation($order->id);
    $drain();
    $transitions->markReady($order->id);
    $transitions->complete($order->id);
    $drain();
    app(RecordCashPayment::class)->handle($order->id, $cashier->id, 'recovery-payment-key');
    $id = DB::table('domain_outbox')->where('event_name', 'CashPaymentRecorded')->value('id');
    config(['broadcasting.default' => str_repeat('x', 51)]);
    foreach ([60, 300, null] as $delay) {
        $job = recoveryJob($id);
        expect(fn () => runRecoveryJob($job))->toThrow(QueryException::class);
        $job->failed(new RuntimeException('Projection failure after payment'));
        if ($delay !== null) {
            $this->travel($delay)->seconds();
        }
    }
    config(['broadcasting.default' => null]);
    $this->artisan('domain:retry-event', ['eventId' => $id, '--reason' => 'Repaired projection configuration'])->assertSuccessful();
    for ($pass = 0; $pass < 5; $pass++) {
        foreach (DB::table('domain_outbox')->whereNull('processed_at')->orderBy('sequence')->pluck('id') as $eventId) {
            runRecoveryJob(recoveryJob($eventId));
        }
    }
    app(RecordCashPayment::class)->handle($order->id, $cashier->id, 'recovery-payment-key');
    runRecoveryJob($job);
    expect($order->fresh()->status)->toBe('completed')
        ->and(DB::table('cash_payments')->count())->toBe(1)
        ->and((float) DB::table('cash_payments')->value('amount'))->toBe(12000.0)
        ->and(DB::table('domain_outbox')->where('event_name', 'OrderPaid')->count())->toBe(1)
        ->and(DB::table('notifications')->count())->toBe(1)
        ->and($ingredient->fresh()->current_stock)->toBe('4.00')
        ->and($ingredient->fresh()->reserved_stock)->toBe('0.00')
        ->and(DB::table('domain_outbox')->whereNull('processed_at')->count())->toBe(0);
});

test('fast outbox dispatch nudges domain and broadcast jobs after commit without duplicating scheduled runs or failing commits', function () {
    config(['pos.fast_outbox_dispatch' => true, 'broadcasting.default' => 'reverb']);
    $product = Product::factory()->withRecipe(5)->create();

    $order = app(SubmitOrder::class)->handle([
        'order_type' => 'takeaway',
        'customer_name' => 'Fast dispatch',
        'cart' => [['id' => $product->id, 'qty' => 1]],
    ], idempotencyKey: (string) Str::uuid(), deviceId: '11111111-1111-4111-8111-111111111111');

    $submitted = DB::table('domain_outbox')->where('event_name', 'OrderSubmitted')->first();
    expect($submitted->dispatched_at)->not->toBeNull()
        ->and($submitted->attempts)->toBe(1);
    Queue::assertPushed(DeliverDomainEvent::class, 1);

    // Subsequent scheduler pass skips already-dispatched rows within the one-minute window.
    Artisan::call('domain:dispatch-outbox');
    Queue::assertPushed(DeliverDomainEvent::class, 1);

    runRecoveryJob(new DeliverDomainEvent($submitted->id, $submitted->active_delivery_id));
    Queue::assertPushed(DeliverDomainEvent::class, 3);
    Queue::assertPushed(DeliverBroadcast::class, 1);
    Artisan::call('broadcasts:dispatch');
    Queue::assertPushed(DeliverBroadcast::class, 1);

    // A Redis outage during afterCommit fast-path must not fail the committed order transaction.
    Queue::swap(Mockery::mock(Factory::class, function ($mock) {
        $mock->shouldReceive('connection')->with('redis')->andThrow(new RuntimeException('Redis unavailable'));
    }));

    $second = app(SubmitOrder::class)->handle([
        'order_type' => 'takeaway',
        'customer_name' => 'Resilient order',
        'cart' => [['id' => $product->id, 'qty' => 1]],
    ], idempotencyKey: (string) Str::uuid(), deviceId: '11111111-1111-4111-8111-111111111111');

    $pending = DB::table('domain_outbox')->where('aggregate_id', $second->id)->where('event_name', 'OrderSubmitted')->first();
    expect($second->exists)->toBeTrue()
        ->and($pending->dispatched_at)->toBeNull()
        ->and($pending->attempts)->toBe(0);
});

test('child fast-dispatch waits until parent completes all five consumers and prioritizes order events over stock events', function () {
    config(['pos.fast_outbox_dispatch' => true, 'broadcasting.default' => 'reverb']);
    $product = Product::factory()->withRecipe(5)->create();

    app(SubmitOrder::class)->handle([
        'order_type' => 'takeaway',
        'customer_name' => 'Deferred child dispatch',
        'cart' => [['id' => $product->id, 'qty' => 1]],
    ], idempotencyKey: (string) Str::uuid(), deviceId: '11111111-1111-4111-8111-111111111111');

    $submitted = DB::table('domain_outbox')->where('event_name', 'OrderSubmitted')->first();
    $pushedCountsAtReceipts = [];
    $enabled = true;

    DB::listen(function (QueryExecuted $query) use (&$enabled, &$pushedCountsAtReceipts, $submitted): void {
        if (! $enabled || ! str_starts_with($query->sql, 'insert into `domain_event_receipts`')
            || ! in_array($submitted->id, $query->bindings, true)) {
            return;
        }

        $pushedCountsAtReceipts[] = Queue::pushed(DeliverDomainEvent::class)->count();
    });

    try {
        runRecoveryJob(new DeliverDomainEvent($submitted->id, $submitted->active_delivery_id));
    } finally {
        $enabled = false;
    }

    expect($pushedCountsAtReceipts)->toBe([1, 1, 1, 1, 1]);

    $pushedJobs = Queue::pushed(DeliverDomainEvent::class)->values();
    expect($pushedJobs)->toHaveCount(3);

    $reserved = DB::table('domain_outbox')->where('event_name', 'InventoryReserved')->first();
    $stockChanged = DB::table('domain_outbox')->where('event_name', 'IngredientStockChanged')->first();

    expect($pushedJobs[1]->eventId)->toBe($reserved->id)
        ->and($pushedJobs[2]->eventId)->toBe($stockChanged->id)
        ->and($reserved->dispatched_at)->not->toBeNull()
        ->and($stockChanged->dispatched_at)->not->toBeNull();

    runRecoveryJob($pushedJobs[1]);

    $reservedFresh = recoveryRow($reserved->id);
    expect($reservedFresh->processed_at)->not->toBeNull()
        ->and($reservedFresh->blocked_event_id)->toBeNull();
});

test('failed consumer discards deferred child fast-dispatch so incomplete parent does not self-block children', function () {
    config(['pos.fast_outbox_dispatch' => true, 'broadcasting.default' => str_repeat('x', 51)]);
    $product = Product::factory()->withRecipe(5)->create();

    app(SubmitOrder::class)->handle([
        'order_type' => 'takeaway',
        'customer_name' => 'Failed projection',
        'cart' => [['id' => $product->id, 'qty' => 1]],
    ], idempotencyKey: (string) Str::uuid(), deviceId: '11111111-1111-4111-8111-111111111111');

    $submitted = DB::table('domain_outbox')->where('event_name', 'OrderSubmitted')->first();
    $job = new DeliverDomainEvent($submitted->id, $submitted->active_delivery_id);

    expect(fn () => runRecoveryJob($job))->toThrow(QueryException::class);

    $reserved = DB::table('domain_outbox')->where('event_name', 'InventoryReserved')->first();
    $stockChanged = DB::table('domain_outbox')->where('event_name', 'IngredientStockChanged')->first();

    expect(Queue::pushed(DeliverDomainEvent::class))->toHaveCount(1)
        ->and($reserved->dispatched_at)->toBeNull()
        ->and($reserved->attempts)->toBe(0)
        ->and($stockChanged->dispatched_at)->toBeNull()
        ->and($stockChanged->attempts)->toBe(0);
});

test('optional inventory queue configuration separates stock events and inventory broadcasts from order queues', function () {
    config([
        'pos.fast_outbox_dispatch' => true,
        'pos.domain_queue' => 'domain',
        'pos.domain_inventory_queue' => 'domain-inventory',
        'pos.broadcast_queue' => 'default',
        'pos.broadcast_inventory_queue' => 'broadcast-inventory',
        'broadcasting.default' => 'reverb',
    ]);
    $product = Product::factory()->withRecipe(5)->create();

    app(SubmitOrder::class)->handle([
        'order_type' => 'takeaway',
        'customer_name' => 'Priority queues',
        'cart' => [['id' => $product->id, 'qty' => 1]],
    ], idempotencyKey: (string) Str::uuid(), deviceId: '11111111-1111-4111-8111-111111111111');

    $submitted = DB::table('domain_outbox')->where('event_name', 'OrderSubmitted')->first();
    runRecoveryJob(new DeliverDomainEvent($submitted->id, $submitted->active_delivery_id, 'domain'));

    $stockChanged = DB::table('domain_outbox')->where('event_name', 'IngredientStockChanged')->first();
    runRecoveryJob(new DeliverDomainEvent($stockChanged->id, $stockChanged->active_delivery_id, 'domain-inventory'));

    $domainJobs = Queue::pushed(DeliverDomainEvent::class)->values();
    $broadcastJobs = Queue::pushed(DeliverBroadcast::class)->values();

    expect($domainJobs)->toHaveCount(3)
        ->and($domainJobs[0]->queue)->toBe('domain')
        ->and($domainJobs[1]->queue)->toBe('domain')
        ->and($domainJobs[2]->queue)->toBe('domain-inventory')
        ->and($broadcastJobs)->toHaveCount(2)
        ->and($broadcastJobs[0]->queue)->toBe('default')
        ->and($broadcastJobs[1]->queue)->toBe('broadcast-inventory');
});

test('blocked dependents auto-dispatch immediately when predecessor completes under fast dispatch while prioritizing non-stock events', function () {
    config([
        'pos.fast_outbox_dispatch' => true,
        'pos.domain_queue' => 'domain',
        'pos.domain_inventory_queue' => 'domain-inventory',
        'broadcasting.default' => 'reverb',
    ]);

    $ingredient = InventoryItem::create([
        'name' => 'Tahu Putih',
        'unit' => 'pcs',
        'current_stock' => '100.00',
        'reserved_stock' => '0.00',
        'low_stock_threshold' => '10.00',
    ]);

    $makeStockEvent = function (int $version) use ($ingredient): string {
        $id = (string) Str::uuid();
        DB::table('domain_outbox')->insert([
            'id' => $id,
            'event_name' => 'IngredientStockChanged',
            'schema_version' => 1,
            'aggregate_type' => InventoryItem::class,
            'aggregate_id' => $ingredient->id,
            'aggregate_version' => $version,
            'correlation_id' => $id,
            'payload' => json_encode([
                'ingredient_id' => $ingredient->id,
                'name' => $ingredient->name,
                'unit' => $ingredient->unit,
                'current_stock' => '100.00',
                'reserved_stock' => '0.00',
                'available' => '100.00',
                'threshold' => '10.00',
                'episode_id' => null,
                'episode_started' => false,
                'occurred_at' => now()->toIso8601String(),
            ], JSON_THROW_ON_ERROR),
            'occurred_at' => now(),
        ]);

        return $id;
    };

    $v1 = $makeStockEvent(1);
    $v2 = $makeStockEvent(2);
    $v3 = $makeStockEvent(3);

    Artisan::call('domain:dispatch-outbox');
    $jobs = Queue::pushed(DeliverDomainEvent::class)->values();
    expect($jobs)->toHaveCount(3);

    // Process v2 and v3 out of order first so both become blocked.
    runRecoveryJob($jobs[1]);
    runRecoveryJob($jobs[2]);

    expect(recoveryRow($v2)->blocked_event_id)->toBe($v1)
        ->and(recoveryRow($v2)->dispatched_at)->toBeNull()
        ->and(recoveryRow($v3)->blocked_event_id)->toBe($v2)
        ->and(recoveryRow($v3)->dispatched_at)->toBeNull();

    // Also attach a higher-sequence non-stock event blocked on v1 to verify priority ordering.
    $priorityDependent = recoveryEvent(99, 9999);
    DB::table('domain_outbox')->where('id', $priorityDependent)->update([
        'blocked_event_id' => $v1,
        'blocked_consumer' => IngredientNotificationConsumer::class,
    ]);

    // Completing v1 auto-dispatches dependents without calling domain:dispatch-outbox.
    runRecoveryJob($jobs[0]);

    $pushedAfterV1 = Queue::pushed(DeliverDomainEvent::class)->values();
    expect(recoveryRow($v1)->processed_at)->not->toBeNull()
        ->and($pushedAfterV1)->toHaveCount(5)
        ->and($pushedAfterV1[3]->eventId)->toBe($priorityDependent)
        ->and($pushedAfterV1[3]->queue)->toBe('domain')
        ->and($pushedAfterV1[4]->eventId)->toBe($v2)
        ->and($pushedAfterV1[4]->queue)->toBe('domain-inventory')
        ->and(recoveryRow($v2)->blocked_event_id)->toBeNull()
        ->and(recoveryRow($v2)->dispatched_at)->not->toBeNull()
        ->and(recoveryRow($v3)->blocked_event_id)->toBe($v2)
        ->and(recoveryRow($v3)->dispatched_at)->toBeNull();

    // Completing v2 automatically wakes up v3 in the domino chain.
    runRecoveryJob($pushedAfterV1[4]);

    $pushedAfterV2 = Queue::pushed(DeliverDomainEvent::class)->values();
    expect(recoveryRow($v2)->processed_at)->not->toBeNull()
        ->and($pushedAfterV2)->toHaveCount(6)
        ->and($pushedAfterV2[5]->eventId)->toBe($v3)
        ->and(recoveryRow($v3)->blocked_event_id)->toBeNull();

    runRecoveryJob($pushedAfterV2[5]);
    expect(recoveryRow($v3)->processed_at)->not->toBeNull();
});

test('block fast-path recovers missed completion race and tolerates Redis outage on auto-unblock', function () {
    config(['pos.fast_outbox_dispatch' => true, 'pos.domain_queue' => 'domain']);

    $v1 = recoveryEvent(1, 555);
    $v2 = recoveryEvent(2, 555);
    recoveryReceipts($v1);
    DB::table('domain_outbox')->where('id', $v1)->update(['processed_at' => now()]);

    $delivery2 = (string) Str::uuid();
    DB::table('domain_outbox')->where('id', $v2)->update(['active_delivery_id' => $delivery2]);

    // Simulate v2 hitting block() right after v1 already committed processed_at.
    app(DomainEventRecovery::class)->block($v2, $delivery2, new AggregateEventNotReady($v1, InventoryEventConsumer::class));

    expect(Queue::pushed(DeliverDomainEvent::class))->toHaveCount(1)
        ->and(recoveryRow($v2)->blocked_event_id)->toBeNull()
        ->and(recoveryRow($v2)->active_delivery_id)->not->toBeNull();

    // Now test best-effort resilience if Redis is unavailable during auto-unblock.
    $p1 = recoveryEvent(1, 556);
    $p2 = recoveryEvent(2, 556);
    $p1Delivery = (string) Str::uuid();
    DB::table('domain_outbox')->where('id', $p1)->update(['active_delivery_id' => $p1Delivery]);
    DB::table('domain_outbox')->where('id', $p2)->update([
        'blocked_event_id' => $p1,
        'blocked_consumer' => InventoryEventConsumer::class,
    ]);

    Queue::swap(Mockery::mock(Factory::class, function ($mock): void {
        $mock->shouldReceive('connection')->with('redis')->andThrow(new RuntimeException('Redis unavailable'));
    }));

    runRecoveryJob(new DeliverDomainEvent($p1, $p1Delivery));

    expect(recoveryRow($p1)->processed_at)->not->toBeNull()
        ->and(recoveryRow($p2)->blocked_event_id)->toBe($p1)
        ->and(recoveryRow($p2)->dispatched_at)->toBeNull();
});

test('deferred broadcast nudge pushes only after complete commits and discards on failure block or stale delivery', function () {
    config(['pos.fast_outbox_dispatch' => true, 'broadcasting.default' => 'reverb']);

    $product = Product::factory()->withRecipe(10)->create();
    $order = app(SubmitOrder::class)->handle([
        'order_type' => 'takeaway',
        'customer_name' => 'Broadcast deferral',
        'cart' => [['id' => $product->id, 'qty' => 1]],
    ], idempotencyKey: (string) Str::uuid(), deviceId: '11111111-1111-4111-8111-111111111111');

    $submitted = DB::table('domain_outbox')->where('event_name', 'OrderSubmitted')->first();
    $broadcastCountsAtReceipts = [];
    $watchReceipts = true;

    DB::listen(function (QueryExecuted $query) use (&$watchReceipts, &$broadcastCountsAtReceipts, $submitted): void {
        if (! $watchReceipts || ! str_starts_with($query->sql, 'insert into `domain_event_receipts`')
            || ! in_array($submitted->id, $query->bindings, true)) {
            return;
        }

        $broadcastCountsAtReceipts[] = Queue::pushed(DeliverBroadcast::class)->count();
    });

    try {
        runRecoveryJob(new DeliverDomainEvent($submitted->id, $submitted->active_delivery_id));
    } finally {
        $watchReceipts = false;
    }

    // Projection consumer (3rd receipt) committed broadcast_outbox, yet DeliverBroadcast waited for complete().
    expect($broadcastCountsAtReceipts)->toBe([0, 0, 0, 0, 0])
        ->and(recoveryRow($submitted->id)->processed_at)->not->toBeNull()
        ->and(Queue::pushed(DeliverBroadcast::class))->toHaveCount(1);

    // Case 2: AggregateEventNotReady on 4th consumer discards deferred broadcast nudge.
    Queue::fake();
    $blockedOrder = app(SubmitOrder::class)->handle([
        'order_type' => 'takeaway',
        'customer_name' => 'Blocked at 4th consumer',
        'cart' => [['id' => $product->id, 'qty' => 1]],
    ], idempotencyKey: (string) Str::uuid(), deviceId: '11111111-1111-4111-8111-111111111111');

    $v1 = DB::table('domain_outbox')->where('aggregate_id', $blockedOrder->id)->where('event_name', 'OrderSubmitted')->first();
    // Predecessor v1 has receipts 1..3 only, missing OrderNotificationConsumer (4th).
    recoveryReceipts($v1->id, [
        InventoryEventConsumer::class,
        OrderEventConsumer::class,
        OrderProjectionConsumer::class,
    ]);

    // Insert a v2 event on the same order directly to test consumer-3 commit followed by consumer-4 block.
    $v2Id = (string) Str::uuid();
    $v2Delivery = (string) Str::uuid();
    DB::table('domain_outbox')->insert([
        'id' => $v2Id,
        'event_name' => 'OrderAwaitingVerification',
        'schema_version' => 1,
        'aggregate_type' => $v1->aggregate_type,
        'aggregate_id' => $blockedOrder->id,
        'aggregate_version' => 2,
        'correlation_id' => $v2Id,
        'payload' => json_encode(['order_id' => $blockedOrder->id], JSON_THROW_ON_ERROR),
        'occurred_at' => now(),
        'active_delivery_id' => $v2Delivery,
    ]);

    runRecoveryJob(new DeliverDomainEvent($v2Id, $v2Delivery));

    expect(recoveryRow($v2Id)->blocked_event_id)->toBe($v1->id)
        ->and(recoveryRow($v2Id)->blocked_consumer)->toBe(OrderNotificationConsumer::class)
        ->and(DB::table('broadcast_outbox')->where('source_event_id', $v2Id)->value('dispatched_at'))->toBeNull()
        ->and(Queue::pushed(DeliverBroadcast::class))->toHaveCount(0);

    // Case 3: Exception on 5th consumer discards deferred broadcast nudge.
    Queue::fake();
    $errOrder = app(SubmitOrder::class)->handle([
        'order_type' => 'takeaway',
        'customer_name' => 'Error at 5th consumer',
        'cart' => [['id' => $product->id, 'qty' => 1]],
    ], idempotencyKey: (string) Str::uuid(), deviceId: '11111111-1111-4111-8111-111111111111');

    $errEvent = DB::table('domain_outbox')->where('aggregate_id', $errOrder->id)->where('event_name', 'OrderSubmitted')->first();
    $failFifth = true;

    DB::listen(function (QueryExecuted $query) use (&$failFifth, $errEvent): void {
        if (! $failFifth || ! str_starts_with($query->sql, 'insert into `domain_event_receipts`')
            || ! in_array($errEvent->id, $query->bindings, true)
            || ! in_array(IngredientNotificationConsumer::class, $query->bindings, true)) {
            return;
        }

        $failFifth = false;
        throw new RuntimeException('Simulated 5th consumer failure');
    });

    try {
        expect(fn () => runRecoveryJob(new DeliverDomainEvent($errEvent->id, $errEvent->active_delivery_id)))
            ->toThrow(RuntimeException::class, 'Simulated 5th consumer failure');
    } finally {
        $failFifth = false;
    }

    expect(recoveryRow($errEvent->id)->processed_at)->toBeNull()
        ->and(recoveryRow($errEvent->id)->last_failed_consumer)->toBe(IngredientNotificationConsumer::class)
        ->and(DB::table('broadcast_outbox')->where('source_event_id', $errEvent->id)->value('dispatched_at'))->toBeNull()
        ->and(Queue::pushed(DeliverBroadcast::class))->toHaveCount(0);

    // Case 4: Stale delivery identity before complete() discards deferred broadcast nudge.
    Queue::fake();
    $staleOrder = app(SubmitOrder::class)->handle([
        'order_type' => 'takeaway',
        'customer_name' => 'Stale before complete',
        'cart' => [['id' => $product->id, 'qty' => 1]],
    ], idempotencyKey: (string) Str::uuid(), deviceId: '11111111-1111-4111-8111-111111111111');

    $staleEvent = DB::table('domain_outbox')->where('aggregate_id', $staleOrder->id)->where('event_name', 'OrderSubmitted')->first();
    $invalidateBeforeComplete = true;

    DB::listen(function (QueryExecuted $query) use (&$invalidateBeforeComplete, $staleEvent): void {
        if (! $invalidateBeforeComplete || ! str_starts_with($query->sql, 'insert into `domain_event_receipts`')
            || ! in_array($staleEvent->id, $query->bindings, true)
            || ! in_array(IngredientNotificationConsumer::class, $query->bindings, true)) {
            return;
        }

        $invalidateBeforeComplete = false;
        DB::afterCommit(fn () => DB::table('domain_outbox')->where('id', $staleEvent->id)->update(['active_delivery_id' => (string) Str::uuid()]));
    });

    try {
        runRecoveryJob(new DeliverDomainEvent($staleEvent->id, $staleEvent->active_delivery_id));
    } finally {
        $invalidateBeforeComplete = false;
    }

    expect(recoveryRow($staleEvent->id)->processed_at)->toBeNull()
        ->and(Queue::pushed(DeliverBroadcast::class))->toHaveCount(0);

    // Case 5: Direct DispatchBroadcasts::nudge outside ProcessDomainEvent still dispatches immediately after commit.
    Queue::fake();
    $directIntentId = DB::table('broadcast_outbox')->where('source_event_id', $staleEvent->id)->value('id');
    DispatchBroadcasts::nudge($directIntentId);
    Queue::assertPushed(DeliverBroadcast::class, 1);
});

test('batched domain and broadcast dispatch commits multiple eligible items in a single transaction', function () {
    config([
        'pos.fast_outbox_dispatch' => false,
        'pos.domain_queue' => 'domain',
        'pos.broadcast_queue' => 'default',
        'broadcasting.default' => 'reverb',
    ]);

    $first = recoveryEvent();
    $second = recoveryEvent();
    $blocked = recoveryEvent(2, 8888);
    DB::table('domain_outbox')->where('id', $blocked)->update([
        'blocked_event_id' => $first,
        'blocked_consumer' => InventoryEventConsumer::class,
    ]);

    $dispatched = app(DomainEventRecovery::class)->dispatchEvents([$second, $first, $blocked, $second]);
    expect($dispatched)->toBe(2);

    $jobs = Queue::pushed(DeliverDomainEvent::class)->values();
    expect($jobs)->toHaveCount(2)
        ->and($jobs[0]->eventId)->toBe($second)
        ->and($jobs[1]->eventId)->toBe($first)
        ->and(recoveryRow($first)->dispatched_at)->not->toBeNull()
        ->and(recoveryRow($second)->dispatched_at)->not->toBeNull()
        ->and(recoveryRow($blocked)->dispatched_at)->toBeNull();

    $intentA = (string) Str::uuid();
    $intentB = (string) Str::uuid();
    $intentSent = (string) Str::uuid();
    $now = now();
    foreach ([
        [$intentA, 'k1', null],
        [$intentB, 'k2', null],
        [$intentSent, 'k3', $now],
    ] as [$intentId, $key, $sentAt]) {
        DB::table('broadcast_outbox')->insert([
            'id' => $intentId,
            'source_event_id' => $first,
            'message_key' => $key,
            'event_name' => 'order.changed',
            'broadcast_connection' => 'reverb',
            'channels' => json_encode(['private-staff.orders']),
            'payload' => json_encode(['order_id' => 1, 'status' => 'pending']),
            'sent_at' => $sentAt,
            'created_at' => $now,
        ]);
    }

    $sentCount = DispatchBroadcasts::dispatchIntents([$intentB, $intentA, $intentSent, $intentB]);
    expect($sentCount)->toBe(2);

    $broadcastJobs = Queue::pushed(DeliverBroadcast::class)->values();
    expect($broadcastJobs)->toHaveCount(2)
        ->and($broadcastJobs[0]->intentId)->toBe($intentB)
        ->and($broadcastJobs[1]->intentId)->toBe($intentA)
        ->and(DB::table('broadcast_outbox')->where('id', $intentSent)->value('dispatched_at'))->toBeNull();
});
