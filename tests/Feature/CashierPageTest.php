<?php

use App\Domain\Events\ProcessDomainEvent;
use App\Domain\Orders\RecordCashPayment;
use App\Domain\Orders\SubmitOrder;
use App\Domain\Orders\TransitionOrder;
use App\Models\Order;
use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

function paymentCashier(): User
{
    Role::findOrCreate('cashier', 'web');
    $cashier = User::factory()->create();
    $cashier->assignRole('cashier');

    return $cashier;
}
function paymentEvents(): void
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
    throw new RuntimeException('Events did not drain');
}
function servedPaymentOrder(): Order
{
    $product = Product::factory()->withRecipe()->create();
    $order = app(SubmitOrder::class)->handle(['order_type' => 'takeaway', 'customer_name' => 'Pembayaran', 'cart' => [['id' => $product->id, 'qty' => 1]]], (string) Str::uuid(), (string) Str::uuid());
    paymentEvents();
    $transitions = app(TransitionOrder::class);
    $transitions->verify($order->id);
    paymentEvents();
    $transitions->startPreparation($order->id);
    paymentEvents();
    $transitions->markReady($order->id);
    $transitions->complete($order->id);
    paymentEvents();

    return $order->fresh();
}

test('cashier home opens payments and old creation URL is gone', function () {
    $this->actingAs(paymentCashier())->get('/')->assertRedirect('/cashier');
    $this->get('/order/create')->assertNotFound();
    $this->get('/cashier')->assertOk()->assertSee('Pembayaran kasir')->assertDontSee('Penjualan baru');
});
test('cashier page requires cashier role', function () {
    $this->get('/cashier')->assertRedirect('/login');
    $this->actingAs(User::factory()->create())->get('/cashier')->assertForbidden();
});
test('cashier records served payment once after confirmation', function () {
    $order = servedPaymentOrder();
    $this->actingAs(paymentCashier());
    $page = Livewire::test('pages::cashier.payments')->assertSet('orderFilter', 'payable')->assertSee($order->order_number);
    $page->call('pay', $order->id)->assertForbidden();
    Livewire::test('pages::cashier.payments')->call('openPayment', $order->id)->assertViewHas('confirmationEligible', true)->call('pay', $order->id)->assertHasNoErrors();
    paymentEvents();
    expect($order->fresh()->status)->toBe('completed')->and(DB::table('cash_payments')->where('order_id', $order->id)->count())->toBe(1);
});
test('payment command rejects early payment and preserves same-key replay', function () {
    $order = servedPaymentOrder();
    $cashier = paymentCashier();
    $payments = app(RecordCashPayment::class);
    $payments->handle($order->id, $cashier->id, 'same');
    paymentEvents();
    expect($payments->handle($order->id, $cashier->id, 'same')->id)->toBe($order->id);
    expect(fn () => $payments->handle($order->id, $cashier->id, 'different'))->toThrow(ValidationException::class);
});
