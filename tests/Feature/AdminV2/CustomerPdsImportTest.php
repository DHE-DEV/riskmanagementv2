<?php

use App\Jobs\ImportPdsChildren;
use App\Livewire\AdminV2\CustomerManagement\Customers\PdsChildrenImport;
use App\Livewire\AdminV2\CustomerManagement\Customers\PdsImport;
use App\Models\Customer;
use App\Models\Employee;
use App\Models\User;
use App\Notifications\PdsChildrenImportCompleted;
use App\Services\PdsAccountImportService;
use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;

/**
 * Kundenverwaltung > Kunden > Account aus pds-admin importieren (einzeln) und
 * Kunde > Unteraccounts > aus pds-admin importieren.
 */
beforeEach(function () {
    config([
        'services.passolution.internal_api_url' => 'https://pds.test/api/v2',
        'services.passolution.internal_token' => 'token',
        'services.passolution.internal_admin_secret' => 'secret',
    ]);
});

function pdsImportAdmin(): User
{
    return User::factory()->create(['is_admin' => true, 'is_active' => true]);
}

function pdsAccount(int $id, array $attributes = []): array
{
    return array_merge([
        'id' => $id,
        'name' => "Agentur {$id}",
        'first_name' => 'Lisa',
        'last_name' => 'Nitsch',
        'email' => "agentur{$id}@solamento.test",
        'phone' => '+49 1',
        'address_line_1' => 'Güterstr. 23b',
        'zip_code' => '45219',
        'city' => 'Essen',
        'state' => null,
        'country_id' => 46,
        'status' => ['active' => true, 'deleted' => false],
    ], $attributes);
}

/**
 * @param  array<int, list<array<string, mixed>>>  $users  PDS Account-ID => User
 */
function fakePds(array $parent, array $children, array $users = []): void
{
    Http::fake([
        'pds.test/api/v2/__internal/admin/accounts/*/users*' => function (Request $request) use ($users) {
            preg_match('#accounts/(\d+)/users#', $request->url(), $match);

            return Http::response(['data' => $users[(int) $match[1]] ?? [], 'meta' => ['last_page' => 1]]);
        },
        "pds.test/api/v2/__internal/admin/accounts/{$parent['id']}/children*" => function (Request $request) use ($children) {
            $page = (int) ($request->data()['page'] ?? 1);
            $chunks = array_chunk($children, 2) ?: [[]];

            return Http::response(['data' => $chunks[$page - 1] ?? [], 'meta' => ['last_page' => count($chunks)]]);
        },
        "pds.test/api/v2/__internal/admin/accounts/{$parent['id']}" => Http::response(['data' => $parent]),
        'pds.test/*' => Http::response(['message' => 'Not found'], 404),
    ]);
}

it('legt einen einzelnen Account als Kunden an', function () {
    fakePds(pdsAccount(3145, ['name' => 'solamento Reisen GmbH', 'first_name' => 'Solamento', 'last_name' => 'Zentrale']), []);

    Livewire::actingAs(pdsImportAdmin())
        ->test(PdsImport::class)
        ->set('pdsAccountId', '3145')
        ->call('fetch')
        ->assertSee('solamento Reisen GmbH')
        ->assertSee('Noch nicht in der Plattform')
        ->call('import')
        ->assertSee('Schon in der Plattform');

    $customer = Customer::where('pds_account_id', 3145)->sole();

    expect($customer)
        ->email->toBe('agentur3145@solamento.test')
        ->company_name->toBe('solamento Reisen GmbH')
        ->company_additional->toBe('Solamento Zentrale')
        ->company_street->toBe('Güterstr.')
        ->company_house_number->toBe('23b')
        ->company_country->toBe('DE')
        ->customer_type->toBe('business')
        ->assign_to->toBeNull()
        ->and(\App\Models\Employee::where('customer_id', $customer->id)->where('email', $customer->email)->exists())->toBeTrue();

    Http::assertSent(fn (Request $request) => $request->hasHeader('X-PDS-Service', 'admin')
        && $request->hasHeader('X-PDS-Secret', 'secret')
        && $request->hasHeader('Authorization', 'Bearer token'));
});

it('erkennt einen schon angelegten Account statt ihn doppelt anzulegen', function () {
    $existing = Customer::factory()->create(['email' => 'AGENTUR3145@solamento.test', 'pds_account_id' => null]);
    fakePds(pdsAccount(3145), []);

    Livewire::actingAs(pdsImportAdmin())
        ->test(PdsImport::class)
        ->set('pdsAccountId', '3145')
        ->call('fetch')
        ->assertSet('customerId', $existing->id)
        ->assertSee('Schon in der Plattform')
        ->assertSee('Fehlt noch: Account-ID')
        ->assertDontSee('Als Kunde anlegen')
        ->call('import')
        ->assertDontSee('Am Kunden ergänzen');

    expect(Customer::where('email', 'agentur3145@solamento.test')->count())->toBe(1)
        ->and($existing->fresh()->pds_account_id)->toBe(3145);
});

it('ordnet einen Unteraccount beim Einzelimport seinem Hauptaccount zu', function () {
    $agency = Customer::factory()->create(['email' => 'zentrale@login.test', 'pds_account_id' => 3145]);
    fakePds(pdsAccount(26054, ['parent' => ['id' => 3145, 'name' => 'solamento Reisen GmbH']]), []);

    Livewire::actingAs(pdsImportAdmin())
        ->test(PdsImport::class)
        ->set('pdsAccountId', '26054')
        ->call('fetch')
        ->assertSee('Wird dem Hauptaccount zugeordnet')
        ->call('import');

    $customer = Customer::where('pds_account_id', 26054)->sole();

    expect($customer->assign_to)->toBe($agency->id)
        ->and($agency->accessibleAccounts()->whereKey($customer->id)->exists())->toBeTrue();
});

it('meldet einen unbekannten Account', function () {
    fakePds(pdsAccount(3145), []);

    Livewire::actingAs(pdsImportAdmin())
        ->test(PdsImport::class)
        ->set('pdsAccountId', '999')
        ->call('fetch')
        ->assertSet('account', null)
        ->assertSee('Account 999 gibt es in pds-admin nicht.');
});

it('zeigt beim Einzelimport einen Hinweis, wenn das Admin-Secret fehlt', function () {
    config(['services.passolution.internal_admin_secret' => null]);

    Livewire::actingAs(pdsImportAdmin())
        ->test(PdsImport::class)
        ->assertSee('Import nicht eingerichtet')
        ->set('pdsAccountId', '3145')
        ->call('fetch')
        ->assertSee('PDS-Import ist nicht eingerichtet');
});

