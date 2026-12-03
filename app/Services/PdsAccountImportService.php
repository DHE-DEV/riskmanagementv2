<?php

namespace App\Services;

use App\Models\Customer;
use App\Models\CustomerFeaturePreauthorization;
use App\Models\Employee;
use App\Models\EmployeeGroup;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Legt Kunden aus pds-admin-Accounts an (Admin-Bereich der pds-api,
 * __internal/admin/accounts) und ordnet Unteraccounts ihrer Agentur zu.
 *
 * Bestehende Kunden werden erkannt – zuerst per pds_account_id, dann per
 * E-Mail – und nie doppelt angelegt. Bei ihnen wird nur ergaenzt, was fehlt
 * (Account-ID); Stammdaten bleiben unangetastet. Der Agentur werden alle
 * zugeordnet – auch solche im Papierkorb oder bei einer anderen Agentur
 * (die dann ihren Account-Zugriff verliert).
 *
 * Die Admin-Routen brauchen neben dem Token das Admin-Service-Secret
 * (X-PDS-Service/X-PDS-Secret, PASSOLUTION_INTERNAL_ADMIN_SECRET).
 */
class PdsAccountImportService
{
    public const STATUS_CREATED = 'created';

    public const STATUS_UPDATED = 'updated';

    public const STATUS_UNCHANGED = 'unchanged';

    public const STATUS_REASSIGNED = 'reassigned';

    public const STATUS_TRASHED = 'trashed';

    public const STATUS_INVALID = 'invalid';

    public const STATUS_DUPLICATE = 'duplicate';

    public const STATUS_DETACHED = 'detached';

    public const STATUS_MOVED = 'moved';

    public const USER_CREATED = 'user_created';

    public const USER_UPDATED = 'user_updated';

    public const USER_DEACTIVATED = 'user_deactivated';

    public const USER_UNCHANGED = 'user_unchanged';

    public const USER_CONFLICT = 'user_conflict';

    public const USER_ERROR = 'user_error';

    public const PREAUTH_DELETED = 'preauth_deleted';

    public const STATUS_LABELS = [
        self::STATUS_CREATED => 'Neu angelegt',
        self::STATUS_UPDATED => 'Ergänzt',
        self::STATUS_UNCHANGED => 'Schon vorhanden',
        self::STATUS_REASSIGNED => 'Von anderer Agentur umgehängt',
        self::STATUS_TRASHED => 'Im Papierkorb, wird zugeordnet',
        self::STATUS_INVALID => 'Ohne gültige E-Mail',
        self::STATUS_DUPLICATE => 'E-Mail doppelt in der Liste',
        self::STATUS_DETACHED => 'In pds-admin gekündigt/deaktiviert, Zuordnung gelöst',
        self::STATUS_MOVED => 'In pds-admin von der Zentrale gelöst, Zuordnung gelöst',
        self::USER_CREATED => 'Mitarbeiter neu angelegt',
        self::USER_UPDATED => 'Mitarbeiter aktualisiert',
        self::USER_DEACTIVATED => 'Mitarbeiter deaktiviert (in pds-admin gelöscht)',
        self::USER_UNCHANGED => 'Mitarbeiter unverändert',
        self::USER_CONFLICT => 'Mitarbeiter übersprungen (E-Mail anderweitig vergeben)',
        self::USER_ERROR => 'User nicht abrufbar',
        self::PREAUTH_DELETED => 'Feature-Vormerkungen gelöscht (Vererbung an)',
    ];

    /**
     * PDS-Laender-ID => ISO-Code. Die Admin-Antwort liefert nur die interne ID;
     * unbekannte IDs bleiben leer und werden beim ersten Login nachgezogen.
     */
    public const COUNTRY_CODES = [
        24 => 'BE', 44 => 'DK', 46 => 'DE', 58 => 'FI', 59 => 'FR', 69 => 'GR',
        87 => 'IE', 90 => 'IT', 113 => 'HR', 122 => 'LI', 124 => 'LU', 154 => 'NL',
        162 => 'NO', 164 => 'AT', 175 => 'PL', 176 => 'PT', 190 => 'SE', 191 => 'CH',
        199 => 'SK', 200 => 'SI', 202 => 'ES', 227 => 'CZ', 229 => 'TR', 235 => 'HU',
        242 => 'US', 243 => 'GB',
    ];

