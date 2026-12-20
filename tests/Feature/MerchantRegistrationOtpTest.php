<?php

namespace Tests\Feature;

use App\Mail\MerchantRegistrationOtpMail;
use App\Models\User;
use App\Services\Auth\MerchantRegistrationOtpService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Tests\Concerns\MerchantRegistrationOtp;
use Tests\TestCase;

class MerchantRegistrationOtpTest extends TestCase
{
    use MerchantRegistrationOtp, RefreshDatabase;

    private const EMAIL = 'owner@example.test';

    private const PASSWORD = 'secret-pass-123';

    protected function setUp(): void
    {
        parent::setUp();

        config(['tenancy.bootstrappers' => []]);
    }

    private function url(string $path): string
    {
        return 'http://localhost/api/'.$path;
    }

    private function payload(string $email = self::EMAIL, array $overrides = []): array
    {
        return array_merge([
            'name' => 'Chủ shop',
            'email' => $email,
            'password' => self::PASSWORD,
        ], $overrides);
    }

    private function wrongCode(string $code): string
    {
        return $code === '000000' ? '111111' : '000000';
    }

    public function test_register_requires_a_valid_email_bound_otp_before_creating_user_or_token(): void
    {
        Mail::fake();

        $this->postJson($this->url('auth/register'), $this->payload())
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['otp']);
        $this->assertDatabaseCount('users', 0);

        $code = $this->requestMerchantRegistrationOtp(self::EMAIL);

        $this->postJson($this->url('auth/register'), $this->payload('other@example.test', ['otp' => $code]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['otp']);
        $this->assertDatabaseCount('users', 0);

        $this->postJson($this->url('auth/register'), $this->payload(self::EMAIL, [
            'otp' => $this->wrongCode($code),
        ]))->assertUnprocessable()->assertJsonValidationErrors(['otp']);
        $this->assertDatabaseCount('users', 0);

        $response = $this->postJson($this->url('auth/register'), $this->payload(self::EMAIL, [
            'otp' => $code,
            'password_confirmation' => self::PASSWORD,
        ]))->assertCreated();

        $response->assertJsonPath('data.email', self::EMAIL);
        $this->assertNotEmpty($response->json('meta.token'));

        $user = User::where('email', self::EMAIL)->firstOrFail();
        $this->assertNotNull($user->email_verified_at);

        $this->assertSame(
            'invalid',
            app(MerchantRegistrationOtpService::class)->verify(self::EMAIL, '127.0.0.1', $code),
            'A consumed registration OTP must not verify again.',
        );
    }

    public function test_otp_request_response_and_logs_never_expose_the_code(): void
    {
        Mail::fake();
        Log::spy();

        $response = $this->postJson($this->url('auth/register/otp'), $this->payload(self::EMAIL, [
            'password_confirmation' => self::PASSWORD,
        ]))->assertOk()->assertJsonPath('message', 'Mã xác minh đã được gửi tới email.');

        $mailable = Mail::sent(MerchantRegistrationOtpMail::class)->last();
        $this->assertNotNull($mailable);
        $this->assertSame(self::EMAIL, $mailable->email);
        $this->assertMatchesRegularExpression('/^\d{6}$/', $mailable->code);
        $this->assertStringNotContainsString($mailable->code, $response->getContent());
        $this->assertArrayNotHasKey('code', $response->json());
        $this->assertArrayNotHasKey('otp', $response->json());
        $this->assertArrayNotHasKey('code_hash', $response->json());

        Log::shouldNotHaveReceived('info');
        Log::shouldNotHaveReceived('debug');
    }