it('importiert Unteraccounts über alle Seiten und ordnet alle dem Kunden zu', function () {
    $agency = Customer::factory()->create(['email' => 'zentrale@login.test', 'pds_account_id' => 3145]);
    $other = Customer::factory()->create(['email' => 'andere@agentur.test']);

    // Schon per Login vorhanden, noch ohne Account-ID und Agentur.
    $known = Customer::factory()->create(['email' => 'Agentur2@solamento.test', 'pds_account_id' => null]);
    // Bereits einer anderen Agentur zugeordnet – wird umgehaengt.
    $foreign = Customer::factory()->create(['email' => 'agentur3@solamento.test', 'pds_account_id' => 3, 'assign_to' => $other->id]);
    $other->accessibleAccounts()->attach($foreign->id);
    // Im Papierkorb – wird trotzdem zugeordnet, bleibt geloescht.
    $trashed = Customer::factory()->create(['email' => 'agentur6@solamento.test', 'pds_account_id' => 6]);
    $trashed->delete();

    fakePds(pdsAccount(3145), [
        pdsAccount(1, ['country_id' => 164]),
        pdsAccount(2),
        pdsAccount(3),
        pdsAccount(4, ['email' => 'keine-mail']),
        pdsAccount(5, ['country_id' => 9999]),
        pdsAccount(6),
    ]);

    $component = Livewire::actingAs(pdsImportAdmin())
        ->test(PdsChildrenImport::class, ['customer' => $agency->id])
        ->assertSet('source', 'api')
        ->call('loadChildren')
        ->assertSet('childCounts', [
            PdsAccountImportService::STATUS_CREATED => 2,
            PdsAccountImportService::STATUS_UPDATED => 1,
            PdsAccountImportService::STATUS_REASSIGNED => 1,
            PdsAccountImportService::STATUS_INVALID => 1,
            PdsAccountImportService::STATUS_TRASHED => 1,
        ])
        ->assertSee('Abgleich starten')
        ->assertSee('2 neu anlegen · 3 ergänzen/zuordnen · Mitarbeiter aller Büros abgleichen');

    // Die Pruefung schreibt nichts.
    expect(Customer::where('assign_to', $agency->id)->count())->toBe(0);

    $component->call('importChildren')
        ->call('refreshRun')
        ->assertSet('result', [
            PdsAccountImportService::STATUS_CREATED => 2,
            PdsAccountImportService::STATUS_UPDATED => 1,
            PdsAccountImportService::STATUS_REASSIGNED => 1,
            PdsAccountImportService::STATUS_INVALID => 1,
            PdsAccountImportService::STATUS_TRASHED => 1,
        ]);

    $created = Customer::where('pds_account_id', 1)->sole();

    expect($created->assign_to)->toBe($agency->id)
        ->and($created->company_country)->toBe('AT')
        ->and(Customer::where('pds_account_id', 5)->sole()->company_country)->toBeNull()
        ->and($known->fresh())->pds_account_id->toBe(2)->assign_to->toBe($agency->id)
        ->and($foreign->fresh()->assign_to)->toBe($agency->id)
        ->and($other->accessibleAccounts()->whereKey($foreign->id)->exists())->toBeFalse()
        ->and(Customer::withTrashed()->find($trashed->id))->trashed()->toBeTrue()->assign_to->toBe($agency->id)
        ->and($agency->accessibleAccounts()->withTrashed()->pluck('customers.id')->sort()->values()->all())
        ->toBe(collect([$created->id, $known->id, $foreign->id, $trashed->id, Customer::where('pds_account_id', 5)->value('id')])->sort()->values()->all());

    // Ein zweiter Lauf legt nichts doppelt an.
    $component->call('importChildren')
        ->call('refreshRun')
        ->assertSet('result', [
            PdsAccountImportService::STATUS_UNCHANGED => 5,
            PdsAccountImportService::STATUS_INVALID => 1,
        ]);

    expect(Customer::withTrashed()->where('assign_to', $agency->id)->count())->toBe(5);
});

it('lädt auf Wunsch auch inaktive Unteraccounts', function () {
    $agency = Customer::factory()->create(['email' => 'zentrale@login.test', 'pds_account_id' => 3145]);
    fakePds(pdsAccount(3145), [pdsAccount(1)]);

    Livewire::actingAs(pdsImportAdmin())
        ->test(PdsChildrenImport::class, ['customer' => $agency->id])
        ->set('onlyActive', false)
        ->call('loadChildren')
        ->assertSet('childCounts', [PdsAccountImportService::STATUS_CREATED => 1]);

    Http::assertSent(fn (Request $request) => str_contains($request->url(), '/children') && ! str_contains(urldecode($request->url()), 'filters'));
});

it('gleicht ohne pds-api einen CSV-Export ab und importiert nur die Differenz', function () {
    config(['services.passolution.internal_admin_secret' => null]);
    Http::fake();

    $agency = Customer::factory()->create(['email' => 'zentrale@login.test', 'pds_account_id' => 3145]);
    // Schon in der Plattform (per Login), wird nur zugeordnet.
    $known = Customer::factory()->create(['email' => 'bekannt@solamento.test', 'pds_account_id' => null]);

    $csv = implode("\n", [
        "\u{FEFF}id;name;first_name;last_name;email;phone;address_line_1;zip_code;city;state;country_id;parent.id;status.active;status.deleted",
        '11;Reisebüro Augsburg;Doreen;Kalberg;neu@solamento.test;0151;Feuerhausstr. 25;86165;Augsburg;;46;3145;true;false',
        '12;Reisebüro Essen;Max;Muster;Bekannt@solamento.test;;Weg 1;45219;Essen;;46;3145;true;false',
        '13;Zweitaccount;;;neu@solamento.test;;;;;;46;3145;true;false',
        '14;Inaktiv;;;inaktiv@solamento.test;;;;;;46;3145;false;false',
        '15;Fremd;;;fremd@solamento.test;;;;;;46;999;true;false',
    ]);

    $component = Livewire::actingAs(pdsImportAdmin())
        ->test(PdsChildrenImport::class, ['customer' => $agency->id])
        ->assertSet('source', 'csv')
        ->call('loadChildren')
        ->assertSee('Bitte zuerst die Importdatei wählen.')
        ->set('csv', UploadedFile::fake()->createWithContent('solamento.csv', $csv))
        ->call('loadChildren')
        ->assertSet('csvSkipped', 2)
        ->assertSet('childCounts', [
            PdsAccountImportService::STATUS_CREATED => 1,
            PdsAccountImportService::STATUS_UPDATED => 1,
            PdsAccountImportService::STATUS_DUPLICATE => 1,
        ])
        ->set('childFilter', 'existing')
        ->assertSee('Reisebüro Essen')
        ->assertDontSee('Reisebüro Augsburg');

    $component->call('importChildren')
        ->call('refreshRun')
        ->assertSet('result', [
            PdsAccountImportService::STATUS_CREATED => 1,
            PdsAccountImportService::STATUS_UPDATED => 1,
            PdsAccountImportService::STATUS_DUPLICATE => 1,
        ]);

    expect(Customer::where('pds_account_id', 11)->sole())
        ->assign_to->toBe($agency->id)
        ->company_city->toBe('Augsburg')
        ->and($known->fresh())->pds_account_id->toBe(12)->assign_to->toBe($agency->id)
        ->and(Customer::where('assign_to', $agency->id)->count())->toBe(2)
        ->and(Customer::where('email', 'inaktiv@solamento.test')->exists())->toBeFalse();

    Http::assertNothingSent();
});

it('fragt die fehlende PDS Account-ID des Kunden ab und speichert sie', function () {
    $agency = Customer::factory()->create(['email' => 'zentrale@login.test', 'pds_account_id' => null]);
    fakePds(pdsAccount(3145), [pdsAccount(1)]);

    Livewire::actingAs(pdsImportAdmin())
        ->test(PdsChildrenImport::class, ['customer' => $agency->id])
        ->assertSee('PDS Account-ID des Kunden')
        ->assertDontSee('2. Unteraccounts')
        ->set('pdsAccountId', '3145')
        ->call('savePdsAccountId')
        ->assertSee('2. Unteraccounts')
        ->call('loadChildren')
        ->assertSet('childCounts', [PdsAccountImportService::STATUS_CREATED => 1]);

    expect($agency->fresh()->pds_account_id)->toBe(3145);
});

it('ist nur für Admins erreichbar und aus Liste und Kunde verlinkt', function () {
    $customer = Customer::factory()->create(['pds_account_id' => 3145]);

    $this->actingAs(User::factory()->create(['is_admin' => false, 'is_active' => true]))
        ->get(route('adminv2.customer-management.customers.import'))
        ->assertForbidden();

    $this->actingAs(User::factory()->create(['is_admin' => false, 'is_active' => true]))
        ->get(route('adminv2.customer-management.customers.import-children', $customer))
        ->assertForbidden();

    $admin = pdsImportAdmin();

    $this->actingAs($admin)
        ->get(route('adminv2.customer-management.customers.index'))
        ->assertSee('Account aus pds-admin importieren');

    $this->actingAs($admin)
        ->get(route('adminv2.customer-management.customers.edit', ['customer' => $customer->id, 'tab' => 'sub-accounts']))
        ->assertSee('Unteraccounts aus pds-admin importieren')
        ->assertSee(route('adminv2.customer-management.customers.import-children', $customer->id));
});