    /** Groesste Seite, die die Children-Route liefert. */
    protected const PER_PAGE = 500;

    public function isConfigured(): bool
    {
        return $this->token() !== '' && $this->secret() !== '';
    }

    /**
     * Einen Account aus pds-admin; null, wenn es ihn nicht gibt.
     *
     * @return array<string, mixed>|null
     */
    public function fetchAccount(int $accountId): ?array
    {
        $response = $this->client()->get("admin/accounts/{$accountId}");

        if ($response->status() === 404) {
            return null;
        }

        $this->ensureSuccessful($response);

        return $response->json('data');
    }

    /**
     * Alle direkten Unteraccounts (alle Seiten).
     *
     * @return list<array<string, mixed>>
     */
    public function fetchChildren(int $accountId, bool $onlyActive = true): array
    {
        $children = [];
        $page = 1;

        do {
            $response = $this->client()->get("admin/accounts/{$accountId}/children", array_filter([
                'per_page' => self::PER_PAGE,
                'page' => $page,
                'filters' => $onlyActive ? ['status' => 'active'] : null,
            ]));

            $this->ensureSuccessful($response);

            array_push($children, ...($response->json('data') ?? []));
            $lastPage = (int) $response->json('meta.last_page', 1);
        } while ($page++ < $lastPage);

        return $children;
    }

    /**
     * Accounts aus einem CSV-Export der pds-admin-Accountliste. Spalten wie in
     * der API, verschachtelte mit Punkt ("status.active", "parent.id");
     * Trennzeichen Semikolon oder Komma.
     *
     * @return list<array<string, mixed>>
     */
    public function parseCsv(string $path): array
    {
        $handle = @fopen($path, 'r');

        if ($handle === false) {
            throw new RuntimeException('Die CSV-Datei lässt sich nicht lesen.');
        }

        $firstLine = (string) fgets($handle);
        $delimiter = substr_count($firstLine, ';') >= substr_count($firstLine, ',') ? ';' : ',';
        $header = array_map('trim', str_getcsv(preg_replace('/^\xEF\xBB\xBF/', '', trim($firstLine)), $delimiter, '"', ''));

        if (! in_array('id', $header, true) || ! in_array('email', $header, true)) {
            fclose($handle);

            throw new RuntimeException('Die CSV braucht mindestens die Spalten id und email.');
        }

        $accounts = [];

        while (($row = fgetcsv($handle, null, $delimiter, '"', '')) !== false) {
            if (count($row) !== count($header)) {
                continue;
            }

            $account = Arr::undot(array_combine($header, array_map(fn ($value) => $value === '' ? null : $value, $row)));

            if (ctype_digit((string) $account['id'])) {
                $accounts[] = $account;
            }
        }

        fclose($handle);

        return $accounts;
    }

    /**
     * Der Plattform-Kunde zu einem Account – per Account-ID, sonst per E-Mail.
     * Gibt es mehrere mit der Account-ID (Doppel aus dem Login mit einer
     * User-E-Mail), zaehlt der mit der Account-E-Mail, dann ein nicht
     * geloeschter, dann der aelteste.
     *
     * @param  array<string, mixed>  $account
     */
    public function findCustomer(array $account): ?Customer
    {
        $email = $this->email($account);

        $customer = Customer::withTrashed()
            ->where('pds_account_id', (int) $account['id'])
            ->when($email !== null, fn ($query) => $query->orderByRaw('email = ? desc', [$email]))
            ->orderByRaw('deleted_at is null desc')
            ->orderBy('id')
            ->first();

        return $customer ?? ($email === null ? null : Customer::withTrashed()->where('email', $email)->orderBy('id')->first());
    }

    /**
     * Doppelte Kunden eines Bueros: weitere Kunden mit seiner PDS Account-ID,
     * aber einer anderen E-Mail – entstanden beim Login eines Users mit seiner
     * User-E-Mail. Kunden mit Unteraccounts zaehlen nie dazu.
     *
     * @return Collection<int, Customer>
     */
    public function duplicatesOf(Customer $office, ?string $accountEmail = null): Collection
    {
        if (! $office->pds_account_id) {
            return new Collection;
        }

        return Customer::query()
            ->where('pds_account_id', $office->pds_account_id)
            ->whereKeyNot($office->id)
            ->whereNotIn('email', array_values(array_filter([$office->email, $accountEmail])))
            ->doesntHave('assignedCustomers')
            ->orderBy('id')
            ->get();
    }

