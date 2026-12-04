<?php

use App\Enums\CryptoNetwork;
use App\Filament\Pages\ManageSiteSettings;
use App\Models\Setting;
use App\Models\User;
use App\Services\Crypto\InvoiceService;
use App\Services\Deposits\PipraPayGateway;
use App\Services\SiteSettings;
use Filament\Actions\Testing\TestAction;
use Filament\Notifications\Notification;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;

test('customers cannot open the settings page', function () {
    $customer = User::factory()->withTwoFactor()->create();

    $this->actingAs($customer)
        ->get(ManageSiteSettings::getUrl())
        ->assertForbidden();
});

test('saved settings are stored and shown on the site straight away', function () {
    $this->actingAs(User::factory()->admin()->withTwoFactor()->create());

    // Render the site first so the settings cache is warm before saving.
    $this->get(route('home'))->assertDontSee('Firmware Hub');

    Livewire::test(ManageSiteSettings::class)
        ->fillForm([
            'site_name' => 'Firmware Hub',
            'ticker_text' => 'Back up the Security partition before flashing.',
            'support_contact_text' => 'Support replies within 24 hours.',
            'telegram_channel_url' => 'https://t.me/firmwarehub',
            'whatsapp_number' => '+8801712345678',
        ])
        ->call('save')
        ->assertHasNoFormErrors()
        ->assertNotified('Settings saved');

    expect(Setting::query()->pluck('value', 'name')->all())->toMatchArray([
        'site_name' => 'Firmware Hub',
        'ticker_text' => 'Back up the Security partition before flashing.',
        'support_contact_text' => 'Support replies within 24 hours.',
        'telegram_channel_url' => 'https://t.me/firmwarehub',
        'whatsapp_number' => '+8801712345678',
    ]);

    $this->get(route('home'))
        ->assertOk()
        ->assertSee('Firmware Hub')
        ->assertSee('Back up the Security partition before flashing.')
        ->assertSee('Support replies within 24 hours.')
        ->assertSee('https://t.me/firmwarehub')
        ->assertSee('https://wa.me/8801712345678');
});

test('the form opens with the saved settings', function () {
    app(SiteSettings::class)->save([
        'site_name' => 'Firmware Hub',
        'youtube_url' => 'https://youtube.com/@firmwarehub',
    ]);

    $this->actingAs(User::factory()->admin()->withTwoFactor()->create());

    Livewire::test(ManageSiteSettings::class)
        ->assertSchemaStateSet([
            'site_name' => 'Firmware Hub',
            'youtube_url' => 'https://youtube.com/@firmwarehub',
        ]);
});

test('the site name starts as the name the site already shows', function () {
    config(['app.name' => 'IT-Firmware.com']);

    $this->actingAs(User::factory()->admin()->withTwoFactor()->create());

    Livewire::test(ManageSiteSettings::class)
        ->assertSchemaStateSet(['site_name' => 'IT-Firmware.com']);
});

test('invalid settings are rejected and nothing is saved', function (array $data, array $errors) {
    $this->actingAs(User::factory()->admin()->withTwoFactor()->create());

    Livewire::test(ManageSiteSettings::class)
        ->fillForm([
            'site_name' => 'Firmware Hub',
            ...$data,
        ])
        ->call('save')
        ->assertHasFormErrors($errors)
        ->assertNotNotified();

    expect(Setting::query()->count())->toBe(0);
})->with([
    'site name is required' => [['site_name' => null], ['site_name' => 'required']],
    'links cannot run scripts' => [['facebook_url' => 'javascript:alert(1)'], ['facebook_url']],
    'links must be web addresses' => [['telegram_group_url' => 'ftp://example.com/files'], ['telegram_group_url']],
    'WhatsApp number must be digits with the country code' => [['whatsapp_number' => '01712-345678'], ['whatsapp_number' => 'regex']],
    'a TRON address with a typo' => [['trc20_address' => 'TR7NHqjeKQxGTCi8q8ZY4pL8otSzgjLj6u'], ['trc20_address']],
    'a BNB Smart Chain address that is too short' => [['bep20_address' => '0x55d398326f99059ff775485246999027b319795'], ['bep20_address' => 'regex']],
    'a Drive key that is not a service account key' => [['google_service_account_json' => '{"type": "authorized_user"}'], ['google_service_account_json']],
    'a PipraPay address without HTTPS' => [['piprapay_base_url' => 'http://pay.example.com'], ['piprapay_base_url']],
    'a Telegram bot token in the wrong shape' => [['telegram_bot_token' => 'not-a-token'], ['telegram_bot_token' => 'regex']],
]);