it('listet im Tab Unteraccounts die zugeordneten Kunden mit Suche', function () {
    $agency = Customer::factory()->create(['email' => 'zentrale@login.test', 'pds_account_id' => 3145]);
    Customer::factory()->create(['company_name' => 'Reisebüro Augsburg', 'email' => 'augsburg@solamento.test', 'pds_account_id' => 26054, 'company_postal_code' => '86165', 'assign_to' => $agency->id]);
    Customer::factory()->create(['company_name' => 'Reisebüro Essen', 'email' => 'essen@solamento.test', 'assign_to' => $agency->id])->delete();
    Customer::factory()->create(['company_name' => 'Fremdes Büro', 'email' => 'fremd@agentur.test']);

    Livewire::actingAs(pdsImportAdmin())
        ->test(\App\Livewire\AdminV2\CustomerManagement\Customers\Editor::class, ['customer' => $agency->id])
        ->call('showTab', 'sub-accounts')
        ->assertSee('Reisebüro Augsburg')
        ->assertSee('26054')
        ->assertSee('Reisebüro Essen')
        ->assertSee('Papierkorb')
        ->assertDontSee('Fremdes Büro')
        ->assertSee('Unteraccounts aus pds-admin importieren')
        ->assertSee('86165')
        ->set('subAccountSearch', '86165')
        ->assertSee('Reisebüro Augsburg')
        ->assertDontSee('Reisebüro Essen');
});

it('pflegt einen Hinweis zu den Unteraccounts und zeigt ihn beim Unteraccount', function () {
    $agency = Customer::factory()->create(['company_name' => 'solamento Reisen GmbH', 'email' => 'zentrale@login.test']);
    $office = Customer::factory()->create(['company_name' => 'Reisebüro Augsburg', 'email' => 'augsburg@solamento.test', 'assign_to' => $agency->id]);
    $note = 'Reisebürokette – eigenständige Büros mit eigenen Logins.';

    Livewire::actingAs(pdsImportAdmin())
        ->test(\App\Livewire\AdminV2\CustomerManagement\Customers\Editor::class, ['customer' => $agency->id])
        ->call('showTab', 'sub-accounts')
        ->assertSee('Hinweis zu den Unteraccounts')
        ->set('subAccountsNote', "  {$note}  ")
        ->call('saveSubAccountsNote')
        ->assertHasNoErrors()
        ->set('subAccountsNote', str_repeat('x', 2001))
        ->call('saveSubAccountsNote')
        ->assertHasErrors('subAccountsNote');

    expect($agency->fresh()->sub_accounts_note)->toBe($note);

    Livewire::actingAs(pdsImportAdmin())
        ->test(\App\Livewire\AdminV2\CustomerManagement\Customers\Editor::class, ['customer' => $office->id])
        ->assertSee('Unteraccount von')
        ->assertSee('solamento Reisen GmbH')
        ->assertSee($note);

    Livewire::actingAs(pdsImportAdmin())
        ->test(\App\Livewire\AdminV2\CustomerManagement\Customers\Editor::class, ['customer' => $agency->id])
        ->assertSet('subAccountsNote', $note)
        ->assertDontSee('Unteraccount von');
});

it('importiert im Hintergrund per Queue, zeigt den Fortschritt und benachrichtigt am Ende', function () {
    Queue::fake();
    Notification::fake();

    $admin = pdsImportAdmin();
    $agency = Customer::factory()->create(['email' => 'zentrale@login.test', 'pds_account_id' => 3145]);
    $children = array_map(fn (int $id) => pdsAccount($id), range(1, 25));
    fakePds(pdsAccount(3145), $children);

    // Ein zweiter Tab hat die Vorschau schon geladen, bevor der Import startet.
    $otherTab = Livewire::actingAs($admin)
        ->test(PdsChildrenImport::class, ['customer' => $agency->id])
        ->call('loadChildren')
        ->assertSee('Abgleich starten')
        ->assertSeeHtml('wire:confirm="Abgleich der 25 Unteraccounts');

    $component = Livewire::actingAs($admin)
        ->test(PdsChildrenImport::class, ['customer' => $agency->id])
        ->call('loadChildren')
        ->call('importChildren')
        ->assertSet('runTotal', 25)
        ->assertSee('Import läuft im Hintergrund')
        ->assertSee('am Ende kommt eine E-Mail an '.$admin->email)
        ->assertSee('0 von 25')
        ->assertDontSee('Abgleich starten');

    $runKey = $component->get('runKey');
    Queue::assertPushed(ImportPdsChildren::class, fn (ImportPdsChildren $job) => $job->agencyId === $agency->id && $job->userId === $admin->id && $job->runKey === $runKey);

    // Kein zweiter Start: der andere Tab haengt sich an statt neu zu starten,
    // eine neu geladene Seite ebenso.
    $otherTab->call('importChildren')
        ->assertDispatched('adminv2-toast', message: 'Für diesen Kunden läuft schon ein Import.')
        ->assertSet('runKey', $runKey)
        ->assertSee('0 von 25')
        ->assertDontSee('Abgleich starten');
    Queue::assertPushed(ImportPdsChildren::class, 1);

    Livewire::actingAs($admin)->test(PdsChildrenImport::class, ['customer' => $agency->id])
        ->assertSet('runKey', $runKey)
        ->assertSee('0 von 25')
        ->call('loadChildren')
        ->assertSet('childrenLoaded', false);

    // Der Worker arbeitet den Job ab.
    app()->call([new ImportPdsChildren($agency->id, $admin->id, $runKey), 'handle']);

    expect(Customer::where('assign_to', $agency->id)->count())->toBe(25);

    $component->call('refreshRun')
        ->assertSet('runKey', null)
        ->assertSet('result', [PdsAccountImportService::STATUS_CREATED => 25])
        ->assertSee('Import abgeschlossen')
        ->assertDispatched('pds-import-finished');

    Notification::assertSentTo($admin, PdsChildrenImportCompleted::class, fn (PdsChildrenImportCompleted $notification) => $notification->total === 25
        && $notification->error === null
        && str_contains($notification->toMail($admin)->subject, 'Unteraccounts von'));

    // Danach laesst sich wieder importieren.
    Livewire::actingAs($admin)->test(PdsChildrenImport::class, ['customer' => $agency->id])
        ->assertSet('runKey', null);
});

it('stellt sich nach der Arbeitszeit für den Rest neu ein', function () {
    Queue::fake();
    Notification::fake();

    $admin = pdsImportAdmin();
    $agency = Customer::factory()->create(['email' => 'zentrale@login.test', 'pds_account_id' => 3145]);
    fakePds(pdsAccount(3145), array_map(fn (int $id) => pdsAccount($id), range(1, 3)));

    $component = Livewire::actingAs($admin)
        ->test(PdsChildrenImport::class, ['customer' => $agency->id])
        ->call('importChildren');
    $runKey = $component->get('runKey');

    // Ohne Arbeitszeit schafft jeder Job genau einen Unteraccount.
    ImportPdsChildren::$runSeconds = 0;

    try {
        app()->call([new ImportPdsChildren($agency->id, $admin->id, $runKey), 'handle']);
        $component->call('refreshRun')->assertSet('runDone', 1)->assertSee('1 von 3');
        Queue::assertPushed(ImportPdsChildren::class, 2);

        app()->call([new ImportPdsChildren($agency->id, $admin->id, $runKey), 'handle']);
        app()->call([new ImportPdsChildren($agency->id, $admin->id, $runKey), 'handle']);
    } finally {
        ImportPdsChildren::$runSeconds = 60;
    }

    $component->call('refreshRun')
        ->assertSet('runKey', null)
        ->assertSet('result', [PdsAccountImportService::STATUS_CREATED => 3]);

    expect(Customer::where('assign_to', $agency->id)->count())->toBe(3);
    Notification::assertSentToTimes($admin, PdsChildrenImportCompleted::class, 1);
});

