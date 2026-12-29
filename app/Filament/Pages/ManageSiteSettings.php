<?php

namespace App\Filament\Pages;

use App\Jobs\SendAdminAlert;
use App\Rules\TronAddress;
use App\Services\Drive\DriveClient;
use App\Services\SiteSettings;
use BackedEnum;
use Closure;
use Filament\Actions\Action;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\Form;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * @property-read Schema $form
 */
class ManageSiteSettings extends Page
{
    /**
     * Where customers' money goes, and where admins are alerted. A change to any of them is
     * reported to the admins' Telegram, using the settings from before the change.
     */
    private const array WATCHED = [
        'bkash_number' => 'bKash number',
        'nagad_number' => 'Nagad number',
        'trc20_address' => 'TRON address',
        'bep20_address' => 'BNB Smart Chain address',
        'piprapay_base_url' => 'PipraPay address',
        'piprapay_api_key' => 'PipraPay API key',
        'telegram_bot_token' => 'Telegram bot token',
        'telegram_admin_chat_id' => 'Telegram admin chat ID',
    ];

    /**
     * Payment details and keys live here, so the admin's password is asked for again.
     *
     * @var string|array<string>
     */
    protected static string|array $routeMiddleware = 'password.confirm';

    protected string $view = 'filament.pages.manage-site-settings';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedCog6Tooth;

    protected static ?string $navigationLabel = 'Settings';

    protected static ?int $navigationSort = 99;

    protected static ?string $title = 'Settings';

    /**
     * @var array<string, mixed>|null
     */
    public ?array $data = [];

