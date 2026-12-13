<?php

declare(strict_types=1);

namespace App\Http\Controllers\Account;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use MaaleArna\Arna\Core\Auth\Models\User as CoreUser;

final class AccountContactVerificationController extends Controller
{
    /**
     * Resend verification only to the authenticated account's current email.
     * The client cannot nominate another address or probe account existence.
     */
    public function resendEmail(Request $request): JsonResponse
    {
        $user = $request->user();

        if (! $user instanceof CoreUser || ! $user->is_active || $user->trashed()) {
            return response()->json([
                'success' => false,
                'error' => ['code' => 'AUTH_UNAUTHENTICATED', 'message' => 'Authentication is required.'],
            ], 401);
        }

        if ($user->hasVerifiedEmail()) {
            return response()->json([
                'success' => false,
                'error' => ['code' => 'AUTH_EMAIL_ALREADY_VERIFIED', 'message' => 'This email address is already verified.'],
            ], 409);
        }

        $user->sendEmailVerificationNotification();

        return response()->json([
            'success' => true,
            'data' => ['verification_email_sent' => true],
        ]);
    }
}
