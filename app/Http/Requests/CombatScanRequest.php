<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Models\MapSolarsystem;
use App\Models\User;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Container\Attributes\RouteParameter;
use Illuminate\Foundation\Http\FormRequest;

final class CombatScanRequest extends FormRequest
{
    public function authorize(#[RouteParameter('mapSolarsystem')] MapSolarsystem $mapSolarsystem, #[CurrentUser] User $user): bool
    {
        return $user->can('update', $mapSolarsystem);
    }

    /**
     * @return array<string, list<string>>
     */
    public function rules(): array
    {
        return [
            'body' => ['required', 'string', 'max:20000'],
            'pilot' => ['nullable', 'string', 'max:80'],
        ];
    }
}