    public function test_otp_request_validates_registration_fields_or_email(): void
    {
        Mail::fake();
        User::factory()->create(['email' => 'taken@example.test']);

        $this->postJson($this->url('auth/register/otp'), [
            'name' => 'A', 'email' => 'not-an-email', 'password' => self::PASSWORD,
        ])->assertUnprocessable()->assertJsonValidationErrors(['email']);

        $this->postJson($this->url('auth/register/otp'), [
            'name' => 'A', 'email' => 'taken@example.test', 'password' => self::PASSWORD,
        ])->assertUnprocessable()->assertJsonValidationErrors(['email']);

        $this->postJson($this->url('auth/register/otp'), [
            'name' => 'A', 'email' => self::EMAIL, 'password' => 'short',
        ])->assertUnprocessable()->assertJsonValidationErrors(['password']);

        $this->postJson($this->url('auth/register/otp'), [
            'email' => self::EMAIL, 'password' => self::PASSWORD,
        ])->assertUnprocessable()->assertJsonValidationErrors(['name']);

        Mail::assertSentCount(0);

        $this->postJson($this->url('auth/register/otp'), ['email' => self::EMAIL])->assertOk();
        Mail::assertSentCount(1);
    }

    public function test_resend_cooldown_and_new_code_invalidates_previous(): void
    {
        Mail::fake();

        $oldCode = $this->requestMerchantRegistrationOtp(self::EMAIL);

        $this->postJson($this->url('auth/register/otp'), $this->payload())
            ->assertStatus(429)
            ->assertJsonPath('code', 'register_otp_cooldown')
            ->assertJsonStructure(['message', 'code', 'retry_after']);
        Mail::assertSentCount(1);

        $this->travel(61)->seconds();

        $newCode = $this->requestMerchantRegistrationOtp(self::EMAIL);
        Mail::assertSentCount(2);
        $this->assertNotSame($oldCode, $newCode);

        $this->postJson($this->url('auth/register'), $this->payload(self::EMAIL, [
            'otp' => $oldCode,
        ]))->assertUnprocessable()->assertJsonValidationErrors(['otp']);
        $this->assertDatabaseCount('users', 0);

        $this->postJson($this->url('auth/register'), $this->payload(self::EMAIL, [
            'otp' => $newCode,
        ]))->assertCreated();
        $this->assertDatabaseCount('users', 1);
    }

    public function test_expired_otp_is_rejected(): void
    {
        Mail::fake();
        $code = $this->requestMerchantRegistrationOtp(self::EMAIL);

        $this->travel(11)->minutes();

        $this->postJson($this->url('auth/register'), $this->payload(self::EMAIL, [
            'otp' => $code,
        ]))->assertUnprocessable()->assertJsonValidationErrors(['otp']);
        $this->assertDatabaseCount('users', 0);
    }

    public function test_email_attempt_limit_blocks_further_guesses(): void
    {
        Mail::fake();
        $code = $this->requestMerchantRegistrationOtp(self::EMAIL);

        for ($attempt = 0; $attempt < 5; $attempt++) {
            $this->postJson($this->url('auth/register'), $this->payload(self::EMAIL, [
                'otp' => $this->wrongCode($code),
            ]))->assertUnprocessable()->assertJsonValidationErrors(['otp']);
        }

        $this->postJson($this->url('auth/register'), $this->payload(self::EMAIL, [
            'otp' => $code,
        ]))->assertUnprocessable()->assertJsonValidationErrors(['otp']);
        $this->assertDatabaseCount('users', 0);
    }

    public function test_ip_attempt_limit_blocks_verification_across_emails(): void
    {
        Mail::fake();

        for ($index = 0; $index < 10; $index++) {
            $email = 'ip-'.$index.'@example.test';
            $code = $this->requestMerchantRegistrationOtp($email);

            $this->postJson($this->url('auth/register'), $this->payload($email, [
                'otp' => $this->wrongCode($code),
            ]))->assertUnprocessable()->assertJsonValidationErrors(['otp']);
        }

        $blockedEmail = 'ip-10@example.test';
        $blockedCode = $this->requestMerchantRegistrationOtp($blockedEmail);

        $this->postJson($this->url('auth/register'), $this->payload($blockedEmail, [
            'otp' => $blockedCode,
        ]))->assertStatus(429)->assertJsonPath('code', 'too_many_attempts');
        $this->assertDatabaseCount('users', 0);
    }

