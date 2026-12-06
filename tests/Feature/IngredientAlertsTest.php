<?php

use App\Domain\Catalog\ManageCatalog;
use App\Domain\Events\ProcessDomainEvent;
use App\Livewire\NotificationBell;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

function drainIngredientAlerts(): void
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

test('low-stock episodes notify each manager once and rearm after recovery', function () {
    Role::findOrCreate('manager', 'web');
    $manager = User::factory()->create();
    $manager->assignRole('manager');
    $catalog = app(ManageCatalog::class);
    $input = ['name' => 'Tepung', 'unit' => 'g', 'current_stock' => '2.00', 'low_stock_threshold' => '2.00'];
    $ingredient = $catalog->saveIngredient(null, $input);
    drainIngredientAlerts();
    expect($manager->notifications()->count())->toBe(1);
    $episode = $ingredient->fresh()->low_stock_episode_id;
    $catalog->saveIngredient($ingredient->id, array_replace($input, ['current_stock' => '0.00']));
    drainIngredientAlerts();
    expect($manager->notifications()->count())->toBe(1)->and($ingredient->fresh()->low_stock_episode_id)->toBe($episode);
    $catalog->saveIngredient($ingredient->id, array_replace($input, ['current_stock' => '3.00']));
    drainIngredientAlerts();
    expect($ingredient->fresh()->low_stock_episode_id)->toBeNull();
    $catalog->saveIngredient($ingredient->id, $input);
    drainIngredientAlerts();
    expect($manager->notifications()->count())->toBe(2)->and($ingredient->fresh()->low_stock_episode_id)->not->toBe($episode);
    expect(DB::table('broadcast_outbox')->where('event_name', 'inventory.changed')->count())->toBe(4);
    $this->actingAs($manager);
    Livewire::test('pages::dashboard.revenue')->assertDontSee('low-stock-heading', false);
    $alerts = $manager->unreadNotifications()->get();
    Livewire::test(NotificationBell::class)->assertSee('Tepung')->assertViewHas('unreadCount', 2);
    Livewire::test(NotificationBell::class)->call('markRead', $alerts[0]->id)->assertViewHas('unreadCount', 1);
    Livewire::test(NotificationBell::class)->call('markRead', $alerts[1]->id)->assertViewHas('unreadCount', 0)->assertDontSee('Tepung');
    expect($alerts[0]->fresh()->read_at)->not->toBeNull()
        ->and($alerts[1]->fresh()->read_at)->not->toBeNull()
        ->and($ingredient->fresh()->low_stock_episode_id)->not->toBeNull();
});

test('notification acknowledgement enforces recipient ownership', function () {
    Role::findOrCreate('manager', 'web');
    $manager = User::factory()->create();
    $manager->assignRole('manager');
    app(ManageCatalog::class)->saveIngredient(null, ['name' => 'Garam', 'unit' => 'g', 'current_stock' => '0', 'low_stock_threshold' => '0']);
    drainIngredientAlerts();
    $alert = $manager->notifications()->first();
    $this->actingAs(User::factory()->create());
    Livewire::test(NotificationBell::class)->call('markRead', $alert->id)->assertNotFound();
    expect($alert->fresh()->read_at)->toBeNull();
});

test('threshold boundaries and empty stock create the correct episode', function (string $stock, string $threshold, bool $low) {
    $ingredient = app(ManageCatalog::class)->saveIngredient(null, ['name' => 'Bahan', 'unit' => 'g', 'current_stock' => $stock, 'low_stock_threshold' => $threshold]);
    expect($ingredient->fresh()->low_stock_episode_id !== null)->toBe($low);
    drainIngredientAlerts();
    expect(DB::table('broadcast_outbox')->where('event_name', 'inventory.changed')->count())->toBe(1);
})->with([['0.00', '0.00', true], ['0.01', '0.00', false], ['1.99', '2.00', true], ['2.00', '2.00', true], ['2.01', '2.00', false]]);

test('rolled back ingredient changes leave neither an episode nor an event', function () {
    expect(fn () => DB::transaction(function () {
        app(ManageCatalog::class)->saveIngredient(null, ['name' => 'Bahan', 'unit' => 'g', 'current_stock' => '0', 'low_stock_threshold' => '1']);
        throw new RuntimeException('Rollback');
    }))->toThrow(RuntimeException::class, 'Rollback');
    expect(DB::table('inventory_items')->count())->toBe(0)->and(DB::table('domain_outbox')->count())->toBe(0);
});

test('notification bell refreshes unread manager alerts on inventory and order broadcast events', function () {
    Role::findOrCreate('manager', 'web');
    $manager = User::factory()->create();
    $manager->assignRole('manager');
    $this->actingAs($manager);

    $bell = Livewire::test(NotificationBell::class)
        ->assertViewHas('unreadCount', 0)
        ->assertDontSee('data-test="notifications-count"', false);

    app(ManageCatalog::class)->saveIngredient(null, [
        'name' => 'Kecap',
        'unit' => 'ml',
        'current_stock' => '1.00',
        'low_stock_threshold' => '2.00',
    ]);
    drainIngredientAlerts();

    $bell->dispatch('inventory-changed')
        ->assertViewHas('unreadCount', 1)
        ->assertSee('Kecap')
        ->assertSee('data-test="notifications-count"', false);

    $bell->dispatch('order-view-changed')
        ->assertViewHas('unreadCount', 1);
});
