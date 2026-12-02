<?php

namespace App\Livewire\AdminV2\CustomerManagement\Customers;

use App\Models\Customer;
use App\Models\Employee;
use App\Services\PdsAccountImportService;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use RuntimeException;

/**
 * Tab „Mitarbeiter“: Mitarbeiter-Zugaenge, die der Kunde selbst angelegt hat
 * (Einstellungen › Benutzerverwaltung) bzw. die aus pds-admin abgeglichenen User.
 */
trait ListsCustomerEmployees
{
    /** Mitarbeiter je Seite */
    public const EMPLOYEES_PER_PAGE = 30;

    public string $employeeSearch = '';

    /** all | active | inactive */
    public string $employeeStatus = 'all';

    public function updatedEmployeeSearch(): void
    {
        $this->resetPage('employeesPage');
    }

    public function updatedEmployeeStatus(): void
    {
        $this->resetPage('employeesPage');
    }

    #[Computed]
    public function employees(): LengthAwarePaginator
    {
        $query = $this->employeeQuery()->with('branch:id,name');

        if (($term = trim($this->employeeSearch)) !== '') {
            $this->whereEveryWord($query, $term, ['first_name', 'last_name', 'email', 'position', 'department', 'personnel_number']);
        }

        $today = today()->toDateString();
        $activeNow = fn ($q) => $q->where('is_active', true)
            ->where(fn ($q) => $q->whereNull('active_from')->orWhereDate('active_from', '<=', $today))
            ->where(fn ($q) => $q->whereNull('active_until')->orWhereDate('active_until', '>=', $today));

        match ($this->employeeStatus) {
            'active' => $query->where($activeNow),
            'inactive' => $query->whereNot($activeNow),
            default => null,
        };

        return $this->paginateWithinRange($query->orderBy('last_name')->orderBy('first_name')->orderBy('id'), self::EMPLOYEES_PER_PAGE, 'employeesPage');
    }

    /**
     * Doppelte Kunden, die vor dem Abgleich zur Loeschung anstehen.
     *
     * @var list<array{id: int, label: string, email: string, created_at: ?string}>
     */
    #[Locked]
    public array $pdsDuplicates = [];

    /**
     * Die User des PDS-Accounts als Mitarbeiter abgleichen – wie beim Import
     * der Unteraccounts. Gibt es zu Usern doppelte Kunden (beim Login mit der
     * User-E-Mail entstanden), wird vorher gefragt, ob sie geloescht werden.
     */
    public function syncPdsUsers(PdsAccountImportService $service): void
    {
        if (! $this->customer->pds_account_id) {
            $this->dispatch('adminv2-toast', message: 'Der Kunde hat keine PDS Account-ID.');

            return;
        }

        try {
            $users = $service->fetchUsers((int) $this->customer->pds_account_id);
        } catch (RuntimeException $e) {
            $this->dispatch('adminv2-toast', message: $e->getMessage(), variant: 'danger');

            return;
        }

        $duplicates = $service->duplicateAccounts($this->customer, $users);

        if ($duplicates->isNotEmpty()) {
            $this->pdsDuplicates = $duplicates->map(fn (Customer $duplicate) => [
                'id' => $duplicate->id,
                'label' => Index::label($duplicate),
                'email' => (string) $duplicate->email,
                'created_at' => $duplicate->created_at?->format('d.m.Y'),
            ])->all();
            $this->modal('pds-duplicates')->show();

            return;
        }

        $this->finishPdsUserSync($service, $users);
    }

    /**
     * Antwort auf die Rueckfrage: doppelte Kunden loeschen (Soft Delete) oder
     * behalten – danach abgleichen. Behaltene User bleiben uebersprungen.
     */
    public function resolvePdsDuplicates(PdsAccountImportService $service, bool $delete): void
    {
        $this->modal('pds-duplicates')->close();

        $deleted = 0;

        if ($delete && $this->pdsDuplicates !== []) {
            // Erneut pruefen: nur, was jetzt noch als Doppel gilt.
            $users = $service->fetchUsers((int) $this->customer->pds_account_id);
            $duplicates = $service->duplicateAccounts($this->customer, $users)
                ->whereIn('id', array_column($this->pdsDuplicates, 'id'));
            $deleted = $service->deleteDuplicateAccounts($duplicates);
        }

        $this->pdsDuplicates = [];
        $this->finishPdsUserSync($service, null, $deleted);
    }

    /**
     * @param  list<array<string, mixed>>|null  $users
     */
    protected function finishPdsUserSync(PdsAccountImportService $service, ?array $users, int $deleted = 0): void
    {
        $result = $service->syncUsers($this->customer, $users);
        unset($this->employees, $this->employeeCount);

        $message = collect($result)->map(fn (int $count, string $status) => PdsAccountImportService::STATUS_LABELS[$status].": {$count}")->implode(', ')
            ?: 'In pds-admin sind keine User hinterlegt.';

        $this->dispatch('adminv2-toast', message: ($deleted ? "{$deleted} doppelte Kunden gelöscht. " : '').$message);
    }

    #[Computed]
    public function employeeCount(): int
    {
        return $this->employeeQuery()->count();
    }

    /**
     * Mitarbeiter des Kunden ohne die Administratoren (automatisch angelegter
     * Inhaber-Eintrag, Systemgruppe „Administratoren“) – der Kunde selbst
     * steht ohnehin oben auf der Seite.
     */
    protected function employeeQuery(): \Illuminate\Database\Eloquent\Builder
    {
        return Employee::query()
            ->where('customer_id', $this->customer->id)
            // Nur „Administratoren“: aeltere Kunden haben auch eine als System
            // markierte Gruppe „Mitarbeiter“ – deren Mitglieder bleiben sichtbar.
            ->whereDoesntHave('groups', fn ($query) => $query->where('is_system', true)->where('name', 'Administratoren'));
    }
}