    /**
     * Doppelte Kunden ueber alle Unteraccounts einer Agentur und die Agentur
     * selbst – fuer die Rueckfrage vor dem Import.
     *
     * @param  list<array<string, mixed>>  $children
     * @return list<array{customer: Customer, office: Customer}>
     */
    public function duplicatesForImport(Customer $agency, array $children): array
    {
        $accounts = collect($children)->keyBy(fn (array $child) => (int) $child['id']);
        $ids = $accounts->keys()->push((int) $agency->pds_account_id)->filter()->unique();

        // Nur Account-IDs mit mehr als einem Kunden kommen in Frage.
        $shared = Customer::query()->whereIn('pds_account_id', $ids)
            ->groupBy('pds_account_id')->havingRaw('count(*) > 1')->pluck('pds_account_id');

        $result = [];

        foreach ($shared as $accountId) {
            $account = $accounts->get((int) $accountId);
            $office = (int) $accountId === (int) $agency->pds_account_id ? $agency : ($account ? $this->findCustomer($account) : null);

            if (! $office) {
                continue;
            }

            foreach ($this->duplicatesOf($office, $account ? $this->email($account) : null) as $duplicate) {
                $result[] = ['customer' => $duplicate, 'office' => $office];
            }
        }

        return $result;
    }

    /**
     * Was ein Import mit dem Account machen wuerde, ohne zu schreiben.
     *
     * @param  array<string, mixed>  $account
     */
    public function plan(array $account, ?Customer $agency = null): string
    {
        return $this->import($account, $agency, dryRun: true)['status'];
    }

    /**
     * Legt den Kunden an bzw. ergaenzt den gefundenen.
     *
     * @param  array<string, mixed>  $account
     * @return array{status: string, customer: ?Customer}
     */
    public function import(array $account, ?Customer $agency = null, bool $dryRun = false): array
    {
        $customer = $this->findCustomer($account);

        if ($customer) {
            $changes = [];
            $previousAgencyId = null;

            if ($customer->pds_account_id === null) {
                $changes['pds_account_id'] = (int) $account['id'];
            }

            // Account-Daten aus pds-admin aktuell halten (z. B. eine geaenderte
            // Account-E-Mail).
            foreach ($this->accountFields($account) as $field => $value) {
                if ($value !== null && (string) $customer->{$field} !== (string) $value) {
                    $changes[$field] = $value;
                }
            }

            // Die E-Mail des Kunden folgt der Account-E-Mail – nur, wenn kein
            // anderer Kunde sie hat (der Login per E-Mail bliebe sonst mehrdeutig).
            $accountEmail = $this->email($account);

            if ($accountEmail !== null && strcasecmp($accountEmail, (string) $customer->email) !== 0
                && ! Customer::withTrashed()->where('email', $accountEmail)->whereKeyNot($customer->id)->exists()) {
                $changes['email'] = $accountEmail;
            }

            if ($agency && $customer->id !== $agency->id && (int) $customer->assign_to !== $agency->id) {
                $previousAgencyId = $customer->assign_to;
                $changes['assign_to'] = $agency->id;
            }

            $grantsAccess = $agency && $customer->id !== $agency->id
                && ! $agency->accessibleAccounts()->withTrashed()->whereKey($customer->id)->exists();

            if ($changes === [] && ! $grantsAccess) {
                return ['status' => self::STATUS_UNCHANGED, 'customer' => $customer];
            }

            if (! $dryRun) {
                DB::transaction(function () use ($customer, $changes, $agency, $previousAgencyId) {
                    $customer->forceFill($changes)->save();
                    $agency?->accessibleAccounts()->syncWithoutDetaching([$customer->id]);

                    if ($previousAgencyId !== null) {
                        Customer::withTrashed()->find($previousAgencyId)?->accessibleAccounts()->detach($customer->id);
                    }
                });
            }

            return ['status' => match (true) {
                $previousAgencyId !== null => self::STATUS_REASSIGNED,
                $customer->trashed() => self::STATUS_TRASHED,
                default => self::STATUS_UPDATED,
            }, 'customer' => $customer];
        }

        $email = $this->email($account);

        if ($email === null) {
            return ['status' => self::STATUS_INVALID, 'customer' => null];
        }

        if ($dryRun) {
            return ['status' => self::STATUS_CREATED, 'customer' => null];
        }

        $country = self::COUNTRY_CODES[(int) ($account['country_id'] ?? 0)] ?? null;
        $contact = Customer::resolveContactName($account);
        $company = Customer::resolveCompanyName($account);

        // create() statt saveQuietly(): der created-Hook legt Gruppen und den
        // Inhaber als Mitarbeiter an. Der Login per SSO findet den Kunden
        // spaeter ueber die E-Mail. Alles in einer Transaktion, damit ein
        // Abbruch keinen halb angelegten Kunden hinterlaesst.
        $customer = DB::transaction(fn () => tap(Customer::create([
            'name' => $contact ?? $company ?? $email,
            'email' => $email,
            'password' => Hash::make(Str::random(40)),
            'phone' => $account['phone'] ?? null,
            'customer_type' => 'business',
            'company_name' => $company,
            'company_additional' => $contact,
            'company_street' => Customer::parseStreet($account['address_line_1'] ?? null),
            'company_house_number' => Customer::parseHouseNumber($account['address_line_1'] ?? null),
            'company_postal_code' => $account['zip_code'] ?? null,
            'company_city' => $account['city'] ?? null,
            'company_country' => $country,
            'pds_account_id' => (int) $account['id'],
            'pds_account_name' => $account['name'] ?? null,
            'pds_account_first_name' => $account['first_name'] ?? null,
            'pds_account_last_name' => $account['last_name'] ?? null,
            'pds_account_email' => $account['email'] ?? null,
            'pds_account_phone' => $account['phone'] ?? null,
            'pds_account_address_line_1' => $account['address_line_1'] ?? null,
            'pds_account_zip_code' => $account['zip_code'] ?? null,
            'pds_account_city' => $account['city'] ?? null,
            'pds_account_state' => $account['state'] ?? null,
            'pds_account_country' => $country,
            'assign_to' => $agency?->id,
            'email_verified_at' => now(),
        ]), fn (Customer $customer) => $agency?->accessibleAccounts()->syncWithoutDetaching([$customer->id])));

        return ['status' => self::STATUS_CREATED, 'customer' => $customer];
    }

