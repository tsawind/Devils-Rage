<?php

declare(strict_types=1);

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

/**
 * 30 Dec: which of your pilots goes to which exit of the chain.
 */
final class WayInRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, list<string>>
     */
    public function rules(): array
    {
        return [
            'to' => ['required', 'integer'],
            'character' => ['required', 'integer'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'to.required' => 'Pick an exit of the chain.',
            'character.required' => 'Pick a pilot.',
        ];
    }
}
