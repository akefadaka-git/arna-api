<?php

declare(strict_types=1);

namespace App\Http\Controllers\Account;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Validation\Rules\File;
use MaaleArna\Arna\Core\Auth\Models\User as CoreUser;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

final class AccountAvatarController extends Controller
{
    private const DISK = 'local';

    private const URL_TTL_MINUTES = 10;

    /**
     * Store a validated avatar in the private account storage disk.
     * The generated path is never returned to the browser.
     */
    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'avatar' => [
                'required',
                File::image()->types(['jpg', 'jpeg', 'png', 'webp'])->max(2048),
                'dimensions:max_width=4096,max_height=4096',
            ],
        ]);

        $user = $request->user();
        if (! $user instanceof CoreUser) {
            return $this->unauthenticated();
        }

        $disk = Storage::disk(self::DISK);
        $oldPath = $user->avatar_path;
        $newPath = $validated['avatar']->store('account-avatars/'.$user->getKey(), self::DISK);

        if (! is_string($newPath) || $newPath === '') {
            return response()->json([
                'success' => false,
                'error' => ['code' => 'ACCOUNT_AVATAR_STORAGE_FAILED', 'message' => 'The avatar could not be stored.'],
            ], 500);
        }

        try {
            $user->forceFill(['avatar_path' => $newPath])->saveOrFail();
        } catch (\Throwable $exception) {
            $disk->delete($newPath);
            throw $exception;
        }

        if (is_string($oldPath) && $oldPath !== '' && $oldPath !== $newPath) {
            $disk->delete($oldPath);
        }

        return response()->json([
            'success' => true,
            'data' => ['avatar_url' => $this->signedUrl($user)],
        ]);
    }

    /** Remove only the authenticated user's own avatar. */
    public function destroy(Request $request): JsonResponse
    {
        $user = $request->user();
        if (! $user instanceof CoreUser) {
            return $this->unauthenticated();
        }

        $oldPath = $user->avatar_path;
        $user->forceFill(['avatar_path' => null])->saveOrFail();

        if (is_string($oldPath) && $oldPath !== '') {
            Storage::disk(self::DISK)->delete($oldPath);
        }

        return response()->json([
            'success' => true,
            'data' => ['avatar_url' => null],
        ]);
    }

    /**
     * Serve an avatar through a short-lived signed capability URL.
     * The file remains on the private disk; no public storage symlink is used.
     */
    public function asset(CoreUser $user): BinaryFileResponse
    {
        abort_if(! is_string($user->avatar_path) || $user->avatar_path === '', 404);

        $disk = Storage::disk(self::DISK);
        abort_unless($disk->exists($user->avatar_path), 404);

        $mime = $disk->mimeType($user->avatar_path);
        abort_unless(in_array($mime, ['image/jpeg', 'image/png', 'image/webp'], true), 404);

        return response()->file($disk->path($user->avatar_path), [
            'Content-Type' => $mime,
            'Cache-Control' => 'private, max-age=300',
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "default-src 'none'; sandbox",
        ]);
    }

    public static function signedUrl(CoreUser $user): ?string
    {
        if (! is_string($user->avatar_path) || $user->avatar_path === '') {
            return null;
        }

        return URL::temporarySignedRoute(
            'api.account.avatar.asset',
            now()->addMinutes(self::URL_TTL_MINUTES),
            ['user' => $user->getKey()],
        );
    }

    private function unauthenticated(): JsonResponse
    {
        return response()->json([
            'success' => false,
            'error' => ['code' => 'AUTH_UNAUTHENTICATED', 'message' => 'Authentication is required.'],
        ], 401);
    }
}
