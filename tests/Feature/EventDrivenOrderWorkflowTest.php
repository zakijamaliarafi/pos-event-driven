<?php

use App\Domain\Events\ProcessDomainEvent;
use App\Domain\Orders\RecordCashPayment;
use App\Domain\Orders\SubmitOrder;
use App\Domain\Orders\TransitionOrder;
use App\Models\InventoryItem;
use App\Models\Product;
use App\Models\Recipe;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

function drainDomainEvents(): void
{
    for ($pass = 0; $pass < 20; $pass++) {
        $ids = DB::table('domain_outbox')->whereNull('processed_at')->orderBy('sequence')->pluck('id');

        if ($ids->isEmpty()) {
            return;
        }

        foreach ($ids as $id) {
            app(ProcessDomainEvent::class)->process($id);
        }
    }

    throw new RuntimeException('The domain event queue did not drain.');
}

test('customer order reaches the kitchen only after waiter verification consumes its stock and completes after service and payment', function () {
    $product = Product::factory()->create(['price' => 25000]);
    $ingredient = InventoryItem::create(['name' => 'Base', 'unit' => 'g', 'current_stock' => 10, 'low_stock_threshold' => 2]);
    Recipe::create(['product_id' => $product->id, 'inventory_item_id' => $ingredient->id, 'quantity_required' => 1.5]);
    $cashier = User::factory()->create();
    $order = app(SubmitOrder::class)->handle([
        'order_type' => 'dine_in',
        'table_number' => 3,
        'customer_name' => 'Customer',
        'cart' => [['id' => $product->id, 'qty' => 2]],
    ], idempotencyKey: (string) Str::uuid(), deviceId: (string) Str::uuid());

    expect($order->expires_at)->toBeNull();
    drainDomainEvents();
    expect($order->fresh()->status)->toBe('awaiting_verification')
        ->and($ingredient->fresh()->reserved_stock)->toBe('3.00')
        ->and(DB::table('order_read_models')->where('order_id', $order->id)->value('status'))->toBe('awaiting_verification');

    expect(fn () => app(TransitionOrder::class)->startPreparation($order->id))->toThrow(ValidationException::class);
    expect(fn () => app(RecordCashPayment::class)->handle($order->id, $cashier->id, 'too-early'))->toThrow(ValidationException::class);

    app(TransitionOrder::class)->verify($order->id);
    expect($order->fresh()->status)->toBe('verifying');
    drainDomainEvents();
    expect($order->fresh()->status)->toBe('pending')
        ->and($ingredient->fresh()->current_stock)->toBe('7.00')
        ->and($ingredient->fresh()->reserved_stock)->toBe('0.00');

    app(TransitionOrder::class)->startPreparation($order->id);
    drainDomainEvents();
    expect($ingredient->fresh()->current_stock)->toBe('7.00');

    app(TransitionOrder::class)->markReady($order->id);
    drainDomainEvents();
    app(TransitionOrder::class)->complete($order->id);
    drainDomainEvents();
    expect($order->fresh()->status)->toBe('awaiting_payment');

    app(RecordCashPayment::class)->handle($order->id, $cashier->id, 'after-meal');
    app(RecordCashPayment::class)->handle($order->id, $cashier->id, 'after-meal');
    drainDomainEvents();
    expect($order->fresh()->status)->toBe('completed')
        ->and(DB::table('cash_payments')->where('order_id', $order->id)->count())->toBe(1)
        ->and(DB::table('order_read_models')->where('order_id', $order->id)->value('paid_at'))->not->toBeNull();
});

