{{-- Tab „Mitarbeiter“: Zugaenge des Kunden und seine User aus pds-admin --}}
@php
    $employees = $this->employees;
@endphp

<div class="flex flex-col gap-4">
    <x-adminv2.card heading="Mitarbeiter" :description="$this->employeeCount.' '.($this->employeeCount === 1 ? 'Zugang' : 'Zugänge').', die der Kunde unter Einstellungen › Benutzerverwaltung angelegt hat oder die aus pds-admin übernommen wurden.'" flush>
        <div class="flex flex-wrap items-center gap-3 px-5 py-4">
            @if ($this->customer->pds_account_id)
                <flux:button wire:click="syncPdsUsers" size="sm" icon="arrow-path" wire:loading.attr="disabled" wire:target="syncPdsUsers">User aus pds-admin abgleichen</flux:button>
            @endif
            <div class="min-w-56 flex-1">
                <flux:input wire:model.live.debounce.300ms="employeeSearch" size="sm" icon="magnifying-glass" placeholder="Name, E-Mail, Position oder Personalnummer …" aria-label="Mitarbeiter durchsuchen" clearable />
            </div>
            <flux:select wire:model.live="employeeStatus" size="sm" class="w-40" aria-label="Nach Status filtern">
                <flux:select.option value="all">Alle</flux:select.option>
                <flux:select.option value="active">Aktiv</flux:select.option>
                <flux:select.option value="inactive">Inaktiv</flux:select.option>
            </flux:select>
        </div>

        @if ($employees->isEmpty())
            @include('livewire.admin-v2.customer-management.customers.partials.empty', [
                'icon' => 'users',
                'heading' => 'Keine Mitarbeiter',
                'text' => $employeeSearch !== '' || $employeeStatus !== 'all' ? 'Zu Suche und Filter passt kein Zugang.' : 'Der Kunde hat noch keine Mitarbeiter-Zugänge angelegt.',
            ])
        @endif
    </x-adminv2.card>

    @if ($employees->isNotEmpty())
        <div class="@container" wire:loading.class="opacity-60" wire:target="employeeSearch, employeeStatus, nextPage, previousPage">
            <div class="grid gap-4 @2xl:grid-cols-2 @5xl:grid-cols-3">
                @foreach ($employees as $employee)
                    @php
                        $active = $employee->isCurrentlyActive();
                        $name = trim($employee->first_name.' '.$employee->last_name) ?: $employee->email;
                    @endphp
                    <article wire:key="employee-{{ $employee->id }}" @class([
                        'flex min-w-0 flex-col rounded-2xl border border-zinc-200 bg-white p-4 shadow-xs dark:border-zinc-800 dark:bg-zinc-950',
                        'opacity-70' => ! $active,
                    ])>
                        <h3 class="min-w-0 text-base font-semibold leading-snug text-zinc-900 dark:text-white">{{ trim(($employee->title ? $employee->title.' ' : '').$name) }}</h3>
                        @if ($employee->position || $employee->department)
                            <p class="text-sm text-zinc-500">{{ collect([$employee->position, $employee->department])->filter()->implode(' · ') }}</p>
                        @endif

                        <div class="mt-2 flex flex-wrap items-center gap-1.5">
                            <flux:badge size="sm" :color="$active ? 'green' : 'zinc'">{{ $active ? 'Aktiv' : 'Inaktiv' }}</flux:badge>
                            @if ($employee->provider)
                                <flux:badge size="sm" color="sky">Login {{ ucfirst($employee->provider) }}</flux:badge>
                            @endif
                            @if ($employee->branch)
                                <flux:badge size="sm" color="zinc">{{ $employee->branch->name }}</flux:badge>
                            @endif
                        </div>

                        <dl class="mt-3 flex flex-col gap-1.5 text-sm text-zinc-600 dark:text-zinc-400">
                            <x-adminv2.master-data.card-row icon="envelope" label="E-Mail">
                                <a href="mailto:{{ $employee->email }}" class="block truncate underline decoration-zinc-300 underline-offset-2 hover:decoration-zinc-900">{{ $employee->email ?: '–' }}</a>
                            </x-adminv2.master-data.card-row>
                            @if ($employee->legacy_usersweb_id)
                                <x-adminv2.master-data.card-row icon="user-circle" label="pds-admin">
                                    <span class="block truncate">User #{{ $employee->legacy_usersweb_id }}@if ($employee->legacy_usersweb_username) · Username {{ $employee->legacy_usersweb_username }}@endif</span>
                                </x-adminv2.master-data.card-row>
                            @endif
                            @if ($employee->phone || $employee->mobile)
                                <x-adminv2.master-data.card-row icon="phone" label="Telefon">
                                    {{ collect([$employee->phone, $employee->mobile])->filter()->implode(' · ') }}
                                </x-adminv2.master-data.card-row>
                            @endif
                            @if ($employee->personnel_number)
                                <x-adminv2.master-data.card-row icon="identification" label="Personalnummer">
                                    Personalnr. {{ $employee->personnel_number }}
                                </x-adminv2.master-data.card-row>
                            @endif
                            @if ($employee->active_from || $employee->active_until)
                                <x-adminv2.master-data.card-row icon="calendar" label="Gültig">
                                    {{ $employee->active_from?->format('d.m.Y') ?? 'offen' }} – {{ $employee->active_until?->format('d.m.Y') ?? 'offen' }}
                                </x-adminv2.master-data.card-row>
                            @endif
                            <x-adminv2.master-data.card-row icon="clock" label="Angelegt">
                                Angelegt {{ $employee->created_at?->format('d.m.Y') ?? '–' }}
                            </x-adminv2.master-data.card-row>
                        </dl>
                    </article>
                @endforeach
            </div>
        </div>

        <div class="overflow-hidden rounded-2xl border border-zinc-200 bg-white dark:border-zinc-800 dark:bg-zinc-950 [&>div]:border-t-0">
            @include('livewire.admin-v2.customer-management.customers.partials.pagination', ['paginator' => $employees, 'pageName' => 'employeesPage'])
        </div>
    @endif
