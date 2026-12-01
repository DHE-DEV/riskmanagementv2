<?php

namespace App\Console\Commands;

use App\Jobs\ImportPdsChildren;
use App\Models\Customer;
use App\Services\PdsAccountImportService;
use Illuminate\Console\Command;
use RuntimeException;

/**
 * Naechtlicher Abgleich der Unteraccounts aus pds-admin fuer alle Hauptaccounts –
 * dasselbe wie Admin v2 › Kunde › Unteraccounts › „Prüfen“ und „Importieren und
 * zuordnen“ (nur aktive Unteraccounts, direkt aus der Schnittstelle).
 *
 * Hauptaccount ist jeder Kunde mit PDS Account-ID, dem schon Unteraccounts
 * zugeordnet sind. Je Hauptaccount laeuft ein eigener Queue-Job
 * (ImportPdsChildren); Hauptaccounts mit laufendem Import werden uebersprungen.
 *
 * Zusaetzlich zum manuellen Import: Unteraccounts, die pds-admin ausdruecklich
 * als gekuendigt bzw. deaktiviert meldet, werden vom Hauptaccount geloest
 * (assign_to leer, kein Account-Zugriff mehr) – sie erben dann keine Freigaben
 * mehr. Ein Account, der nur fehlt, bleibt zugeordnet.
 *
 *   php artisan pds:import-children --dry-run          (nur pruefen)
 *   php artisan pds:import-children --customer=1198    (nur dieser Kunde)
 */
class ImportPdsChildrenNightly extends Command
{
    protected $signature = 'pds:import-children
                            {--customer=* : Nur diese Kunden (ID)}
                            {--dry-run : Nur pruefen und anzeigen, nichts importieren}';

    protected $description = 'Importiert und ordnet die Unteraccounts aller Hauptaccounts aus pds-admin zu';

    public function handle(PdsAccountImportService $service): int
    {
        if (! $service->isConfigured()) {
            $this->error('PDS-Import ist nicht eingerichtet.');

            return self::FAILURE;
        }

        $dryRun = (bool) $this->option('dry-run');
        $agencies = Customer::query()
            ->whereNotNull('pds_account_id')
            ->has('assignedCustomers')
            ->when($this->option('customer'), fn ($query, array $ids) => $query->whereKey($ids))
            ->orderBy('id')
            ->get();

        $this->info(now()->toDateTimeString().' – '.$agencies->count().' Hauptaccounts'.($dryRun ? ' (Testlauf)' : ''));
        $failed = 0;

        foreach ($agencies as $agency) {
            $label = "#{$agency->id} ".($agency->company_name ?: $agency->name);

            try {
                $all = $service->fetchChildren((int) $agency->pds_account_id, onlyActive: false);
            } catch (RuntimeException $e) {
                $this->warn("{$label}: {$e->getMessage()}");
                $failed++;

                continue;
            }

            $children = array_values(array_filter($all, fn (array $child) => ! $service->isInactive($child)));
            $activeIds = array_map(fn (array $child) => (int) $child['id'], $children);
            $detached = [];

            foreach ($all as $child) {
                if ($service->isInactive($child) && ! in_array((int) $child['id'], $activeIds, true)
                    && ($customer = $service->detach($child, $agency, $dryRun))) {
                    $detached[] = "#{$customer->id}";
                }
            }

            if ($detached !== []) {
                $this->line("{$label}: ".count($detached).' gekündigt/deaktiviert'.($dryRun ? ', würden gelöst: ' : ', Zuordnung gelöst: ').implode(', ', $detached));
            }

            $plan = [];

            foreach (ImportPdsChildren::queueFor($children) as [$child, $status]) {
                $status ??= $service->plan($child, $agency);
                $plan[$status] = ($plan[$status] ?? 0) + 1;
            }

            $open = count($children) - ($plan[PdsAccountImportService::STATUS_UNCHANGED] ?? 0)
                - ($plan[PdsAccountImportService::STATUS_INVALID] ?? 0) - ($plan[PdsAccountImportService::STATUS_DUPLICATE] ?? 0);
            $summary = collect($plan)->map(fn (int $count, string $status) => (PdsAccountImportService::STATUS_LABELS[$status] ?? $status).": {$count}")->implode(', ');

            // Nichts zu tun: kein Job, keine Last.
            if ($dryRun || $open === 0) {
                $this->line("{$label}: ".count($children)." Unteraccounts – {$summary}");

                continue;
            }

            $runKey = ImportPdsChildren::start($agency, $children, null, null);

            $this->line("{$label}: ".($runKey ? 'Import gestartet' : 'übersprungen, es läuft schon ein Import')." – {$summary}");
        }

        return $failed > 0 ? self::FAILURE : self::SUCCESS;
    }
}