    /**
     * Alle User eines Accounts – auch geloeschte (alle Seiten).
     *
     * @return list<array<string, mixed>>
     */
    public function fetchUsers(int $accountId): array
    {
        $users = [];
        $page = 1;

        do {
            $response = $this->client()->get("admin/accounts/{$accountId}/users", [
                'per_page' => self::PER_PAGE,
                'page' => $page,
                'status' => 'all',
            ]);

            $this->ensureSuccessful($response);

            array_push($users, ...($response->json('data') ?? []));
            $lastPage = (int) $response->json('meta.last_page', 1);
        } while ($page++ < $lastPage);

        return $users;
    }

    /**
     * Gleicht die User des PDS-Accounts eines Kunden mit seinen Mitarbeitern ab:
     * fehlende anlegen, vorhandene aktualisieren, in pds-admin geloeschte
     * deaktivieren. Ein User wird per pds-User-ID (legacy_usersweb_id) erkannt,
     * sonst per E-Mail unter den Mitarbeitern des Kunden (etwa der Inhaber).
     *
     * Uebersprungen wird ein User, dessen E-Mail schon ein anderer Kunde oder
     * ein aktiver Mitarbeiter eines anderen Kunden hat – der Login per E-Mail
     * waere sonst nicht mehr eindeutig.
     *
     * @return array<string, int> Status => Anzahl
     */
    public function syncUsers(Customer $customer, ?array $users = null): array
    {
        // Ohne Schnittstelle (CSV-Import) gibt es keine User abzugleichen.
        if (! $customer->pds_account_id || ! $this->isConfigured()) {
            return [];
        }

        try {
            $users ??= $this->fetchUsers((int) $customer->pds_account_id);
        } catch (RuntimeException) {
            return [self::USER_ERROR => 1];
        }

        $result = [];

        foreach ($users as $user) {
            if ($status = $this->syncUser($customer, $user)) {
                $result[$status] = ($result[$status] ?? 0) + 1;
            }
        }

        // Feste Reihenfolge wie in STATUS_LABELS.
        return array_filter(array_replace(array_fill_keys([
            self::USER_CREATED, self::USER_UPDATED, self::USER_DEACTIVATED, self::USER_UNCHANGED, self::USER_CONFLICT,
        ], 0), $result));
    }