    public function mount(SiteSettings $settings): void
    {
        $this->form->fill([
            // Keys are never sent to the browser; their fields start empty.
            ...Arr::except($settings->all(), SiteSettings::SECRETS),
            // Until a name is saved the site shows the app name, so start from that.
            'site_name' => $settings->siteName(),
        ]);
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Form::make([
                    Section::make('Site')
                        ->schema([
                            TextInput::make('site_name')
                                ->label('Site name')
                                ->required()
                                ->maxLength(100),
                            Textarea::make('ticker_text')
                                ->label('Notice ticker')
                                ->helperText('Shown in the scrolling bar at the top of every page.')
                                ->maxLength(500)
                                ->rows(3),
                            Textarea::make('support_contact_text')
                                ->label('Support contact')
                                ->helperText('Shown in the footer. Tell customers how to reach support.')
                                ->maxLength(500)
                                ->rows(3),
                        ]),
                    Section::make('bKash and Nagad')
                        ->description('Customers pay into these accounts and report the TrxID; you approve each deposit.')
                        ->schema([
                            TextInput::make('bdt_per_usd')
                                ->label('Taka per dollar')
                                ->helperText('Saved with each deposit, so changing it never affects deposits already submitted.')
                                ->regex('/^\d{1,6}(\.\d{1,4})?$/'),
                            TextInput::make('mfs_min_bdt')
                                ->label('Smallest deposit (BDT)')
                                ->regex('/^\d{1,9}(\.\d{1,2})?$/')
                                ->placeholder('100'),
                            TextInput::make('bkash_number')->label('bKash number')->regex('/^01\d{9}$/'),
                            Select::make('bkash_account_type')->label('bKash account type')->options(self::accountTypes()),
                            TextInput::make('nagad_number')->label('Nagad number')->regex('/^01\d{9}$/'),
                            Select::make('nagad_account_type')->label('Nagad account type')->options(self::accountTypes()),
                        ])
                        ->columns(2),
                    Section::make('USDT')
                        ->description('Customers send USDT straight to these wallets. Use wallets whose recovery phrase only you hold, not exchange deposit addresses. Never enter a private key or recovery phrase anywhere on this site.')
                        ->schema([
                            TextInput::make('trc20_address')
                                ->label('TRON (TRC20) address')
                                ->helperText('Payments to an old address are no longer found after a change, so change it while no crypto deposit is open.')
                                ->rule(new TronAddress)
                                ->maxLength(34),
                            TextInput::make('bep20_address')
                                ->label('BNB Smart Chain (BEP20) address')
                                ->regex('/^0x[0-9a-fA-F]{40}$/')
                                ->validationMessages(['regex' => 'This is not a valid BNB Smart Chain address. Copy it from your wallet.'])
                                ->maxLength(42),
                            TextInput::make('crypto_min_usd')
                                ->label('Smallest deposit (USD)')
                                ->regex('/^\d{1,6}(\.\d{1,2})?$/')
                                ->placeholder('5'),
                            $this->secretInput('trongrid_api_key', 'TronGrid API key', 'Free at trongrid.io. TRON payments are found with it.'),
                        ])
                        ->columns(2),
                    Section::make('Google Drive')
                        ->description('The service account that reads the store\'s files. Share the Drive folder that holds the files (or the Shared Drive) with its email address as a Viewer.')
                        ->schema([
                            TextInput::make('google_shared_drive_id')
                                ->label('Shared Drive ID')
                                ->helperText('Only for a Google Workspace Shared Drive: the last part of its address in your browser. Leave empty for a normal Drive folder.')
                                ->regex('/^[A-Za-z0-9_-]{10,100}$/'),
                            $this->secretInput('google_service_account_json', 'Service account key', 'Paste the whole key file (JSON) downloaded from Google Cloud.', multiline: true, rules: [
                                // Filament evaluates closures in a rule list, so the validation closure is returned from one.
                                fn (): Closure => function (string $attribute, mixed $value, Closure $fail): void {
                                    $key = is_string($value) ? json_decode($value, true) : null;

                                    if (! is_array($key) || ($key['type'] ?? null) !== 'service_account' || blank($key['client_email'] ?? null) || blank($key['private_key'] ?? null)) {
                                        $fail('Paste the whole service account key file. It is JSON that contains "type": "service_account".');
                                    }
                                },
                            ]),
                        ]),
                    Section::make('Telegram alerts')
                        ->key('telegram')
                        ->description('Admins get a message about new deposits, failed backups and server errors.')
                        ->afterHeader([
                            Action::make('sendTelegramTest')
                                ->label('Send test message')
                                ->icon(Heroicon::OutlinedPaperAirplane)
                                ->link()
                                ->action(fn () => $this->sendTelegramTest()),
                        ])
                        ->schema([
                            $this->secretInput('telegram_bot_token', 'Bot token', 'From @BotFather.', rules: ['regex:/^\d{5,15}:[A-Za-z0-9_-]{30,50}$/']),
                            TextInput::make('telegram_admin_chat_id')
                                ->label('Admin chat ID')
                                ->regex('/^-?\d{1,20}$/'),
                        ])
                        ->columns(2),
                    Section::make('PipraPay')
                        ->description('Optional: credits bKash and Nagad payments automatically through your own PipraPay. Leave empty to approve every deposit by hand.')
                        ->schema([
                            $this->linkInput('piprapay_base_url', 'PipraPay address')
                                ->rule('starts_with:https://'),
                            $this->secretInput('piprapay_api_key', 'API key'),
                        ])
                        ->columns(2),
                    Section::make('Downloads')
                        ->schema([
                            TextInput::make('download_link_hours')
                                ->label('Link valid for (hours)')
                                ->integer()->minValue(1)->maxValue(72)
                                ->placeholder('6'),
                            TextInput::make('download_max_ips_per_token')
                                ->label('Places a link works from')
                                ->helperText('Different IP addresses one download link may be used from.')
                                ->integer()->minValue(1)->maxValue(20)
                                ->placeholder('3'),
                            TextInput::make('download_daily_limit_per_user')
                                ->label('Downloads per customer per day')
                                ->integer()->minValue(1)->maxValue(1000)
                                ->placeholder('50'),
                            TextInput::make('download_max_at_once')
                                ->label('Downloads at the same time (whole site)')
                                ->helperText('Each running download uses one of the hosting plan\'s PHP processes. Keep this well below the plan\'s limit so the store stays fast.')
                                ->integer()->minValue(1)->maxValue(500)
                                ->placeholder('12'),
                            TextInput::make('download_max_at_once_per_user')
                                ->label('Downloads at the same time (per customer)')
                                ->helperText('Download managers open one connection per part, and each counts.')
                                ->integer()->minValue(1)->maxValue(50)
                                ->placeholder('2'),
                        ])
                        ->columns(3),
                    Section::make('Community links')
                        ->description('Leave a field empty to hide that link.')
                        ->schema([
                            $this->linkInput('telegram_channel_url', 'Telegram channel'),
                            $this->linkInput('telegram_group_url', 'Telegram group'),
                            $this->linkInput('facebook_url', 'Facebook'),
                            $this->linkInput('youtube_url', 'YouTube'),
                            TextInput::make('whatsapp_number')
                                ->label('WhatsApp number')
                                ->helperText('With the country code, e.g. 8801712345678.')
                                ->tel()
                                ->regex('/^\+?[0-9]{8,15}$/')
                                ->maxLength(16),
                        ])
                        ->columns(2),
                ])
                    ->livewireSubmitHandler('save')
                    ->footer([
                        Actions::make([
                            Action::make('save')
                                ->label('Save settings')
                                ->submit('save')
                                ->keyBindings(['mod+s']),
                        ]),
                    ]),
            ])
            ->statePath('data');
    }

    public function save(SiteSettings $settings): void
    {
        /** @var array<string, mixed> $state */
        $state = $this->form->getState();

        $values = [];
        foreach ($state as $name => $value) {
            if (! str_starts_with($name, 'remove_') && ! in_array($name, SiteSettings::SECRETS, true)) {
                $values[$name] = is_string($value) ? trim($value) : null;
            }
        }

        // An empty key field keeps the saved key; it is only replaced or removed on purpose.
        foreach (SiteSettings::SECRETS as $name) {
            if (($state["remove_{$name}"] ?? false) === true) {
                $values[$name] = null;
            } elseif (is_string($state[$name] ?? null) && trim($state[$name]) !== '') {
                $values[$name] = trim($state[$name]);
            }
        }

        $this->alertAboutWatchedChanges($settings, $values);

        $settings->save($values);

        if (array_key_exists('google_service_account_json', $values)) {
            DriveClient::forgetAccessToken();
        }

        foreach (SiteSettings::SECRETS as $name) {
            $this->data[$name] = null;
            $this->data["remove_{$name}"] = false;
        }

        Notification::make()
            ->success()
            ->title('Settings saved')
            ->send();
    }

    /**
     * Sends a message with the saved Telegram settings, the same way alerts are sent.
     */
    private function sendTelegramTest(): void
    {
        $settings = app(SiteSettings::class);

        if (blank($settings->telegramBotToken()) || blank($settings->telegramAdminChatId())) {
            Notification::make()
                ->warning()
                ->title('Save the bot token and chat ID first')
                ->send();

            return;
        }

        try {
            SendAdminAlert::dispatchSync("Test message from the {$settings->siteName()} admin panel. Admin alerts will arrive in this chat.");
        } catch (RequestException $error) {
            Notification::make()
                ->danger()
                ->title('Telegram refused the message')
                ->body(Str::limit((string) ($error->response->json('description') ?? 'Unknown error'), 200).'. Check that you pressed Start in the chat with your bot, and that the bot token and chat ID are right.')
                ->persistent()
                ->send();

            return;
        } catch (ConnectionException) {
            Notification::make()
                ->danger()
                ->title('Could not reach Telegram')
                ->body('Try again in a minute.')
                ->send();

            return;
        }

        Notification::make()
            ->success()
            ->title('Test message sent')
            ->body('Check the Telegram chat.')
            ->send();
    }

    /**
     * Sent before saving, so a changed Telegram token or chat can't hide its own change.
     *
     * @param  array<string, string|null>  $values
     */
    private function alertAboutWatchedChanges(SiteSettings $settings, array $values): void
    {
        $changes = [];

        foreach (self::WATCHED as $name => $label) {
            if (! array_key_exists($name, $values)) {
                continue;
            }

            if (in_array($name, SiteSettings::SECRETS, true)) {
                if ($values[$name] !== $settings->secret($name)) {
                    $changes[] = $values[$name] === null ? "{$label} removed" : "{$label} replaced";
                }

                continue;
            }

            $before = $settings->get($name);

            if (($values[$name] ?? '') !== ($before ?? '')) {
                $changes[] = sprintf('%s: %s → %s', $label, $before ?: '(empty)', $values[$name] ?: '(empty)');
            }
        }

        if ($changes === []) {
            return;
        }

        try {
            SendAdminAlert::dispatchSync('Payment settings changed by '.auth()->user()?->email.":\n".implode("\n", $changes));
        } catch (Throwable $error) {
            Log::warning('Could not send the payment settings alert.', ['error' => $error->getMessage()]);
        }
    }

    /**
     * A key or password: typed in to replace it, never shown again once saved.
     *
     * @param  array<int, string|Closure>  $rules
     */
    private function secretInput(string $name, string $label, ?string $helperText = null, bool $multiline = false, array $rules = []): Group
    {
        $isSaved = fn (): bool => app(SiteSettings::class)->secret($name) !== null;
        $placeholder = fn (): string => $isSaved() ? 'Saved. Leave empty to keep it.' : 'Not set';

        $input = $multiline
            ? Textarea::make($name)->rows(4)->placeholder($placeholder)
            : TextInput::make($name)->password()->autocomplete('new-password')->placeholder($placeholder);

        return Group::make([
            $input->label($label)->helperText($helperText)->maxLength(5000)->rules($rules),
            Checkbox::make("remove_{$name}")
                ->label("Remove the saved {$label}")
                ->visible($isSaved),
        ]);
    }

    /**
     * @return array<string, string>
     */
    private static function accountTypes(): array
    {
        return ['personal' => 'Personal (customers use Send Money)', 'agent' => 'Agent (customers use Cash Out)', 'merchant' => 'Merchant (customers use Payment)'];
    }

    /**
     * Links are rendered as hrefs on the public site, so only web addresses are accepted.
     */
    private function linkInput(string $name, string $label): TextInput
    {
        return TextInput::make($name)
            ->label($label)
            ->url()
            ->rule('url:http,https')
            ->maxLength(255);
    }
}