    public function test_otp_is_stored_hashed_in_the_shared_database_cache(): void
    {
        config(['cache.default' => 'database']);
        Cache::getFacadeRoot()->setDefaultDriver('database');
        Cache::store('database')->flush();
        Mail::fake();

        $this->postJson($this->url('auth/register/otp'), $this->payload())->assertOk();

        $code = Mail::sent(MerchantRegistrationOtpMail::class)->last()->code;
        $stored = Cache::store('database')->getStore()
            ->getConnection()
            ->table('cache')
            ->pluck('value')
            ->implode("\n");

        $this->assertStringContainsString('code_hash', $stored);
        $this->assertStringNotContainsString('"'.$code.'"', $stored);
    }

    public function test_registration_normalizes_email_across_otp_and_signup(): void
    {
        Mail::fake();

        $this->postJson($this->url('auth/register/otp'), $this->payload('  OWNER@Example.TEST  '))
            ->assertOk();

        $mailable = Mail::sent(MerchantRegistrationOtpMail::class)->last();
        $this->assertNotNull($mailable);
        $this->assertSame(self::EMAIL, $mailable->email);

        $this->postJson($this->url('auth/register'), $this->payload('Owner@EXAMPLE.test', [
            'otp' => $mailable->code,
        ]))->assertCreated()->assertJsonPath('data.email', self::EMAIL);

        $this->assertDatabaseHas('users', ['email' => self::EMAIL]);
        $this->assertDatabaseMissing('users', ['email' => 'Owner@EXAMPLE.test']);
    }

    public function test_registration_rejects_existing_mixed_case_email_at_both_steps(): void
    {
        Mail::fake();
        User::factory()->create(['email' => 'MixedCase@Example.Test']);

        $this->postJson($this->url('auth/register/otp'), $this->payload('mixedcase@example.test'))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['email']);
        Mail::assertSentCount(0);

        $this->postJson($this->url('auth/register'), $this->payload('  MixedCase@Example.Test  ', [
            'otp' => '123456',
        ]))->assertUnprocessable()
            ->assertJsonValidationErrors(['email']);
        $this->assertDatabaseCount('users', 1);
    }

    public function test_registration_rejects_legacy_mixed_case_email_with_surrounding_spaces_at_both_steps(): void
    {
        Mail::fake();
        User::factory()->create(['email' => '  LegacyMixed@Example.Test  ']);

        $this->postJson($this->url('auth/register/otp'), $this->payload('legacymixed@example.test'))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['email']);
        Mail::assertSentCount(0);

        $this->postJson($this->url('auth/register'), $this->payload('  LEGACYMIXED@EXAMPLE.TEST  ', [
            'otp' => '123456',
        ]))->assertUnprocessable()
            ->assertJsonValidationErrors(['email']);

        $this->assertDatabaseCount('users', 1);
    }

    public function test_registration_rejects_non_string_email_payloads_safely(): void
    {
        Mail::fake();

        foreach ([['owner@example.test'], 12345, null, true] as $email) {
            $this->postJson($this->url('auth/register/otp'), $this->payload(self::EMAIL, ['email' => $email]))
                ->assertUnprocessable()
                ->assertJsonValidationErrors(['email']);

            $this->postJson($this->url('auth/register'), $this->payload(self::EMAIL, [
                'email' => $email,
                'otp' => '123456',
            ]))->assertUnprocessable()
                ->assertJsonValidationErrors(['email']);
        }

        Mail::assertSentCount(0);
        $this->assertDatabaseCount('users', 0);
    }

    public function test_mail_delivery_failure_returns_a_safe_503_message(): void
    {
        Log::spy();
        Mail::shouldReceive('to')->once()->andThrow(new \RuntimeException('SMTP credentials secret'));

        $response = $this->postJson($this->url('auth/register/otp'), $this->payload())
            ->assertStatus(503)
            ->assertJsonPath('message', 'Không thể gửi mã xác minh. Vui lòng thử lại.');

        $this->assertStringNotContainsString('SMTP', $response->getContent());
        $this->assertDatabaseCount('users', 0);
    }
}
