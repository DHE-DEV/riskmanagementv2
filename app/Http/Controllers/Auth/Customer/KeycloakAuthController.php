<?php

namespace App\Http\Controllers\Auth\Customer;

use App\Http\Controllers\Auth\Customer\Concerns\ResolvesSsoLogout;
use App\Http\Controllers\Controller;
use App\Models\Customer;
use App\Models\Employee;
use App\Services\CustomerFeaturePreauthorizationService;
use App\Services\PassolutionApiService;
use App\Services\TravelAlertOrderService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Laravel\Socialite\Facades\Socialite;

/**
 * Wickelt den SSO-Login der Kunden ab.
 *
 * Der konkrete Socialite-Treiber ist ueber config('services.sso.driver')
 * (ENV: SSO_DRIVER) umschaltbar:
 *   - 'keycloak'        : Passolution Keycloak (OIDC)               [Standard]
 *   - 'laravelpassport' : Passolution Laravel Passport (OAuth2)
 *
 * Damit laesst sich Keycloak per .env deaktivieren und der Laravel-Passport-
 * Login aktivieren, ohne Code-Aenderungen. Die Routen-Namen (auth.keycloak.*)
 * bleiben aus Kompatibilitaetsgruenden erhalten.
 */
class KeycloakAuthController extends Controller
{
    use ResolvesSsoLogout;

    /**
     * Aktiver SSO-Treiber laut Konfiguration.
     */
    protected function ssoDriver(): string
    {
        return config('services.sso.driver', 'keycloak');
    }

    /**
     * End any existing session, then redirect to the actual login.
     */
    public function redirect(Request $request): RedirectResponse
    {
        // Frueher wurde hier ZUERST ein Keycloak-Logout ausgeloest, um einen frischen
        // Login zu erzwingen. Ohne id_token_hint (z. B. direkt nach dem Abmelden)
        // zeigt Keycloak dabei aber eine "Wollen Sie sich abmelden?"-Bestaetigungsseite.
        // Stattdessen erzwingen wir den frischen Login direkt ueber prompt=login
        // (siehe startLogin) – ohne Logout-Umweg und ohne Bestaetigungsseite.
        return $this->startLogin($request);
    }

    /**
     * Actually start the SSO login (called after session was cleared).
     */
    public function startLogin(Request $request): RedirectResponse
    {
        // Rücksprungziel (falls lokal) als intended-URL merken, damit der Callback
        // nach erfolgreichem Login wieder dorthin zurückführt.
        if ($request->filled('redirect') && str_starts_with($request->query('redirect'), url('/'))) {
            redirect()->setIntendedUrl($request->query('redirect'));
        }

        // Wurde der Login aus dem eingebetteten iframe-Modal gestartet, merken wir
        // das in der Session. Der Callback leitet dann statt aufs Dashboard auf eine
        // Mini-Seite, die das Parent-Fenster per postMessage benachrichtigt.
        if ($request->query('from') === 'iframe') {
            $request->session()->put('sso_iframe_login', true);
        }

        // Stiller Login (silent=1): NICHT prompt=login erzwingen, damit eine bereits
        // bestehende SSO-Session genutzt wird und der Nutzer ohne Login-Formular
        // zurueckkommt. Wird vom Plattform-Status-Sync (user-state=logged-in) gesetzt.
        $silent = $request->boolean('silent');

        $driver = $this->ssoDriver();

        if ($driver === 'keycloak') {
            // prompt=login erzwingt eine frische Authentifizierung (Login-Formular),
            // auch wenn noch eine Keycloak-SSO-Session besteht. Beim stillen Login
            // bewusst weglassen, damit die bestehende Session greift.
            $keycloak = Socialite::driver('keycloak')
                ->setScopes(['openid', 'profile', 'email'])
                ->enablePKCE();

            if (! $silent) {
                $keycloak->with(['prompt' => 'login']);
            }

            return $keycloak->redirect();
        }

        // Laravel Passport (Passolution) – Standard-OAuth2 Authorization-Code-Flow.
        // Optional prompt=login, um eine frische Anmeldung zu erzwingen (damit ein
        // Logout nicht durch eine bestehende Provider-Session sofort wieder
        // ueberschrieben wird) – wirkt nur, wenn der Auth-Server den Parameter kennt.
        // Beim stillen Login (silent) weglassen.
        $passport = Socialite::driver($driver);

        if (config('services.sso.prompt_login') && ! $silent) {
            $passport->with(['prompt' => 'login']);
        }

        return $passport->redirect();
    }

