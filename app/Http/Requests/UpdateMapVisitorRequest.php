<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Models\Map;
use App\Models\MapVisitor;
use App\Models\User;
use Illuminate\Container\Attributes\CurrentUser;
use Illuminate\Container\Attributes\RouteParameter;
use Illuminate\Foundation\Http\FormRequest;

final class UpdateMapVisitorRequest extends FormRequest
{
    public function authorize(#[RouteParameter('mapVisitor')] MapVisitor $mapVisitor, #[CurrentUser] User $user): bool
    {
        return $user->can('update', Map::query()->findOrFail($mapVisitor->map_id));
    }

    /**
     * @return array<string, list<string>>
     */
    public function rules(): array
    {
        return [
            'pilot_name' => ['sometimes', 'nullable', 'string', 'max:80'],
            'pilot_id' => ['sometimes', 'nullable', 'integer', 'min:1'],
            'ours' => ['sometimes', 'boolean'],
        ];
    }
}
