<?php

namespace Tests\Feature;

use App\Filament\Resources\UserResource\Pages\EditUser;
use App\Filament\Resources\UserResource\Pages\ListUsers;
use App\Models\Counties;
use App\Models\RolesModel;
use App\Models\User;
use App\Models\UserAccountEvent;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Livewire\Livewire;
use Tests\Support\AdminPanelDatabase;
use Tests\TestCase;

/**
 * @preserveGlobalState disabled
 *
 * @runTestsInSeparateProcesses
 */
class AuthPasswordLifecycleTest extends TestCase
{
    private const PASSWORD = 'signup-strong-password';

    private Counties $county;

    private string $otpCode;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:',
            'services.talksasa.api_key' => 'test-talksasa-key',
            'services.talksasa.base_url' => 'https://bulksms.talksasa.com/api/v3',
            'services.talksasa.sender_id' => 'VisibleDM',
        ]);
        DB::purge('sqlite');
        DB::reconnect('sqlite');
        Queue::fake();
        Http::preventStrayRequests();
        Http::fake([
            'bulksms.talksasa.com/*' => function (Request $request) {
                preg_match('/\b\d{6}\b/', $request['message'], $matches);
                $this->otpCode = $matches[0];

                return Http::response(['message_id' => 'test-signup-otp'], 200);
            },
        ]);
        AdminPanelDatabase::build();
        // Sign-in reads a MySQL-only fraud summary. These isolated SQLite fixtures
        // contain no fraud reviews, so JSON_SEARCH must always return NULL here.
        DB::connection()->getPdo()->sqliteCreateFunction('JSON_SEARCH', static fn ($document, $mode, $value) => null, 3);
        RolesModel::firstOrCreate(['name' => 'Customer Champion'], ['slug' => 'salesman']);
        $this->county = Counties::create(['name' => 'Nairobi', 'capital' => 'Nairobi', 'code' => '047']);
        \Filament\Facades\Filament::setCurrentPanel(\Filament\Facades\Filament::getPanel('admin'));
    }

    private function signup(): User
    {
        $response = $this->postJson('/api/v1/auth/signup', [
            'fullname' => 'Signup Password User', 'username' => 'signup_password_user',
            'phone' => '+254712345678', 'email' => 'signup-password@example.test',
            'password' => self::PASSWORD, 'password_confirmation' => self::PASSWORD,
            'occupation' => 'Promoter', 'gender' => 'Male', 'county' => $this->county->id,
        ])->assertOk()->assertJsonPath('data.requires_phone_verification', true)->assertJsonMissingPath('data.password');

        return User::findOrFail($response->json('data.user_id'));
    }

    private function verifyPhone(User $user): void
    {
        $this->postJson('/api/v1/auth/signup/otp/verify', ['phone' => $user->phone, 'otp' => $this->otpCode])
            ->assertOk()->assertJsonPath('data.user_id', $user->id)->assertJsonPath('data.is_active', false);
        $user->refresh();
    }

    private function activeSignup(): User
    {
        $user = $this->signup();
        $this->verifyPhone($user);
        $user->update(['is_active' => true]);

        return $user;
    }

    private function signIn(string $identifier, string $password = self::PASSWORD): TestResponse
    {
        return $this->postJson('/api/v1/auth/signin', [
            'username' => $identifier, 'password' => $password, 'app_version' => 'password-regression-test',
        ]);
    }

    private function resetInDashboard(User $user, string $password): void
    {
        $this->actingAs(AdminPanelDatabase::user());
        Livewire::test(ListUsers::class)->callTableAction('reset_password', $user, [
            'password' => $password, 'password_confirmation' => $password,
        ])->assertHasNoTableActionErrors();
    }

    public function test_signup_password_works_for_username_email_and_phone_without_a_reset(): void
    {
        $user = $this->activeSignup();
        $storedHash = $user->getRawOriginal('password');
        $this->assertTrue(Hash::check(self::PASSWORD, $storedHash));
        $this->assertNotSame(self::PASSWORD, $storedHash);
        foreach ([$user->username, $user->email, $user->phone] as $identifier) {
            $this->signIn($identifier)->assertOk()->assertJsonPath('data.id', $user->id)
                ->assertJsonPath('message', 'Successfully logged in.')->assertJsonStructure(['token'])
                ->assertJsonMissingPath('data.password');
        }
        $this->assertSame(3, $user->tokens()->count());
        $this->assertSame($storedHash, $user->fresh()->getRawOriginal('password'));
    }

    public function test_correct_signup_password_still_requires_phone_verification_and_activation(): void
    {
        $user = $this->signup();
        $storedHash = $user->getRawOriginal('password');
        $this->signIn($user->username)->assertUnauthorized()->assertJsonPath('requires_phone_verification', true);
        $this->assertSame(0, $user->tokens()->count());
        $this->verifyPhone($user);
        $this->signIn($user->username)->assertUnauthorized()->assertJsonPath('message', 'Account not yet Activated');
        $this->assertSame(0, $user->tokens()->count());
        $this->assertSame($storedHash, $user->fresh()->getRawOriginal('password'));
    }

    public function test_wrong_password_or_unknown_account_cannot_obtain_a_token(): void
    {
        $user = $this->activeSignup();
        $storedHash = $user->getRawOriginal('password');
        $this->signIn($user->username, 'wrong-password')->assertUnauthorized()->assertJsonMissingPath('token');
        $this->signIn('missing-user')->assertUnauthorized()->assertJsonMissingPath('token');
        $this->assertSame(0, $user->tokens()->count());
        $this->assertSame($storedHash, $user->fresh()->getRawOriginal('password'));
    }

    public function test_dashboard_reset_hashes_once_revokes_sessions_and_accepts_only_the_new_password(): void
    {
        $user = $this->activeSignup();
        $this->signIn($user->username)->assertOk();
        $this->assertSame(1, $user->tokens()->count());
        DB::table('sessions')->insert([
            'id' => 'password-reset-session', 'user_id' => $user->id, 'payload' => 'test-session', 'last_activity' => time(),
        ]);
        $newPassword = 'new-dashboard-password';
        $this->resetInDashboard($user, $newPassword);
        $user->refresh();
        $this->assertTrue(Hash::check($newPassword, $user->password));
        $this->assertFalse(Hash::check(self::PASSWORD, $user->password));
        $this->assertNotNull($user->phone_verified_at);
        $this->assertTrue($user->is_active);
        $this->assertSame(0, $user->tokens()->count());
        $this->assertDatabaseMissing('sessions', ['user_id' => $user->id]);
        $audit = UserAccountEvent::where('user_id', $user->id)->where('action', 'profile_updated')->firstOrFail();
        $this->assertContains('password', $audit->metadata['changed_fields']);
        $this->assertStringNotContainsString($newPassword, $audit->toJson());
        $this->assertStringNotContainsString($user->password, $audit->toJson());
        $this->signIn($user->username)->assertUnauthorized();
        $this->signIn($user->username, $newPassword)->assertOk()->assertJsonPath('data.id', $user->id);
    }

    public function test_editing_a_profile_without_a_new_password_preserves_the_working_signup_password(): void
    {
        $user = $this->activeSignup();
        $storedHash = $user->getRawOriginal('password');
        $this->actingAs(AdminPanelDatabase::user());
        Livewire::test(EditUser::class, ['record' => $user->id])->fillForm([
            'fullname' => 'Updated Signup User', 'password' => '',
        ])->call('save')->assertHasNoFormErrors();
        $this->assertSame($storedHash, $user->fresh()->getRawOriginal('password'));
        $this->signIn($user->username)->assertOk()->assertJsonPath('data.id', $user->id);
    }

    public function test_legacy_double_hashed_password_stays_unchanged_until_reset_and_works_afterward(): void
    {
        $user = $this->activeSignup();
        // Reproduce a record saved by the old signup implementation.
        $user->password = Hash::make(self::PASSWORD);
        $user->save();
        $legacyHash = $user->getRawOriginal('password');
        $this->assertFalse(Hash::check(self::PASSWORD, $legacyHash));
        $this->signIn($user->username)->assertUnauthorized();
        $this->assertSame($legacyHash, $user->fresh()->getRawOriginal('password'));
        $this->resetInDashboard($user, self::PASSWORD);
        $this->assertTrue(Hash::check(self::PASSWORD, $user->fresh()->password));
        $this->signIn($user->username)->assertOk()->assertJsonPath('data.id', $user->id);
    }
}
