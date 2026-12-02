<?php

namespace Tests\Feature;

use App\Filament\Resources\AdvertSubmissionResource\Pages\ManageAdvertSubmissions;
use App\Models\AdvertImages;
use App\Models\AdvertSubmission;
use App\Models\AdvertSubmissionMedia;
use App\Models\AppVersion;
use App\Models\Campaign;
use App\Models\TokenHold;
use App\Models\TokenTransaction;
use App\Models\TokenType;
use App\Models\TokenWallet;
use App\Models\User;
use App\Services\TokenService;
use Filament\Forms\Components\FileUpload;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Livewire\Livewire;
use Tests\Support\AdminPanelDatabase;
use Tests\TestCase;

/**
 * @preserveGlobalState disabled
 *
 * @runTestsInSeparateProcesses
 */
class FullImageSubmissionUploadsTest extends TestCase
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
        Storage::fake('local');
        Storage::fake('admin_media');
        AdminPanelDatabase::build();
        AppVersion::create(['versions' => '1.0.0']);
        $this->owner = AdminPanelDatabase::user('campaign_owner');
        $this->apiToken = $this->owner->createToken('api-token-v1.0.0')->plainTextToken;
        TokenType::where('code', 'EMERALD')->update(['unit_price' => 20, 'is_active' => true]);
        TokenType::query()->update(['people_per_token' => 10]);
        foreach (['PLATINUM', 'EMERALD'] as $code) {
            app(TokenService::class)->adjustBalance($this->owner->id, $code, 100, 'Multi-image fixture');
        }
        $this->originalPublicPath = public_path();
        $this->temporaryPublicPath = sys_get_temp_dir().'/visible-full-image-uploads-'.Str::uuid();
        File::ensureDirectoryExists($this->temporaryPublicPath);
        app()->usePublicPath($this->temporaryPublicPath);
        \Filament\Facades\Filament::setCurrentPanel(\Filament\Facades\Filament::getPanel('admin'));
    }

    protected function tearDown(): void
    {
        app()->usePublicPath($this->originalPublicPath);
        File::deleteDirectory($this->temporaryPublicPath);
        parent::tearDown();
    }

    private function images(int $count): array
    {
        return array_map(fn ($index) => UploadedFile::fake()->image('source-'.$index.'.png', 200, 200), range(1, $count));
    }

    private function submit(array $images, string $type = 'IMAGE'): TestResponse
    {
        $this->app['auth']->forgetGuards();

        return $this->post('/api/v1/campaign-owner/campaign/submission', [
            'user_id' => $this->owner->id, 'name' => 'Combined banner brief', 'description' => 'Combine every source into one finished banner.',
            'type' => $type, 'target_reach' => 100, 'images' => $images,
        ], ['Authorization' => 'Bearer '.$this->apiToken, 'Accept' => 'application/json']);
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

    public function test_full_image_accepts_multiple_sources_in_order_and_reserves_one_advert_quote(): void
    {
        $response = $this->submit($this->images(3))->assertCreated()->assertJsonCount(3, 'data.submission.original_images')
            ->assertJsonCount(3, 'data.submission.media')->assertJsonPath('data.token_usage.token_type', 'PLATINUM')
            ->assertJsonPath('data.token_usage.tokens_required', 13)->assertJsonPath('data.token_usage.submission_tokens', 3);
        $paths = [];
        foreach ($response->json('data.submission.original_images') as $index => $media) {
            $this->assertSame('source-'.($index + 1).'.png', $media['original_name']);
            $this->assertSame($index, $media['sort_order']);
            $this->assertFileExists(public_path('storage/'.$media['path']));
            $paths[] = $media['path'];
        }
        $this->assertCount(3, array_unique($paths));
        $this->assertSame(1, AdvertSubmission::count());
        $this->assertSame(3, AdvertSubmissionMedia::count());
        $this->assertSame(1, TokenHold::count());
        $this->assertSame(87, $this->wallet('PLATINUM')->balance);
        $this->assertSame(13, $this->wallet('PLATINUM')->locked_balance);
        $this->assertSame(100, $this->wallet('EMERALD')->balance);
    }

    public function test_full_image_accepts_ten_sources_and_normalizes_existing_full_image_aliases(): void
    {
        foreach (['IMAGE', 'image', 'FULL_IMAGE'] as $type) {
            $this->submit($this->images(10), $type)->assertCreated()->assertJsonCount(10, 'data.submission.original_images')
                ->assertJsonPath('data.submission.type', 'IMAGE')->assertJsonPath('data.token_usage.tokens_required', 13);
        }
        $this->assertSame(30, AdvertSubmissionMedia::count());
        $this->assertSame(3, TokenHold::count());
        $this->assertSame(61, $this->wallet('PLATINUM')->balance);
    }

    public function test_more_than_ten_sources_are_rejected_without_creating_records_or_charging_tokens(): void
    {
        $before = $this->financialState();
        $this->submit($this->images(11))->assertUnprocessable()->assertJsonValidationErrors('images')
            ->assertJsonPath('errors.images.0', 'A full image advert supports up to 10 source images for one final banner.');
        $this->assertSame(0, Campaign::count());
        $this->assertSame(0, AdvertSubmission::count());
        $this->assertSame(0, AdvertSubmissionMedia::count());
        $this->assertSame($before, $this->financialState());
        $this->assertSame([], File::allFiles($this->temporaryPublicPath));
    }

    public function test_ads_images_still_accept_only_one_source_including_legacy_aliases(): void
    {
        $before = $this->financialState();
        foreach (['ADS_IMAGE', 'ads', 'ADS'] as $type) {
            $this->submit($this->images(2), $type)->assertUnprocessable()->assertJsonValidationErrors('images');
        }
        $this->assertSame($before, $this->financialState());
        $this->assertSame(0, AdvertSubmissionMedia::count());
        $this->submit($this->images(1), 'ADS_IMAGE')->assertCreated()->assertJsonCount(1, 'data.submission.original_images')
            ->assertJsonPath('data.token_usage.token_type', 'EMERALD');
        $this->assertSame(100, $this->wallet('PLATINUM')->balance);
        $this->assertSame(87, $this->wallet('EMERALD')->balance);
    }

    public function test_full_image_still_requires_at_least_one_source(): void
    {
        $before = $this->financialState();
        $this->submit([])->assertUnprocessable()->assertJsonValidationErrors('images');
        $this->assertSame(0, Campaign::count());
        $this->assertSame(0, AdvertSubmission::count());
        $this->assertSame($before, $this->financialState());
    }

    public function test_every_source_must_be_an_allowed_file_and_fit_the_ten_megabyte_limit(): void
    {
        $before = $this->financialState();
        foreach ([
            UploadedFile::fake()->create('notes.txt', 1, 'text/plain'),
            UploadedFile::fake()->image('oversized.png')->size(10241),
        ] as $invalid) {
            $this->submit([UploadedFile::fake()->image('valid.png'), $invalid])
                ->assertUnprocessable()->assertJsonValidationErrors('images.1');
        }
        $this->assertSame(0, AdvertSubmission::count());
        $this->assertSame($before, $this->financialState());
        $this->assertSame([], File::allFiles($this->temporaryPublicPath));
    }

    public function test_admin_sees_every_source_and_publishes_one_final_banner_with_one_token_settlement(): void
    {
        $response = $this->submit($this->images(3))->assertCreated();
        $submission = AdvertSubmission::findOrFail($response->json('data.submission.id'));
        $admin = AdminPanelDatabase::user();
        $this->actingAs($admin, 'web');
        Livewire::test(ManageAdvertSubmissions::class)->mountTableAction('view', $submission)
            ->assertSee('3 source images')->assertSeeInOrder(['source-1.png', 'source-2.png', 'source-3.png']);
        Livewire::test(ManageAdvertSubmissions::class)->callTableAction('approve', $submission)->assertHasNoTableActionErrors();
        Livewire::test(ManageAdvertSubmissions::class)->mountTableAction('final_design', $submission->fresh())
            ->assertFormFieldExists('final_image', 'mountedTableActionForm', fn (FileUpload $field) => ! $field->isMultiple()
                && str_contains($field->getHelperText(), 'single final banner'));
        Livewire::test(ManageAdvertSubmissions::class)->callTableAction('final_design', $submission->fresh(), [
            'designer_id' => $admin->id, 'final_image' => UploadedFile::fake()->image('combined-banner.png', 1200, 400),
        ])->assertHasNoTableActionErrors();
        Livewire::test(ManageAdvertSubmissions::class)->callTableAction('publish', $submission->fresh(), [
            'category' => 'General', 'badge' => ['Sponsored'], 'description' => 'Combined banner',
            'valid_until' => now()->addWeek()->toDateTimeString(),
        ])->assertHasNoTableActionErrors();
        $advert = AdvertImages::where('submission_id', $submission->id)->sole();
        $this->assertSame('IMAGE', $advert->type);
        $this->assertSame($submission->fresh()->final_image_path, $advert->image_path);
        $this->assertSame([1200, 400], array_slice(getimagesize(public_path('storage/'.$advert->image_path)), 0, 2));
        $this->assertSame(3, $submission->media()->count());
        $this->assertSame(13, $submission->fresh()->tokens_spent);
        $this->assertSame(87, $this->wallet('PLATINUM')->balance);
        $this->assertSame(0, $this->wallet('PLATINUM')->locked_balance);
        $this->assertSame(1, TokenTransaction::where('type', TokenTransaction::SPEND)->count());
    }

    public function test_final_design_api_still_rejects_multiple_final_images(): void
    {
        $response = $this->submit($this->images(3))->assertCreated();
        $submission = AdvertSubmission::findOrFail($response->json('data.submission.id'));
        $admin = AdminPanelDatabase::user();
        $token = $admin->createToken('api-token-v1.0.0')->plainTextToken;
        $before = $this->financialState();
        $this->app['auth']->forgetGuards();
        $this->post('/api/v1/campaign-owner/submissions/'.$submission->id.'/final', [
            'designer_id' => $admin->id, 'final_image' => $this->images(2),
        ], ['Authorization' => 'Bearer '.$token, 'Accept' => 'application/json'])
            ->assertUnprocessable()->assertJsonValidationErrors('final_image');
        $this->assertNull($submission->fresh()->final_image_path);
        $this->assertSame(3, $submission->media()->count());
        $this->assertSame($before, $this->financialState());
    }

    public function test_failure_on_the_second_source_rolls_back_records_tokens_and_all_moved_files(): void
    {
        $attempts = 0;
        AdvertSubmissionMedia::creating(static function () use (&$attempts): void {
            if (++$attempts === 2) {
                throw new \RuntimeException('Simulated second-source storage failure');
            }
        });
        $before = $this->financialState();
        $this->submit($this->images(3))->assertStatus(500);
        $this->assertSame(0, Campaign::count());
        $this->assertSame(0, AdvertSubmission::count());
        $this->assertSame(0, AdvertSubmissionMedia::count());
        $this->assertSame($before, $this->financialState());
        $this->assertSame([], File::allFiles($this->temporaryPublicPath));
    }
}