it('meldet einen abgebrochenen Hintergrund-Import', function () {
    Queue::fake();
    Notification::fake();

    $admin = pdsImportAdmin();
    $agency = Customer::factory()->create(['email' => 'zentrale@login.test', 'pds_account_id' => 3145]);
    fakePds(pdsAccount(3145), [pdsAccount(1)]);

    $component = Livewire::actingAs($admin)
        ->test(PdsChildrenImport::class, ['customer' => $agency->id])
        ->call('importChildren');

    (new ImportPdsChildren($agency->id, $admin->id, $component->get('runKey')))->failed(new RuntimeException('Zeitlimit'));

    $component->call('refreshRun')
        ->assertSet('runKey', null)
        ->assertSee('Der Import ist abgebrochen: Zeitlimit');

    Notification::assertSentTo($admin, PdsChildrenImportCompleted::class, fn (PdsChildrenImportCompleted $notification) => $notification->error !== null);
});

it('lässt einen laufenden Import abbrechen und danach neu starten', function () {
    Queue::fake();
    Notification::fake();

    $admin = pdsImportAdmin();
    $agency = Customer::factory()->create(['email' => 'zentrale@login.test', 'pds_account_id' => 3145]);
    fakePds(pdsAccount(3145), [pdsAccount(1), pdsAccount(2)]);

    $component = Livewire::actingAs($admin)
        ->test(PdsChildrenImport::class, ['customer' => $agency->id])
        ->call('importChildren');
    $runKey = $component->get('runKey');

    $component->call('cancelImport')
        ->assertSet('runKey', null)
        ->assertSee('Der Import wurde abgebrochen.');

    // Der wartende Job tut nichts mehr und schickt keine Mail.
    app()->call([new ImportPdsChildren($agency->id, $admin->id, $runKey), 'handle']);
    expect(Customer::where('assign_to', $agency->id)->count())->toBe(0);
    Notification::assertNothingSent();

    $component->call('importChildren')->assertNotSet('runKey', null);
    Queue::assertPushed(ImportPdsChildren::class, 2);
});

it('erkennt einen fehlgeschlagenen Import-Job, etwa bei veraltetem Worker', function () {
    Queue::fake();

    $agency = Customer::factory()->create(['email' => 'zentrale@login.test', 'pds_account_id' => 3145]);
    fakePds(pdsAccount(3145), [pdsAccount(1)]);

    $component = Livewire::actingAs(pdsImportAdmin())
        ->test(PdsChildrenImport::class, ['customer' => $agency->id])
        ->call('importChildren')
        ->call('refreshRun')
        ->assertSet('runJobFailed', false);

    \Illuminate\Support\Facades\DB::table('failed_jobs')->insert([
        'uuid' => (string) \Illuminate\Support\Str::uuid(),
        'connection' => 'database',
        'queue' => 'default',
        'payload' => json_encode(['data' => ['command' => 'O:24:"App\\Jobs\\ImportPdsChildren":3:{s:6:"runKey";s:'.strlen($component->get('runKey')).':"'.$component->get('runKey').'";}']]),
        'exception' => 'Exception: Job is incomplete class',
        'failed_at' => now(),
    ]);

    $component->call('refreshRun')
        ->assertSet('runJobFailed', true)
        ->assertSee('Der Import-Job ist fehlgeschlagen')
        ->assertNotSet('runKey', null);
});

it('schaltet im Admin „Agenturen als Adressen anzeigen“ je Kunde', function () {
    $agency = Customer::factory()->create(['email' => 'zentrale@login.test']);

    Livewire::actingAs(pdsImportAdmin())
        ->test(\App\Livewire\AdminV2\CustomerManagement\Customers\Editor::class, ['customer' => $agency->id])
        ->assertSee('Agenturen als Adressen anzeigen')
        ->assertSet('showSubAccountsAsBranches', false)
        ->set('showSubAccountsAsBranches', true)
        ->call('save')
        ->assertHasNoErrors();

    expect($agency->fresh()->show_sub_accounts_as_branches)->toBeTrue();
});

it('erklärt Einstellungen, GTM API und Feature-Überschreibungen per Info-Symbol', function () {
    $customer = Customer::factory()->create();

    Livewire::actingAs(pdsImportAdmin())
        ->test(\App\Livewire\AdminV2\CustomerManagement\Customers\Editor::class, ['customer' => $customer->id])
        ->assertSee('Was bedeutet „Adressverzeichnis aktiv“?', false)
        ->assertSee('Was bedeutet „GTM API Zugang aktiv“?', false)
        ->assertSee('Was bedeutet das Rate Limit?')
        ->assertSee('Was bedeutet „Einstellungen: Organisationsstruktur“?', false)
        ->assertSee('HTTP 429')
        ->assertSee(\App\Models\CustomerFeatureOverride::getFeatureDescriptions()['navigation_doctors_network_enabled']);

    expect(array_keys(\App\Models\CustomerFeatureOverride::getFeatureDescriptions()))
        ->toEqualCanonicalizing(\App\Models\CustomerFeatureOverride::getFeatureKeys());
});

it('schaltet die Vererbung an Unteraccounts im Admin und setzt Abweichungen zurück', function () {
    $agency = Customer::factory()->create(['email' => 'zentrale@login.test']);
    $office = Customer::factory()->create(['assign_to' => $agency->id]);
    $other = Customer::factory()->create(['assign_to' => $agency->id]);
    \App\Models\CustomerFeatureOverride::create(['customer_id' => $office->id, 'navigation_cruise_enabled' => false, 'navigation_events_enabled' => true]);
    \App\Models\CustomerFeatureOverride::create(['customer_id' => $other->id, 'navigation_cruise_enabled' => true]);

    $component = Livewire::actingAs(pdsImportAdmin())
        ->test(\App\Livewire\AdminV2\CustomerManagement\Customers\Editor::class, ['customer' => $agency->id])
        ->assertSee('Vererbung an 2 Unteraccounts')
        ->assertDontSee('An Unteraccounts vererben (immer)')
        // Ohne gespeicherte Auswahl: die drei Einstellungsbereiche sind vorgewählt.
        ->assertSet('inheritedFeatures', ['settings_master_data_enabled', 'settings_organization_enabled', 'settings_users_enabled'])
        ->assertDontSee('2 Unteraccounts weichen ab')
        ->set('inheritedFeatures', ['navigation_cruise_enabled', 'navigation_events_enabled', 'gibt_es_nicht'])
        ->call('save')
        ->assertSee('2 Unteraccounts weichen ab')
        ->assertSee('Gilt auch für die Unteraccounts, solange dort nichts gesetzt ist.')
        ->call('resetSubAccountFeatures', 'navigation_cruise_enabled');

    expect($agency->fresh()->inherited_features)->toBe(['navigation_events_enabled', 'navigation_cruise_enabled'])
        ->and($office->featureOverrides()->first()->navigation_cruise_enabled)->toBeNull()
        ->and($office->featureOverrides()->first()->navigation_events_enabled)->toBeTrue();

    $component->call('resetSubAccountFeatures', 'all');

    expect($office->featureOverrides()->first()->navigation_events_enabled)->toBeNull();

    Livewire::actingAs(pdsImportAdmin())
        ->test(\App\Livewire\AdminV2\CustomerManagement\Customers\Editor::class, ['customer' => $office->id])
        ->assertSee('Standard (Zentrale bzw. .env)')
        ->assertSee('Wird von der Zentrale vererbt');
});

