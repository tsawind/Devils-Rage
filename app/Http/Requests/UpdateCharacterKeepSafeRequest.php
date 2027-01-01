<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Models\Character;
use App\Models\User;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

/**
 * 31 Dec: a pilot too valuable to light a cyno, marked by its owner.
 */
final class UpdateCharacterKeepSafeRequest extends FormRequest
{
    public function authorize(): bool
    {
        $character = $this->route('character');
        $user = $this->user();

        return $character instanceof Character && $user instanceof User && $character->user_id === $user->id;
    }

    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'keep_safe' => ['required', 'boolean'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'keep_safe.required' => 'Say whether to keep this pilot safe.',
        ];
    }
}
