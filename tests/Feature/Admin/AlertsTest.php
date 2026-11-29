<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Enums\Role;
use App\Models\User;
use App\Support\Settings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class AlertsTest extends TestCase
{
    use RefreshDatabase;

    public function test_owner_sets_guest_options_volume_and_ringtones(): void
    {
        Storage::fake('public');
        $owner = User::factory()->superAdmin()->create();

        $this->get(route('admin.alerts.edit'))->assertRedirect(route('login'));
        $this->actingAs(User::factory()->role(Role::Waiter)->create())->get(route('admin.alerts.edit'))->assertForbidden();
        $this->actingAs($owner)->get(route('admin.alerts.edit'))->assertOk();

        $this->actingAs($owner)->put(route('admin.alerts.update'), ['guest_ordering' => false, 'guest_call_any_status' => true, 'ring_volume' => 5])
            ->assertSessionHasErrors('ring_volume');
        $this->actingAs($owner)->put(route('admin.alerts.update'), ['guest_ordering' => false, 'guest_call_any_status' => true, 'ring_volume' => 60])
            ->assertSessionHasNoErrors();
        Settings::flush();
        $this->assertFalse(Settings::bool('guest_ordering'));
        $this->assertTrue(Settings::bool('guest_call_any_status'));

        $this->actingAs($owner)->post(route('admin.alerts.ringtone'), ['event' => 'cabin', 'file' => UploadedFile::fake()->create('x.exe', 10, 'application/x-msdownload')])
            ->assertSessionHasErrors('file');
        $this->actingAs($owner)->post(route('admin.alerts.ringtone'), ['event' => 'cabin', 'file' => UploadedFile::fake()->create('bell.mp3', 40, 'audio/mpeg')])
            ->assertSessionHasNoErrors();
        Settings::flush();
        $path = (array) Settings::get('ringtones');
        Storage::disk('public')->assertExists((string) $path['cabin']);

        // A waiter's screens get the ringtone URL and volume.
        $this->actingAs(User::factory()->role(Role::Waiter)->create())->get(route('pos.index'))
            ->assertInertia(fn ($page) => $page->where('alerts.volume', 60)->where('alerts.urls.cabin', Storage::disk('public')->url((string) $path['cabin'])));

        $this->actingAs($owner)->delete(route('admin.alerts.ringtone.remove', 'cabin'))->assertSessionHasNoErrors();
        Storage::disk('public')->assertMissing((string) $path['cabin']);
        $this->actingAs($owner)->delete(route('admin.alerts.ringtone.remove', 'nope'))->assertNotFound();
    }
}