it('zeigt im Tab Unteraccounts 20 je Seite', function () {
    $agency = Customer::factory()->create(['email' => 'zentrale@login.test']);
    Customer::factory()->count(25)->create(['assign_to' => $agency->id]);

    Livewire::actingAs(pdsImportAdmin())
        ->test(\App\Livewire\AdminV2\CustomerManagement\Customers\Editor::class, ['customer' => $agency->id])
        ->call('showTab', 'sub-accounts')
        ->assertSee('1–20')
        ->assertSee('von 25')
        ->assertSee('Seite 1 von 2');
});

it('importiert nachts die Unteraccounts aller Hauptaccounts wie der manuelle Import', function () {
    Notification::fake();

    $agency = Customer::factory()->create(['email' => 'zentrale@login.test', 'pds_account_id' => 3145]);
    $known = Customer::factory()->create(['email' => 'agentur1@solamento.test', 'assign_to' => $agency->id]);
    // Ohne Unteraccounts kein Hauptaccount – wird nicht abgefragt.
    Customer::factory()->create(['email' => 'einzel@login.test', 'pds_account_id' => 4000]);
    fakePds(pdsAccount(3145), [pdsAccount(1), pdsAccount(2), pdsAccount(3), pdsAccount(4, ['email' => 'AGENTUR2@solamento.test'])]);

    $this->artisan('pds:import-children', ['--dry-run' => true])
        ->expectsOutputToContain('#'.$agency->id)
        ->assertSuccessful();

    expect(Customer::where('assign_to', $agency->id)->count())->toBe(1);

    $this->artisan('pds:import-children')
        ->expectsOutputToContain('Import gestartet')
        ->assertSuccessful();

    expect(Customer::where('assign_to', $agency->id)->pluck('email')->sort()->values()->all())
        ->toBe(['agentur1@solamento.test', 'agentur2@solamento.test', 'agentur3@solamento.test'])
        ->and($known->fresh()->pds_account_id)->toBe(1)
        ->and($agency->accessibleAccounts()->count())->toBe(3);

    Http::assertNotSent(fn (Request $request) => str_contains($request->url(), 'accounts/4000'));
    Notification::assertNothingSent();

    // Zweite Nacht: keine neuen Unteraccounts; der Lauf gleicht trotzdem die User ab.
    $this->artisan('pds:import-children')
        ->expectsOutputToContain('Schon vorhanden: 3')
        ->assertSuccessful();

    expect(Customer::where('assign_to', $agency->id)->count())->toBe(3);
});

it('löst nachts die Zuordnung in pds-admin gekündigter bzw. deaktivierter Unteraccounts', function () {
    $agency = Customer::factory()->create(['email' => 'zentrale@login.test', 'pds_account_id' => 3145]);
    $deactivated = Customer::factory()->create(['email' => 'agentur1@solamento.test', 'pds_account_id' => 1, 'assign_to' => $agency->id]);
    $cancelled = Customer::factory()->create(['email' => 'agentur2@solamento.test', 'pds_account_id' => 2, 'assign_to' => $agency->id]);
    // Gleiche E-Mail wie ein gekuendigter Account, aber anderer Account – bleibt.
    $sameEmail = Customer::factory()->create(['email' => 'agentur9@solamento.test', 'pds_account_id' => 9, 'assign_to' => $agency->id]);
    // Fehlt nur in der Liste – bleibt.
    $missing = Customer::factory()->create(['email' => 'agentur5@solamento.test', 'pds_account_id' => 5, 'assign_to' => $agency->id]);
    $agency->accessibleAccounts()->sync([$deactivated->id, $cancelled->id, $sameEmail->id, $missing->id]);

    fakePds(pdsAccount(3145), [
        pdsAccount(1, ['status' => ['active' => false, 'deleted' => false]]),
        pdsAccount(2, ['status' => ['active' => true, 'deleted' => true]]),
        pdsAccount(3),
        pdsAccount(8, ['email' => 'agentur9@solamento.test', 'status' => ['active' => false, 'deleted' => false]]),
        pdsAccount(9),
    ]);

    $this->artisan('pds:import-children', ['--dry-run' => true])
        ->expectsOutputToContain('2 gekündigt/deaktiviert, würden gelöst')
        ->assertSuccessful();

    expect($deactivated->fresh()->assign_to)->toBe($agency->id);

    $this->artisan('pds:import-children')
        ->expectsOutputToContain('Zuordnung gelöst: #'.$deactivated->id.', #'.$cancelled->id)
        ->assertSuccessful();

    expect($deactivated->fresh()->assign_to)->toBeNull()
        ->and($cancelled->fresh()->assign_to)->toBeNull()
        ->and($sameEmail->fresh()->assign_to)->toBe($agency->id)
        ->and($missing->fresh()->assign_to)->toBe($agency->id)
        ->and(Customer::where('email', 'agentur3@solamento.test')->value('assign_to'))->toBe($agency->id)
        ->and($agency->accessibleAccounts()->pluck('customers.id')->sort()->values()->all())
        ->toBe(collect([$sameEmail->id, $missing->id, Customer::where('email', 'agentur3@solamento.test')->value('id')])->sort()->values()->all());
});

function pdsUser(int $id, int $accountId, array $attributes = []): array
{
    return array_merge([
        'id' => $id,
        'account_id' => $accountId,
        'username' => "user{$id}",
        'email' => "user{$id}@solamento.test",
        'forename' => 'Lisa',
        'surname' => "Nitsch {$id}",
        'phone' => '+49 2',
        'mobile' => null,
        'access_expires_at' => null,
        'deleted_at' => null,
    ], $attributes);
}

it('gleicht die User eines Büros aus pds-admin als Mitarbeiter ab', function () {
    $office = Customer::factory()->create(['email' => 'buero@login.test', 'name' => 'Büro Inhaber', 'pds_account_id' => 3145]);
    $owner = Employee::where('customer_id', $office->id)->sole();
    $gone = Employee::create(['customer_id' => $office->id, 'first_name' => 'Alt', 'last_name' => 'User', 'email' => 'alt@solamento.test', 'is_active' => true, 'legacy_usersweb_id' => 12]);
    Customer::factory()->create(['email' => 'vergeben@solamento.test']);

    fakePds(pdsAccount(3145), [], [3145 => [
        pdsUser(10, 3145, ['email' => 'BUERO@login.test', 'forename' => 'Ina', 'surname' => 'Haber']),
        pdsUser(11, 3145, ['access_expires_at' => '2027-03-31T00:00:00.000000Z']),
        pdsUser(12, 3145, ['email' => 'alt@solamento.test', 'deleted_at' => '2026-11-01T00:00:00.000000Z']),
        pdsUser(13, 3145, ['deleted_at' => '2026-11-01T00:00:00.000000Z']),
        pdsUser(14, 3145, ['email' => 'vergeben@solamento.test']),
    ]]);

    Livewire::actingAs(pdsImportAdmin())
        ->test(\App\Livewire\AdminV2\CustomerManagement\Customers\Editor::class, ['customer' => $office->id])
        ->set('tab', 'employees')
        ->assertSee('User aus pds-admin abgleichen')
        ->call('syncPdsUsers')
        ->assertDispatched('adminv2-toast', message: 'Mitarbeiter neu angelegt: 1, Mitarbeiter aktualisiert: 1, Mitarbeiter deaktiviert (in pds-admin gelöscht): 1, Mitarbeiter übersprungen (E-Mail anderweitig vergeben): 1');

    // Der Inhaber ist der User mit der Account-E-Mail.
    expect($owner->fresh())->legacy_usersweb_id->toBe(10)->first_name->toBe('Ina')->last_name->toBe('Haber')
        ->and($gone->fresh()->is_active)->toBeFalse();

    $new = Employee::where('legacy_usersweb_id', 11)->sole();
    expect($new)->customer_id->toBe($office->id)->email->toBe('user11@solamento.test')->last_name->toBe('Nitsch 11')->legacy_usersweb_username->toBe('user11')
        ->and($new->active_until->toDateString())->toBe('2027-03-31')
        ->and($new->groups()->pluck('name')->all())->toBe(['Mitarbeiter'])
        ->and(Employee::where('legacy_usersweb_id', 13)->exists())->toBeFalse()
        ->and(Employee::where('customer_id', $office->id)->where('email', 'vergeben@solamento.test')->exists())->toBeFalse();

    // Die Karte zeigt User-ID und Username aus pds-admin.
    Livewire::actingAs(pdsImportAdmin())
        ->test(\App\Livewire\AdminV2\CustomerManagement\Customers\Editor::class, ['customer' => $office->id])
        ->set('tab', 'employees')
        ->assertSeeText('User #11 · Username user11');

    // Zweiter Abgleich: nichts mehr zu tun.
    expect(app(PdsAccountImportService::class)->syncUsers($office->fresh()))
        ->toBe([PdsAccountImportService::USER_UNCHANGED => 3, PdsAccountImportService::USER_CONFLICT => 1]);
});

