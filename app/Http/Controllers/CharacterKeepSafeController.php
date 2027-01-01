<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Requests\UpdateCharacterKeepSafeRequest;
use App\Models\Character;
use Illuminate\Http\JsonResponse;

/**
 * 31 Dec: mark one of your pilots as too valuable to light a cyno (or take that back).
 */
final class CharacterKeepSafeController extends Controller
{
    public function update(UpdateCharacterKeepSafeRequest $request, Character $character): JsonResponse
    {
        $character->forceFill(['keep_safe' => $request->boolean('keep_safe')])->save();

        return response()->json(['keep_safe' => $character->keep_safe]);
    }
}