test('waiter rejection releases customer reservations and prevents verification', function () {
    $product = Product::factory()->withRecipe(1)->create();
    $ingredient = $product->recipes()->firstOrFail()->inventoryItem;
    $order = app(SubmitOrder::class)->handle([
        'order_type' => 'dine_in',
        'table_number' => 1,
        'customer_name' => 'Customer',
        'cart' => [['id' => $product->id, 'qty' => 1]],
    ], idempotencyKey: (string) Str::uuid(), deviceId: (string) Str::uuid());
    drainDomainEvents();

    app(TransitionOrder::class)->reject($order->id);
    drainDomainEvents();
    drainDomainEvents();

    expect($order->fresh()->status)->toBe('rejected')
        ->and($ingredient->fresh()->current_stock)->toBe('1.00')
        ->and($ingredient->fresh()->reserved_stock)->toBe('0.00');
    expect(fn () => app(TransitionOrder::class)->verify($order->id))->toThrow(ValidationException::class);
});

test('customer cancellation before verification releases reserved stock once', function () {
    $product = Product::factory()->withRecipe(1)->create();
    $ingredient = $product->recipes()->firstOrFail()->inventoryItem;
    $order = app(SubmitOrder::class)->handle([
        'order_type' => 'dine_in', 'table_number' => 1, 'customer_name' => 'Customer',
        'cart' => [['id' => $product->id, 'qty' => 1]],
    ], idempotencyKey: (string) Str::uuid(), deviceId: (string) Str::uuid());
    drainDomainEvents();

    app(TransitionOrder::class)->cancel($order->id);
    drainDomainEvents();
    drainDomainEvents();

    expect($order->fresh()->status)->toBe('cancelled')
        ->and($ingredient->fresh()->current_stock)->toBe('1.00')
        ->and($ingredient->fresh()->reserved_stock)->toBe('0.00');
    expect(fn () => app(TransitionOrder::class)->verify($order->id))->toThrow(ValidationException::class);
});

test('customer handoffs notify waiter kitchen and cashier once each', function () {
    foreach (['waiter', 'kitchen', 'cashier'] as $role) {
        Role::findOrCreate($role, 'web');
    }
    $waiter = User::factory()->create();
    $waiter->assignRole('waiter');
    $cook = User::factory()->create();
    $cook->assignRole('kitchen');
    $cashier = User::factory()->create();
    $cashier->assignRole('cashier');
    $product = Product::factory()->withRecipe(1)->create();
    $ingredient = $product->recipes()->firstOrFail()->inventoryItem;
    $order = app(SubmitOrder::class)->handle([
        'order_type' => 'dine_in', 'table_number' => 1, 'customer_name' => 'Customer',
        'cart' => [['id' => $product->id, 'qty' => 1]],
    ], idempotencyKey: (string) Str::uuid(), deviceId: (string) Str::uuid());
    drainDomainEvents();
    expect($waiter->notifications()->count())->toBe(1)
        ->and($cook->notifications()->count())->toBe(0)
        ->and($cashier->notifications()->count())->toBe(0);

    app(TransitionOrder::class)->verify($order->id);
    $verifiedId = DB::table('domain_outbox')->where('event_name', 'OrderVerified')->value('id');
    drainDomainEvents();
    app(ProcessDomainEvent::class)->process($verifiedId);
    expect($cook->notifications()->count())->toBe(1)
        ->and($ingredient->fresh()->current_stock)->toBe('0.00');

    app(TransitionOrder::class)->startPreparation($order->id);
    drainDomainEvents();
    app(TransitionOrder::class)->markReady($order->id);
    drainDomainEvents();
    app(TransitionOrder::class)->complete($order->id);
    drainDomainEvents();
    expect($waiter->notifications()->count())->toBe(2)
        ->and($cashier->notifications()->count())->toBe(1);

    app(RecordCashPayment::class)->handle($order->id, $cashier->id, 'paid-after-service');
    drainDomainEvents();
    expect($cook->notifications()->count())->toBe(1);
});