    /**
     * Handle callback from the SSO provider.
     */
    public function callback(): RedirectResponse
    {
        $driver = $this->ssoDriver();

        try {
            $socialite = Socialite::driver($driver);

            // Keycloak-Flow nutzt PKCE; der Laravel-Passport-Treiber nicht.
            if ($driver === 'keycloak') {
                $socialite = $socialite->enablePKCE();
            }

            $ssoUser = $socialite->user();
        } catch (\Throwable $e) {
            Log::error('SSO login failed', ['driver' => $driver, 'error' => $e->getMessage()]);

            return redirect()->route('customer.login')
                ->with('error', 'Anmeldung fehlgeschlagen: '.$e->getMessage());
        }

        // Provisioning + Anmeldung kapseln: schlaegt hier etwas fehl (z. B. ein
        // Schema-Drift nach einem Daten-Import), soll das eine saubere Fehlermeldung
        // ergeben statt eines nackten 500.
        try {
            return $this->finishSsoLogin($ssoUser, $driver);
        } catch (\Throwable $e) {
            Log::error('SSO provisioning failed', ['driver' => $driver, 'error' => $e->getMessage()]);

            return redirect()->route('customer.login')
                ->with('error', 'Anmeldung fehlgeschlagen. Bitte versuchen Sie es spaeter erneut.');
        }
    }

