<?php

declare(strict_types=1);

namespace App\Http\Requests\Pos;

/** Who ordered an item in a shared table / cabin (separate bills, FR-4.5). */
class SetGuestRequest extends PosRequest
{
    /**
     * @return array<string, list<string>>
     */
    public function rules(): array
    {
        return ['guest' => ['nullable', 'string', 'max:40']];
    }
}
