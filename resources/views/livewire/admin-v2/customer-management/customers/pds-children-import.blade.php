@php
    use App\Services\PdsAccountImportService as Import;

    $back = route('adminv2.customer-management.customers.edit', ['customer' => $agency->id, 'tab' => 'sub-accounts']);
    $link = 'text-zinc-900 underline decoration-zinc-300 underline-offset-2 hover:decoration-zinc-900 dark:text-white';
    $importable = collect($childCounts)->only([Import::STATUS_CREATED, Import::STATUS_UPDATED, Import::STATUS_REASSIGNED, Import::STATUS_TRASHED])->sum();
    $childTotal = array_sum($childCounts);
    $agencyName = $agency->company_name ?: $agency->name;
@endphp

<div
    class="flex flex-col gap-6"
    {{-- Browser-Benachrichtigung am Ende, auch wenn der Tab im Hintergrund ist --}}
    x-on:pds-import-finished.window="'Notification' in window && Notification.permission === 'granted' && new Notification($event.detail.title, { body: $event.detail.body })"
    @if ($runKey) wire:poll.5s="refreshRun" @elseif ($childrenLoaded) wire:poll.15s="attachRunningImport" @endif
>
    <div>
        <a href="{{ $back }}" class="inline-flex items-center gap-1 text-sm text-zinc-500 hover:text-zinc-900 dark:hover:text-white">
            <flux:icon.arrow-left variant="micro" /> {{ $agencyName }}
        </a>
        <flux:heading size="xl" level="1" class="mt-1">Unteraccounts aus pds-admin importieren</flux:heading>
        <flux:subheading>Die Unteraccounts von {{ $agencyName }} (Kunde #{{ $agency->id }}) werden per Account-ID bzw. E-Mail mit den Kunden abgeglichen. Alle werden diesem Kunden zugeordnet und für ihn freigegeben (Account-Zugriff) – auch vorhandene, solche im Papierkorb und solche einer anderen Agentur. Neu angelegt werden nur die fehlenden.</flux:subheading>
    </div>

    @if ($error)
        <flux:callout variant="danger" icon="x-circle" :heading="$error" />
    @endif

    <x-adminv2.card heading="1. Hauptaccount und Quelle">
        @if ($agency->pds_account_id)
            <p class="text-sm">PDS Account-ID von {{ $agencyName }}: <span class="font-medium tabular-nums text-zinc-900 dark:text-white">{{ $agency->pds_account_id }}</span></p>
        @else
            <form wire:submit="savePdsAccountId" class="flex flex-wrap items-start gap-3">
                <div class="w-64">
                    <flux:input wire:model="pdsAccountId" type="number" min="1" step="1" inputmode="numeric" label="PDS Account-ID des Kunden" description="Fehlt noch – wird am Kunden gespeichert." />
                </div>
                <flux:button type="submit" class="mt-6" icon="check">Speichern</flux:button>
            </form>
        @endif

        <flux:radio.group wire:model.live="source" label="Quelle" class="mt-5">
            @foreach (\App\Livewire\AdminV2\CustomerManagement\Customers\PdsChildrenImport::SOURCES as $value => $label)
                <flux:radio
                    :value="$value"
                    :label="$label"
                    :description="$value === 'api'
                        ? ($this->isConfigured() ? 'Liest die Unteraccounts über __internal/admin/accounts/{ID}/children, alle Seiten.' : 'Nicht verfügbar: PASSOLUTION_INTERNAL_ADMIN_SECRET fehlt in der .env.')
                        : 'Eine CSV aus der Accountliste in pds-admin (Spalten id, email, …).'"
                    :disabled="$value === 'api' && ! $this->isConfigured()"
                />
            @endforeach
        </flux:radio.group>
    </x-adminv2.card>

    @if ($agency->pds_account_id)
        <x-adminv2.card heading="2. Unteraccounts prüfen und abgleichen">
            <div class="mb-4 flex flex-wrap items-center gap-x-6 gap-y-3 text-sm">
                @if ($source === 'csv')
                    @if ($csv)
                        <flux:badge icon="document-text">Importdatei: {{ $csv->getClientOriginalName() }}</flux:badge>
                        <flux:button size="sm" variant="ghost" icon="x-mark" wire:click="removeCsv">Andere Datei</flux:button>
                    @else
                        <div class="w-72">
                            <flux:input type="file" wire:model="csv" accept=".csv,text/csv,text/plain" aria-label="Importdatei" />
                        </div>
                    @endif
                    <flux:error name="csv" />
                @else
                    <flux:badge icon="cloud-arrow-down">Quelle: pds-admin, Account {{ $agency->pds_account_id }}</flux:badge>
                @endif
                <flux:checkbox wire:model.live="onlyActive" label="Nur aktive Unteraccounts" />
            </div>

            <div class="flex flex-wrap items-center gap-3">
                <flux:button icon="magnifying-glass" wire:click="loadChildren" :disabled="($source === 'csv' && ! $csv) || $runKey" wire:loading.attr="disabled" wire:target="loadChildren">{{ $childrenLoaded ? 'Neu prüfen' : 'Unteraccounts laden und prüfen' }}</flux:button>

                {{-- Auch ohne neue Unteraccounts: der Abgleich gleicht die Mitarbeiter (User) ab. --}}
                @if ($childrenLoaded && $childTotal > 0 && ! $runKey)
                    <flux:button
                        variant="primary"
                        icon="arrow-path"
                        wire:click="importChildren"
                        x-on:click="'Notification' in window && Notification.permission === 'default' && Notification.requestPermission()"
                        :wire:confirm="$duplicateRows === [] ? 'Abgleich der '.$childTotal.' Unteraccounts von '.$agencyName.' jetzt starten?' : null"
                        wire:loading.attr="disabled"
                        wire:target="importChildren"
                        :disabled="(bool) $runKey"
                    >Abgleich starten</flux:button>
                @endif

                <span wire:loading wire:target="csv, loadChildren, importChildren" class="text-sm text-zinc-500">Läuft … das kann bei vielen Accounts eine Weile dauern.</span>
            </div>

            @if ($childrenLoaded && $childTotal > 0 && ! $runKey)
                @php
                    $toCreate = $childCounts[Import::STATUS_CREATED] ?? 0;
                    $toAssign = collect($childCounts)->only([Import::STATUS_UPDATED, Import::STATUS_REASSIGNED, Import::STATUS_TRASHED])->sum();
                    $plan = array_filter([
                        $toCreate ? $toCreate.' neu anlegen' : null,
                        $toAssign ? $toAssign.' ergänzen/zuordnen' : null,
                        $source === 'api' ? 'Mitarbeiter aller Büros abgleichen' : null,
                        $duplicateRows !== [] ? count($duplicateRows).' doppelte Accounts (Rückfrage vor dem Löschen)' : null,
                        $detachRows !== [] ? count($detachRows).' Zuordnungen lösen' : null,
                    ]);
                @endphp
                <p class="mt-2 text-sm text-zinc-500">Der Abgleich: {{ $plan !== [] ? implode(' · ', $plan) : 'alles aktuell – nur prüfen' }}.</p>
            @endif

            @if ($runKey)
                {{-- Laufender Import im Hintergrund (Queue-Job), Fortschritt per wire:poll --}}
                <div class="mt-4 flex flex-col gap-2" role="status">
                    <div class="flex items-center justify-between text-sm">
                        <span class="flex items-center gap-2 font-medium text-zinc-900 dark:text-white"><flux:icon.arrow-path variant="micro" class="animate-spin" /> Import läuft im Hintergrund – die Seite darf geschlossen werden{{ $runNotify ? ', am Ende kommt eine E-Mail an '.$runNotify : '' }}</span>
                        <span class="flex items-center gap-3">
                            <span class="tabular-nums text-zinc-500">{{ $runDone }} von {{ $runTotal }}</span>
                            <flux:button size="xs" variant="ghost" icon="x-mark" wire:click="cancelImport" wire:confirm="Import abbrechen? Bereits Importiertes bleibt, ein neuer Lauf setzt fort.">Abbrechen</flux:button>
                        </span>
                    </div>
                    <div class="h-2 overflow-hidden rounded-full bg-zinc-100 dark:bg-zinc-800">
                        <div class="h-full rounded-full bg-[var(--color-accent)] transition-all" style="width: {{ $runTotal > 0 ? round($runDone / $runTotal * 100) : 0 }}%"></div>
                    </div>
                    @if ($runJobFailed)
                        <flux:callout variant="danger" icon="x-circle" heading="Der Import-Job ist fehlgeschlagen">
                            <flux:callout.text>
                                Meist läuft der Queue-Worker noch mit dem Code von vor dem letzten Deploy („incomplete class“). Worker neu starten (Forge › Processes › Queue › Restart oder <code>php artisan queue:restart</code>), dann unter
                                <a href="{{ route('adminv2.system.automator.index') }}" class="underline">System › Automator</a>
                                den Job „ImportPdsChildren“ erneut versuchen – der Import läuft dann hier weiter. Oder hier abbrechen und neu starten.
                            </flux:callout.text>
                        </flux:callout>
                    @elseif ($runQueuedAt && now()->getTimestamp() - $runQueuedAt > 60)
                        <p class="text-sm text-amber-700 dark:text-amber-300">Der Import wartet seit über einer Minute auf einen Queue-Worker. Läuft auf dem Server <code>php artisan queue:work</code>?</p>
                    @endif
                </div>
            @endif

            @if ($result && ! $runKey)
                <flux:callout variant="success" icon="check-circle" class="mt-4" heading="Import abgeschlossen">
                    <flux:callout.text>
                        @foreach ($result as $status => $count)
                            {{ $labels[$status] }}: {{ $count }}@if (! $loop->last), @endif
                        @endforeach
                    </flux:callout.text>
                </flux:callout>
            @endif

            @if ($childrenLoaded)
                <div class="mt-4 flex flex-wrap gap-2 text-sm">
                    <flux:badge>{{ $childTotal }} {{ $onlyActive ? 'aktive ' : '' }}Unteraccounts</flux:badge>
                    @if ($csvSkipped > 0)
                        <flux:badge color="zinc">{{ $csvSkipped }} Zeilen der Datei ignoriert ({{ $onlyActive ? 'inaktiv, gelöscht oder ' : '' }}anderer Hauptaccount)</flux:badge>
                    @endif
                    {{-- Ein Klick zeigt die Accounts dahinter (Name, E-Mail, Plattform-Kunde) --}}
                    @foreach ($childCounts as $status => $count)
                        <button type="button" wire:click="showStatusDetails('{{ $status }}')" title="Accounts anzeigen" class="rounded-md focus-visible:outline-2 focus-visible:outline-sky-500">
                            <flux:badge as="span" icon-trailing="chevron-right" :color="match ($status) { Import::STATUS_CREATED => 'green', Import::STATUS_UPDATED => 'sky', Import::STATUS_UNCHANGED => 'zinc', Import::STATUS_INVALID, Import::STATUS_DUPLICATE => 'red', default => 'amber' }">{{ $labels[$status] }}: {{ $count }}</flux:badge>
                        </button>
                    @endforeach
                </div>

                @if ($detachRows !== [])
                    {{-- Zuordnungen, die der Abgleich loest --}}
                    <flux:callout variant="warning" icon="link-slash" class="mt-4" heading="{{ count($detachRows) }} Zuordnungen werden gelöst">
                        <flux:callout.text>
                            Diese Kunden hängen auf der Plattform noch an {{ $agencyName }}, in pds-admin aber nicht mehr (gekündigt/deaktiviert oder von der Zentrale gelöst). Der Abgleich löst die Zuordnung – die Kunden bleiben bestehen, erben aber nichts mehr.
                        </flux:callout.text>
                        <ul class="mt-2 flex flex-col gap-1 text-sm">
                            @foreach ($detachRows as $row)
                                <li wire:key="detach-{{ $row['id'] }}"><a href="{{ route('adminv2.customer-management.customers.edit', $row['id']) }}" target="_blank" class="{{ $link }}">#{{ $row['id'] }} {{ $row['label'] }}</a> <span class="text-zinc-500">· pds-Account {{ $row['pds_account_id'] }} · {{ $row['reason'] }}</span></li>
                            @endforeach
                        </ul>
                    </flux:callout>
                @endif

                @if ($duplicateRows !== [])
                    {{-- Doppelte Kunden: werden vor dem Import nach Rueckfrage geloescht --}}
                    <flux:callout variant="warning" icon="document-duplicate" class="mt-4" heading="{{ count($duplicateRows) }} doppelte Accounts gefunden">
                        <flux:callout.text>
                            Diese Kunden tragen die PDS Account-ID eines Büros, aber eine andere E-Mail – entstanden beim Login eines Users mit seiner User-E-Mail. Vor dem Abgleich wird gefragt, ob die ausgewählten gelöscht werden (Papierkorb); ihre User werden dann Mitarbeiter des Büros.
                        </flux:callout.text>
                    </flux:callout>
                    <div class="mt-2 max-h-80 overflow-auto">
                        <table class="w-full text-left text-sm">
                            <thead class="sticky top-0 bg-white text-xs text-zinc-500 dark:bg-zinc-900">
                                <tr>
                                    <th class="w-8 py-2 pe-3 font-medium"><span class="sr-only">Löschen</span></th>
                                    <th class="py-2 pe-3 font-medium">Doppelter Account</th>
                                    <th class="py-2 pe-3 font-medium">E-Mail</th>
                                    <th class="py-2 pe-3 font-medium">Angelegt</th>
                                    <th class="py-2 font-medium">Gehört zum Büro</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-zinc-100 dark:divide-zinc-800">
                                @foreach ($duplicateRows as $duplicate)
                                    <tr wire:key="duplicate-{{ $duplicate['id'] }}">
                                        <td class="py-2 pe-3"><flux:checkbox wire:model.live="selectedDuplicates" :value="$duplicate['id']" aria-label="#{{ $duplicate['id'] }} löschen" /></td>
                                        <td class="py-2 pe-3"><a href="{{ route('adminv2.customer-management.customers.edit', $duplicate['id']) }}" target="_blank" class="{{ $link }}">#{{ $duplicate['id'] }} {{ $duplicate['label'] }}</a></td>
                                        <td class="py-2 pe-3">{{ $duplicate['email'] }}</td>
                                        <td class="py-2 pe-3 tabular-nums">{{ $duplicate['created_at'] }}</td>
                                        <td class="py-2"><a href="{{ route('adminv2.customer-management.customers.edit', $duplicate['office_id']) }}" target="_blank" class="{{ $link }}">#{{ $duplicate['office_id'] }} {{ $duplicate['office'] }}</a></td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                @endif

                @if ($childRows !== [])
                    <div class="mt-4 w-64">
                        <flux:select wire:model.live="childFilter" aria-label="Vorschau filtern">
                            @foreach (\App\Livewire\AdminV2\CustomerManagement\Customers\PdsChildrenImport::FILTERS as $value => $label)
                                <flux:select.option :value="$value">{{ $label }}</flux:select.option>
                            @endforeach
                        </flux:select>
                    </div>
                    <div class="mt-2 max-h-[32rem] overflow-auto">
                        <table class="w-full text-left text-sm">
                            <thead class="sticky top-0 bg-white text-xs text-zinc-500 dark:bg-zinc-900">
                                <tr>
                                    <th class="py-2 pe-3 font-medium">Account</th>
                                    <th class="py-2 pe-3 font-medium">Name</th>
                                    <th class="py-2 pe-3 font-medium">E-Mail</th>
                                    <th class="py-2 pe-3 font-medium">Ort</th>
                                    <th class="py-2 font-medium">Beim Import</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-zinc-100 dark:divide-zinc-800">
                                @forelse ($visibleRows as $row)
                                    <tr wire:key="child-{{ $row['id'] }}">
                                        <td class="py-2 pe-3 tabular-nums">{{ $row['id'] }}</td>
                                        <td class="py-2 pe-3">
                                            @if ($row['customer_id'])
                                                <a href="{{ route('adminv2.customer-management.customers.edit', $row['customer_id']) }}" class="{{ $link }}">{{ $row['name'] }}</a>
                                            @else
                                                {{ $row['name'] }}
                                            @endif
                                        </td>
                                        <td class="py-2 pe-3">{{ $row['email'] }}</td>
                                        <td class="py-2 pe-3">{{ $row['city'] }}</td>
                                        <td class="py-2">{{ $labels[$row['status']] }}</td>
                                    </tr>
                                @empty
                                    <tr><td colspan="5" class="py-3 text-zinc-500">Keine Unteraccounts in dieser Auswahl.</td></tr>
                                @endforelse
                            </tbody>
                        </table>
                    </div>
                @endif
            @endif
        </x-adminv2.card>
    @endif

    {{-- Details zu einem Badge: welche Accounts mit welcher E-Mail --}}
    <flux:modal name="pds-status-details" class="md:w-[48rem]">
        <div class="flex flex-col gap-5">
            <div>
                <flux:heading size="lg">{{ $detailStatus ? $labels[$detailStatus] : '' }}</flux:heading>
                @if ($detailStatus === Import::STATUS_DUPLICATE)
                    <p class="mt-2 text-sm leading-relaxed text-zinc-600 dark:text-zinc-400">
                        Diese Accounts haben in pds-admin dieselbe E-Mail-Adresse. Je Adresse gibt es auf der Plattform nur einen Kunden – der erste wird abgeglichen, die übrigen übersprungen.
                        Abhilfe in pds-admin: die richtige E-Mail eintragen oder einen doppelten Account deaktivieren.
                    </p>
                @elseif ($detailStatus === Import::STATUS_INVALID)
                    <p class="mt-2 text-sm leading-relaxed text-zinc-600 dark:text-zinc-400">Ohne gültige E-Mail lässt sich kein Kunde anlegen – in pds-admin eine E-Mail eintragen.</p>
                @endif
            </div>

            <div class="flex max-h-[28rem] flex-col gap-3 overflow-auto">
                @foreach ($detailGroups as $email => $group)
                    <div wire:key="detail-group-{{ md5((string) $email) }}" class="rounded-xl border border-zinc-200 dark:border-zinc-800">
                        @if ($email !== '')
                            <p class="border-b border-zinc-200 bg-zinc-50 px-4 py-2 text-sm font-medium text-zinc-900 dark:border-zinc-800 dark:bg-zinc-800/60 dark:text-white">{{ $email }}</p>
                        @endif
                        <ul class="divide-y divide-zinc-100 text-sm dark:divide-zinc-800">
                            @foreach ($group as $row)
                                <li wire:key="detail-row-{{ $row['id'] }}" class="flex flex-wrap items-baseline justify-between gap-x-4 gap-y-1 px-4 py-2.5">
                                    <div class="min-w-0">
                                        <span class="font-medium text-zinc-900 dark:text-white">{{ $row['name'] ?: '–' }}</span>
                                        <span class="text-zinc-500">· pds-Account {{ $row['id'] }}@if ($row['city']) · {{ $row['city'] }}@endif</span>
                                        @if ($email === '')
                                            <span class="block truncate text-zinc-500">{{ $row['email'] ?: 'keine E-Mail' }}</span>
                                        @endif
                                    </div>
                                    <span class="text-xs">
                                        @if ($row['customer_id'])
                                            <a href="{{ route('adminv2.customer-management.customers.edit', $row['customer_id']) }}" target="_blank" class="{{ $link }}">Kunde #{{ $row['customer_id'] }}</a>
                                        @else
                                            <span class="text-zinc-500">kein Kunde</span>
                                        @endif
                                        · {{ $labels[$row['status']] }}
                                    </span>
                                </li>
                            @endforeach
                        </ul>
                    </div>
                @endforeach
            </div>

            <div class="flex justify-end">
                <flux:modal.close><flux:button variant="ghost">Schließen</flux:button></flux:modal.close>
            </div>
        </div>
    </flux:modal>

    {{-- Rueckfrage vor dem Import: ausgewaehlte doppelte Accounts loeschen? --}}
    <flux:modal name="pds-import-duplicates" class="md:w-[40rem]">
        @php
            $selected = collect($duplicateRows)->whereIn('id', array_map('intval', $selectedDuplicates));
        @endphp
        <div class="flex flex-col gap-5">
            <div>
                <flux:heading size="lg">{{ $selected->count() }} doppelte Accounts löschen?</flux:heading>
                <p class="mt-2 text-sm leading-relaxed text-zinc-600 dark:text-zinc-400">
                    @if ($selected->isNotEmpty())
                        Diese Accounts kommen in den Papierkorb (Soft Delete), ihre User werden beim Abgleich Mitarbeiter des jeweiligen Büros. Danach startet der Abgleich.
                    @else
                        Es ist kein doppelter Account ausgewählt – der Abgleich startet ohne Löschen.
                    @endif
                    @if ($selected->count() < count($duplicateRows))
                        {{ count($duplicateRows) - $selected->count() }} nicht ausgewählte bleiben unverändert.
                    @endif
                </p>
            </div>

            @if ($selected->isNotEmpty())
                <ul class="flex max-h-72 flex-col divide-y divide-zinc-100 overflow-auto rounded-xl border border-zinc-200 text-sm dark:divide-zinc-800 dark:border-zinc-800">
                    @foreach ($selected as $duplicate)
                        <li wire:key="confirm-duplicate-{{ $duplicate['id'] }}" class="flex flex-wrap items-baseline justify-between gap-x-3 px-4 py-2.5">
                            <span class="font-medium text-zinc-900 dark:text-white">#{{ $duplicate['id'] }} {{ $duplicate['label'] }}</span>
                            <span class="text-zinc-500">{{ $duplicate['email'] }} · Büro #{{ $duplicate['office_id'] }}</span>
                        </li>
                    @endforeach
                </ul>
            @endif

            <div class="flex flex-wrap justify-end gap-2">
                <flux:modal.close><flux:button variant="ghost">Abbrechen</flux:button></flux:modal.close>
                <flux:button wire:click="resolveDuplicates(false)">Nein, nichts löschen – nur abgleichen</flux:button>
                @if ($selected->isNotEmpty())
                    <flux:button variant="danger" icon="trash" wire:click="resolveDuplicates(true)">Ja, {{ $selected->count() }} löschen und abgleichen</flux:button>
                @endif
            </div>
        </div>
    </flux:modal>
</div>
