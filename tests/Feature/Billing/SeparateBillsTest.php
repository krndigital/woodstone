<?php

declare(strict_types=1);

namespace Tests\Feature\Billing;

use App\Enums\OrderStatus;
use App\Enums\Role;
use App\Models\Bill;
use App\Models\Customer;
use App\Models\DiningTable;
use App\Models\MenuItem;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SeparateBillsTest extends TestCase
{
    use RefreshDatabase;

    /** @return array{0: Order, 1: OrderItem, 2: OrderItem} */
    private function cabinOrder(): array
    {
        $waiter = User::factory()->role(Role::Waiter)->create();
        $this->actingAs($waiter)->post(route('pos.orders.store'), ['type' => 'dine_in', 'dining_table_id' => DiningTable::factory()->create()->id, 'guests' => 5]);
        $order = Order::query()->latest('id')->firstOrFail();
        $this->actingAs($waiter)->post(route('pos.orders.items.store', $order), ['menu_item_id' => MenuItem::factory()->create(['price' => '170'])->id, 'quantity' => 3]);
        $this->actingAs($waiter)->post(route('pos.orders.items.store', $order), ['menu_item_id' => MenuItem::factory()->create(['price' => '550'])->id, 'quantity' => 1]);
        $this->actingAs($waiter)->post(route('pos.orders.kot', $order));
        [$momo, $beer] = $order->items()->orderBy('id')->get()->all();

        return [$order, $momo, $beer];
    }

    public function test_two_groups_in_one_cabin_get_their_own_bills(): void
    {
        [$order, $momo, $beer] = $this->cabinOrder();
        $cashier = User::factory()->role(Role::Cashier)->create();
        $ram = Customer::factory()->create(['credit_limit' => '5000']);

        // Every unit must be given to someone.
        $this->actingAs($cashier)->post(route('billing.settle-separately', $order), ['parts' => [
            ['payer' => 'Friends', 'method' => 'cash', 'items' => [$momo->id => 2]],
            ['payer' => 'Ram', 'method' => 'qr', 'qr_checked' => true, 'items' => [$beer->id => 1]],
        ]])->assertSessionHasErrors('parts');

        $this->actingAs($cashier)->post(route('billing.settle-separately', $order), ['parts' => [
            ['payer' => 'Friends', 'method' => 'cash', 'items' => [$momo->id => 2]],
            ['payer' => 'Ram', 'customer_id' => $ram->id, 'method' => 'due', 'items' => [$momo->id => 1, $beer->id => 1]],
        ]])->assertSessionHasNoErrors()->assertRedirect(route('pos.index'));

        $bills = Bill::query()->orderBy('id')->get();
        $this->assertCount(2, $bills);
        $this->assertNotSame($bills[0]->number, $bills[1]->number);
        $this->assertSame('340.00', $bills[0]->total);
        $this->assertSame('720.00', $bills[1]->total);
        $this->assertSame('720.00', $bills[1]->due_amount);
        $this->assertSame($ram->id, $bills[1]->customer_id);
        $this->assertSame(1060.0, (float) Bill::query()->sum('total'));
        $this->assertSame(0, Order::query()->where('status', OrderStatus::Open->value)->count());
        $this->assertSame(4, (int) OrderItem::query()->sum('quantity'));
    }

    public function test_items_are_taken_per_person_on_the_pos(): void
    {
        $waiter = User::factory()->role(Role::Waiter)->create();
        $this->actingAs($waiter)->post(route('pos.orders.store'), ['type' => 'dine_in', 'dining_table_id' => DiningTable::factory()->create()->id, 'guests' => 4]);
        $order = Order::query()->latest('id')->firstOrFail();
        $this->actingAs($waiter)->post(route('pos.orders.items.store', $order), ['menu_item_id' => MenuItem::factory()->create()->id, 'quantity' => 1, 'guest' => 'Ram'])->assertSessionHasNoErrors();
        $this->actingAs($waiter)->post(route('pos.orders.items.store', $order), ['menu_item_id' => MenuItem::factory()->create()->id, 'quantity' => 2, 'guest' => str_repeat('x', 41)])->assertSessionHasErrors('guest');
        $this->actingAs($waiter)->post(route('pos.orders.items.store', $order), ['menu_item_id' => MenuItem::factory()->create()->id, 'quantity' => 2])->assertSessionHasNoErrors();
        $shared = $order->items()->whereNull('guest')->firstOrFail();

        $this->actingAs($waiter)->patch(route('pos.items.guest', $shared), ['guest' => 'Friends'])->assertSessionHasNoErrors();
        $this->actingAs(User::factory()->role(Role::Kitchen)->create())->patch(route('pos.items.guest', $shared), ['guest' => 'Hack'])->assertForbidden();
        $this->assertEqualsCanonicalizing(['Friends', 'Ram'], $order->items()->pluck('guest')->all());

        $this->actingAs($waiter)->post(route('pos.orders.kot', $order));
        $this->actingAs(User::factory()->role(Role::Cashier)->create())->get(route('billing.checkout', $order))
            ->assertInertia(fn ($page) => $page->where('order.items.0.guest', 'Ram'));
    }

    public function test_part_paid_now_and_the_rest_goes_on_due_to_a_named_customer(): void
    {
        [$order, $momo, $beer] = $this->cabinOrder();
        $cashier = User::factory()->role(Role::Cashier)->create();

        // Hari's bill is 720: pays 200 cash (gives 500), the rest goes on due to Shyam (new customer).
        $this->actingAs($cashier)->post(route('billing.settle-separately', $order), ['parts' => [
            ['payer' => 'Ram', 'method' => 'cash', 'items' => [$momo->id => 2]],
            ['payer' => 'Hari', 'method' => 'cash', 'paid' => '200', 'tendered' => '500', 'due_name' => 'Shyam', 'items' => [$momo->id => 1, $beer->id => 1]],
        ]])->assertSessionHasNoErrors();

        $shyam = Customer::query()->where('name', 'Shyam')->firstOrFail();
        $bill = Bill::query()->orderByDesc('id')->firstOrFail();
        $this->assertSame('520.00', $bill->due_amount);
        $this->assertSame($shyam->id, $bill->customer_id);
        $cash = $bill->payments()->where('method', 'cash')->firstOrFail();
        $this->assertSame('200.00', $cash->amount);
        $this->assertSame('500.00', $cash->tendered);
        $this->assertSame(52000, $shyam->balancePaisa());

        $this->actingAs(User::factory()->superAdmin()->create())->get(route('reports.show', ['customer-bills', 'from' => now()->toDateString(), 'to' => now()->toDateString()]))
            ->assertOk()->assertInertia(fn ($page) => $page->where('data.rows.0.name', 'Shyam'));
    }

    public function test_cash_given_less_than_the_amount_is_refused(): void
    {
        [$order, $momo, $beer] = $this->cabinOrder();
        $this->actingAs(User::factory()->role(Role::Cashier)->create())->post(route('billing.settle-separately', $order), ['parts' => [
            ['payer' => 'Ram', 'method' => 'cash', 'tendered' => '100', 'items' => [$momo->id => 3, $beer->id => 1]],
        ]])->assertSessionHasErrors();
        $this->assertSame(0, Bill::query()->count());
    }

    public function test_due_needs_a_real_name_and_shows_on_dashboard_and_daily_report(): void
    {
        [$order, $momo, $beer] = $this->cabinOrder();
        $cashier = User::factory()->role(Role::Cashier)->create();

        // "Person 2" is a seat label, not a customer.
        $this->actingAs($cashier)->post(route('billing.settle-separately', $order), ['parts' => [
            ['payer' => 'Person 1', 'method' => 'cash', 'items' => [$momo->id => 3]],
            ['payer' => 'Person 2', 'method' => 'cash', 'paid' => '100', 'items' => [$beer->id => 1]],
        ]])->assertSessionHasErrors('parts.1.due_name');
        $this->assertSame(0, Customer::query()->count());

        $this->actingAs($cashier)->post(route('billing.settle-separately', $order), ['parts' => [
            ['payer' => 'Person 1', 'method' => 'cash', 'items' => [$momo->id => 3]],
            ['payer' => 'Person 2', 'method' => 'cash', 'paid' => '100', 'due_name' => 'Gita', 'items' => [$beer->id => 1]],
        ]])->assertSessionHasNoErrors();
        $gita = Customer::query()->where('name', 'Gita')->firstOrFail();

        // She pays back 200 of the 450 later.
        $this->actingAs($cashier)->post(route('customers.payments.store', $gita), ['method' => 'cash', 'amount' => '200.00'])->assertSessionHasNoErrors();

        $owner = User::factory()->superAdmin()->create();
        $this->actingAs($owner)->get(route('dashboard'))->assertInertia(fn ($page) => $page
            ->where('owner.dues.owed', 25000)->where('owner.dues.added', 45000)->where('owner.dues.received', 20000)
            ->where('owner.dues.top.0.name', 'Gita'));
        $today = now()->toDateString();
        $this->actingAs($owner)->get(route('reports.show', ['daily-sales', 'from' => $today, 'to' => $today]))
            ->assertInertia(fn ($page) => $page->where('data.rows.0.due', 45000)->where('data.rows.0.due_in', 20000));
        $this->actingAs($owner)->get(route('reports.show', ['due-book', 'from' => $today, 'to' => $today]))
            ->assertInertia(fn ($page) => $page->where('data.rows.0.customer', 'Gita')->where('data.rows.0.added', 45000)
                ->where('data.rows.1.received', 20000)->where('data.rows.1.method', 'Cash'));
        $this->actingAs($cashier)->get(route('pos.index'))->assertInertia(fn ($page) => $page->where('can.dues', true)->where('owing.0.name', 'Gita')->where('owing.0.balance', '250.00'));
        $this->actingAs(User::factory()->role(Role::Waiter)->create())->get(route('pos.index'))->assertInertia(fn ($page) => $page->where('owing', []));
    }

    public function test_rules(): void
    {
        [$order, $momo] = $this->cabinOrder();
        $this->app['auth']->forgetGuards();
        $this->post(route('billing.settle-separately', $order), [])->assertRedirect(route('login'));
        $this->actingAs(User::factory()->role(Role::Waiter)->create())->post(route('billing.settle-separately', $order), ['parts' => []])->assertForbidden();
        $this->actingAs(User::factory()->role(Role::Cashier)->create())->post(route('billing.settle-separately', $order), ['parts' => [
            ['method' => 'cash', 'items' => [$momo->id => 3]],
        ]])->assertSessionHasErrors('parts');
        $this->actingAs(User::factory()->role(Role::Cashier)->create())->post(route('billing.settle-separately', $order), ['parts' => [
            ['method' => 'points', 'items' => [$momo->id => 1]], ['method' => 'cash', 'items' => [$momo->id => 2]],
        ]])->assertSessionHasErrors('parts.0.method');
    }
}