test('only a waiter can verify a customer order from the waiter page', function () {
    Role::findOrCreate('waiter', 'web');
    Role::findOrCreate('cashier', 'web');
    $waiter = User::factory()->create();
    $waiter->assignRole('waiter');
    $cashier = User::factory()->create();
    $cashier->assignRole('cashier');
    $product = Product::factory()->withRecipe(1)->create();
    $order = app(SubmitOrder::class)->handle([
        'order_type' => 'dine_in', 'table_number' => 1, 'customer_name' => 'Customer',
        'cart' => [['id' => $product->id, 'qty' => 1]],
    ], idempotencyKey: (string) Str::uuid(), deviceId: (string) Str::uuid());
    drainDomainEvents();

    $this->actingAs($cashier)->get(route('waiter.view'))->assertForbidden();
    Livewire::actingAs($waiter)->test('pages::waiter.view')
        ->assertSee('Menunggu verifikasi')
        ->assertSee($order->order_number)
        ->assertSee('Tolak')
        ->call('openConfirmation', $order->id, 'verify')
        ->call('verify', $order->id)
        ->assertHasNoErrors();
    expect($order->fresh()->status)->toBe('verifying');
    drainDomainEvents();
    expect($order->fresh()->status)->toBe('pending');
});

test('duplicate delivery does not reserve stock twice', function () {
    $product = Product::factory()->withRecipe(2)->create();
    $ingredient = $product->recipes()->firstOrFail()->inventoryItem;
    $order = app(SubmitOrder::class)->handle([
        'order_type' => 'takeaway',
        'customer_name' => 'Customer',
        'cart' => [['id' => $product->id, 'qty' => 1]],
    ], idempotencyKey: (string) Str::uuid(), deviceId: '11111111-1111-4111-8111-111111111111');
    $eventId = DB::table('domain_outbox')->where('event_name', 'OrderSubmitted')->value('id');

    app(ProcessDomainEvent::class)->process($eventId);
    app(ProcessDomainEvent::class)->process($eventId);

    expect($ingredient->fresh()->reserved_stock)->toBe('1.00')
        ->and(DB::table('stock_reservations')->where('order_id', $order->id)->count())->toBe(1);
});

test('competing orders cannot reserve the same final ingredient portion', function () {
    $product = Product::factory()->withRecipe(1)->create();
    $ingredient = $product->recipes()->firstOrFail()->inventoryItem;
    $input = [
        'order_type' => 'takeaway',
        'customer_name' => 'Customer',
        'cart' => [['id' => $product->id, 'qty' => 1]],
    ];

    $first = app(SubmitOrder::class)->handle($input, idempotencyKey: (string) Str::uuid(), deviceId: '11111111-1111-4111-8111-111111111111');
    $second = app(SubmitOrder::class)->handle($input, idempotencyKey: (string) Str::uuid(), deviceId: '11111111-1111-4111-8111-111111111111');
    drainDomainEvents();

    $statuses = [$first->fresh()->status, $second->fresh()->status];
    sort($statuses);

    expect($statuses)->toBe(['awaiting_verification', 'rejected'])
        ->and($ingredient->fresh()->reserved_stock)->toBe('1.00');
});

test('cash payment retry records one payment and invalid transition is rejected', function () {
    $product = Product::factory()->withRecipe(2)->create();
    $cashier = User::factory()->create();
    $order = app(SubmitOrder::class)->handle([
        'order_type' => 'takeaway',
        'customer_name' => 'Customer',
        'cart' => [['id' => $product->id, 'qty' => 1]],
    ], idempotencyKey: (string) Str::uuid(), deviceId: '11111111-1111-4111-8111-111111111111');
    drainDomainEvents();

    app(RecordCashPayment::class)->handle($order->id, $cashier->id, 'same-payment');
    app(RecordCashPayment::class)->handle($order->id, $cashier->id, 'same-payment');
    drainDomainEvents();

    expect(DB::table('cash_payments')->where('order_id', $order->id)->count())->toBe(1)
        ->and($order->fresh()->status)->toBe('pending');

    app(TransitionOrder::class)->markReady($order->id);
})->throws(ValidationException::class);

