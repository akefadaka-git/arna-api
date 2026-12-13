<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use MaaleArna\Arna\Core\Auth\Models\User;
use Tests\TestCase;

final class AccountAvatarIdentityTest extends TestCase
{
    use RefreshDatabase;

    public function test_authenticated_user_can_upload_and_read_only_their_private_avatar_through_a_signed_url(): void
    {
        Storage::fake('local');
        $user = User::factory()->create();

        $response = $this->actingAs($user, 'sanctum')
            ->post('/api/account/avatar', [
                'avatar' => UploadedFile::fake()->image('profile.webp', 128, 128)->mimeType('image/webp'),
            ], ['Accept' => 'application/json'])
            ->assertOk()
            ->assertJsonStructure(['success', 'data' => ['avatar_url']]);

        $user->refresh();
        $this->assertNotNull($user->avatar_path);
        Storage::disk('local')->assertExists($user->avatar_path);

        $avatarUrl = $response->json('data.avatar_url');
        $this->assertIsString($avatarUrl);
        $this->get($avatarUrl)->assertOk()->assertHeader('X-Content-Type-Options', 'nosniff');
    }

    public function test_avatar_upload_rejects_svg_and_oversized_images(): void
    {
        Storage::fake('local');
        $user = User::factory()->create();

        $this->actingAs($user, 'sanctum')
            ->postJson('/api/account/avatar', [
                'avatar' => UploadedFile::fake()->createWithContent('avatar.svg', '<svg xmlns="http://www.w3.org/2000/svg"></svg>'),
            ])
            ->assertUnprocessable();

        $this->actingAs($user, 'sanctum')
            ->post('/api/account/avatar', [
                'avatar' => UploadedFile::fake()->image('large.jpg')->size(2049),
            ], ['Accept' => 'application/json'])
            ->assertUnprocessable();

        $this->assertNull($user->fresh()->avatar_path);
        $this->assertSame([], Storage::disk('local')->allFiles('account-avatars/'.$user->id));
    }

    public function test_avatar_delete_removes_the_private_file_and_clears_the_reference(): void
    {
        Storage::fake('local');
        $user = User::factory()->create();
        $path = UploadedFile::fake()->image('avatar.png')->store('account-avatars/'.$user->id, 'local');
        $user->forceFill(['avatar_path' => $path])->save();

        $this->actingAs($user, 'sanctum')
            ->deleteJson('/api/account/avatar')
            ->assertOk()
            ->assertJsonPath('data.avatar_url', null);

        $this->assertNull($user->fresh()->avatar_path);
        Storage::disk('local')->assertMissing($path);
    }

    public function test_avatar_asset_requires_a_valid_unexpired_signature(): void
    {
        $user = User::factory()->create();
        $expired = URL::temporarySignedRoute(
            'api.account.avatar.asset',
            now()->subMinute(),
            ['user' => $user->id],
        );

        $this->get($expired)->assertForbidden();
    }

    public function test_profile_exposes_contact_verification_state_without_exposing_phone_verification_digest(): void
    {
        $user = User::factory()->create([
            'phone' => '+251911000000',
            'phone_verified_at' => now(),
            'phone_verified_phone_hash' => hash('sha256', '+251900000000'),
        ]);

        $this->assertArrayNotHasKey('avatar_path', $user->toArray());

        $this->actingAs($user, 'sanctum')
            ->getJson('/api/profile')
            ->assertOk()
            ->assertJsonPath('data.phone', '+251911000000')
            ->assertJsonPath('data.phone_is_verified', false)
            ->assertJsonPath('data.phone_verified_at', null)
            ->assertJsonMissingPath('data.phone_verified_phone_hash')
            ->assertJsonMissingPath('data.avatar_path');
    }


    public function test_profile_update_cannot_assign_the_private_avatar_storage_path(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user, 'sanctum')
            ->patchJson('/api/profile', ['avatar_path' => 'account-avatars/other-user/secret.jpg'])
            ->assertUnprocessable();

        $this->assertNull($user->fresh()->avatar_path);
    }

    public function test_authenticated_user_can_resend_only_their_own_email_verification_notification(): void
    {
        Notification::fake();
        $user = User::factory()->create(['email_verified_at' => null]);

        $this->actingAs($user, 'sanctum')
            ->postJson('/api/auth/email/verification/resend')
            ->assertOk()
            ->assertJsonPath('data.verification_email_sent', true);

        Notification::assertSentTo($user, \MaaleArna\Arna\Core\Auth\Models\CustomVerifyEmailNotification::class);
    }

    public function test_verified_email_cannot_request_another_verification_notification(): void
    {
        Notification::fake();
        $user = User::factory()->create(['email_verified_at' => now()]);

        $this->actingAs($user, 'sanctum')
            ->postJson('/api/auth/email/verification/resend')
            ->assertStatus(409)
            ->assertJsonPath('error.code', 'AUTH_EMAIL_ALREADY_VERIFIED');

        Notification::assertNothingSent();
    }
}
