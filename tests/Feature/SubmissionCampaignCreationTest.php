<?php

namespace Tests\Feature;

use App\Models\AdvertSubmission;
use App\Models\AdvertSubmissionMedia;
use App\Models\AppVersion;
use App\Models\Campaign;
use App\Models\CampaignOwnerProfile;
use App\Models\TokenHold;
use App\Models\TokenTransaction;
use App\Models\TokenType;
use App\Models\TokenWallet;
use App\Models\User;
use App\Services\TokenService;
use App\Services\TokenUsageService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\AdminPanelDatabase;
use Tests\TestCase;

/**
 * @preserveGlobalState disabled
 *
 * @runTestsInSeparateProcesses
 */
class SubmissionCampaignCreationTest extends TestCase
{
    private User $owner;

    private string $apiToken;

    private string $originalPublicPath;

    private string $temporaryPublicPath;

    protected function setUp(): void
    {
        parent::setUp();
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:']);
        DB::purge('sqlite');
        DB::reconnect('sqlite');
        Queue::fake();
        Http::preventStrayRequests();
        AdminPanelDatabase::build();
        AppVersion::create(['versions' => '1.0.0']);
        $this->owner = AdminPanelDatabase::user('campaign_owner');
        $this->owner->update(['fullname' => 'Amina Njeri']);
        $this->apiToken = $this->owner->createToken('api-token-v1.0.0')->plainTextToken;
        TokenType::where('code', 'EMERALD')->update(['unit_price' => 20, 'is_active' => true]);
        TokenType::query()->update(['people_per_token' => 10]);
        foreach (TokenType::codes() as $code) {
            app(TokenService::class)->adjustBalance($this->owner->id, $code, 100, 'Campaign creation fixture');
        }
        $this->originalPublicPath = public_path();
        $this->temporaryPublicPath = sys_get_temp_dir().'/visible-submission-campaign-'.Str::uuid();
        File::ensureDirectoryExists($this->temporaryPublicPath);
        app()->usePublicPath($this->temporaryPublicPath);
    }

    protected function tearDown(): void
    {
        app()->usePublicPath($this->originalPublicPath);
        File::deleteDirectory($this->temporaryPublicPath);
        parent::tearDown();
    }

    private function submit(string $type = 'TEXT', array $extra = []): TestResponse
    {
        $data = array_replace([
            'user_id' => $this->owner->id, 'name' => 'Campaign creation brief', 'description' => 'Advert to submit',
            'type' => $type, 'target_reach' => 100,
        ], $extra);
        if (TokenType::isImageMedia($type)) {
            $data['images'] = [UploadedFile::fake()->image('original.png', 200, 200)];
        } elseif ($type === 'VIDEO') {
            $data['videos'] = [UploadedFile::fake()->create('original.mp4', 50, 'video/mp4')];
            $data['video_duration_seconds'] ??= 20;
        }
        $this->app['auth']->forgetGuards();

        return $this->post('/api/v1/campaign-owner/campaign/submission', $data, [
            'Authorization' => 'Bearer '.$this->apiToken, 'Accept' => 'application/json',
        ]);
    }

    private function profile(string $businessName): CampaignOwnerProfile
    {
        return CampaignOwnerProfile::create([
            'user_id' => $this->owner->id, 'business_name' => $businessName, 'mpesa_phone' => $this->owner->phone,
        ]);
    }

    private function wallet(string $code): TokenWallet
    {
        return TokenWallet::where('user_id', $this->owner->id)
            ->where('token_type_id', TokenType::where('code', $code)->value('id'))->firstOrFail();
    }

    private function financialState(): array
    {
        $state = [];
        foreach (['token_wallets', 'token_holds', 'token_transactions'] as $table) {
            $state[$table] = DB::table($table)->orderBy('id')->get()->toJson();
        }

        return $state;
    }

