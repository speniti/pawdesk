<?php

declare(strict_types=1);

use App\Filament\Pages\Tenancy\EditTenantSettings;
use App\Models\Tenant;
use App\Models\User;
use Filament\Forms\Components\TextInput;
use Livewire\Livewire;

beforeEach(function () {
    $this->tenant = Tenant::factory()->create();
    $this->admin = User::factory()->admin()->forTenant($this->tenant)->create();
});

describe('authorization', function () {
    test('admin can access settings page', function () {
        bootFilamentPanelAs($this->admin, $this->tenant);

        Livewire::test(EditTenantSettings::class)
            ->assertOk();
    });

    test('staff cannot access settings page', function () {
        $staff = User::factory()->forTenant($this->tenant)->create();

        bootFilamentPanelAs($staff, $this->tenant);

        Livewire::test(EditTenantSettings::class)
            ->assertStatus(404);
    });

    test('admin from another tenant cannot access settings page', function () {
        $otherTenant = Tenant::factory()->create();
        $otherAdmin = User::factory()->admin()->forTenant($otherTenant)->create();

        bootFilamentPanelAs($otherAdmin, $this->tenant);

        Livewire::test(EditTenantSettings::class)
            ->assertStatus(404);
    });
});

describe('form rendering', function () {
    test('settings page loads with tenant data', function () {
        bootFilamentPanelAs($this->admin, $this->tenant);

        Livewire::test(EditTenantSettings::class)
            ->assertOk()
            ->assertFormFieldIsVisible('settings.slot_duration_minutes')
            ->assertFormFieldIsHidden('settings.buffer_minutes')
            ->assertDontSee('Buffer tra appuntamenti')
            ->assertDontSee('buffer tra appuntamenti')
            ->assertFormSet([
                'settings' => [
                    'slot_duration_minutes' => 30,
                    'buffer_minutes' => 15,
                    'tax_coefficient' => 78,
                    'tax_rate' => 15,
                    'inps_mode' => null,
                    'inps_fixed_amount' => null,
                    'inps_percentage' => null,
                    'privacy_business_name' => null,
                    'privacy_owner_name' => null,
                    'privacy_vat_number' => null,
                    'privacy_business_address' => null,
                    'privacy_contact_email' => null,
                    'privacy_contact_phone' => null,
                ],
            ]);
    });
});

describe('saving opening hours', function () {
    test('can save opening hours for each day', function () {
        bootFilamentPanelAs($this->admin, $this->tenant);

        $openingHours = [
            'monday' => [['open' => '08:00', 'close' => '19:00']],
            'tuesday' => [['open' => '08:00', 'close' => '19:00']],
            'wednesday' => [['open' => '08:00', 'close' => '19:00']],
            'thursday' => [['open' => '08:00', 'close' => '19:00']],
            'friday' => [['open' => '08:00', 'close' => '19:00']],
            'saturday' => [['open' => '09:00', 'close' => '13:00']],
            'sunday' => [],
        ];

        Livewire::test(EditTenantSettings::class)
            ->fillForm(['opening_hours' => $openingHours])
            ->call('save')
            ->assertNotified();

        $this->tenant->refresh();

        expect($this->tenant->opening_hours)->toBe($openingHours);
    });

    test('can save multiple time ranges per day', function () {
        bootFilamentPanelAs($this->admin, $this->tenant);

        $openingHours = [
            'monday' => [
                ['open' => '09:00', 'close' => '13:00'],
                ['open' => '14:30', 'close' => '19:00'],
            ],
            'tuesday' => [],
            'wednesday' => [],
            'thursday' => [],
            'friday' => [],
            'saturday' => [],
            'sunday' => [],
        ];

        Livewire::test(EditTenantSettings::class)
            ->fillForm(['opening_hours' => $openingHours])
            ->call('save')
            ->assertNotified();

        $this->tenant->refresh();

        expect($this->tenant->opening_hours['monday'])->toHaveCount(2)
            ->and($this->tenant->opening_hours['monday'][0])->toBe(['open' => '09:00', 'close' => '13:00'])
            ->and($this->tenant->opening_hours['monday'][1])->toBe(['open' => '14:30', 'close' => '19:00']);
    });

    test('close time must be after open time', function () {
        bootFilamentPanelAs($this->admin, $this->tenant);

        $openingHours = [
            'monday' => [['open' => '18:00', 'close' => '09:00']],
            'tuesday' => [],
            'wednesday' => [],
            'thursday' => [],
            'friday' => [],
            'saturday' => [],
            'sunday' => [],
        ];

        Livewire::test(EditTenantSettings::class)
            ->fillForm(['opening_hours' => $openingHours])
            ->call('save')
            ->assertHasFormErrors();
    });

    test('empty day means closed', function () {
        bootFilamentPanelAs($this->admin, $this->tenant);

        $openingHours = [
            'monday' => [['open' => '09:00', 'close' => '18:00']],
            'tuesday' => [],
            'wednesday' => [],
            'thursday' => [],
            'friday' => [],
            'saturday' => [],
            'sunday' => [],
        ];

        Livewire::test(EditTenantSettings::class)
            ->fillForm(['opening_hours' => $openingHours])
            ->call('save')
            ->assertNotified();

        $this->tenant->refresh();

        expect($this->tenant->opening_hours['tuesday'])->toBe([])
            ->and($this->tenant->opening_hours['sunday'])->toBe([]);
    });
});

