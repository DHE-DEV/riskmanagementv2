<?php

namespace App\Livewire\AdminV2\CustomerManagement\Customers;

use App\Models\Employee;
use App\Services\PdsAccountImportService;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Livewire\Attributes\Computed;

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
     * Die User des PDS-Accounts als Mitarbeiter abgleichen – wie beim Import
     * der Unteraccounts.
     */
    public function syncPdsUsers(PdsAccountImportService $service): void
    {
        if (! $this->customer->pds_account_id) {
            $this->dispatch('adminv2-toast', message: 'Der Kunde hat keine PDS Account-ID.');

            return;
        }

        $result = $service->syncUsers($this->customer);
        unset($this->employees, $this->employeeCount);

        $this->dispatch('adminv2-toast', message: $result === []
            ? 'In pds-admin sind keine User hinterlegt.'
            : collect($result)->map(fn (int $count, string $status) => PdsAccountImportService::STATUS_LABELS[$status].": {$count}")->implode(', '));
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
            ->whereDoesntHave('groups', fn ($query) => $query->where('is_system', true));
    }
}