    public function test_missing_campaign_and_profile_uses_full_name_and_reserves_the_owners_wallet(): void
    {
        $response = $this->submit()->assertCreated()->assertJsonPath('data.submission.campaign.name', 'Amina Njeri campaign');
        $campaign = Campaign::sole();
        $submission = AdvertSubmission::findOrFail($response->json('data.submission.id'));
        $this->assertSame($this->owner->id, $campaign->owner_id);
        $this->assertSame($campaign->id, $submission->campaign_id);
        $this->assertSame($this->owner->id, $submission->submitted_by);
        $this->assertSame(0, CampaignOwnerProfile::count());
        $this->assertSame(89, $this->wallet('SILVER')->balance);
        $this->assertSame(11, $this->wallet('SILVER')->locked_balance);
        $this->assertSame($this->wallet('SILVER')->id, $submission->tokenHold->token_wallet_id);
    }

    public function test_profile_business_name_is_used_instead_of_full_name(): void
    {
        $profile = $this->profile('  Amina Digital Ltd  ');
        $this->submit()->assertCreated()->assertJsonPath('data.submission.campaign.name', 'Amina Digital Ltd');
        $this->assertSame($this->owner->id, Campaign::sole()->owner_id);
        $this->assertSame('  Amina Digital Ltd  ', $profile->fresh()->business_name);
    }

    public function test_empty_business_name_falls_back_to_the_users_full_name(): void
    {
        $this->profile('   ');
        $this->submit()->assertCreated()->assertJsonPath('data.submission.campaign.name', 'Amina Njeri campaign');
        $this->assertSame(1, Campaign::count());
    }

    public function test_existing_oldest_campaign_is_reused_without_renaming_or_reassigning_it(): void
    {
        $this->profile('New business name');
        $oldest = Campaign::create(['name' => 'Original campaign name', 'owner_id' => $this->owner->id]);
        $oldest->forceFill(['created_at' => now()->subDay()])->save();
        Campaign::create(['name' => 'Second campaign', 'owner_id' => $this->owner->id]);
        $this->submit()->assertCreated()->assertJsonPath('data.submission.campaign_id', $oldest->id);
        $this->assertSame(2, Campaign::count());
        $this->assertSame('Original campaign name', $oldest->fresh()->name);
        $this->assertSame($this->owner->id, $oldest->fresh()->owner_id);
    }

    public function test_repeated_submissions_reuse_the_campaign_even_if_business_details_change(): void
    {
        $campaignId = $this->submit()->assertCreated()->json('data.submission.campaign_id');
        $this->profile('Later business name');
        $this->owner->update(['fullname' => 'Updated Full Name']);
        for ($attempt = 0; $attempt < 2; $attempt++) {
            $this->submit()->assertCreated()->assertJsonPath('data.submission.campaign_id', $campaignId);
        }
        $this->assertSame(1, Campaign::count());
        $this->assertSame('Amina Njeri campaign', Campaign::sole()->name);
        $this->assertSame(3, AdvertSubmission::count());
        $this->assertSame(3, TokenHold::count());
        $this->assertSame(3, TokenTransaction::where('type', TokenTransaction::HOLD)->count());
        $this->assertSame(67, $this->wallet('SILVER')->balance);
    }

    public function test_all_media_formats_keep_their_own_wallets_and_share_the_auto_created_campaign(): void
    {
        foreach (['TEXT', 'IMAGE', 'ADS_IMAGE', 'VIDEO'] as $mediaType) {
            $tokenType = TokenType::where('media_type', $mediaType)->firstOrFail();
            $expected = app(TokenUsageService::class)->quote($tokenType, 100, $mediaType === 'VIDEO' ? 20 : null)['tokens_required'];
            $before = TokenWallet::where('user_id', $this->owner->id)->get()->keyBy('token_type_id');
            $response = $this->submit($mediaType)->assertCreated()->assertJsonPath('data.token_usage.token_type', $tokenType->code);
            foreach ($before as $typeId => $wallet) {
                $this->assertSame($wallet->balance - ($typeId === $tokenType->id ? $expected : 0), $wallet->fresh()->balance);
                $this->assertSame($wallet->locked_balance + ($typeId === $tokenType->id ? $expected : 0), $wallet->fresh()->locked_balance);
            }
            $this->assertSame(Campaign::sole()->id, $response->json('data.submission.campaign_id'));
        }
        $this->assertSame(1, Campaign::count());
        $this->assertSame(4, AdvertSubmission::count());
        $this->assertSame(3, AdvertSubmissionMedia::count());
    }

