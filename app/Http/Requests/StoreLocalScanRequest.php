<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Models\Map;
use Illuminate\Foundation\Http\FormRequest;

final class StoreLocalScanRequest extends FormRequest
{
    public function authorize(): bool
    {
        $map = $this->route('map');

        return $map instanceof Map && $this->user()?->can('update', $map) === true;
    }

    /**
     * @return array<string, list<string>>
     */
    public function rules(): array
    {
        return [
            'text' => ['required', 'string', 'max:30000'],
            // The system it was copied in (EVE's id); without it the list is read but not kept.
            'solarsystem_id' => ['nullable', 'integer', 'exists:solarsystems,id'],
            'pilot' => ['nullable', 'string', 'max:80'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'text.required' => 'Copy the names in Local first (click one, Ctrl+A, Ctrl+C).',
            'text.max' => 'That is too long for a Local list.',
        ];
    }
}