it('gleicht beim Import der Unteraccounts auch die User der Büros und des Hauptaccounts ab', function () {
    $agency = Customer::factory()->create(['email' => 'zentrale@login.test', 'pds_account_id' => 3145]);
    Customer::factory()->create(['email' => 'agentur1@solamento.test', 'pds_account_id' => 1, 'assign_to' => $agency->id]);

    fakePds(pdsAccount(3145), [pdsAccount(1), pdsAccount(2)], [
        3145 => [pdsUser(30, 3145)],
        1 => [pdsUser(31, 1), pdsUser(32, 1)],
        2 => [pdsUser(33, 2)],
    ]);

    // Nachtlauf: auch ohne neue Unteraccounts kommen neue User dazu.
    $this->artisan('pds:import-children')->expectsOutputToContain('Import gestartet')->assertSuccessful();

    $office2 = Customer::where('pds_account_id', 2)->sole();

    expect(Employee::where('legacy_usersweb_id', 30)->value('customer_id'))->toBe($agency->id)
        ->and(Employee::whereIn('legacy_usersweb_id', [31, 32])->pluck('customer_id')->unique()->all())->toBe([Customer::where('pds_account_id', 1)->value('id')])
        ->and(Employee::where('legacy_usersweb_id', 33)->value('customer_id'))->toBe($office2->id);
});

it('fragt beim User-Abgleich, ob doppelte Accounts gelöscht werden, und löscht sie nur mit Ja', function () {
    $office = Customer::factory()->create(['email' => 'buero@login.test', 'pds_account_id' => 3145]);
    // Beim Login mit der User-E-Mail entstanden: eigener Kunde zum selben PDS-Account.
    $duplicate = Customer::factory()->create(['email' => 'user11@solamento.test', 'pds_account_id' => 3145, 'provider' => 'laravelpassport', 'provider_id' => 'lp-11']);
    // Eigenstaendiger Kunde mit anderer Account-ID – kein Doppel.
    $real = Customer::factory()->create(['email' => 'user12@solamento.test', 'pds_account_id' => 999]);

    fakePds(pdsAccount(3145), [], [3145 => [pdsUser(10, 3145, ['email' => 'buero@login.test']), pdsUser(11, 3145), pdsUser(12, 3145)]]);

    $editor = Livewire::actingAs(pdsImportAdmin())
        ->test(\App\Livewire\AdminV2\CustomerManagement\Customers\Editor::class, ['customer' => $office->id])
        ->set('tab', 'employees')
        ->call('syncPdsUsers')
        ->assertSet('pdsDuplicates', fn (array $rows) => array_column($rows, 'id') === [$duplicate->id])
        ->assertSee('Doppelte Accounts löschen?')
        ->assertSee('user11@solamento.test');

    // Vor der Antwort wird nichts abgeglichen.
    expect(Employee::where('legacy_usersweb_id', 11)->exists())->toBeFalse();

    // Nein: Account bleibt, der User wird nicht übernommen.
    $editor->call('resolvePdsDuplicates', false)
        ->assertSet('pdsDuplicates', []);

    expect($duplicate->fresh()->trashed())->toBeFalse()
        ->and(Employee::where('legacy_usersweb_id', 11)->exists())->toBeFalse();

    // Ja: Soft Delete, SSO-Verknüpfung gelöst, User wird Mitarbeiter.
    $editor->call('syncPdsUsers')
        ->call('resolvePdsDuplicates', true)
        ->assertDispatched('adminv2-toast', fn (string $name, array $params) => str_starts_with($params['message'], '1 doppelte Kunden gelöscht.'));

    $trashed = Customer::withTrashed()->find($duplicate->id);
    expect($trashed->trashed())->toBeTrue()
        ->and($trashed->provider_id)->toBeNull()
        ->and(Employee::where('customer_id', $duplicate->id)->where('is_active', true)->exists())->toBeFalse()
        ->and(Employee::where('legacy_usersweb_id', 11)->value('customer_id'))->toBe($office->id)
        ->and($real->fresh()->trashed())->toBeFalse()
        ->and(Employee::where('legacy_usersweb_id', 12)->exists())->toBeFalse();
});

it('zeigt beim Import doppelte Accounts der Büros und löscht nur die ausgewählten nach Rückfrage', function () {
    $admin = pdsImportAdmin();
    $agency = Customer::factory()->create(['email' => 'zentrale@login.test', 'pds_account_id' => 3145]);
    // Doppel aelter als das Buero: beim Login mit der User-E-Mail entstanden.
    $duplicate = Customer::factory()->create(['email' => 'user11@solamento.test', 'pds_account_id' => 1, 'provider' => 'laravelpassport', 'provider_id' => 'lp-11']);
    $office = Customer::factory()->create(['email' => 'agentur1@solamento.test', 'pds_account_id' => 1, 'assign_to' => $agency->id]);
    $kept = Customer::factory()->create(['email' => 'user21@solamento.test', 'pds_account_id' => 2]);
    $office2 = Customer::factory()->create(['email' => 'agentur2@solamento.test', 'pds_account_id' => 2, 'assign_to' => $agency->id]);

    fakePds(pdsAccount(3145), [pdsAccount(1), pdsAccount(2)], [
        1 => [pdsUser(11, 1)],
        2 => [pdsUser(21, 2)],
    ]);

    $page = Livewire::actingAs($admin)
        ->test(PdsChildrenImport::class, ['customer' => $agency->id])
        ->call('loadChildren')
        ->assertSet('duplicateRows', fn (array $rows) => array_column($rows, 'id') === [$duplicate->id, $kept->id]
            && array_column($rows, 'office_id') === [$office->id, $office2->id])
        ->assertSee('2 doppelte Accounts gefunden')
        // Erst die Rueckfrage, noch kein Import.
        ->call('importChildren')
        ->assertSet('runKey', null)
        ->assertSee('2 doppelte Accounts löschen?');

    // Nur das erste löschen.
    $page->set('selectedDuplicates', [$duplicate->id])
        ->assertSee('1 doppelte Accounts löschen?')
        ->call('resolveDuplicates', true)
        ->assertDispatched('adminv2-toast', message: '1 doppelte Kunden gelöscht.')
        // Nach dem Import zeigt die Vorschau nur noch das behaltene Doppel.
        ->call('refreshRun')
        ->assertSet('duplicateRows', fn (array $rows) => array_column($rows, 'id') === [$kept->id]);

    expect(Customer::withTrashed()->find($duplicate->id)->trashed())->toBeTrue()
        ->and($kept->fresh()->trashed())->toBeFalse()
        // Das Buero bleibt zugeordnet, nicht das aeltere Doppel.
        ->and($office->fresh()->assign_to)->toBe($agency->id)
        ->and(Employee::where('legacy_usersweb_id', 11)->value('customer_id'))->toBe($office->id)
        ->and(Employee::where('legacy_usersweb_id', 21)->exists())->toBeFalse();
});