    /**
     * Legt den Kunden aus dem SSO-Response an bzw. aktualisiert ihn und meldet
     * ihn an. Aus callback() ausgelagert, damit dieser Teil vollstaendig in
     * try/catch gekapselt werden kann (kein nackter 500 bei Schema-Drift o. Ae.).
     */
    private function finishSsoLogin($ssoUser, string $driver): RedirectResponse
    {
        $email = $ssoUser->getEmail();

        // Roh-Payload des SSO-userinfo-Response. Laravel Passport liefert hier auch
        // account_id/username/name, die Socialite NICHT auf das typisierte User-Objekt
        // mappt (nur id/nickname/name/email/avatar). Keycloak liefert diese Keys nicht,
        // daher durchweg null-safe ausgelesen.
        $raw = method_exists($ssoUser, 'getRaw') ? (array) $ssoUser->getRaw() : (array) ($ssoUser->user ?? []);
        $ssoName = isset($raw['name']) && trim((string) $raw['name']) !== '' ? trim((string) $raw['name']) : null;
        $ssoUsername = $raw['username'] ?? null;
        // Top-level account_id; faellt auf das verschachtelte account.id zurueck
        // (selbe Account-ID, neuer userinfo-Response mit account-Objekt).
        $ssoAccountId = $raw['account_id'] ?? data_get($raw, 'account.id');

        $customer = null;
        $employee = null;
        // Bei der Neuanlage werden die Stammdaten bereits frisch geholt – der
        // Abgleich weiter unten wuerde denselben Request nur wiederholen.
        $justProvisioned = false;

        // Mitarbeiter zu diesem pds-User aus dem User-Abgleich (pds-admin) –
        // unabhaengig von der E-Mail, die beim Mitarbeiter abweichen kann.
        $pdsUserEmployee = $this->employeeForPdsUser($driver, (string) $ssoUser->getId(), $email);

        // 1. Try to find customer by SSO provider_id.
        //    withTrashed(): ein in /admin geloeschter Kunde soll beim erneuten
        //    Login wiederhergestellt werden, nicht als Duplikat neu entstehen.
        $customer = Customer::withTrashed()
            ->where('provider', $driver)
            ->where('provider_id', $ssoUser->getId())
            ->first();

        // Ist der pds-User inzwischen Mitarbeiter eines anderen Kunden (z. B. nach
        // dem Zusammenfuehren), bleibt der geloeschte Kunde geloescht – egal, ob er
        // ueber die Doppel-Erkennung oder von Hand geloescht wurde.
        if ($customer?->trashed() && $pdsUserEmployee !== null && $pdsUserEmployee->customer_id !== $customer->id) {
            $customer = null;
        }

        // 2. If not found by provider_id, try by email as customer
        if (! $customer && $email) {
            $existing = Customer::withTrashed()->where('email', $email)->first();

            // Als Doppel geloeschter Kunde (User-Abgleich aus pds-admin): nicht
            // wiederherstellen, der User meldet sich als Mitarbeiter an – auch wenn
            // der Mitarbeiter eine andere E-Mail hat als der Login (Username).
            if ($existing?->trashed() && (
                Employee::where('email', $email)->where('is_active', true)->where('customer_id', '!=', $existing->id)->exists()
                || ($pdsUserEmployee !== null && $pdsUserEmployee->customer_id !== $existing->id)
            )) {
                $existing = null;
            }

            if ($existing) {
                $existing->update([
                    'provider' => $driver,
                    'provider_id' => $ssoUser->getId(),
                    'provider_token' => $ssoUser->token,
                    'provider_refresh_token' => $ssoUser->refreshToken ?? null,
                    'avatar' => $ssoUser->getAvatar() ?? $existing->avatar,
                    'email_verified_at' => $existing->email_verified_at ?? now(),
                ]);
                $customer = $existing;
            }
        }

        // 3. If not a customer, try to find as employee.
        //
        //    Matching-Strategie (deterministisch, kollisionsarm):
        //      a) Zuerst per (provider, provider_id) – das ist die unveraenderliche
        //         SSO-Identitaet und kann NICHT mit fremden Personen kollidieren.
        //      b) Fallback per E-Mail nur wenn:
        //         - GENAU EIN aktiver Employee mit dieser Mail existiert,
        //         - und dieser Employee noch KEINE provider_id gesetzt hat.
        //         Wird der Fallback akzeptiert, verankern wir provider/provider_id
        //         am Employee, sodass er kuenftig nur noch ueber Schritt (a) matcht.
        //      c) Sonst: Nicht matchen (fall-safe). Beim Erstlogin landet der
        //         Nutzer dann in Schritt 4 (Neuanlage als Kunde) – Kollisionen
        //         werden geloggt, damit Admins nachziehen koennen.
        if (! $customer && $email) {
            $providerIdColumnExists = Schema::hasColumn('employees', 'provider_id');

            if ($providerIdColumnExists) {
                $employee = Employee::where('provider', $driver)
                    ->where('provider_id', $ssoUser->getId())
                    ->where('is_active', true)
                    ->first();
            }

            // a2) Mitarbeiter aus dem User-Abgleich ueber die pds-User-ID bzw. den
            //     Username – dessen E-Mail kann von der Login-E-Mail abweichen.
            if (! $employee && $pdsUserEmployee !== null) {
                $employee = $pdsUserEmployee;

                if ($providerIdColumnExists && blank($employee->provider_id)) {
                    $employee->forceFill([
                        'provider' => $driver,
                        'provider_id' => $ssoUser->getId(),
                    ])->save();
                }
            }

            if (! $employee) {
                $emailMatches = Employee::where('email', $email)
                    ->where('is_active', true)
                    ->get();

                if ($emailMatches->count() === 1) {
                    $candidate = $emailMatches->first();
                    $existingProviderId = $providerIdColumnExists ? $candidate->provider_id : null;

                    if ($existingProviderId === null || $existingProviderId === '') {
                        $employee = $candidate;

                        // Provider/Provider-ID am Employee festnageln, damit kuenftige
                        // Logins deterministisch ueber Schritt (a) laufen.
                        if ($providerIdColumnExists) {
                            $employee->forceFill([
                                'provider' => $driver,
                                'provider_id' => $ssoUser->getId(),
                            ])->save();
                        }
                    } else {
                        Log::warning('SSO login: Employee-E-Mail-Match uebersprungen, provider_id gehoert bereits einem anderen SSO-User', [
                            'driver' => $driver,
                            'sso_provider_id' => $ssoUser->getId(),
                            'employee_id' => $candidate->id,
                            'existing_provider_id' => $existingProviderId,
                            'email' => $email,
                        ]);
                    }
                } elseif ($emailMatches->count() > 1) {
                    Log::warning('SSO login: mehrere aktive Employees mit derselben E-Mail – E-Mail-Fallback deaktiviert, Admin-Review noetig', [
                        'driver' => $driver,
                        'sso_provider_id' => $ssoUser->getId(),
                        'email' => $email,
                        'employee_ids' => $emailMatches->pluck('id')->all(),
                    ]);
                }
            }

            if ($employee && $employee->isCurrentlyActive() && $employee->customer) {
                $customer = $employee->customer;
            }
        }

        // 3b. Gefundenen, aber in /admin geloeschten Kunden wiederherstellen –
        //     der Login reaktiviert den Datensatz statt einen neuen anzulegen.
        //     Travel Alert wird dabei bewusst deaktiviert: der Zugang soll nach
        //     einer Loeschung nicht von selbst wieder aufleben, sondern erst
        //     nach einer neuen Bestellung/Freischaltung.
        if ($customer && method_exists($customer, 'trashed') && $customer->trashed()) {
            $customer->restore();

            app(TravelAlertOrderService::class)->disableFeature($customer);

            Log::info('SSO login: geloeschter Kunde wiederhergestellt, Travel Alert deaktiviert', [
                'driver' => $driver,
                'customer_id' => $customer->id,
                'email' => $email,
            ]);
        }

        // 4. Kein Kunde/Mitarbeiter gefunden -> automatisch als Kunde anlegen
        //    (Just-in-Time-Provisioning). Stammdaten werden – falls vorhanden –
        //    per Service-Key aus der Passolution-API (account/info per E-Mail) gezogen.
        if (! $customer && $email) {
            $account = app(PassolutionApiService::class)->fetchAccountByEmail($email);

            $contactOrCompany = is_array($account)
                ? (Customer::resolveContactName($account) ?? Customer::resolveCompanyName($account))
                : null;

            $customer = Customer::create([
                'name' => $contactOrCompany ?? $email,
                'email' => $email,
                'provider' => $driver,
                'provider_id' => $ssoUser->getId(),
                'provider_token' => $ssoUser->token,
                'provider_refresh_token' => $ssoUser->refreshToken ?? null,
                'avatar' => $ssoUser->getAvatar(),
                'email_verified_at' => now(),
                // Stammdaten aus der Passolution-API (nur wenn gefunden).
                // address_line_1 enthaelt Strasse + Hausnummer und wird aufgeteilt,
                // damit die company_*-Spalten wie im Admin-Formular belegt sind.
                'company_name' => is_array($account) ? Customer::resolveCompanyName($account) : null,
                // Kontaktperson (Vor-/Nachname) als Zusatz.
                'company_additional' => is_array($account) ? Customer::resolveContactName($account) : null,
                'company_street' => Customer::parseStreet($account['address_line_1'] ?? null),
                'company_house_number' => Customer::parseHouseNumber($account['address_line_1'] ?? null),
                'company_postal_code' => $account['zip_code'] ?? null,
                'company_city' => $account['city'] ?? null,
                'company_country' => $account['country_code'] ?? null,
            ]);

            $justProvisioned = true;

            Log::info('SSO login: neuer Kunde automatisch angelegt', [
                'driver' => $driver,
                'email' => $email,
                'stammdaten' => $account !== null,
            ]);
        }

        // 4b. Ohne E-Mail kein Konto möglich -> ablehnen
        if (! $customer) {
            Log::warning('SSO login: no email in token, cannot provision', ['driver' => $driver, 'email' => $email]);

            return redirect()->route('customer.login')
                ->with('error', 'Anmeldung fehlgeschlagen: keine E-Mail-Adresse vom Login-Anbieter erhalten.');
        }

        // Update tokens on customer (only set provider_id if this is a direct customer login, not employee)
        $updateData = [
            'provider' => $driver,
            'provider_token' => $ssoUser->token,
            'provider_refresh_token' => $ssoUser->refreshToken ?? $customer->provider_refresh_token,
        ];

        if (! $employee) {
            $updateData['provider_id'] = $ssoUser->getId();
            $updateData['avatar'] = $ssoUser->getAvatar() ?? $customer->avatar;

            // Weitere Felder aus dem SSO-Response bei JEDEM Login synchronisieren,
            // damit Aenderungen auf der Plattform lokal durchschlagen. Nur setzen,
            // wenn der Anbieter den Wert geliefert hat (sonst bestehenden behalten).
            if ($ssoName !== null) {
                $updateData['name'] = $ssoName;
            }
            // E-Mail des Kunden = Account-E-Mail aus pds-admin (wie beim Abgleich
            // der Unteraccounts); der Anbieter liefert als Login-E-Mail nur den
            // Username des Users. Ohne Account-E-Mail bleibt es bei der Login-E-Mail.
            $accountEmail = filter_var(trim((string) data_get($raw, 'account.email')), FILTER_VALIDATE_EMAIL) ?: null;

            if ($accountEmail && ! Customer::where('email', $accountEmail)->whereKeyNot($customer->id)->exists()) {
                $updateData['email'] = strtolower($accountEmail);
            } elseif ($email) {
                $updateData['email'] = $email;
            }
            // Rohwerte des userinfo-Response zusaetzlich 1:1 in dedizierten Spalten
            // ablegen (username + pds_*). NUR schreiben, wenn die Spalte existiert –
            // sonst wuerde ein noch nicht deployter Migration-Stand den kompletten
            // Login brechen (update() auf unbekannte Spalte -> SQL-Fehler -> keine Auth).
            $ssoRawFields = [
                'username' => $ssoUsername,
                'pds_id' => $raw['id'] ?? $ssoUser->getId(),
                'pds_name' => $raw['name'] ?? null,
                'pds_username' => $ssoUsername,
                'pds_email' => $raw['email'] ?? null,
                'pds_account_id' => $ssoAccountId,
                // Verschachteltes account-Objekt flach ablegen.
                'pds_account_type' => data_get($raw, 'account.type'),
                'pds_account_name' => data_get($raw, 'account.name'),
                'pds_account_first_name' => data_get($raw, 'account.first_name'),
                'pds_account_last_name' => data_get($raw, 'account.last_name'),
                'pds_account_email' => data_get($raw, 'account.email'),
                'pds_account_phone' => data_get($raw, 'account.phone'),
                'pds_account_address_line_1' => data_get($raw, 'account.address_line_1'),
                'pds_account_zip_code' => data_get($raw, 'account.zip_code'),
                'pds_account_city' => data_get($raw, 'account.city'),
                'pds_account_state' => data_get($raw, 'account.state'),
                'pds_account_country' => data_get($raw, 'account.country'),
                'pds_account_subscription_type' => data_get($raw, 'account.subscription.type'),
            ];
            foreach ($ssoRawFields as $ssoColumn => $ssoValue) {
                if ($ssoValue !== null && Schema::hasColumn('customers', $ssoColumn)) {
                    $updateData[$ssoColumn] = $ssoValue;
                }
            }
        }

        // Der SSO-Anbieter hat die Identitaet (inkl. E-Mail) bereits verifiziert ->
        // keine erneute E-Mail-Bestaetigung auf der Plattform noetig.
        if (! $customer->email_verified_at) {
            $updateData['email_verified_at'] = now();
        }

        $customer->update($updateData);

        // Vorgemerkte Feature-Freischaltungen einloesen. Sie haengen an der
        // pds_account_id und koennen deshalb schon gesetzt sein, bevor sich der
        // Account jemals eingeloggt hat. Bereits im Admin gesetzte Werte bleiben
        // unangetastet; ein Fehlschlag darf die Anmeldung nicht blockieren.
        try {
            app(CustomerFeaturePreauthorizationService::class)
                ->applyForCustomer($customer, $ssoAccountId);
        } catch (\Throwable $e) {
            Log::warning('SSO login: Feature-Vormerkung konnte nicht angewendet werden', [
                'customer_id' => $customer->id,
                'pds_account_id' => $customer->pds_account_id,
                'message' => $e->getMessage(),
            ]);
        }

        // Stammdaten (inkl. Firmenadresse) bei JEDEM Login frisch gegen die
        // Passolution-API abgleichen – eine Adressaenderung auf der Plattform
        // schlaegt damit sofort im /admin-Datensatz durch. Ein Fehlschlag darf
        // die Anmeldung nicht blockieren.
        if (! $justProvisioned) {
            try {
                $customer->syncPdsAccountData(0);
            } catch (\Throwable $e) {
                Log::warning('SSO login: Stammdaten-Abgleich fehlgeschlagen', [
                    'customer_id' => $customer->id,
                    'message' => $e->getMessage(),
                ]);
            }
        }

        Auth::guard('customer')->login($customer, true);

        // Store SSO id_token (falls vorhanden, z. B. Keycloak OIDC) fuer sauberes
        // Logout/Re-Login plus die tatsaechliche Anmelde-E-Mail. (Customer im
        // customer-Guard kann die Firma sein – die echte Anmelde-Identität brauchen
        // z. B. iframe-SSO und Dashboard-Anzeige.) Die Session-Keys bleiben aus
        // Kompatibilitaetsgruenden mit 'keycloak_'-Praefix erhalten.
        session([
            'keycloak_id_token' => $ssoUser->accessTokenResponseBody['id_token'] ?? null,
            'keycloak_email' => $email,
        ]);

        // Store employee context in session
        if ($employee) {
            session([
                'logged_in_employee_id' => $employee->id,
                'logged_in_employee_name' => $employee->first_name.' '.$employee->last_name,
                'logged_in_employee_email' => $employee->email,
            ]);

            Log::info('Employee logged in via SSO', [
                'driver' => $driver,
                'employee_id' => $employee->id,
                'email' => $employee->email,
                'customer_id' => $customer->id,
            ]);
        }

        // Zusaetzlich: pruefen, ob es zur SSO-E-Mail lokale Alt-Datensaetze gibt
        // (Customer/Employee), damit im Frontend nachvollziehbar ist, welchen
        // lokalen Stand der SSO-Login "geerbt" hat. Rein informativ; die Auth-
        // Entscheidung ist zu diesem Zeitpunkt bereits gefallen.
        $this->storeLegacyLocalMatchesInSession($email);

        // iframe-Login: nicht aufs Dashboard im iframe leiten, sondern auf die
        // Done-Seite, die das Parent-Fenster benachrichtigt (Parent laedt dann neu).
        if (session()->pull('sso_iframe_login')) {
            return redirect()->route('auth.keycloak.iframe-done');
        }

        return redirect()->intended('/customer/dashboard')
            ->with('success', 'Erfolgreich angemeldet!');
    }