    /**
     * Doppelte Kunden zu den Usern eines Kunden: beim ersten Login eines Users
     * mit seiner User-E-Mail entstand ein eigener Kunde zum selben PDS-Account
     * (gleiche pds_account_id). Er verhindert, dass der User als Mitarbeiter
     * abgeglichen wird. Kunden mit Unteraccounts zaehlen nie dazu.
     *
     * @param  list<array<string, mixed>>  $users
     * @return Collection<int, Customer>
     */
    public function duplicateAccounts(Customer $customer, array $users): Collection
    {
        $emails = collect($users)->map(fn (array $user) => $this->email($user))->filter()
            ->reject(fn (string $email) => strcasecmp($email, (string) $customer->email) === 0)
            ->unique()->values();

        if ($emails->isEmpty() || ! $customer->pds_account_id) {
            return new Collection;
        }

        return Customer::query()
            ->whereKeyNot($customer->id)
            ->where('pds_account_id', $customer->pds_account_id)
            ->whereIn('email', $emails)
            ->doesntHave('assignedCustomers')
            ->orderBy('id')
            ->get();
    }

    /**
     * Doppelte Kunden in den Papierkorb (Soft Delete), ihre Mitarbeiter werden
     * deaktiviert. Die SSO-Verknuepfung wird geloest, damit der naechste Login des Users ihn nicht wiederherstellt,
     * sondern ueber den Mitarbeiter im richtigen Kunden landet.
     *
     * @param  Collection<int, Customer>  $duplicates
     */
    public function deleteDuplicateAccounts(Collection $duplicates): int
    {
        foreach ($duplicates as $duplicate) {
            DB::transaction(function () use ($duplicate) {
                $duplicate->forceFill(['provider' => null, 'provider_id' => null, 'provider_token' => null, 'provider_refresh_token' => null])->save();
                // Sein Inhaber-Eintrag traegt dieselbe E-Mail – aktiv bliebe der
                // Login per Mitarbeiter mehrdeutig.
                Employee::where('customer_id', $duplicate->id)->update(['is_active' => false]);
                $duplicate->delete();
            });
        }

        return $duplicates->count();
    }

    /**
     * @param  array<string, mixed>  $user
     */
    protected function syncUser(Customer $customer, array $user): ?string
    {
        $email = $this->email($user);
        $deleted = ! empty($user['deleted_at']);

        $employee = Employee::where('legacy_usersweb_id', (int) $user['id'])->first();

        if ($employee && $employee->customer_id !== $customer->id) {
            return self::USER_CONFLICT;
        }

        $employee ??= $email === null ? null : Employee::where('customer_id', $customer->id)
            ->whereNull('legacy_usersweb_id')
            ->where('email', $email)
            ->orderBy('id')
            ->first();

        // Geloeschte User, die es hier nie gab, nicht anlegen; ohne E-Mail kein Login.
        if (! $employee && ($deleted || $email === null)) {
            return null;
        }

        if ($email !== null && $this->emailTakenElsewhere($email, $customer, $employee)) {
            return self::USER_CONFLICT;
        }

        $forename = trim((string) ($user['forename'] ?? ''));
        $surname = trim((string) ($user['surname'] ?? ''));
        $fallback = trim((string) ($user['realname'] ?? '')) ?: trim((string) ($user['name'] ?? '')) ?: ($email ?? (string) $user['username']);

        $attributes = array_filter([
            'first_name' => $forename !== '' || $surname !== '' ? $forename : $fallback,
            'last_name' => $surname,
            'email' => $email,
            'phone' => $user['phone'] ?? null,
            'mobile' => $user['mobile'] ?? null,
        ], fn ($value) => $value !== null) + [
            'is_active' => ! $deleted,
            'active_until' => ! empty($user['access_expires_at']) ? substr((string) $user['access_expires_at'], 0, 10) : null,
            'legacy_usersweb_id' => (int) $user['id'],
            'legacy_client_account_id' => (int) ($user['account_id'] ?? $customer->pds_account_id),
            'legacy_usersweb_username' => $user['username'] ?? null,
        ];

        if (! $employee) {
            DB::transaction(function () use ($customer, $attributes) {
                $employee = Employee::create(['customer_id' => $customer->id, ...$attributes]);
                $group = EmployeeGroup::where('customer_id', $customer->id)->where('is_system', false)->where('name', 'Mitarbeiter')->first();

                if ($group) {
                    $employee->groups()->attach($group->id);
                }
            });

            return self::USER_CREATED;
        }

        $wasActive = (bool) $employee->is_active;
        $employee->fill($attributes);

        if (! $employee->isDirty()) {
            return self::USER_UNCHANGED;
        }

        $employee->save();

        return $wasActive && $deleted ? self::USER_DEACTIVATED : self::USER_UPDATED;
    }

