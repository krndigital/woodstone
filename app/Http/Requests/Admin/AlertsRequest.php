<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin;

use App\Enums\Permission;
use App\Models\User;
use App\Support\Ringtones;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** Alerts & ringtones: guest QR options, volume, and one uploaded sound per alert. */
class AlertsRequest extends FormRequest
{
    public function authorize(): bool
    {
        $user = $this->user();

        return $user instanceof User && $user->hasPermission(Permission::ManageSettings);
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        if ($this->routeIs('admin.alerts.ringtone')) {
            return [
                'event' => ['required', Rule::in(array_keys(Ringtones::EVENTS))],
                'file' => ['required', 'file', 'max:2048', 'mimes:mp3,wav,ogg,m4a', 'mimetypes:audio/mpeg,audio/mp3,audio/wav,audio/x-wav,audio/wave,audio/ogg,audio/mp4,audio/x-m4a,audio/aac'],
            ];
        }

        return [
            'guest_ordering' => ['required', 'boolean'],
            'guest_call_any_status' => ['required', 'boolean'],
            'ring_volume' => ['required', 'integer', 'min:10', 'max:100'],
        ];
    }
}