it('importiert ohne zu löschen, wenn die Rückfrage verneint wird', function () {
    $agency = Customer::factory()->create(['email' => 'zentrale@login.test', 'pds_account_id' => 3145]);
    Customer::factory()->create(['email' => 'agentur1@solamento.test', 'pds_account_id' => 1, 'assign_to' => $agency->id]);
    $duplicate = Customer::factory()->create(['email' => 'user11@solamento.test', 'pds_account_id' => 1]);
    fakePds(pdsAccount(3145), [pdsAccount(1)], [1 => [pdsUser(11, 1)]]);

    Livewire::actingAs(pdsImportAdmin())
        ->test(PdsChildrenImport::class, ['customer' => $agency->id])
        ->call('loadChildren')
        ->call('importChildren')
        ->call('resolveDuplicates', false)
        ->assertNotDispatched('adminv2-toast', message: '1 doppelte Kunden gelöscht.');

    expect($duplicate->fresh()->trashed())->toBeFalse()
        ->and(Employee::where('legacy_usersweb_id', 11)->exists())->toBeFalse();
});

it('übernimmt beim Abgleich die geänderte Account-E-Mail aus pds-admin als E-Mail des Kunden', function () {
    $agency = Customer::factory()->create(['email' => 'zentrale@login.test', 'pds_account_id' => 3145]);
    $office = Customer::factory()->create([
        'email' => 'jasper@login.de', 'pds_account_id' => 1, 'pds_account_email' => 'jasper@login.de', 'assign_to' => $agency->id,
    ]);
    // Die neue Adresse hat schon ein anderer Kunde: die bisherige E-Mail bleibt.
    $blocked = Customer::factory()->create(['email' => 'ina@login.de', 'pds_account_id' => 2, 'assign_to' => $agency->id]);
    Customer::factory()->create(['email' => 'ina@login.nl']);
    $agency->accessibleAccounts()->sync([$office->id, $blocked->id]);
    fakePds(pdsAccount(3145), [pdsAccount(1, ['email' => 'jasper@login.eu']), pdsAccount(2, ['email' => 'ina@login.nl'])]);

    $this->artisan('pds:import-children')->expectsOutputToContain('Ergänzt: 2')->assertSuccessful();

    expect($office->fresh())->pds_account_email->toBe('jasper@login.eu')->email->toBe('jasper@login.eu')
        ->and($blocked->fresh())->pds_account_email->toBe('ina@login.nl')->email->toBe('ina@login.de');

    $this->actingAs(pdsImportAdmin());
    Livewire::test(\App\Livewire\AdminV2\CustomerManagement\Customers\Editor::class, ['customer' => $office->id])
        ->assertSet('email', 'jasper@login.eu')
        ->assertDontSeeText('Account-E-Mail (pds-admin)');

    Livewire::test(\App\Livewire\AdminV2\CustomerManagement\Customers\Editor::class, ['customer' => $agency->id])
        ->set('tab', 'sub-accounts')
        ->assertSeeText('ina@login.nl')
        ->assertSeeText('Login: ina@login.de');
});

it('löscht beim Abgleich offene Feature-Vormerkungen der Büros, wenn die Zentrale das Feature vererbt', function () {
    $agency = Customer::factory()->create(['email' => 'zentrale@login.test', 'pds_account_id' => 3145, 'inherited_features' => ['navigation_risk_overview_enabled']]);
    $office = Customer::factory()->create(['email' => 'agentur1@solamento.test', 'pds_account_id' => 1, 'assign_to' => $agency->id]);
    \App\Models\CustomerFeaturePreauthorization::query()->delete();
    \App\Models\CustomerFeaturePreauthorization::create(['pds_account_id' => 1, 'feature_key' => 'navigation_risk_overview_enabled', 'enabled' => true]);
    // Nicht vererbt – bleibt.
    \App\Models\CustomerFeaturePreauthorization::create(['pds_account_id' => 1, 'feature_key' => 'navigation_cruise_enabled', 'enabled' => true]);
    // Kein Unteraccount dieser Zentrale – bleibt.
    \App\Models\CustomerFeaturePreauthorization::create(['pds_account_id' => 77, 'feature_key' => 'navigation_risk_overview_enabled', 'enabled' => true]);

    fakePds(pdsAccount(3145), [pdsAccount(1)]);

    $this->artisan('pds:import-children')->assertSuccessful();

    expect(\App\Models\CustomerFeaturePreauthorization::orderBy('pds_account_id')->get(['pds_account_id', 'feature_key'])->map->only(['pds_account_id', 'feature_key'])->all())
        ->toBe([
            ['pds_account_id' => 1, 'feature_key' => 'navigation_cruise_enabled'],
            ['pds_account_id' => 77, 'feature_key' => 'navigation_risk_overview_enabled'],
        ])
        ->and($office->fresh()->assign_to)->toBe($agency->id);
});

it('zeigt per Klick, welche Unteraccounts abweichen, und setzt sie einzeln zurück', function () {
    $agency = Customer::factory()->create(['email' => 'zentrale@login.test', 'company_name' => 'Zentrale', 'inherited_features' => ['navigation_risk_overview_enabled']]);
    \App\Models\CustomerFeatureOverride::create(['customer_id' => $agency->id, 'navigation_risk_overview_enabled' => true]);
    $office = Customer::factory()->create(['assign_to' => $agency->id, 'company_name' => 'Reisebüro Nord']);
    $other = Customer::factory()->create(['assign_to' => $agency->id, 'company_name' => 'Reisebüro Süd']);
    $foreign = Customer::factory()->create(['company_name' => 'Fremdes Büro']);
    \App\Models\CustomerFeatureOverride::create(['customer_id' => $office->id, 'navigation_risk_overview_enabled' => true]);
    \App\Models\CustomerFeatureOverride::create(['customer_id' => $other->id, 'navigation_risk_overview_enabled' => false]);
    \App\Models\CustomerFeatureOverride::create(['customer_id' => $foreign->id, 'navigation_risk_overview_enabled' => true]);

    $component = Livewire::actingAs(pdsImportAdmin())
        ->test(\App\Livewire\AdminV2\CustomerManagement\Customers\Editor::class, ['customer' => $agency->id])
        ->assertSee('2 Unteraccounts weichen ab')
        ->call('showSubAccountDeviations', 'navigation_risk_overview_enabled')
        ->assertSet('subAccountDeviationRows', fn (array $rows) => collect($rows)->pluck('value', 'id')->all() === [$other->id => false, $office->id => true]
            || collect($rows)->pluck('value', 'id')->all() === [$office->id => true, $other->id => false])
        ->assertSee('Abweichende Unteraccounts: Travel Alert')
        ->assertSee(['Reisebüro Nord', 'Reisebüro Süd'])
        ->assertDontSee('Fremdes Büro')
        // Kein Unteraccount dieser Zentrale: bleibt unberührt.
        ->call('resetSubAccountFeature', $foreign->id)
        ->call('resetSubAccountFeature', $office->id)
        ->assertDispatched('adminv2-toast', message: 'Abweichung zurückgesetzt – dort gilt wieder die Zentrale.')
        ->assertSee('1 Unteraccount weicht ab');

    expect($office->featureOverrides()->first()->navigation_risk_overview_enabled)->toBeNull()
        ->and($other->featureOverrides()->first()->navigation_risk_overview_enabled)->toBeFalse()
        ->and($foreign->featureOverrides()->first()->navigation_risk_overview_enabled)->toBeTrue();

    $component->call('showSubAccountDeviations', 'gibt_es_nicht')
        ->assertSet('deviationKey', 'navigation_risk_overview_enabled');
});