    public function test_long_unicode_full_name_fits_the_campaign_name_and_retains_the_suffix(): void
    {
        $this->owner->update(['fullname' => str_repeat('名', 255)]);
        $this->submit()->assertCreated();
        $this->assertSame(str_repeat('名', 246).' campaign', Campaign::sole()->name);
        $this->assertSame(255, mb_strlen(Campaign::sole()->name));
    }

    public function test_insufficient_tokens_roll_back_the_new_campaign_and_financial_records(): void
    {
        $this->wallet('SILVER')->update(['balance' => 0]);
        $before = $this->financialState();
        $this->submit()->assertStatus(402)->assertJsonValidationErrors('tokens');
        $this->assertSame(0, Campaign::count());
        $this->assertSame(0, AdvertSubmission::count());
        $this->assertSame($before, $this->financialState());
    }

    public function test_quote_validation_rolls_back_the_new_campaign_before_any_tokens_are_reserved(): void
    {
        TokenType::where('code', 'GOLD')->update(['max_video_duration_seconds' => 10]);
        $before = $this->financialState();
        $this->submit('VIDEO', ['video_duration_seconds' => 20])->assertUnprocessable()->assertJsonValidationErrors('video_duration_seconds');
        $this->assertSame(0, Campaign::count());
        $this->assertSame(0, AdvertSubmission::count());
        $this->assertSame($before, $this->financialState());
    }

    public function test_invalid_request_does_not_create_a_campaign(): void
    {
        $before = $this->financialState();
        $this->submit(extra: ['name' => '', 'target_reach' => 0])->assertUnprocessable()->assertJsonValidationErrors(['name', 'target_reach']);
        $this->assertSame(0, Campaign::count());
        $this->assertSame($before, $this->financialState());
    }

    public function test_another_user_id_does_not_change_campaign_or_wallet_ownership(): void
    {
        $other = AdminPanelDatabase::user('campaign_owner');
        app(TokenService::class)->adjustBalance($other->id, 'SILVER', 40, 'Other owner balance');
        $otherWallet = TokenWallet::where('user_id', $other->id)->firstOrFail();
        $this->submit(extra: ['user_id' => $other->id])->assertCreated()
            ->assertJsonPath('data.submission.submitted_by', $this->owner->id)
            ->assertJsonPath('data.submission.campaign.owner_id', $this->owner->id);
        $this->assertSame(0, Campaign::where('owner_id', $other->id)->count());
        $this->assertSame(40, $otherWallet->fresh()->balance);
        $this->assertSame(0, $otherWallet->fresh()->locked_balance);
        $this->assertSame(89, $this->wallet('SILVER')->balance);
    }

    public function test_inactive_and_unauthenticated_requests_cannot_create_campaigns(): void
    {
        $before = $this->financialState();
        $validToken = $this->apiToken;
        $this->apiToken = 'invalid-token';
        $this->submit()->assertUnauthorized();
        $this->apiToken = $validToken;
        $this->owner->update(['is_active' => false]);
        $this->submit()->assertUnauthorized();
        $this->assertSame(0, Campaign::count());
        $this->assertSame($before, $this->financialState());
    }

    public function test_late_media_failure_rolls_back_campaign_tokens_and_cleans_up_the_uploaded_file(): void
    {
        AdvertSubmissionMedia::creating(static function (): void {
            throw new \RuntimeException('Simulated media record failure');
        });
        $before = $this->financialState();
        $this->submit('IMAGE')->assertStatus(500)->assertJsonPath('message', 'Failed to submit advert.');
        $this->assertSame(0, Campaign::count());
        $this->assertSame(0, AdvertSubmission::count());
        $this->assertSame(0, AdvertSubmissionMedia::count());
        $this->assertSame($before, $this->financialState());
        $this->assertSame([], File::allFiles($this->temporaryPublicPath));
    }
}
