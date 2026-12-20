<?php

namespace Tests\Feature;

use App\Mail\ResetPasswordMail;
use App\Models\User;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Password;
use Tests\TenantApiTestCase;

class MerchantEmailLookupTest extends TenantApiTestCase
{
    private function login(string $email, string $password = 'password')
    {
        return $this->postJson($this->adminUrl('auth/login'), [
            'email' => $email,
            'password' => $password,
        ]);
    }

    public function test_login_accepts_case_and_surrounding_spaces_without_rewriting_legacy_email(): void
    {
        $user = User::factory()->create(['email' => 'Owner@Example.test']);

        $response = $this->login('  owner@EXAMPLE.test  ')->assertOk();

        $response->assertJsonPath('data.id', $user->id);
        $response->assertJsonPath('data.email', 'Owner@Example.test');
        $this->assertNotEmpty($response->json('meta.token'));
        $this->assertSame('Owner@Example.test', $user->fresh()->email);
    }

    public function test_login_applies_lockout_to_the_resolved_legacy_account(): void
    {
        $user = User::factory()->create([
            'email' => 'Locked@Example.test',
            'locked_at' => now(),
            'locked_reason' => 'Locked for test',
        ]);

        $this->login('  locked@example.TEST  ')->assertStatus(403)
            ->assertJsonPath('code', 'account_locked');

        $this->assertSame(0, $user->tokens()->count());
    }

    public function test_forgot_password_mails_the_resolved_persisted_address(): void
    {
        Mail::fake();
        $user = User::factory()->create(['email' => 'Forgot@Example.test']);

        $this->postJson($this->adminUrl('auth/password/forgot'), [
            'email' => '  forgot@EXAMPLE.test  ',
        ])->assertOk()->assertJsonPath('message', 'Nếu email tồn tại, liên kết đặt lại mật khẩu đã được gửi.');

        Mail::assertQueuedCount(1);
        Mail::assertQueued(ResetPasswordMail::class, fn (ResetPasswordMail $mail) => $mail->email === 'Forgot@Example.test');
        $this->assertSame('Forgot@Example.test', $user->fresh()->email);
    }

    public function test_reset_password_accepts_case_and_spaces_and_revokes_tokens(): void
    {
        $user = User::factory()->create(['email' => 'Reset@Example.test']);
        $user->createToken('old-session');
        $token = Password::broker()->createToken($user);

        $this->postJson($this->adminUrl('auth/password/reset'), [
            'token' => $token,
            'email' => '  reset@EXAMPLE.test  ',
            'password' => 'new-secret-pass',
            'password_confirmation' => 'new-secret-pass',
        ])->assertOk();

        $this->assertTrue(Hash::check('new-secret-pass', $user->fresh()->password));
        $this->assertSame(0, $user->tokens()->count());
        $this->assertSame('Reset@Example.test', $user->fresh()->email);
    }

    public function test_exact_trimmed_match_wins_when_accounts_differ_only_by_case(): void
    {
        Mail::fake();
        $upper = User::factory()->create(['email' => 'Shared@Example.test']);
        $lower = User::factory()->create(['email' => 'shared@example.test']);
        $lower->createToken('lower-session');

        $login = $this->login('  Shared@Example.test  ')->assertOk();
        $login->assertJsonPath('data.id', $upper->id);
        $this->assertSame('Shared@Example.test', $login->json('data.email'));

        $this->postJson($this->adminUrl('auth/password/forgot'), [
            'email' => ' Shared@Example.test ',
        ])->assertOk();
        Mail::assertQueuedCount(1);
        Mail::assertQueued(ResetPasswordMail::class, fn (ResetPasswordMail $mail) => $mail->email === 'Shared@Example.test');

        $upper->createToken('upper-session');
        $resetToken = Password::broker()->createToken($upper);

        $this->postJson($this->adminUrl('auth/password/reset'), [
            'token' => $resetToken,
            'email' => ' Shared@Example.test ',
            'password' => 'new-secret-pass',
            'password_confirmation' => 'new-secret-pass',
        ])->assertOk();

        $this->assertTrue(Hash::check('new-secret-pass', $upper->fresh()->password));
        $this->assertTrue(Hash::check('password', $lower->fresh()->password));
        $this->assertSame(0, $upper->tokens()->count());
        $this->assertSame(1, $lower->tokens()->count());
    }

    public function test_ambiguous_case_variant_fails_generically_without_side_effects(): void
    {
        Mail::fake();
        $upper = User::factory()->create(['email' => 'Ambiguous@Example.test']);
        $lower = User::factory()->create(['email' => 'ambiguous@example.test']);
        $upperToken = $upper->createToken('upper-session');
        $lowerToken = $lower->createToken('lower-session');
        $resetToken = Password::broker()->createToken($upper);
        $variant = 'ambiguous@EXAMPLE.test';

        $this->login($variant)->assertUnprocessable()
            ->assertJsonValidationErrors(['email'])
            ->assertJsonPath('errors.email.0', 'The provided credentials are incorrect.');

        $this->postJson($this->adminUrl('auth/password/forgot'), [
            'email' => $variant,
        ])->assertOk()->assertJsonPath('message', 'Nếu email tồn tại, liên kết đặt lại mật khẩu đã được gửi.');
        Mail::assertNothingQueued();

        $this->postJson($this->adminUrl('auth/password/reset'), [
            'token' => $resetToken,
            'email' => $variant,
            'password' => 'new-secret-pass',
            'password_confirmation' => 'new-secret-pass',
        ])->assertUnprocessable()
            ->assertJsonValidationErrors(['email'])
            ->assertJsonPath('errors.email.0', 'Liên kết đặt lại mật khẩu không hợp lệ hoặc đã hết hạn.');

        $this->assertTrue(Hash::check('password', $upper->fresh()->password));
        $this->assertTrue(Hash::check('password', $lower->fresh()->password));
        $this->assertSame(1, $upper->tokens()->whereKey($upperToken->accessToken->id)->count());
        $this->assertSame(1, $lower->tokens()->whereKey($lowerToken->accessToken->id)->count());
    }

    public function test_forgot_password_stays_generic_for_unknown_email(): void
    {
        Mail::fake();

        $this->postJson($this->adminUrl('auth/password/forgot'), [
            'email' => 'nobody@example.test',
        ])->assertOk()->assertJsonPath('message', 'Nếu email tồn tại, liên kết đặt lại mật khẩu đã được gửi.');

        Mail::assertNothingQueued();
    }
}
