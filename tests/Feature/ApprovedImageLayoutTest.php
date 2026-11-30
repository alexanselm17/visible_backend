<?php

namespace Tests\Feature;

use App\Filament\Pages\ImageStudio;
use App\Filament\Resources\AdvertSubmissionResource\Pages\ManageAdvertSubmissions;
use App\Models\AdvertImages;
use App\Models\AdvertSubmission;
use App\Models\Campaign;
use App\Models\TokenType;
use App\Models\TokenWallet;
use App\Models\User;
use App\Services\AdvertQrCodeService;
use App\Services\ImageEncoderService;
use App\Services\InvisibleImageWatermarkService;
use App\Services\TokenService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\Support\AdminPanelDatabase;
use Tests\TestCase;

/**
 * @preserveGlobalState disabled
 *
 * @runTestsInSeparateProcesses
 */
class ApprovedImageLayoutTest extends TestCase
{
    private User $admin;

    private User $owner;

    private User $member;

    private Campaign $campaign;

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
        Storage::fake('admin_media');
        AdminPanelDatabase::build();
        \Filament\Facades\Filament::setCurrentPanel(\Filament\Facades\Filament::getPanel('admin'));
        $this->admin = AdminPanelDatabase::user();
        $this->owner = AdminPanelDatabase::user('campaign_owner');
        $this->member = AdminPanelDatabase::user('member');
        $this->campaign = Campaign::create(['name' => 'Layout campaign', 'owner_id' => $this->owner->id]);
        TokenType::where('code', 'EMERALD')->update(['unit_price' => 20, 'is_active' => true]);
        $this->originalPublicPath = public_path();
        $this->temporaryPublicPath = sys_get_temp_dir().'/visible-approval-layout-'.Str::uuid();
        File::ensureDirectoryExists($this->temporaryPublicPath.'/storage/test-layouts');
        app()->usePublicPath($this->temporaryPublicPath);
        $creative = UploadedFile::fake()->image('creative.png', 300, 300);
        File::copy($creative->getPathname(), public_path('storage/test-layouts/creative.png'));
        $this->withoutMiddleware()->actingAs($this->admin);
    }

    protected function tearDown(): void
    {
        app()->usePublicPath($this->originalPublicPath);
        File::deleteDirectory($this->temporaryPublicPath);
        parent::tearDown();
    }

    private function submission(string $type = 'ADS_IMAGE', array $extra = []): AdvertSubmission
    {
        $token = TokenType::where('media_type', $type)->firstOrFail();
        app(TokenService::class)->adjustBalance($this->owner->id, $token->code, 100, 'Layout test fixture');
        $submission = AdvertSubmission::create($extra + [
            'campaign_id' => $this->campaign->id, 'submitted_by' => $this->owner->id,
            'name' => 'Layout advert', 'description' => 'Design brief', 'type' => $type,
            'token_type_id' => $token->id, 'target_reach' => 100, 'capital_invested' => 0,
            'status' => 'PENDING_APPROVAL', 'tokens_reserved' => 13, 'people_per_token_snapshot' => 10,
        ]);
        app(TokenService::class)->reserveForSubmission($this->owner->id, $submission, $token, 13);

        return $submission;
    }

    private function advert(?string $layout = null, array $extra = []): AdvertImages
    {
        return AdvertImages::create($extra + [
            'campaign_id' => $this->campaign->id, 'name' => 'Attached advert', 'type' => 'ADS_IMAGE', 'layout' => $layout,
            'image_path' => 'test-layouts/creative.png', 'description' => 'Test advert', 'category' => 'General',
            'capital_invested' => 0, 'selling_price' => 0, 'capacity' => 100, 'valid_until' => now()->addWeek(),
        ]);
    }

    public function test_approval_modal_offers_all_supported_layouts_and_saves_the_selected_choice(): void
    {
        $this->assertSame(ImageEncoderService::supportedLayouts(), array_keys(ImageEncoderService::layoutOptions()));
        foreach (ImageEncoderService::supportedLayouts() as $layout) {
            $submission = $this->submission();
            Livewire::test(ManageAdvertSubmissions::class)->mountTableAction('approve', $submission)
                ->assertFormFieldIsVisible('layout', 'mountedTableActionForm')
                ->assertTableActionDataSet(['layout' => 'smart_overlay'])->assertSee('Floating advert');
            Livewire::test(ManageAdvertSubmissions::class)->callTableAction('approve', $submission, ['layout' => $layout])
                ->assertHasNoTableActionErrors();
            $this->assertSame($layout, $submission->fresh()->layout);
            $this->assertSame('PENDING_DESIGN', $submission->fresh()->status);
            $this->assertSame($this->admin->id, $submission->fresh()->reviewed_by);
        }
    }

    public function test_approval_requires_a_valid_selection_in_the_panel_without_changing_wallets_or_status_on_error(): void
    {
        $submission = $this->submission();
        $wallet = TokenWallet::where('user_id', $this->owner->id)->firstOrFail();
        $before = $wallet->only(['balance', 'locked_balance']);
        foreach ([null, 'unrecognised-layout'] as $layout) {
            Livewire::test(ManageAdvertSubmissions::class)->callTableAction('approve', $submission, ['layout' => $layout])
                ->assertHasTableActionErrors(['layout']);
            $this->assertSame('PENDING_APPROVAL', $submission->fresh()->status);
            $this->assertNull($submission->fresh()->layout);
            $this->assertSame($before, $wallet->fresh()->only(['balance', 'locked_balance']));
        }
    }

    public function test_approval_api_validates_layout_and_preserves_legacy_callers_that_omit_it(): void
    {
        $submission = $this->submission();
        $endpoint = '/api/v1/campaign-owner/submissions/'.$submission->id.'/approve';
        $this->postJson($endpoint, ['layout' => 'bad'])->assertUnprocessable()->assertJsonValidationErrors('layout');
        $this->assertSame('PENDING_APPROVAL', $submission->fresh()->status);
        $this->postJson($endpoint, ['layout' => 'floating_advert'])->assertOk()->assertJsonPath('data.layout', 'floating_advert');
        $this->postJson($endpoint, ['layout' => 'story'])->assertUnprocessable();
        $this->assertSame('floating_advert', $submission->fresh()->layout);
        $legacy = $this->submission();
        $this->postJson('/api/v1/campaign-owner/submissions/'.$legacy->id.'/approve')->assertOk()->assertJsonPath('data.layout', null);
        $other = $this->submission();
        $this->actingAs($this->member)->postJson('/api/v1/campaign-owner/submissions/'.$other->id.'/approve', ['layout' => 'balanced'])->assertForbidden();
        $this->assertSame('PENDING_APPROVAL', $other->fresh()->status);
    }

    public function test_other_formats_do_not_show_or_accept_an_attachment_layout(): void
    {
        foreach (['IMAGE', 'VIDEO', 'TEXT'] as $type) {
            $submission = $this->submission($type);
            Livewire::test(ManageAdvertSubmissions::class)->mountTableAction('approve', $submission)
                ->assertFormFieldIsHidden('layout', 'mountedTableActionForm');
            $endpoint = '/api/v1/campaign-owner/submissions/'.$submission->id.'/approve';
            $this->postJson($endpoint, ['layout' => 'balanced'])->assertUnprocessable()->assertJsonValidationErrors('layout');
            $this->postJson($endpoint)->assertOk()->assertJsonPath('data.layout', null);
            $this->assertSame($type === 'TEXT' ? 'DESIGN_DONE' : 'PENDING_DESIGN', $submission->fresh()->status);
        }
    }

    public function test_layout_survives_design_publication_reposts_and_real_watermarked_image_generation(): void
    {
        $submission = $this->submission();
        Livewire::test(ManageAdvertSubmissions::class)->callTableAction('approve', $submission, ['layout' => 'balanced'])->assertHasNoTableActionErrors();
        Livewire::test(ManageAdvertSubmissions::class)->callTableAction('final_design', $submission->fresh(), [
            'designer_id' => $this->admin->id, 'final_image' => UploadedFile::fake()->image('final.png', 400, 300),
        ])->assertHasNoTableActionErrors();
        $this->assertSame('balanced', $submission->fresh()->layout);
        Livewire::test(ManageAdvertSubmissions::class)->callTableAction('publish', $submission->fresh(), [
            'category' => 'General', 'badge' => ['Sponsored'], 'description' => 'Approved attached image', 'valid_until' => now()->addWeek()->toDateTimeString(),
        ])->assertHasNoTableActionErrors();
        $advert = AdvertImages::where('submission_id', $submission->id)->firstOrFail();
        $this->assertSame('balanced', $advert->layout);
        $this->assertSame(13, $submission->fresh()->tokens_spent);
        $wallet = TokenWallet::where('user_id', $this->owner->id)->firstOrFail();
        $this->assertSame(87, $wallet->balance);
        $this->assertSame(0, $wallet->locked_balance);
        $repostId = $this->postJson('/api/v1/campaign/repost_product_advert', [
            'advert_id' => $advert->id, 'valid_until' => now()->addWeek()->toDateTimeString(), 'layout' => 'story',
        ])->assertOk()->json('data.repost_advert_id');
        $repost = AdvertImages::findOrFail($repostId);
        $this->assertSame('balanced', $repost->layout);
        $this->assertSame($submission->id, $repost->submission_id);
        $this->assertSame(87, $wallet->fresh()->balance);
        $this->actingAs($this->member, 'sanctum');
        $response = $this->post('/api/v1/image/stamp', [
            'advert_id' => $repost->id, 'image' => UploadedFile::fake()->image('personal.png', 300, 500),
        ], ['Accept' => 'application/json'])->assertOk()->assertJsonPath('layout', 'balanced')
            ->assertJsonPath('layout_locked', true)->assertJsonPath('available_layouts', ['balanced']);
        $path = public_path('storage/image_ads/encoded/'.$response->json('filename'));
        $this->assertFileExists($path);
        $reference = app(InvisibleImageWatermarkService::class)->extract($path);
        $this->assertSame($repost->id, app(AdvertQrCodeService::class)->verifyOrFail($reference, $this->member, $repost)->advert_id);
        $this->assertSame([1080, 1350], array_slice(getimagesize($path), 0, 2));
    }

    public function test_member_layout_cannot_override_a_saved_admin_choice_and_listing_exposes_it(): void
    {
        $advert = $this->advert('ad_focus');
        $this->mock(ImageEncoderService::class)->shouldReceive('encode')->once()
            ->withArgs(fn (...$args) => $args[6] === 'ad_focus')->andReturn(['filename' => 'approved.png']);
        $this->actingAs($this->member, 'sanctum');
        $this->post('/api/v1/image/stamp', [
            'advert_id' => $advert->id, 'layout' => 'story', 'image' => UploadedFile::fake()->image('personal.png'),
        ], ['Accept' => 'application/json'])->assertOk()->assertJsonPath('layout', 'ad_focus')->assertJsonPath('layout_locked', true);
        $data = $this->getJson('/api/v1/campaign/get_product_advert?status=available')->assertOk()->json('data.data');
        $listed = collect($data)->firstWhere('id', $advert->id);
        $this->assertSame('ad_focus', $listed['layout']);
        $this->assertTrue($listed['layout_locked']);
        $this->assertSame('ad_focus', $advert->fresh()->layout);
    }

    public function test_legacy_adverts_keep_member_layout_choice_and_story_fallback(): void
    {
        $advert = $this->advert();
        $this->mock(ImageEncoderService::class)->shouldReceive('encode')->times(3)
            ->withArgs(fn (...$args) => in_array($args[6], ['story', 'balanced'], true))->andReturn(['filename' => 'legacy.png']);
        $this->actingAs($this->member, 'sanctum');
        foreach ([[], ['layout' => null], ['layout' => 'balanced']] as $options) {
            $this->post('/api/v1/image/stamp', $options + [
                'advert_id' => $advert->id, 'image' => UploadedFile::fake()->image('personal.png'),
            ], ['Accept' => 'application/json'])->assertOk()->assertJsonPath('layout', $options['layout'] ?? 'story')
                ->assertJsonPath('layout_locked', false)->assertJsonPath('available_layouts', ImageEncoderService::supportedLayouts());
        }
        $this->assertNull($advert->fresh()->layout);
    }

    public function test_admin_studio_uses_the_saved_layout_even_if_a_different_preview_value_is_submitted(): void
    {
        $advert = $this->advert('balanced');
        $this->mock(ImageEncoderService::class)->shouldReceive('encode')->once()
            ->withArgs(fn (...$args) => $args[6] === 'balanced')->andReturn(['filename' => 'preview.png']);
        Livewire::test(ImageStudio::class)->fillForm([
            'user_id' => $this->member->id, 'advert_id' => $advert->id, 'layout' => 'story',
            'image' => UploadedFile::fake()->image('personal.png'),
        ])->assertFormFieldIsDisabled('layout')->call('generate')->assertHasNoFormErrors()
            ->assertSet('previewUrl', asset('storage/image_ads/encoded/preview.png'));
    }

    public function test_migration_adds_nullable_columns_without_changing_legacy_records_and_preserves_choices_on_rerun(): void
    {
        $submission = $this->submission();
        $advert = $this->advert();
        $financialBefore = DB::table('token_wallets')->get()->toJson();
        Schema::table('advert_submissions', fn ($table) => $table->dropColumn('layout'));
        Schema::table('advert_images', fn ($table) => $table->dropColumn('layout'));
        $arguments = ['--database' => 'sqlite', '--path' => 'database/migrations/2026_11_30_100000_add_layout_to_advert_submissions_and_images.php', '--force' => true];
        $this->artisan('migrate', $arguments)->assertExitCode(0);
        $migration = require database_path('migrations/2026_11_30_100000_add_layout_to_advert_submissions_and_images.php');
        $migration->up();
        $this->assertNull($submission->fresh()->layout);
        $this->assertNull($advert->fresh()->layout);
        $submission->update(['layout' => 'smart_overlay']);
        $advert->update(['layout' => 'floating_advert']);
        $this->artisan('migrate', $arguments)->assertExitCode(0);
        $this->artisan('migrate:rollback', $arguments)->assertExitCode(0);
        $this->artisan('migrate', $arguments)->assertExitCode(0);
        $migration->up();
        $migration->down();
        $migration->up();
        $this->assertSame('smart_overlay', $submission->fresh()->layout);
        $this->assertSame('floating_advert', $advert->fresh()->layout);
        $this->assertSame($financialBefore, DB::table('token_wallets')->get()->toJson());
    }
}