</div>

{{-- Rueckfrage vor dem Abgleich: doppelte Kunden zu den Usern loeschen? --}}
<flux:modal name="pds-duplicates" class="md:w-[36rem]">
    <div class="flex flex-col gap-5">
        <div>
            <flux:heading size="lg">Doppelte Accounts löschen?</flux:heading>
            <p class="mt-2 text-sm leading-relaxed text-zinc-600 dark:text-zinc-400">
                Zu diesen Usern aus pds-admin gibt es einen eigenen Kunden mit der User-E-Mail – entstanden beim Login mit dieser Adresse.
                Gelöscht werden sie in den Papierkorb (Soft Delete) und der User wird Mitarbeiter dieses Kunden. Behaltene Accounts bleiben unverändert, der User wird dann nicht als Mitarbeiter übernommen.
            </p>
        </div>

        <ul class="flex flex-col divide-y divide-zinc-100 rounded-xl border border-zinc-200 text-sm dark:divide-zinc-800 dark:border-zinc-800">
            @foreach ($pdsDuplicates as $duplicate)
                <li wire:key="pds-duplicate-{{ $duplicate['id'] }}" class="flex flex-wrap items-baseline justify-between gap-x-3 px-4 py-2.5">
                    <a href="{{ route('adminv2.customer-management.customers.edit', ['customer' => $duplicate['id']]) }}" target="_blank" class="font-medium text-zinc-900 hover:underline dark:text-white">#{{ $duplicate['id'] }} {{ $duplicate['label'] }}</a>
                    <span class="text-zinc-500">{{ $duplicate['email'] }}@if ($duplicate['created_at']) · angelegt {{ $duplicate['created_at'] }}@endif</span>
                </li>
            @endforeach
        </ul>

        <div class="flex flex-wrap justify-end gap-2">
            <flux:button variant="ghost" wire:click="resolvePdsDuplicates(false)">Nein, behalten</flux:button>
            <flux:button variant="danger" icon="trash" wire:click="resolvePdsDuplicates(true)">Ja, {{ count($pdsDuplicates) }} löschen</flux:button>
        </div>
    </div>
</flux:modal>
