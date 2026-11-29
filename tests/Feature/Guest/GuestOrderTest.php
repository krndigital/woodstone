<?php

declare(strict_types=1);

namespace Tests\Feature\Guest;

use App\Enums\OrderItemStatus;
use App\Enums\Role;
use App\Enums\TableStatus;
use App\Models\DiningTable;
use App\Models\GuestOrder;
use App\Models\MenuItem;
use App\Models\Order;
use App\Models\ServiceCall;
use App\Models\User;
use App\Support\Settings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class GuestOrderTest extends TestCase
{
    use RefreshDatabase;

    public function test_guest_orders_from_a_cabin_and_staff_accept_it_into_the_kitchen(): void
    {
        $table = DiningTable::factory()->create();
        $momo = MenuItem::factory()->create(['price' => '170', 'show_on_qr' => true]);
        $tea = MenuItem::factory()->create(['price' => '50', 'show_on_qr' => true]);
        $url = route('guest.order.store', $table->qr_token);

        // The owner can turn it off.
        $owner = User::factory()->superAdmin()->create();
        Settings::save(['guest_ordering' => false], $owner);
        $this->post($url, ['items' => [['menu_item_id' => $momo->id, 'quantity' => 2]]])->assertSessionHasErrors('items');
        Settings::save(['guest_ordering' => true], $owner);

        $this->post($url, ['items' => []])->assertSessionHasErrors('items');
        $this->post($url, ['items' => [['menu_item_id' => $momo->id, 'quantity' => 2], ['menu_item_id' => $tea->id, 'quantity' => 1]], 'note' => 'less spicy'])
            ->assertSessionHasNoErrors();
        $guestOrder = GuestOrder::query()->sole();
        $this->assertSame('pending', $guestOrder->status);
        // A second order waits until staff handle the first.
        $this->post($url, ['items' => [['menu_item_id' => $tea->id, 'quantity' => 1]]])->assertSessionHasErrors('items');

        // Guests can't accept it themselves.
        $this->postJson(route('calls.orders.accept', $guestOrder))->assertUnauthorized();

        // It rings for staff with the lines and total.
        $waiter = User::factory()->role(Role::Waiter)->create();
        $this->actingAs($waiter)->getJson(route('calls.pending'))->assertOk()
            ->assertJsonPath('calls.0.type', 'order')->assertJsonPath('calls.0.place', 'table')
            ->assertJsonPath('calls.0.order.total', '390.00')
            ->assertJsonPath('calls.0.order.lines.0.quantity', 2);

        // Kitchen staff can't accept it.
        $this->actingAs(User::factory()->role(Role::Kitchen)->create())->postJson(route('calls.orders.accept', $guestOrder))->assertForbidden();

        $this->actingAs($waiter)->postJson(route('calls.orders.accept', $guestOrder))->assertOk()->assertJsonPath('added', 2);
        $order = Order::query()->where('dining_table_id', $table->id)->sole();
        $this->assertSame(3, (int) $order->items()->sum('quantity'));
        $this->assertSame(0, $order->items()->where('status', OrderItemStatus::Draft->value)->count());
        $this->assertSame(TableStatus::Occupied, $table->fresh()?->status);
        $this->assertSame('accepted', $guestOrder->fresh()?->status);

        // Handled once only; the guest sees it confirmed.
        $this->actingAs($waiter)->postJson(route('calls.orders.accept', $guestOrder))->assertUnprocessable();
        $call = $guestOrder->fresh()?->service_call_id;
        $publicId = ServiceCall::query()->whereKey($call)->value('public_id');
        $this->getJson(route('guest.calls.status', [$table->qr_token, $publicId]))->assertJsonPath('order.status', 'accepted');
    }

    public function test_staff_reject_with_a_reason(): void
    {
        Settings::save(['guest_ordering' => true], User::factory()->superAdmin()->create());
        $table = DiningTable::factory()->create();
        $item = MenuItem::factory()->create(['show_on_qr' => true]);
        $this->post(route('guest.order.store', $table->qr_token), ['items' => [['menu_item_id' => $item->id, 'quantity' => 1]]])->assertSessionHasNoErrors();
        $guestOrder = GuestOrder::query()->sole();

        $this->actingAs(User::factory()->role(Role::Cashier)->create())
            ->postJson(route('calls.orders.reject', $guestOrder), ['reason' => str_repeat('x', 200)])->assertUnprocessable();
        $this->actingAs(User::factory()->role(Role::Cashier)->create())
            ->postJson(route('calls.orders.reject', $guestOrder), ['reason' => 'Kitchen closed'])->assertOk();
        $this->assertSame('rejected', $guestOrder->fresh()?->status);
        $this->assertSame(0, Order::query()->count());
    }
}