    /**
     * Aktiver Mitarbeiter, den der User-Abgleich aus pds-admin zu diesem SSO-User
     * angelegt hat: beim Laravel-Passport-Login ist die SSO-ID die pds-User-ID
     * (legacy_usersweb_id), sonst zaehlt der Username (= Login-E-Mail). Nur ein
     * eindeutiger Treffer, dessen SSO-Verknuepfung frei ist oder zu diesem User gehoert.
     */
    private function employeeForPdsUser(string $driver, string $ssoId, ?string $email): ?Employee
    {
        $matches = collect();

        if ($driver === 'laravelpassport' && ctype_digit($ssoId)) {
            $matches = Employee::where('legacy_usersweb_id', (int) $ssoId)->where('is_active', true)->get();
        }

        if ($matches->isEmpty() && $email) {
            $matches = Employee::where('legacy_usersweb_username', $email)->where('is_active', true)->get();
        }

        $employee = $matches->count() === 1 ? $matches->first() : null;

        if ($employee === null || ! $employee->isCurrentlyActive() || ! $employee->customer) {
            return null;
        }

        if (Schema::hasColumn('employees', 'provider_id') && filled($employee->provider_id)
            && ($employee->provider !== $driver || (string) $employee->provider_id !== $ssoId)) {
            return null;
        }

        return $employee;
    }