    /**
     * Hat ein anderer Kunde oder ein aktiver Mitarbeiter eines anderen Kunden
     * diese E-Mail? Der Kunde selbst (Inhaber) zaehlt nicht.
     */
    protected function emailTakenElsewhere(string $email, Customer $customer, ?Employee $employee): bool
    {
        return Customer::where('email', $email)->whereKeyNot($customer->id)->exists()
            || Employee::where('email', $email)
                ->where('customer_id', '!=', $customer->id)
                ->where('is_active', true)
                ->when($employee, fn ($query) => $query->whereKeyNot($employee->id))
                ->exists();
    }

    /**
     * Offene Feature-Vormerkungen eines Bueros loeschen, deren Feature es von
     * seiner Zentrale erbt („An Unteraccounts vererben“) – sonst wuerde der
     * naechste Login sie als eigene Einstellung setzen und die Vererbung
     * aushebeln. Bereits eingeloeste Vormerkungen bleiben als Verlauf stehen.
     */
    public function deleteInheritedPreauthorizations(Customer $office, Customer $agency): int
    {
        if (! $office->pds_account_id || (int) $office->assign_to !== $agency->id) {
            return 0;
        }

        $features = app(CustomerFeatureService::class);
        $deleted = 0;

        foreach (CustomerFeaturePreauthorization::query()->pending()->where('pds_account_id', $office->pds_account_id)->get() as $preauthorization) {
            if ($features->inheritsFromAgency($agency->id, $preauthorization->feature_key)) {
                $preauthorization->delete();
                $deleted++;
            }
        }

        if ($deleted > 0) {
            Log::info('PDS-Abgleich: Feature-Vormerkungen geloescht, Feature wird von der Zentrale geerbt', [
                'customer_id' => $office->id,
                'agency_id' => $agency->id,
                'pds_account_id' => $office->pds_account_id,
                'deleted' => $deleted,
            ]);
        }

        return $deleted;
    }

    /**
     * Die pds_account_*-Felder eines Kunden aus einem pds-admin-Account.
     *
     * @param  array<string, mixed>  $account
     * @return array<string, mixed>
     */
    protected function accountFields(array $account): array
    {
        return [
            'pds_account_name' => $account['name'] ?? null,
            'pds_account_first_name' => $account['first_name'] ?? null,
            'pds_account_last_name' => $account['last_name'] ?? null,
            'pds_account_email' => $this->email($account),
            'pds_account_phone' => $account['phone'] ?? null,
            'pds_account_address_line_1' => $account['address_line_1'] ?? null,
            'pds_account_zip_code' => $account['zip_code'] ?? null,
            'pds_account_city' => $account['city'] ?? null,
            'pds_account_state' => $account['state'] ?? null,
            'pds_account_country' => self::COUNTRY_CODES[(int) ($account['country_id'] ?? 0)] ?? null,
        ];
    }

    /**
     * Ist der Account in pds-admin gekuendigt bzw. deaktiviert?
     *
     * @param  array<string, mixed>  $account
     */
    public function isInactive(array $account): bool
    {
        return filter_var(data_get($account, 'status.deleted'), FILTER_VALIDATE_BOOL)
            || (data_get($account, 'status.active') !== null && ! filter_var(data_get($account, 'status.active'), FILTER_VALIDATE_BOOL));
    }

    /**
     * Loest die Zuordnung eines in pds-admin gekuendigten bzw. deaktivierten
     * Unteraccounts zu seiner Agentur (assign_to und Account-Zugriff). Nur fuer
     * den Kunden mit genau dieser Account-ID – nie per E-Mail, damit ein neu
     * angelegter Account mit derselben Adresse nicht mitgerissen wird.
     *
     * @param  array<string, mixed>  $account
     */
    public function detach(array $account, Customer $agency, bool $dryRun = false): ?Customer
    {
        $customer = Customer::withTrashed()
            ->where('pds_account_id', (int) $account['id'])
            ->where('assign_to', $agency->id)
            ->first();

        if ($customer && ! $dryRun) {
            $this->detachCustomer($customer, $agency);
        }

        return $customer;
    }

