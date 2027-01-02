<?php

namespace App\Filament\Operations\Pages;

use App\Filament\Operations\Pages\Concerns\ControlsSidebarVisibility;

use BackedEnum;
use Filament\Support\Icons\Heroicon;

use App\Filament\Pages\SettingsPage;
use App\Services\SettingService;
use App\Support\Audit;
use Filament\Forms\Components\ColorPicker;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\HtmlString;

/**
 * Settings -> Identity Branding (dashboard build, Step 2).
 *
 * Source for the fixed round OM medallion in the dashboard header:
 * photo / video / GIF, fallback photo, ring colour, glass opacity.
 * Operation Manager / Owner (admin) only; every save is audit-logged.
 */
class IdentityBranding extends SettingsPage
{
    use ControlsSidebarVisibility;

    protected static function sidebarKey(): array
    {
        return ['system', 'identity_branding'];
    }

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedIdentification;

    protected static string $settingsGroup = 'identity';

    protected static string|\UnitEnum|null $navigationGroup = 'System';

    protected static ?string $navigationLabel = 'Identity Branding';

    protected static ?string $title = 'Identity Branding';

    protected static ?string $slug = 'identity-branding';

    protected static ?int $navigationSort = 2;

    public static function canAccess(): bool
    {
        $user = Auth::user();

        return (bool) $user && ($user->isOperationManager() || $user->is_admin);
    }

    public function save(SettingService $settings): void
    {
        // V176: name/designation sob dashboard er medallion e
        // dekha jay — phone/email bosale hidden contact field
        // bypass kore raw beroto (employee edit guard er motoi).
        // Bhag kore bosaleo (name er sesh + designation) badha.
        $omName = is_string($this->data['om_name'] ?? null)
            ? $this->data['om_name'] : null;
        $omDesignation = is_string($this->data['om_designation'] ?? null)
            ? $this->data['om_designation'] : null;
        if (\App\Support\ContactGuard::contains($omDesignation)) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'data.om_designation' => 'Designation cannot be a phone number or email.',
            ]);
        }
        if (\App\Support\ContactGuard::contains($omName)
            || \App\Support\ContactGuard::splitContains(
                [$omName, $omDesignation])) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'data.om_name' => 'Name cannot be a phone number or email.',
            ]);
        }
        // V125: type ar file mile na hole (Photo+MP4) header
        // medallion sob dashboard e bhenge jeto, save success.
        $type = $this->data['om_media_type'] ?? null;
        $path = $this->data['om_media_path'] ?? null;
        if (is_array($path)) {
            $path = collect($path)->first();
        }
        if (is_string($path) && $path !== '' && is_string($type)) {
            $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));
            $allowed = match ($type) {
                'photo' => ['jpg', 'jpeg', 'png', 'webp'],
                'gif' => ['gif'],
                'video' => ['mp4', 'webm'],
                default => [],
            };
            // Uploaded temp file er ext na thakle mime check
            // Filament nije kore; stored path holei badha.
            if ($allowed !== [] && $ext !== ''
                && ! in_array($ext, $allowed, true)) {
                throw \Illuminate\Validation\ValidationException::withMessages([
                    'data.om_media_path' => 'File does not match the media type. '
                        .ucfirst($type).' needs: '.implode(', ', $allowed).'.',
                ]);
            }
        }
        $before = $settings->group('identity');

        parent::save($settings);
        $settings->flush();

        Audit::log('identity_branding.updated', null, before: $before, after: $settings->group('identity'));
    }

    protected function formComponents(): array
    {
        return [
            Section::make('Operation Manager identity')
                ->description('Shown in the fixed round medallion at the centre top of the dashboard. Changes apply after saving.')
                ->schema([
                    Placeholder::make('medallion_preview')
                        ->label('Preview')
                        ->content(function (Get $get): HtmlString {
                            $ring = preg_match('/^#[0-9a-fA-F]{6}$/', (string) $get('om_ring_color')) ? $get('om_ring_color') : '#145a32';
                            $name = e($get('om_name') ?: 'Operation Manager');
                            $designation = e($get('om_designation') ?: 'Operation Manager');

                            return new HtmlString(
                                '<div style="text-align:center;padding:18px;border-radius:16px;background:radial-gradient(480px 220px at 50% -60px,#1d6b49,#071a12);color:#eef7f0">'
                                .'<div style="width:84px;height:84px;margin:0 auto;border-radius:50%;padding:4px;background:conic-gradient(from 210deg,#6fae44,#c9a227,'.e($ring).',#6fae44)">'
                                .'<div style="width:100%;height:100%;border-radius:50%;display:flex;align-items:center;justify-content:center;background:radial-gradient(circle at 35% 28%,#9fd08a,#0b3d27);color:#fff;font-weight:900;font-size:26px">OM</div></div>'
                                .'<div style="font-weight:900;margin-top:10px">'.$name.'</div>'
                                .'<div style="font-size:10px;letter-spacing:.18em;text-transform:uppercase;color:#9fd08a">'.$designation.' · Desh Maya</div>'
                                .'<div style="font-size:11px;color:#bfe3cc;margin-top:8px">Live preview of ring colour and text. Uploaded photo/video/GIF appears here on the dashboard after saving.</div>'
                                .'</div>'
                            );
                        })
                        ->columnSpanFull(),
                    TextInput::make('om_name')
                        ->label('Name')
                        ->maxLength(100)
                        // V122: invisible-only name e header blank
                        // dekhato, fallback asto na.
                        ->rules([\App\Support\TextGuard::visible()])
                        ->helperText('Leave blank to use the Operation Manager account name.')
                        ->live(),
                    TextInput::make('om_designation')
                        ->label('Designation')
                        ->maxLength(100)
                        ->rules([\App\Support\TextGuard::visible()])
                        ->live(),
                    Select::make('om_media_type')
                        ->label('Medallion media type')
                        ->options([
                            'photo' => 'Photo',
                            'video' => 'Video (muted, loop)',
                            'gif' => 'GIF',
                        ])
                        ->required(),
                    FileUpload::make('om_media_path')
                        ->label('Medallion photo / video / GIF')
                        ->helperText('Square works best. Video plays muted and looped inside the round medallion.')
                        ->disk('public')
                        ->directory('identity')
                        ->visibility('public')
                        // V122: image/* te SVG o asto — public disk e script-ola SVG na.
                        ->acceptedFileTypes(['image/jpeg', 'image/png', 'image/gif', 'image/webp', 'video/mp4', 'video/webm'])
                        ->maxSize(10240),
                    FileUpload::make('om_fallback_photo')
                        ->label('Fallback photo')
                        ->helperText('Shown if the video/GIF cannot play, and as the poster frame.')
                        ->image()
                        // V123: image() te SVG o asto — public disk e
                        // script-ola SVG na (om_media_path er motoi).
                        ->acceptedFileTypes(['image/jpeg', 'image/png', 'image/gif', 'image/webp'])
                        ->disk('public')
                        ->directory('identity')
                        ->visibility('public')
                        ->maxSize(4096),
                    ColorPicker::make('om_ring_color')
                        ->label('Theme ring colour')
                        ->hex()
                        ->required()
                        ->rules(['regex:/^#[0-9a-fA-F]{6}$/'])
                        ->live(),
                    TextInput::make('om_glass_opacity')
                        ->label('Glass opacity (0 to 1)')
                        ->numeric()
                        ->minValue(0)
                        ->maxValue(1)
                        ->step(0.01)
                        ->required(),
                ])
                ->columns(2),
        ];
    }
}