describe('saving slot settings', function () {
    test('saving slot duration preserves existing buffer_minutes', function (mixed $storedBuffer) {
        $this->tenant->update([
            'settings' => [
                'slot_duration_minutes' => 30,
                'buffer_minutes' => $storedBuffer,
            ],
        ]);

        bootFilamentPanelAs($this->admin, $this->tenant);

        Livewire::test(EditTenantSettings::class)
            ->fillForm([
                'settings' => [
                    'slot_duration_minutes' => 45,
                ],
            ])
            ->call('save')
            ->assertHasNoFormErrors()
            ->assertNotified();

        $this->tenant->refresh();

        expect($this->tenant->settings['slot_duration_minutes'])->toBe(45)
            ->and($this->tenant->settings['buffer_minutes'])->toBe($storedBuffer);
    })->with([
        'default 15' => [15],
        'falsy zero' => [0],
    ]);

    test('slot duration must be positive', function () {
        bootFilamentPanelAs($this->admin, $this->tenant);

        Livewire::test(EditTenantSettings::class)
            ->fillForm([
                'settings' => [
                    'slot_duration_minutes' => 0,
                ],
            ])
            ->call('save')
            ->assertHasFormErrors(['settings.slot_duration_minutes']);
    });

    test('ignores forged buffer_minutes updates while the field is hidden', function (mixed $tamperedValue) {
        bootFilamentPanelAs($this->admin, $this->tenant);

        Livewire::test(EditTenantSettings::class)
            ->fillForm([
                'settings' => [
                    'slot_duration_minutes' => 45,
                ],
            ])
            ->set('data.settings.buffer_minutes', $tamperedValue)
            ->call('save')
            ->assertHasNoFormErrors()
            ->assertNotified();

        $this->tenant->refresh();

        expect($this->tenant->settings['slot_duration_minutes'])->toBe(45)
            ->and($this->tenant->settings['buffer_minutes'])->toBe(15);
    })->with([
        'valid-looking override' => [10],
        'negative value' => [-5],
    ]);

    test('ignores forged buffer_minutes on a tenant without the key and never writes it', function (mixed $tamperedValue) {
        $this->tenant->update([
            'settings' => [],
        ]);

        bootFilamentPanelAs($this->admin, $this->tenant);

        Livewire::test(EditTenantSettings::class)
            ->fillForm([
                'settings' => [
                    'slot_duration_minutes' => 45,
                ],
            ])
            ->set('data.settings.buffer_minutes', $tamperedValue)
            ->call('save')
            ->assertHasNoFormErrors()
            ->assertNotified();

        $this->tenant->refresh();

        expect($this->tenant->settings['slot_duration_minutes'])->toBe(45)
            ->and($this->tenant->settings)->not->toHaveKey('buffer_minutes');
    })->with([
        'valid-looking override' => [10],
        'negative value' => [-5],
    ]);

    test('saving settings succeeds without writing buffer_minutes when tenant starts with empty settings', function () {
        $this->tenant->update([
            'settings' => [],
        ]);

        bootFilamentPanelAs($this->admin, $this->tenant);

        Livewire::test(EditTenantSettings::class)
            ->fillForm([
                'settings' => [
                    'slot_duration_minutes' => 45,
                ],
            ])
            ->call('save')
            ->assertHasNoFormErrors()
            ->assertNotified();

        $this->tenant->refresh();

        expect($this->tenant->settings['slot_duration_minutes'])->toBe(45)
            ->and($this->tenant->settings)->not->toHaveKey('buffer_minutes');
    });
});