    /**
     * Zuordnungen loesen, die pds-admin nicht mehr hergibt: Bueros, die dort
     * gekuendigt bzw. deaktiviert sind, und Bueros, die dort nicht mehr unter
     * dieser Zentrale haengen (von ihr geloest oder umgehaengt). Ein Buero,
     * das nur in der Liste fehlt, wird einzeln nachgefragt und nur geloest,
     * wenn pds-admin einen anderen bzw. keinen uebergeordneten Account meldet –
     * eine unvollstaendige Antwort loest also nichts.
     *
     * @param  list<array<string, mixed>>|null  $all  alle Unteraccounts (auch inaktive); null = abrufen
     * @return array{inactive: list<Customer>, moved: list<Customer>}
     */
    public function detachObsolete(Customer $agency, ?array $all = null, bool $dryRun = false): array
    {
        $all ??= $this->fetchChildren((int) $agency->pds_account_id, onlyActive: false);
        $activeIds = collect($all)->reject(fn (array $child) => $this->isInactive($child))->map(fn (array $child) => (int) $child['id'])->all();
        $result = ['inactive' => [], 'moved' => []];

        foreach ($all as $child) {
            if ($this->isInactive($child) && ! in_array((int) $child['id'], $activeIds, true)
                && ($customer = $this->detach($child, $agency, $dryRun))) {
                $result['inactive'][] = $customer;
            }
        }

        $listed = collect($all)->map(fn (array $child) => (int) $child['id'])->all();
        $candidates = Customer::query()
            ->where('assign_to', $agency->id)
            ->whereNotNull('pds_account_id')
            ->whereNotIn('pds_account_id', [...$listed, (int) $agency->pds_account_id])
            ->orderBy('id')
            ->get();

        foreach ($candidates as $customer) {
            try {
                $account = $this->fetchAccount((int) $customer->pds_account_id);
            } catch (RuntimeException) {
                continue;
            }

            // Unbekannt (404) oder laut pds-admin doch noch unter dieser Zentrale: nichts tun.
            if ($account === null || (int) data_get($account, 'parent.id') === (int) $agency->pds_account_id) {
                continue;
            }

            if (! $dryRun) {
                $this->detachCustomer($customer, $agency);
            }

            $result['moved'][] = $customer;
        }

        return $result;
    }

    protected function detachCustomer(Customer $customer, Customer $agency): void
    {
        DB::transaction(function () use ($customer, $agency) {
            $customer->forceFill(['assign_to' => null])->save();
            $agency->accessibleAccounts()->detach($customer->id);
        });

        Log::info('PDS-Abgleich: Zuordnung zur Zentrale geloest', ['customer_id' => $customer->id, 'agency_id' => $agency->id]);
    }

    /**
     * @param  array<string, mixed>  $account
     */
    protected function email(array $account): ?string
    {
        $email = strtolower(trim((string) ($account['email'] ?? '')));

        return filter_var($email, FILTER_VALIDATE_EMAIL) ? $email : null;
    }

    protected function client(): PendingRequest
    {
        if (! $this->isConfigured()) {
            throw new RuntimeException('PDS-Import ist nicht eingerichtet: PASSOLUTION_INTERNAL_TOKEN und PASSOLUTION_INTERNAL_ADMIN_SECRET setzen.');
        }

        return Http::baseUrl(rtrim((string) config('services.passolution.internal_api_url'), '/').'/__internal')
            ->withToken($this->token())
            ->withHeaders([
                'Accept' => 'application/json',
                'X-PDS-Service' => 'admin',
                'X-PDS-Secret' => $this->secret(),
            ])
            ->timeout(60);
    }

    protected function ensureSuccessful(\Illuminate\Http\Client\Response $response): void
    {
        if ($response->failed()) {
            throw new RuntimeException("pds-api antwortet mit HTTP {$response->status()}.");
        }
    }

    protected function token(): string
    {
        return (string) (config('services.passolution.internal_token') ?: config('services.passolution.api_key'));
    }

    protected function secret(): string
    {
        return (string) config('services.passolution.internal_admin_secret');
    }
}