test('the settings page asks for the admin password again', function () {
    $this->actingAs(User::factory()->admin()->create());

    $this->get(ManageSiteSettings::getUrl())->assertRedirect(route('password.confirm'));

    $this->withSession(['auth.password_confirmed_at' => time()])
        ->get(ManageSiteSettings::getUrl())
        ->assertOk();
});

test('wallet addresses saved here are the ones customers pay to', function () {
    $this->actingAs(User::factory()->admin()->create());

    Livewire::test(ManageSiteSettings::class)
        ->fillForm([
            'trc20_address' => 'TR7NHqjeKQxGTCi8q8ZY4pL8otSzgjLj6t',
            'bep20_address' => '0x55D398326f99059fF775485246999027B3197955',
            'crypto_min_usd' => '10',
        ])
        ->call('save')
        ->assertHasNoFormErrors();

    expect(CryptoNetwork::Trc20->address())->toBe('TR7NHqjeKQxGTCi8q8ZY4pL8otSzgjLj6t')
        ->and(CryptoNetwork::Bep20->address())->toBe('0x55d398326f99059ff775485246999027b3197955')
        ->and(InvoiceService::minimumDeposit())->toBe('10.00');
});

test('keys are stored encrypted and never sent back to the browser', function () {
    $this->actingAs(User::factory()->admin()->create());
    $token = '123456789:AAHdqTcvCH1vGWJxfSeofSAs0K5PALDsaw';

    Livewire::test(ManageSiteSettings::class)
        ->fillForm(['telegram_bot_token' => $token])
        ->call('save')
        ->assertHasNoFormErrors()
        ->assertSchemaStateSet(['telegram_bot_token' => null]);

    $stored = Setting::query()->where('name', 'telegram_bot_token')->value('value');

    expect($stored)->not->toContain($token)
        ->and(app(SiteSettings::class)->telegramBotToken())->toBe($token);

    Livewire::test(ManageSiteSettings::class)
        ->assertSchemaStateSet(['telegram_bot_token' => null])
        ->assertDontSee($token)
        ->assertDontSee((string) $stored);
});

test('an empty key field keeps the saved key, and removing it clears it', function () {
    $this->actingAs(User::factory()->admin()->create());
    app(SiteSettings::class)->save(['piprapay_api_key' => 'pp-key-123']);

    Livewire::test(ManageSiteSettings::class)
        ->fillForm(['piprapay_base_url' => 'https://pay.example.com'])
        ->call('save')
        ->assertHasNoFormErrors();

    expect(app(SiteSettings::class)->pipraPayApiKey())->toBe('pp-key-123')
        ->and(PipraPayGateway::isEnabled())->toBeTrue();

    Livewire::test(ManageSiteSettings::class)
        ->fillForm(['remove_piprapay_api_key' => true])
        ->call('save')
        ->assertHasNoFormErrors();

    expect(app(SiteSettings::class)->pipraPayApiKey())->toBeNull()
        ->and(PipraPayGateway::isEnabled())->toBeFalse();
});