it('lässt auch die Einstellungsbereiche an- und abwählen und vererbt danach nur die Auswahl', function () {
    $agency = Customer::factory()->create(['email' => 'zentrale@login.test']);
    $office = Customer::factory()->create(['assign_to' => $agency->id]);
    \App\Models\CustomerFeatureOverride::create(['customer_id' => $agency->id, 'settings_users_enabled' => false]);
    $features = app(\App\Services\CustomerFeatureService::class);

    // Vorgabe: Benutzerverwaltung wird geerbt (Zentrale: aus).
    expect($features->isFeatureEnabled('settings_users_enabled', $office))->toBeFalse();

    Livewire::actingAs(pdsImportAdmin())
        ->test(\App\Livewire\AdminV2\CustomerManagement\Customers\Editor::class, ['customer' => $agency->id])
        ->set('inheritedFeatures', ['settings_master_data_enabled'])
        ->call('save')
        ->assertHasNoErrors();

    expect($agency->fresh()->inherited_features)->toBe(['settings_master_data_enabled'])
        ->and($features->isFeatureEnabled('settings_users_enabled', $office->fresh()))->toBeTrue();

    // Nichts angehakt bleibt nichts – nicht die Vorgabe.
    Livewire::actingAs(pdsImportAdmin())
        ->test(\App\Livewire\AdminV2\CustomerManagement\Customers\Editor::class, ['customer' => $agency->id])
        ->set('inheritedFeatures', [])
        ->call('save');

    expect($agency->fresh()->inherited_features)->toBe([])
        ->and($agency->fresh()->inheritedFeatureKeys())->toBe([]);
});

it('ergänzt per Migration die Einstellungsbereiche bei Zentralen mit gespeicherter Auswahl', function () {
    $agency = Customer::factory()->create(['inherited_features' => ['navigation_risk_overview_enabled']]);
    $default = Customer::factory()->create();

    (require database_path('migrations/'.collect(scandir(database_path('migrations')))->first(fn ($f) => str_contains($f, 'keep_settings_inheritance_for_agencies'))))->up();

    expect($agency->fresh()->inherited_features)->toBe(['navigation_risk_overview_enabled', 'settings_master_data_enabled', 'settings_organization_enabled', 'settings_users_enabled'])
        ->and($default->fresh()->inherited_features)->toBeNull();
});

it('zeigt per Klick auf ein Badge die Accounts dahinter, doppelte E-Mails gruppiert', function () {
    $agency = Customer::factory()->create(['email' => 'zentrale@login.test', 'pds_account_id' => 3145]);
    fakePds(pdsAccount(3145), [
        pdsAccount(1, ['name' => 'Büro Leisnig', 'email' => 'gleich@solamento.test', 'city' => 'Leisnig']),
        pdsAccount(2, ['name' => 'Büro Hassfurt', 'email' => 'GLEICH@solamento.test', 'city' => 'Hassfurt']),
        pdsAccount(3, ['name' => 'Büro ohne Mail', 'email' => '']),
        pdsAccount(4, ['name' => 'Büro Essen']),
    ]);

    $page = Livewire::actingAs(pdsImportAdmin())
        ->test(PdsChildrenImport::class, ['customer' => $agency->id])
        ->call('loadChildren')
        ->call('showStatusDetails', PdsAccountImportService::STATUS_DUPLICATE)
        ->assertSet('detailStatus', PdsAccountImportService::STATUS_DUPLICATE)
        ->assertSeeText('Diese Accounts haben in pds-admin dieselbe E-Mail-Adresse')
        ->assertSeeText(['gleich@solamento.test', 'Büro Leisnig', 'pds-Account 1', 'Büro Hassfurt', 'pds-Account 2']);

    $page->call('showStatusDetails', PdsAccountImportService::STATUS_INVALID)
        ->assertSeeText(['Büro ohne Mail', 'keine E-Mail']);

    // Unbekannter bzw. nicht vorhandener Status: bleibt beim bisherigen.
    $page->call('showStatusDetails', 'gibt_es_nicht')
        ->call('showStatusDetails', PdsAccountImportService::STATUS_TRASHED)
        ->assertSet('detailStatus', PdsAccountImportService::STATUS_INVALID);
});

it('löst die Zuordnung, wenn ein Büro in pds-admin von der Zentrale gelöst wurde – nachts und beim Abgleich', function () {
    $agency = Customer::factory()->create(['email' => 'zentrale@login.test', 'pds_account_id' => 3145]);
    $stays = Customer::factory()->create(['email' => 'agentur1@solamento.test', 'pds_account_id' => 1, 'assign_to' => $agency->id]);
    $moved = Customer::factory()->create(['email' => 'weg@solamento.test', 'pds_account_id' => 50, 'company_name' => 'Gelöstes Büro', 'assign_to' => $agency->id]);
    $stillChild = Customer::factory()->create(['email' => 'noch@solamento.test', 'pds_account_id' => 51, 'assign_to' => $agency->id]);
    $unknown = Customer::factory()->create(['email' => 'unbekannt@solamento.test', 'pds_account_id' => 52, 'assign_to' => $agency->id]);
    $agency->accessibleAccounts()->sync([$stays->id, $moved->id, $stillChild->id, $unknown->id]);

    Http::fake([
        'pds.test/api/v2/__internal/admin/accounts/*/users*' => Http::response(['data' => [], 'meta' => ['last_page' => 1]]),
        'pds.test/api/v2/__internal/admin/accounts/3145/children*' => Http::response(['data' => [pdsAccount(1)], 'meta' => ['last_page' => 1]]),
        // Von der Zentrale geloest: kein uebergeordneter Account mehr.
        'pds.test/api/v2/__internal/admin/accounts/50' => Http::response(['data' => pdsAccount(50, ['parent' => null])]),
        // Fehlt nur in der Liste, haengt laut pds-admin aber noch dran: bleibt.
        'pds.test/api/v2/__internal/admin/accounts/51' => Http::response(['data' => pdsAccount(51, ['parent' => ['id' => 3145, 'name' => 'Zentrale']])]),
        'pds.test/api/v2/__internal/admin/accounts/3145' => Http::response(['data' => pdsAccount(3145)]),
        // 52: unbekannt (404) – bleibt.
        'pds.test/*' => Http::response(['message' => 'Not found'], 404),
    ]);

    // Abgleich auf der Importseite: Vorschau, dann ausführen.
    Livewire::actingAs(pdsImportAdmin())
        ->test(PdsChildrenImport::class, ['customer' => $agency->id])
        ->call('loadChildren')
        ->assertSet('detachRows', fn (array $rows) => array_column($rows, 'id') === [$moved->id])
        ->assertSeeText('1 Zuordnungen werden gelöst')
        ->assertSeeText('Gelöstes Büro');

    expect($moved->fresh()->assign_to)->toBe($agency->id);

    $this->artisan('pds:import-children', ['--dry-run' => true])
        ->expectsOutputToContain('1 in pds-admin von der Zentrale gelöst, würden gelöst: #'.$moved->id)
        ->assertSuccessful();

    Livewire::actingAs(pdsImportAdmin())
        ->test(PdsChildrenImport::class, ['customer' => $agency->id])
        ->call('loadChildren')
        ->call('importChildren')
        ->assertDispatched('adminv2-toast', message: '1 Zuordnungen gelöst (in pds-admin gekündigt/deaktiviert oder von der Zentrale gelöst).');

    expect($moved->fresh()->assign_to)->toBeNull()
        ->and($agency->accessibleAccounts()->whereKey($moved->id)->exists())->toBeFalse()
        ->and($stillChild->fresh()->assign_to)->toBe($agency->id)
        ->and($unknown->fresh()->assign_to)->toBe($agency->id)
        ->and($stays->fresh()->assign_to)->toBe($agency->id);
});