    /**
     * Legt fuer Debug/Anzeige alle lokalen Alt-Datensaetze (Customer + Employee)
     * mit der SSO-Anmelde-E-Mail in `gtm_old_*`-Session-Keys ab. Bei mehreren
     * Treffern pro Typ wird der erste (nach ID) genommen; die Gesamtzahl steht
     * in `gtm_old_matches_count_*`, damit Kollisionen erkennbar bleiben.
     * Bewusst NULL-Reset, damit alte Werte aus vorherigen Logins nicht kleben.
     */
    private function storeLegacyLocalMatchesInSession(?string $email): void
    {
        $keys = [
            'gtm_old_customer_id', 'gtm_old_customer_name', 'gtm_old_customer_email',
            'gtm_old_customer_provider', 'gtm_old_customer_created_at',
            'gtm_old_employee_id', 'gtm_old_employee_name', 'gtm_old_employee_email',
            'gtm_old_employee_customer_id', 'gtm_old_employee_created_at',
            'gtm_old_matches_count_customers', 'gtm_old_matches_count_employees',
        ];
        foreach ($keys as $key) {
            session()->forget($key);
        }

        if (! $email) {
            return;
        }

        try {
            $customers = Customer::withTrashed()
                ->where('email', $email)
                ->orderBy('id')
                ->get(['id', 'name', 'email', 'provider', 'created_at']);

            if ($customers->isNotEmpty()) {
                $first = $customers->first();
                session([
                    'gtm_old_customer_id' => $first->id,
                    'gtm_old_customer_name' => $first->name,
                    'gtm_old_customer_email' => $first->email,
                    'gtm_old_customer_provider' => $first->provider,
                    'gtm_old_customer_created_at' => optional($first->created_at)->toDateTimeString(),
                    'gtm_old_matches_count_customers' => $customers->count(),
                ]);
            }

            $employees = Employee::where('email', $email)
                ->orderBy('id')
                ->get(['id', 'first_name', 'last_name', 'email', 'customer_id', 'created_at']);

            if ($employees->isNotEmpty()) {
                $first = $employees->first();
                session([
                    'gtm_old_employee_id' => $first->id,
                    'gtm_old_employee_name' => trim($first->first_name.' '.$first->last_name),
                    'gtm_old_employee_email' => $first->email,
                    'gtm_old_employee_customer_id' => $first->customer_id,
                    'gtm_old_employee_created_at' => optional($first->created_at)->toDateTimeString(),
                    'gtm_old_matches_count_employees' => $employees->count(),
                ]);
            }
        } catch (\Throwable $e) {
            // Fehlgeschlagene Debug-Info darf den Login niemals blockieren.
            Log::warning('SSO login: gtm_old_* Session-Info nicht ermittelbar', [
                'email' => $email,
                'message' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Logout from the SSO provider.
     *
     * Keycloak: OIDC end-session (beendet auch die Keycloak-Session).
     * Laravel Passport: lokaler Logout + Rueckleitung zur Login-Seite
     * (kein OIDC-End-Session-Endpunkt).
     */
    public function logout(): RedirectResponse
    {
        $driver = $this->ssoDriver();

        if ($driver === 'keycloak') {
            $realm = config('services.keycloak.realms', 'passolution');
            $logoutRedirect = config('services.keycloak.base_url')
                .'/realms/'.$realm.'/protocol/openid-connect/logout'
                .'?post_logout_redirect_uri='.urlencode(env('OIDC_LOGOUT_REDIRECT_URI', config('app.url')))
                .'&client_id='.config('services.keycloak.client_id');

            Auth::guard('customer')->logout();
            request()->session()->invalidate();
            request()->session()->regenerateToken();

            return redirect($logoutRedirect);
        }

        // Laravel Passport: lokal abmelden. Ist ein Provider-Logout-Endpunkt
        // (SSO_LOGOUT_URL) konfiguriert, wird dorthin weitergeleitet, sonst zur
        // Login-Seite (bzw. SSO_LOGOUT_REDIRECT_URI).
        Auth::guard('customer')->logout();
        request()->session()->invalidate();
        request()->session()->regenerateToken();

        return redirect($this->ssoLogoutUrl());
    }
}
