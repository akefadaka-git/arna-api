<?php

declare(strict_types=1);

namespace App\Http\Controllers\Account;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use MaaleArna\Arna\Core\Auth\Models\User as CoreUser;

final class AccountPreferencesController extends Controller
{
    private const DEFAULTS = [
        'density' => 'comfortable',
        'notifications' => [
            'email' => true,
            'push' => true,
            'in_app_unread_only' => false,
        ],
        'dashboard' => [
            'default_view' => 'overview',
        ],
    ];

    public function show(Request $request): JsonResponse
    {
        $user = $this->user($request);
        $row = DB::table('user_preferences')->where('user_id', $user->getKey())->first();
        $stored = $row ? json_decode((string) $row->preferences, true) : [];
        $preferences = array_replace_recursive(self::DEFAULTS, is_array($stored) ? $stored : []);

        return response()->json(['success' => true, 'data' => ['preferences' => $preferences]]);
    }

    public function update(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'preferences' => ['required', 'array:density,notifications,dashboard'],
            'preferences.density' => ['sometimes', 'string', 'in:comfortable,compact'],
            'preferences.notifications' => ['sometimes', 'array:email,push,in_app_unread_only'],
            'preferences.notifications.email' => ['sometimes', 'boolean'],
            'preferences.notifications.push' => ['sometimes', 'boolean'],
            'preferences.notifications.in_app_unread_only' => ['sometimes', 'boolean'],
            'preferences.dashboard' => ['sometimes', 'array:default_view'],
            'preferences.dashboard.default_view' => ['sometimes', 'string', 'in:overview,calendar'],
        ]);

        if (($validated['preferences'] ?? []) === []) {
            throw ValidationException::withMessages([
                'preferences' => ['Provide at least one supported preference.'],
            ]);
        }

        $user = $this->user($request);
        $query = DB::table('user_preferences')->where('user_id', $user->getKey());
        $existing = $query->first();
        $stored = $existing ? json_decode((string) $existing->preferences, true) : [];
        $preferences = array_replace_recursive(
            self::DEFAULTS,
            is_array($stored) ? $stored : [],
            $validated['preferences']
        );

        if ($existing) {
            $query->update([
                'preferences' => json_encode($preferences, JSON_THROW_ON_ERROR),
                'updated_at' => now(),
            ]);
        } else {
            DB::table('user_preferences')->insert([
                'user_id' => $user->getKey(),
                'preferences' => json_encode($preferences, JSON_THROW_ON_ERROR),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        return response()->json(['success' => true, 'data' => ['preferences' => $preferences]]);
    }

    private function user(Request $request): CoreUser
    {
        $user = $request->user();
        abort_unless($user instanceof CoreUser, 401, 'Authentication is required.');

        return $user;
    }
}