describe('saving notification credentials', function () {
    test('can save notification credentials', function () {
        bootFilamentPanelAs($this->admin, $this->tenant);

        Livewire::test(EditTenantSettings::class)
            ->fillForm([
                'notification_settings' => [
                    'mailgun_api_key' => 'key-test-mailgun-123',
                    'mailgun_domain' => 'mg.example.com',
                    'vonage_api_key' => 'key-test-vonage-456',
                    'vonage_api_secret' => 'secret-test-vonage-789',
                    'vonage_sms_sender_id' => 'PawDesk',
                ],
            ])
            ->call('save')
            ->assertNotified();

        $this->tenant->refresh();

        expect($this->tenant->notification_settings)->toBe([
            'mailgun_api_key' => 'key-test-mailgun-123',
            'mailgun_domain' => 'mg.example.com',
            'mailgun_region' => null,
            'mail_from_address' => null,
            'mail_from_name' => null,
            'vonage_api_key' => 'key-test-vonage-456',
            'vonage_api_secret' => 'secret-test-vonage-789',
            'vonage_sms_sender_id' => 'PawDesk',
        ]);
    });

    test('sender id is required when vonage api key is filled', function () {
        bootFilamentPanelAs($this->admin, $this->tenant);

        Livewire::test(EditTenantSettings::class)
            ->fillForm([
                'notification_settings' => [
                    'vonage_api_key' => 'key-test-vonage-456',
                    'vonage_api_secret' => 'secret-test-vonage-789',
                ],
            ])
            ->call('save')
            ->assertHasFormErrors(['notification_settings.vonage_sms_sender_id']);
    });

    test('sender id cannot exceed 11 characters', function () {
        bootFilamentPanelAs($this->admin, $this->tenant);

        Livewire::test(EditTenantSettings::class)
            ->fillForm([
                'notification_settings' => [
                    'vonage_api_key' => 'key-test-vonage-456',
                    'vonage_api_secret' => 'secret-test-vonage-789',
                    'vonage_sms_sender_id' => 'PawDeskTroppoLungo',
                ],
            ])
            ->call('save')
            ->assertHasFormErrors(['notification_settings.vonage_sms_sender_id']);
    });
});

describe('saving privacy owner data', function () {
    test('can save the data controller details', function () {
        bootFilamentPanelAs($this->admin, $this->tenant);

        Livewire::test(EditTenantSettings::class)
            ->fillForm([
                'settings' => [
                    'privacy_business_name' => 'Ace S.r.l.',
                    'privacy_owner_name' => 'Mario Rossi',
                    'privacy_vat_number' => 'IT01234567890',
                    'privacy_business_address' => 'Via Roma 1, 00100 Roma (RM)',
                    'privacy_contact_email' => 'privacy@saloneace.it',
                    'privacy_contact_phone' => '+39021234567',
                ],
            ])
            ->call('save')
            ->assertNotified();

        $this->tenant->refresh();

        expect($this->tenant->settings['privacy_business_name'])->toBe('Ace S.r.l.')
            ->and($this->tenant->settings['privacy_owner_name'])->toBe('Mario Rossi')
            ->and($this->tenant->settings['privacy_vat_number'])->toBe('IT01234567890')
            ->and($this->tenant->settings['privacy_business_address'])->toBe('Via Roma 1, 00100 Roma (RM)')
            ->and($this->tenant->settings['privacy_contact_email'])->toBe('privacy@saloneace.it')
            ->and($this->tenant->settings['privacy_contact_phone'])->toBe('+39021234567');
    });
});