test('changing where payments go alerts the admins through the Telegram chat set before the change', function () {
    Http::fake(['api.telegram.org/*' => Http::response(['ok' => true])]);
    app(SiteSettings::class)->save([
        'telegram_bot_token' => '111111:'.str_repeat('a', 35),
        'telegram_admin_chat_id' => '-100200',
        'trc20_address' => 'TR7NHqjeKQxGTCi8q8ZY4pL8otSzgjLj6t',
    ]);
    $this->actingAs(User::factory()->admin()->create(['email' => 'owner@example.com']));

    Livewire::test(ManageSiteSettings::class)
        ->fillForm([
            'trc20_address' => 'TN3W4H6rK2ce4vX9YnFQHwKENnHjoxb3m9',
            'telegram_bot_token' => '222222:'.str_repeat('b', 35),
        ])
        ->call('save')
        ->assertHasNoFormErrors();

    Http::assertSentCount(1);
    Http::assertSent(fn (Request $request): bool => str_starts_with($request->url(), 'https://api.telegram.org/bot111111:')
        && $request['chat_id'] === '-100200'
        && str_contains($request['text'], 'owner@example.com')
        && str_contains($request['text'], 'TRON address: TR7NHqjeKQxGTCi8q8ZY4pL8otSzgjLj6t → TN3W4H6rK2ce4vX9YnFQHwKENnHjoxb3m9')
        && str_contains($request['text'], 'Telegram bot token replaced'));
});

test('saving settings that do not route payments sends no alert', function () {
    Http::fake();
    app(SiteSettings::class)->save(['telegram_bot_token' => '111111:'.str_repeat('a', 35), 'telegram_admin_chat_id' => '-100200']);
    $this->actingAs(User::factory()->admin()->create());

    Livewire::test(ManageSiteSettings::class)
        ->fillForm(['ticker_text' => 'New firmware every day.'])
        ->call('save')
        ->assertHasNoFormErrors();

    Http::assertNothingSent();
});

test('a test message is sent with the saved Telegram settings', function () {
    Http::fake(['api.telegram.org/*' => Http::response(['ok' => true])]);
    app(SiteSettings::class)->save(['telegram_bot_token' => '111111:'.str_repeat('a', 35), 'telegram_admin_chat_id' => '-100200']);
    $this->actingAs(User::factory()->admin()->create());

    Livewire::test(ManageSiteSettings::class)
        ->callAction(TestAction::make('sendTelegramTest')->schemaComponent('telegram', schema: 'form'))
        ->assertNotified('Test message sent');

    Http::assertSent(fn (Request $request): bool => str_starts_with($request->url(), 'https://api.telegram.org/bot111111:')
        && $request['chat_id'] === '-100200'
        && str_contains($request['text'], 'Test message'));
});

test('the Telegram test asks for the settings to be saved first', function () {
    Http::fake();
    $this->actingAs(User::factory()->admin()->create());

    Livewire::test(ManageSiteSettings::class)
        ->callAction(TestAction::make('sendTelegramTest')->schemaComponent('telegram', schema: 'form'))
        ->assertNotified('Save the bot token and chat ID first');

    Http::assertNothingSent();
});

test("the Telegram test shows Telegram's reason when the message is refused", function () {
    Http::fake(['api.telegram.org/*' => Http::response(['ok' => false, 'error_code' => 400, 'description' => 'Bad Request: chat not found'], 400)]);
    app(SiteSettings::class)->save(['telegram_bot_token' => '111111:'.str_repeat('a', 35), 'telegram_admin_chat_id' => '12345']);
    $this->actingAs(User::factory()->admin()->create());

    Livewire::test(ManageSiteSettings::class)
        ->callAction(TestAction::make('sendTelegramTest')->schemaComponent('telegram', schema: 'form'))
        ->assertNotified(
            Notification::make()
                ->danger()
                ->title('Telegram refused the message')
                ->body('Bad Request: chat not found. Check that you pressed Start in the chat with your bot, and that the bot token and chat ID are right.')
                ->persistent(),
        );
});
