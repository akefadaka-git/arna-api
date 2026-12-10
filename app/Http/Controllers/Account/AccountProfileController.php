<?php

declare(strict_types=1);

namespace App\Http\Controllers\Account;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use MaaleArna\Arna\Core\Auth\Models\User as CoreUser;

final class AccountProfileController extends Controller
{
    /**
     * Update only personal-name and address fields owned by the account.
     * Login identifiers are intentionally handled by the step-up identity API.
     */
    public function update(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'first_name_am' => ['sometimes', 'nullable', 'string', 'max:100'],
            'first_name_en' => ['sometimes', 'nullable', 'string', 'max:100'],
            'father_name_am' => ['sometimes', 'nullable', 'string', 'max:100'],
            'father_name_en' => ['sometimes', 'nullable', 'string', 'max:100'],
            'grandfather_name_am' => ['sometimes', 'nullable', 'string', 'max:100'],
            'grandfather_name_en' => ['sometimes', 'nullable', 'string', 'max:100'],
            'address' => ['sometimes', 'nullable', 'string', 'max:255'],
        ]);

        if ($validated === []) {
            throw ValidationException::withMessages([
                'profile' => ['Provide at least one supported profile field.'],
            ]);
        }

        $user = $request->user();
        if (! $user instanceof CoreUser) {
            return response()->json([
                'success' => false,
                'error' => ['code' => 'AUTH_UNAUTHENTICATED', 'message' => 'Authentication is required.'],
            ], 401);
        }

        $user->fill($validated)->save();

        return response()->json([
            'success' => true,
            'data' => [
                'profile' => [
                    'id' => $user->getKey(),
                    'name' => $user->name,
                    'first_name_am' => $user->first_name_am,
                    'first_name_en' => $user->first_name_en,
                    'father_name_am' => $user->father_name_am,
                    'father_name_en' => $user->father_name_en,
                    'grandfather_name_am' => $user->grandfather_name_am,
                    'grandfather_name_en' => $user->grandfather_name_en,
                    'address' => $user->address,
                ],
            ],
        ]);
    }
}
