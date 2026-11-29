<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\AlertsRequest;
use App\Models\User;
use App\Support\Ringtones;
use App\Support\Settings;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Settings → Alerts & ringtones: guest QR ordering / calling, ring volume, and an uploaded
 * MP3 per alert (table, cabin, QR order, bill, kitchen). No upload = the built-in tone.
 */
class AlertsController extends Controller
{
    public function edit(): Response
    {
        $client = Ringtones::forClient();

        return Inertia::render('admin/Alerts', [
            'settings' => [
                'guest_ordering' => Settings::bool('guest_ordering'),
                'guest_call_any_status' => Settings::bool('guest_call_any_status'),
                'ring_volume' => $client['volume'],
            ],
            'events' => array_map(fn (string $key, string $label): array => [
                'key' => $key, 'label' => $label, 'url' => $client['urls'][$key] ?? null,
            ], array_keys(Ringtones::EVENTS), Ringtones::EVENTS),
        ]);
    }

    public function update(AlertsRequest $request): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();
        Settings::save([
            'guest_ordering' => $request->boolean('guest_ordering'),
            'guest_call_any_status' => $request->boolean('guest_call_any_status'),
            'ring_volume' => $request->integer('ring_volume'),
        ], $user);
        Inertia::flash('toast', ['type' => 'success', 'message' => __('Alerts saved.')]);

        return back();
    }

    public function uploadRingtone(AlertsRequest $request): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();
        $event = $request->string('event')->toString();
        $path = $request->file('file')?->store('ringtones', 'public');
        if (! is_string($path)) {
            return back()->withErrors(['file' => __('Upload failed. Try again.')]);
        }
        $this->setRingtone($event, $path, $user);
        Inertia::flash('toast', ['type' => 'success', 'message' => __('Ringtone saved for :e.', ['e' => Ringtones::EVENTS[$event]])]);

        return back();
    }

    public function removeRingtone(Request $request, string $event): RedirectResponse
    {
        abort_unless(isset(Ringtones::EVENTS[$event]), 404);
        /** @var User $user */
        $user = $request->user();
        $this->setRingtone($event, null, $user);
        Inertia::flash('toast', ['type' => 'success', 'message' => __('Back to the built-in tone.')]);

        return back();
    }

    private function setRingtone(string $event, ?string $path, User $user): void
    {
        $current = Ringtones::paths();
        $old = $current[$event] ?? null;
        if ($path === null) {
            unset($current[$event]);
        } else {
            $current[$event] = $path;
        }
        Settings::save(['ringtones' => $current], $user);
        if ($old !== null && $old !== $path) {
            Storage::disk('public')->delete($old);
        }
    }
}