test('an outbox event remains pending while the dispatcher is not running', function () {
    $product = Product::factory()->withRecipe(2)->create();
    $order = app(SubmitOrder::class)->handle([
        'order_type' => 'takeaway',
        'customer_name' => 'Customer',
        'cart' => [['id' => $product->id, 'qty' => 1]],
    ], idempotencyKey: (string) Str::uuid(), deviceId: '11111111-1111-4111-8111-111111111111');

    expect(DB::table('domain_outbox')->where('event_name', 'OrderSubmitted')->whereNull('processed_at')->count())->toBe(1)
        ->and($order->fresh()->status)->toBe('awaiting_inventory');

    drainDomainEvents();

    expect($order->fresh()->status)->toBe('awaiting_verification');
});

test('reordered events wait for the preceding aggregate version', function () {
    $product = Product::factory()->withRecipe(1)->create();
    $ingredient = $product->recipes()->firstOrFail()->inventoryItem;
    $order = app(SubmitOrder::class)->handle([
        'order_type' => 'takeaway',
        'customer_name' => 'Customer',
        'cart' => [['id' => $product->id, 'qty' => 1]],
    ], idempotencyKey: (string) Str::uuid(), deviceId: '11111111-1111-4111-8111-111111111111');
    app(TransitionOrder::class)->cancel($order->id);

    $submittedId = DB::table('domain_outbox')->where('event_name', 'OrderSubmitted')->value('id');
    $cancelledId = DB::table('domain_outbox')->where('event_name', 'OrderCancelled')->value('id');

    expect(fn () => app(ProcessDomainEvent::class)->process($cancelledId))
        ->toThrow(RuntimeException::class);

    app(ProcessDomainEvent::class)->process($submittedId);
    app(ProcessDomainEvent::class)->process($cancelledId);
    drainDomainEvents();

    expect($order->fresh()->status)->toBe('cancelled')
        ->and($ingredient->fresh()->reserved_stock)->toBe('0.00')
        ->and(DB::table('domain_event_receipts')->where('event_id', $cancelledId)->count())->toBe(5);
});

test('recipe changes after submission do not change reserved ingredient quantities', function () {
    $product = Product::factory()->create();
    $ingredient = InventoryItem::create(['name' => 'Base', 'unit' => 'g', 'current_stock' => 10, 'low_stock_threshold' => 2]);
    $recipe = Recipe::create(['product_id' => $product->id, 'inventory_item_id' => $ingredient->id, 'quantity_required' => 1.5]);
    $order = app(SubmitOrder::class)->handle([
        'order_type' => 'takeaway',
        'customer_name' => 'Customer',
        'cart' => [['id' => $product->id, 'qty' => 2]],
    ], idempotencyKey: (string) Str::uuid(), deviceId: '11111111-1111-4111-8111-111111111111');

    $recipe->update(['quantity_required' => 4]);
    drainDomainEvents();

    expect($ingredient->fresh()->reserved_stock)->toBe('3.00')
        ->and((float) DB::table('stock_reservations')->where('order_id', $order->id)->value('quantity'))->toBe(3.0);
});

test('cancelling an unpaid reserved order releases its stock once', function () {
    $product = Product::factory()->withRecipe(1)->create();
    $ingredient = $product->recipes()->firstOrFail()->inventoryItem;
    $order = app(SubmitOrder::class)->handle([
        'order_type' => 'takeaway',
        'customer_name' => 'Customer',
        'cart' => [['id' => $product->id, 'qty' => 1]],
    ], idempotencyKey: (string) Str::uuid(), deviceId: '11111111-1111-4111-8111-111111111111');
    drainDomainEvents();

    app(TransitionOrder::class)->cancel($order->id);
    drainDomainEvents();
    drainDomainEvents();

    expect($order->fresh()->status)->toBe('cancelled')
        ->and($ingredient->fresh()->current_stock)->toBe('1.00')
        ->and($ingredient->fresh()->reserved_stock)->toBe('0.00');
});
