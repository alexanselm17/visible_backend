<?php

namespace Tests\Feature;

use App\Filament\Resources\AdvertImagesResource;
use App\Filament\Resources\AdvertImagesResource\Pages\CreateAdvertImages;
use App\Filament\Resources\AdvertImagesResource\Pages\EditAdvertImages;
use App\Filament\Resources\AdvertImagesResource\Pages\ListAdvertImages;
use App\Models\AdvertImages;
use App\Models\AdvertSubmission;
use App\Models\Campaign;
use App\Models\TokenType;
use App\Models\User;
use App\Services\ImageEncoderService;
use App\Services\TokenService;
use Filament\Forms\Components\Select;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Tests\Support\AdminPanelDatabase;
use Tests\TestCase;

/**
 * @preserveGlobalState disabled
 *
 * @runTestsInSeparateProcesses
 */
class PublishedAdvertMediaTest extends TestCase
{
    private User $admin;

    private User $owner;

    private Campaign $campaign;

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
        $this->campaign = Campaign::create(['name' => 'Published media campaign', 'owner_id' => $this->owner->id]);
        UploadedFile::fake()->image('creative.png', 300, 300)->storeAs('uploads', 'creative.png', 'admin_media');
        $this->withoutMiddleware()->actingAs($this->admin);
    }

    private function formData(string $type, array $extra = []): array
    {
        return array_replace([
            'campaign_id' => $this->campaign->id, 'name' => $type.' published advert',
            'type' => $type, 'description' => 'Advert description', 'category' => 'General',
            'capacity' => 100, 'valid_until' => now()->addWeek()->toDateTimeString(), 'badge' => ['Sponsored'],
        ], $extra);
    }

    private function advert(string $type = 'ADS_IMAGE', array $extra = []): AdvertImages
    {
        return AdvertImages::create($extra + $this->formData($type) + [
            'image_path' => 'uploads/creative.png', 'capital_invested' => 0, 'selling_price' => 0,
        ]);
    }

    private function fundedAdvert(?string $layout = 'balanced'): AdvertImages
    {
        $submission = AdvertSubmission::create([
            'campaign_id' => $this->campaign->id, 'submitted_by' => $this->owner->id,
            'name' => 'Paid attached image', 'description' => 'Original design brief', 'type' => 'ADS_IMAGE',
            'layout' => $layout, 'token_type_id' => TokenType::where('code', 'EMERALD')->value('id'),
            'capital_invested' => 0, 'status' => 'PUBLISHED', 'tokens_spent' => 13,
        ]);

        return $this->advert(extra: ['submission_id' => $submission->id, 'layout' => $layout]);
    }

    public function test_form_offers_exactly_four_ordered_media_types_and_only_relevant_fields(): void
    {
        $form = Livewire::test(CreateAdvertImages::class)
            ->assertFormFieldExists('type', fn (Select $field) => $field->getLabel() === 'Media type' && $field->getOptions() === [
                'TEXT' => 'Text', 'IMAGE' => 'Full image', 'ADS_IMAGE' => 'Ads image', 'VIDEO' => 'Video',
            ]);
        foreach (['TEXT', 'IMAGE', 'ADS_IMAGE', 'VIDEO'] as $type) {
            $form->fillForm(['type' => $type]);
            if ($type === 'ADS_IMAGE') {
                $form->assertFormFieldIsVisible('layout')->assertFormFieldIsEnabled('layout')
                    ->assertFormFieldExists('layout', fn (Select $field) => $field->getOptions() === ImageEncoderService::layoutOptions());
            } else {
                $form->assertFormFieldIsHidden('layout');
            }
            $type === 'TEXT' ? $form->assertFormFieldIsHidden('image_path') : $form->assertFormFieldIsVisible('image_path');
            $type === 'VIDEO' ? $form->assertFormFieldIsVisible('video_path') : $form->assertFormFieldIsHidden('video_path');
        }
    }

    public function test_staff_can_create_each_media_type_including_text_without_uploads(): void
    {
        foreach (['TEXT', 'IMAGE', 'ADS_IMAGE', 'VIDEO'] as $type) {
            $data = $this->formData($type, ['layout' => 'floating_advert']);
            if ($type !== 'TEXT') {
                $data['image_path'] = UploadedFile::fake()->image('image.png', 300, 300);
            }
            if ($type === 'VIDEO') {
                $data['video_path'] = UploadedFile::fake()->create('video.mp4', 50, 'video/mp4');
            }
            Livewire::test(CreateAdvertImages::class)->fillForm($data)->call('create')->assertHasNoFormErrors();
            $advert = AdvertImages::where('name', $data['name'])->firstOrFail();
            $this->assertSame($type, $advert->type);
            $this->assertSame($type === 'ADS_IMAGE' ? 'floating_advert' : null, $advert->layout);
            if ($type === 'TEXT') {
                $this->assertNull($advert->image_path);
            } else {
                Storage::disk('admin_media')->assertExists($advert->image_path);
            }
            if ($type === 'VIDEO') {
                Storage::disk('admin_media')->assertExists($advert->video_path);
            } else {
                $this->assertNull($advert->video_path);
            }
        }
        $this->assertSame(4, AdvertImages::count());
    }

    public function test_ads_images_can_be_created_with_each_of_the_five_layouts(): void
    {
        foreach (ImageEncoderService::supportedLayouts() as $layout) {
            Livewire::test(CreateAdvertImages::class)->fillForm($this->formData('ADS_IMAGE', [
                'name' => 'Layout '.$layout, 'layout' => $layout,
                'image_path' => UploadedFile::fake()->image('advert.png'),
            ]))->call('create')->assertHasNoFormErrors();
            $advert = AdvertImages::where('name', 'Layout '.$layout)->firstOrFail();
            $this->assertSame($layout, $advert->layout);
            $this->assertSame($layout, $advert->stampLayout('story'));
            $this->assertTrue($advert->deliveryDetails()['layout_locked']);
        }
    }

    public function test_invalid_types_layouts_and_missing_required_uploads_are_rejected(): void
    {
        foreach ([null, 'not-a-layout'] as $layout) {
            Livewire::test(CreateAdvertImages::class)->fillForm($this->formData('ADS_IMAGE', [
                'layout' => $layout, 'image_path' => UploadedFile::fake()->image('advert.png'),
            ]))->call('create')->assertHasFormErrors(['layout']);
        }
        Livewire::test(CreateAdvertImages::class)->fillForm($this->formData('OTHER', [
            'image_path' => UploadedFile::fake()->image('advert.png'),
        ]))->call('create')->assertHasFormErrors(['type']);
        foreach (['IMAGE', 'ADS_IMAGE', 'VIDEO'] as $type) {
            $form = Livewire::test(CreateAdvertImages::class)->fillForm($this->formData($type, ['layout' => 'story']))->call('create');
            $form->assertHasFormErrors($type === 'VIDEO' ? ['image_path', 'video_path'] : ['image_path']);
        }
        $this->assertSame(0, AdvertImages::count());
    }

    public function test_funded_advert_layout_is_editable_without_changing_approval_history_or_money(): void
    {
        app(TokenService::class)->adjustBalance($this->owner->id, 'PLATINUM', 87, 'Existing balance');
        $advert = $this->fundedAdvert();
        $submissionBefore = $advert->submission->getRawOriginal();
        $financialBefore = [];
        foreach (['token_types', 'token_wallets', 'token_purchases', 'token_transactions', 'token_holds'] as $table) {
            $financialBefore[$table] = DB::table($table)->orderBy('id')->get()->toJson();
        }
        foreach (ImageEncoderService::supportedLayouts() as $layout) {
            Livewire::test(EditAdvertImages::class, ['record' => $advert->id])
                ->assertFormFieldIsDisabled('type')->assertFormFieldIsVisible('layout')->assertFormFieldIsEnabled('layout')
                ->fillForm(['layout' => $layout])->call('save')->assertHasNoFormErrors();
            $this->assertSame('ADS_IMAGE', $advert->fresh()->type);
            $this->assertSame($layout, $advert->fresh()->layout);
            $this->assertSame($layout, $advert->fresh()->stampLayout('story'));
            $this->assertSame($layout, $advert->fresh()->deliveryDetails()['layout']);
        }
        $this->assertSame($submissionBefore, $advert->submission()->firstOrFail()->getRawOriginal());
        foreach ($financialBefore as $table => $records) {
            $this->assertSame($records, DB::table($table)->orderBy('id')->get()->toJson(), $table.' must not change when editing layout.');
        }
    }

    public function test_funded_adverts_reject_tampered_media_type_and_invalid_or_missing_layout(): void
    {
        $advert = $this->fundedAdvert();
        Livewire::test(EditAdvertImages::class, ['record' => $advert->id])
            ->fillForm(['type' => 'IMAGE', 'layout' => null])->call('save')->assertHasFormErrors(['type']);
        foreach ([null, 'not-a-layout'] as $layout) {
            Livewire::test(EditAdvertImages::class, ['record' => $advert->id])
                ->fillForm(['layout' => $layout])->call('save')->assertHasFormErrors(['layout']);
        }
        $this->assertSame('ADS_IMAGE', $advert->fresh()->type);
        $this->assertSame('balanced', $advert->fresh()->layout);
    }

    public function test_legacy_media_types_are_loaded_as_canonical_choices_and_keep_their_correct_layout_behavior(): void
    {
        foreach (['ads' => 'ADS_IMAGE', 'ADS' => 'ADS_IMAGE', 'image' => 'IMAGE', 'FULL_IMAGE' => 'IMAGE'] as $legacy => $canonical) {
            $advert = $this->advert($legacy);
            $form = Livewire::test(EditAdvertImages::class, ['record' => $advert->id])->assertFormSet(['type' => $canonical]);
            if ($canonical === 'ADS_IMAGE') {
                $form->assertFormFieldIsVisible('layout')->assertFormSet(['layout' => 'smart_overlay']);
            } else {
                $form->assertFormFieldIsHidden('layout');
            }
            $form->call('save')->assertHasNoFormErrors();
            $this->assertSame($canonical, $advert->fresh()->type);
            $this->assertSame($canonical === 'ADS_IMAGE' ? 'smart_overlay' : null, $advert->fresh()->layout);
        }
        $funded = $this->fundedAdvert(null);
        Livewire::test(EditAdvertImages::class, ['record' => $funded->id])
            ->assertFormSet(['layout' => 'smart_overlay'])->call('save')->assertHasNoFormErrors();
        $this->assertSame('smart_overlay', $funded->fresh()->layout);
        $this->assertNull($funded->submission()->firstOrFail()->layout);
    }

    public function test_changing_direct_advert_to_text_clears_layout_without_deleting_existing_media(): void
    {
        $advert = $this->advert(extra: ['layout' => 'balanced']);
        Livewire::test(EditAdvertImages::class, ['record' => $advert->id])->assertFormFieldIsEnabled('type')
            ->fillForm(['type' => 'TEXT'])->assertFormFieldIsHidden('layout')->assertFormFieldIsHidden('image_path')
            ->call('save')->assertHasNoFormErrors();
        $this->assertSame('TEXT', $advert->fresh()->type);
        $this->assertNull($advert->fresh()->layout);
        Storage::disk('admin_media')->assertExists('uploads/creative.png');
    }

    public function test_published_table_shows_layout_and_filters_legacy_image_formats(): void
    {
        $ads = $this->advert('ads', ['layout' => 'floating_advert']);
        $full = $this->advert('FULL_IMAGE');
        $form = Livewire::test(ListAdvertImages::class)->assertCanSeeTableRecords([$ads, $full])
            ->assertSee('Floating advert')->filterTable('type', 'ADS_IMAGE')
            ->assertCanSeeTableRecords([$ads])->assertCanNotSeeTableRecords([$full]);
        $form->filterTable('type', 'IMAGE')->assertCanSeeTableRecords([$full])->assertCanNotSeeTableRecords([$ads]);
    }

    public function test_members_cannot_edit_published_layouts(): void
    {
        $advert = $this->fundedAdvert();
        $this->actingAs(AdminPanelDatabase::user('member'));
        $this->assertFalse(AdvertImagesResource::canCreate());
        $this->assertFalse(AdvertImagesResource::canEdit($advert));
        Livewire::test(EditAdvertImages::class, ['record' => $advert->id])->assertForbidden();
        $this->assertSame('balanced', $advert->fresh()->layout);
    }
}