describe('saving fiscal settings', function () {
    test('can save forfettario tax settings with percentage inps', function () {
        bootFilamentPanelAs($this->admin, $this->tenant);

        Livewire::test(EditTenantSettings::class)
            ->fillForm([
                'settings' => [
                    'slot_duration_minutes' => 30,
                    'tax_coefficient' => 78,
                    'tax_rate' => 5,
                    'inps_mode' => 'percentage',
                    'inps_fixed_amount' => null,
                    'inps_percentage' => 26.07,
                ],
            ])
            ->call('save')
            ->assertNotified();

        $this->tenant->refresh();

        expect($this->tenant->settings['tax_coefficient'])->toBe(78)
            ->and($this->tenant->settings['tax_rate'])->toBe(5)
            ->and($this->tenant->settings['inps_mode'])->toBe('percentage')
            ->and($this->tenant->settings['inps_percentage'])->toBe(26.07);
    });

    test('fixed annual contribution is required when inps mode is fixed', function () {
        bootFilamentPanelAs($this->admin, $this->tenant);

        Livewire::test(EditTenantSettings::class)
            ->fillForm([
                'settings' => [
                    'tax_coefficient' => 78,
                    'tax_rate' => 15,
                    'inps_mode' => 'fixed',
                    'inps_fixed_amount' => null,
                ],
            ])
            ->call('save')
            ->assertHasFormErrors(['settings.inps_fixed_amount']);
    });
});

describe('api keys masking (#161)', function () {
    // Le credenziali restano MASCHERATE: la lente revealable mostra il
    // valore in chiaro a chiunque abbia la sessione aperta — ridurre il
    // danno in lettura di una sessione Admin rubata è lo scopo (#161,
    // analisi security-engineer 02/12/2026). Il campo resta password(),
    // quindi il valore continua a essere submittabile.
    test('the mailgun and vonage credentials are not revealable', function () {
        bootFilamentPanelAs($this->admin, $this->tenant);

        $component = Livewire::test(EditTenantSettings::class)->instance();

        assert($component instanceof EditTenantSettings);

        $schema = $component->getSchema('form');

        $mailgunApiKey = $schema->getComponent('notification_settings.mailgun_api_key');

        assert($mailgunApiKey instanceof TextInput);

        $vonageApiKey = $schema->getComponent('notification_settings.vonage_api_key');

        assert($vonageApiKey instanceof TextInput);

        $vonageApiSecret = $schema->getComponent('notification_settings.vonage_api_secret');

        assert($vonageApiSecret instanceof TextInput);

        expect($mailgunApiKey->isPasswordRevealable())->toBeFalse()
            ->and($vonageApiKey->isPasswordRevealable())->toBeFalse()
            ->and($vonageApiSecret->isPasswordRevealable())->toBeFalse();
    });
});

describe('api keys confidentiality (#161, review security s1)', function () {
    // Le chiavi ESISTENTI non lasciano mai il server: il fill non le idrata
    // nello stato Livewire (wire:snapshot serializza le proprietà pubbliche —
    // password() e la rimozione della lente cambiano solo il rendering,
    // review security-engineer #161 s1). Sul blank il save ripristina dal DB
    // col medesimo pattern di buffer_minutes (#81).
    test('existing api keys never reach the client state', function () {
        $this->tenant->update([
            'notification_settings' => [
                'mailgun_api_key' => 'chiave-nel-db',
                'vonage_api_key' => 'vonage-nel-db',
                'vonage_api_secret' => 'segreto-nel-db',
            ],
        ]);

        bootFilamentPanelAs($this->admin, $this->tenant);

        $component = Livewire::test(EditTenantSettings::class)->instance();

        assert($component instanceof EditTenantSettings);

        expect($component->data['notification_settings']['mailgun_api_key'] ?? null)->toBeNull()
            ->and($component->data['notification_settings']['vonage_api_key'] ?? null)->toBeNull()
            ->and($component->data['notification_settings']['vonage_api_secret'] ?? null)->toBeNull();
    });

    test('saving with blank api keys preserves the stored values', function () {
        $this->tenant->update([
            'notification_settings' => [
                'mailgun_api_key' => 'chiave-nel-db',
                'vonage_api_key' => 'vonage-nel-db',
                'vonage_api_secret' => 'segreto-nel-db',
                'mailgun_domain' => 'vecchio.example.com',
            ],
        ]);

        bootFilamentPanelAs($this->admin, $this->tenant);

        Livewire::test(EditTenantSettings::class)
            ->fillForm([
                'notification_settings' => [
                    'mailgun_domain' => 'nuovo.example.com',
                ],
            ])
            ->call('save')
            ->assertNotified();

        $settings = $this->tenant->refresh()->notification_settings;

        expect($settings['mailgun_api_key'])->toBe('chiave-nel-db')
            ->and($settings['vonage_api_key'])->toBe('vonage-nel-db')
            ->and($settings['vonage_api_secret'])->toBe('segreto-nel-db')
            ->and($settings['mailgun_domain'])->toBe('nuovo.example.com');
    });
});
