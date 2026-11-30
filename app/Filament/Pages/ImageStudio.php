<?php

namespace App\Filament\Pages;

use App\Models\AdvertImages;
use App\Models\TokenType;
use App\Services\AdvertQrCodeService;
use App\Services\ImageEncoderService;
use App\Support\AdminAccess;
use Filament\Forms\Components as F;
use Filament\Forms\Form;
use Filament\Forms\Get;
use Filament\Forms\Set;
use Filament\Pages\Page;
use Illuminate\Validation\Rule;

class ImageStudio extends Page
{
    use \App\Filament\Support\NotifiesWorkflowErrors;

    protected static ?int $navigationSort = 6;

    protected static ?string $navigationIcon = 'heroicon-o-sparkles';

    protected static ?string $navigationGroup = 'Campaigns';

    protected static ?string $navigationLabel = 'Image layout studio';

    protected static string $view = 'filament.pages.image-studio';

    public ?array $data = [];

    public ?string $previewUrl = null;

    public static function canAccess(): bool
    {
        return AdminAccess::allows('campaigns');
    }

    public function mount(): void
    {
        $this->form->fill(['layout' => 'smart_overlay']);
    }

    public function form(Form $form): Form
    {
        return $form->schema([
            \App\Filament\Support\Fields::user()->required()->helperText('The image will be linked to this member and the selected advert.'),
            \App\Filament\Support\Fields::advert()->required()->helperText('Attached-image ads only. Full-image adverts are downloaded on their own.')
                ->live()->afterStateUpdated(fn ($state, Set $set) => $set('layout', AdvertImages::find($state)?->layout ?: 'smart_overlay'))
                ->getSearchResultsUsing(fn (string $search) => AdvertImages::whereIn('type', [TokenType::ADS_IMAGE, 'ads', 'ADS'])
                    ->where('name', 'like', "%{$search}%")->latest()->limit(50)->pluck('name', 'id')->all()),
            F\Select::make('layout')->options(ImageEncoderService::layoutOptions())->required()
                ->rules([Rule::in(ImageEncoderService::supportedLayouts())])
                ->disabled(fn (Get $get) => filled(AdvertImages::find($get('advert_id'))?->layout))->dehydrated()
                ->helperText('A saved approval layout is fixed for this advert. Legacy adverts without one allow a layout choice.'),
            F\FileUpload::make('image')->image()->acceptedFileTypes(['image/jpeg', 'image/png'])->maxSize(10240)->storeFiles(false)->required()->label('Member’s image'),
        ])->columns(2)->statePath('data');
    }

    public function generate(): void
    {
        abort_unless(static::canAccess(), 403);
        $data = $this->form->getState();
        $member = \App\Models\User::findOrFail($data['user_id']);
        $advert = AdvertImages::findOrFail($data['advert_id']);
        if (! $advert->requiresPersonalImage()) {
            throw \Illuminate\Validation\ValidationException::withMessages(['data.advert_id' => 'Choose an attached-image ad. Full-image adverts cannot use the layout studio.']);
        }
        $source = public_path('storage/'.ltrim((string) $advert->image_path, '/'));
        if (! is_file($source)) {
            throw \Illuminate\Validation\ValidationException::withMessages(['data.advert_id' => 'The advert image is missing from storage.']);
        }
        $codes = app(AdvertQrCodeService::class);
        $result = app(ImageEncoderService::class)->encode(
            $data['image']->getRealPath(), $codes->issue($member, $advert), $source,
            visibleProofCode: $codes->visibleCodeFor($member, $advert), layout: $advert->stampLayout($data['layout'])
        );
        $this->previewUrl = asset('storage/image_ads/encoded/'.$result['filename']);
    }
}
