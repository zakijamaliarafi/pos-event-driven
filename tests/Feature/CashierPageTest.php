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
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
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

test('cashier selects an active order on the left to inspect itemized pricing and pay on the right', function () {
    $kopi = Product::factory()->withRecipe()->create(['name' => 'Es Kopi Susu', 'price' => 18000]);
    $tahu = Product::factory()->withRecipe()->create(['name' => 'Tahu Walik Crispy', 'price' => 15000]);

    $order = app(SubmitOrder::class)->handle([
        'order_type' => 'dine_in',
        'table_number' => 7,
        'customer_name' => 'Budi Santoso',
        'customer_phone' => '081234567890',
        'cart' => [
            ['id' => $kopi->id, 'qty' => 2],
            ['id' => $tahu->id, 'qty' => 1],
        ],
    ], (string) Str::uuid(), (string) Str::uuid());
    paymentEvents();

    $transitions = app(TransitionOrder::class);
    $transitions->verify($order->id);
    paymentEvents();
    $transitions->startPreparation($order->id);
    paymentEvents();
    $transitions->markReady($order->id);
    $transitions->complete($order->id);
    paymentEvents();

    $this->actingAs(paymentCashier());

    $page = Livewire::test('pages::cashier.payments')
        ->assertSet('selectedOrderId', null)
        ->assertSee('Pesanan aktif')
        ->assertSee('Rincian pesanan')
        ->assertSee('Belum ada pesanan dipilih')
        ->assertSee($order->order_number)
        ->assertSee('Budi Santoso')
        ->assertSee('Meja 7')
        ->assertDontSee('Kirim pesanan')
        ->assertDontSee('Batalkan pesanan');

    $page->call('selectOrder', $order->id)
        ->assertSet('selectedOrderId', $order->id)
        ->assertViewHas('selectedOrderCanPay', true)
        ->assertDontSee('Jenis pesanan')
        ->assertDontSee(__('orders.type.dine_in'))
        ->assertDontSee(__('orders.status.awaiting_payment'))
        ->assertDontSee('Pembayaran setelah makan')
        ->assertSee('Rincian harga')
        ->assertSee('Es Kopi Susu')
        ->assertSee('Tahu Walik Crispy')
        ->assertSee('081234567890')
        ->assertSee(config('pos.currency').' 36,000')
        ->assertSee(config('pos.currency').' 15,000')
        ->assertSee(config('pos.currency').' 51,000');

    $page->call('clearSelection')
        ->assertSet('selectedOrderId', null)
        ->assertSee('Belum ada pesanan dipilih');

    $page->call('selectOrder', $order->id)
        ->call('openPayment', $order->id)
        ->assertSet('showConfirmation', true)
        ->assertDontSee(__('orders.status.awaiting_payment'))
        ->assertDontSee('Pembayaran setelah makan')
        ->call('pay', $order->id)
        ->assertHasNoErrors()
        ->assertSet('selectedOrderId', null)
        ->assertSet('showConfirmation', false);

    paymentEvents();
    expect($order->fresh()->status)->toBe('completed');
});

test('non-payable active orders can be inspected in all filter without enabling payment', function () {
    $product = Product::factory()->withRecipe()->create(['name' => 'Tempe Mendoan', 'price' => 12000]);
    $unserved = app(SubmitOrder::class)->handle([
        'order_type' => 'takeaway',
        'customer_name' => 'Siti Aminah',
        'cart' => [['id' => $product->id, 'qty' => 2]],
    ], (string) Str::uuid(), (string) Str::uuid());
    paymentEvents();

    $this->actingAs(paymentCashier());

    $page = Livewire::test('pages::cashier.payments')
        ->assertSet('orderFilter', 'payable')
        ->assertDontSee($unserved->order_number)
        ->set('orderFilter', 'all')
        ->assertSee($unserved->order_number)
        ->call('selectOrder', $unserved->id)
        ->assertSet('selectedOrderId', $unserved->id)
        ->assertViewHas('selectedOrderCanPay', false)
        ->assertSee(__('orders.status.'.$unserved->fresh()->status))
        ->assertSee('Tempe Mendoan')
        ->assertSee(config('pos.currency').' 24,000')
        ->assertSee('Tidak ada tindakan kasir saat ini.');

    $page->call('openPayment', $unserved->id)
        ->assertViewHas('confirmationEligible', false);
});

test('cashier search, filter reset, pagination, and locked selection are enforced', function () {
    for ($index = 1; $index <= 12; $index++) {
        $order = servedPaymentOrder();
        $order->update(['customer_name' => sprintf('Pelanggan %02d', $index)]);
    }

    $target = Order::query()->where('customer_name', 'Pelanggan 01')->firstOrFail();

    $this->actingAs(paymentCashier());

    $page = Livewire::test('pages::cashier.payments')
        ->assertSee('Menampilkan 1 sampai 10 dari 12 pesanan')
        ->call('nextPage', 'ordersPage')
        ->assertSee('Menampilkan 11 sampai 12 dari 12 pesanan')
        ->set('orderSearch', 'Pelanggan 01')
        ->assertSee('Menampilkan 1 sampai 1 dari 1 pesanan')
        ->assertSee($target->order_number)
        ->call('resetOrderFilters')
        ->assertSet('orderSearch', '')
        ->assertSet('orderFilter', 'payable')
        ->assertSee('Menampilkan 1 sampai 10 dari 12 pesanan');

    $page->call('selectOrder', 999999)
        ->assertSet('selectedOrderId', null)
        ->assertSee('Pesanan tidak lagi aktif.');

    $page->call('selectOrder', $target->id)
        ->assertSet('selectedOrderId', $target->id);

    $target->update(['status' => 'completed']);

    $page->dispatch('order-view-changed')
        ->assertSet('selectedOrderId', null);
});

test('cashier locked selection property rejects client tampering', function () {
    $order = servedPaymentOrder();
    $this->actingAs(paymentCashier());

    expect(fn () => Livewire::test('pages::cashier.payments')->set('selectedOrderId', $order->id))
        ->toThrow(CannotUpdateLockedPropertyException::class);
});
