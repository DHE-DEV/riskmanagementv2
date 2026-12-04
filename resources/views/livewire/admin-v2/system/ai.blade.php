@php
    use App\Support\AdminV2\AiAreas;
    use App\Support\AiProviderStatus;
    use App\Support\AiProviders;
    use App\Support\AiSettings;

    $keySource = AiSettings::apiKeySource();
    $activeModel = AiSettings::model();
    $modelSource = AiSettings::modelSource();
    $models = $this->filteredModels;
    $knownIds = array_column($this->models, 'id');
@endphp

<div class="flex flex-col gap-6">
    <div>
        <flux:heading size="xl" level="1">KI</flux:heading>
        <flux:subheading>System · Schlüssel und Modell, KI-Suche nach Ereignissen und KI-Prüfungen in den Stammdaten.</flux:subheading>
    </div>


    {{-- Reiter: Ereignisse, je Stammdaten-Bereich die KI-Pruefungen, zuletzt die Einstellungen --}}
    <div class="flex flex-wrap gap-1">
        @foreach ($this->tabs() as $key => $label)
            <button
                type="button"
                wire:click="$set('tab', '{{ $key }}')"
                wire:key="tab-{{ $key }}"
                @class([
                    'inline-flex shrink-0 items-center gap-2 rounded-full px-3.5 py-1.5 text-sm font-medium transition',
                    'bg-zinc-900 text-white dark:bg-white dark:text-zinc-900' => $tab === $key,
                    'text-zinc-600 hover:bg-zinc-200/60 dark:text-zinc-400 dark:hover:bg-zinc-800' => $tab !== $key,
                ])
            >
                {{ $label }}
                @if (isset($this->tabCounts[$key]))
                    <span @class(['rounded-full px-1.5 text-xs tabular-nums', 'bg-white/20 dark:bg-zinc-900/10' => $tab === $key, 'bg-zinc-200 text-zinc-600 dark:bg-zinc-800 dark:text-zinc-400' => $tab !== $key])>{{ $this->tabCounts[$key] }}</span>
                @endif
            </button>
        @endforeach
    </div>

    {{-- Je Reiter ein eigener, mit Schluessel versehener Block: beim Wechsel wird er komplett
         ersetzt statt Stueck fuer Stueck abgeglichen – das vertraegt der DOM-Abgleich sonst nicht. --}}
    <div wire:key="tab-content-{{ $tab }}" class="flex flex-col gap-6">
    @if ($tab === 'settings')
    <div class="flex flex-col gap-6">
        {{-- OpenAI: Standard fuer alle KI-Funktionen --}}
        <x-adminv2.card heading="OpenAI" description="Standard-Anbieter für alle KI-Funktionen: KI-Assistent, Quellen-Prüfung, KI-Prüfungen und KI-Suche. Der Schlüssel wird verschlüsselt gespeichert und nicht wieder angezeigt.">
            <x-slot:actions>
                @if ($keySource)
                    <flux:badge color="green" size="sm">Hinterlegt</flux:badge>
                @else
                    <flux:badge color="amber" size="sm">Fehlt</flux:badge>
                @endif
            </x-slot:actions>

            <div class="flex flex-col gap-5">
                <div class="flex flex-wrap items-center gap-3">
                    @if ($keySource)
                        <flux:badge color="green" inset="top bottom">Hinterlegt</flux:badge>
                        <span class="font-mono text-sm text-zinc-800 dark:text-zinc-200">{{ AiSettings::maskedApiKey() }}</span>
                        <span class="text-sm text-zinc-500">
                            {{ $keySource === 'admin' ? 'im Admin-Bereich gespeichert' : 'aus der .env (RISK_CHARGPT_KEY)' }}
                        </span>
                    @else
                        <flux:badge color="amber" inset="top bottom">Fehlt</flux:badge>
                        <span class="text-sm text-zinc-500">Ohne Schlüssel stehen KI-Assistent und Quellen-Prüfung nicht zur Verfügung.</span>
                    @endif
                </div>

                <form wire:submit="saveApiKey" class="flex flex-col gap-3">
                    <flux:input
                        wire:model="newApiKey"
                        type="password"
                        label="{{ $keySource === 'admin' ? 'Schlüssel ersetzen' : 'Schlüssel hinterlegen' }}"
                        placeholder="sk-…"
                        autocomplete="off"
                        viewable
                    />
                    <div class="flex flex-wrap items-center gap-2">
                        <flux:button type="submit" variant="primary" icon="key">Schlüssel speichern</flux:button>
                        @if ($keySource === 'admin')
                            <flux:button variant="ghost" wire:click="removeApiKey" wire:confirm="Den hinterlegten Schlüssel entfernen? Danach gilt wieder der Schlüssel aus der .env, falls dort einer steht.">
                                Hinterlegten Schlüssel entfernen
                            </flux:button>
                        @endif
                    </div>
                </form>

                <flux:separator />

                <div class="flex flex-col gap-3">
                    <div class="flex flex-wrap items-center gap-3">
                        <flux:button icon="signal" wire:click="testConnection" :disabled="! $keySource">Verbindung testen</flux:button>
                        <span class="text-sm text-zinc-500">Schickt eine kurze Anfrage an „{{ $model ?: $activeModel }}“.</span>
                    </div>

                    <div wire:loading.flex wire:target="testConnection" class="hidden items-center gap-2 text-sm text-zinc-600 dark:text-zinc-400" role="status">
                        <flux:icon.arrow-path variant="micro" class="animate-spin" /> Die KI wird gefragt …
                    </div>

                    @if ($testResult)
                        <div
                            wire:loading.remove
                            wire:target="testConnection"
                            @class([
                                'flex gap-2 rounded-lg border px-3 py-2 text-sm',
                                'border-green-200 bg-green-50 text-green-900 dark:border-green-400/20 dark:bg-green-400/10 dark:text-green-100' => $testResult['ok'],
                                'border-red-200 bg-red-50 text-red-900 dark:border-red-400/20 dark:bg-red-400/10 dark:text-red-100' => ! $testResult['ok'],
                            ])
                        >
                            <flux:icon :icon="$testResult['ok'] ? 'check-circle' : 'x-circle'" variant="mini" class="mt-0.5 shrink-0" />
                            <span class="min-w-0 break-words">{{ $testResult['ok'] ? 'Verbindung in Ordnung. ' : 'Verbindung fehlgeschlagen: ' }}{{ $testResult['message'] }}</span>
                        </div>
                    @endif
                </div>
            </div>

            <flux:separator class="my-6" />

            {{-- Modelle des Schluessels, Standardmodell und Preise --}}
            <div class="mb-4 flex flex-wrap items-start justify-between gap-3">
                <div>
                    <h3 class="text-sm font-semibold text-zinc-900 dark:text-white">Modelle und Standardmodell</h3>
                    <p class="mt-0.5 text-sm text-zinc-500 dark:text-zinc-400">Das Standardmodell gilt für alle KI-Funktionen. Die Liste zeigt die Modelle, die mit dem hinterlegten Schlüssel verfügbar sind.</p>
                </div>
                <flux:button size="sm" icon="arrow-path" wire:click="refreshModels" :disabled="! $keySource">Liste aktualisieren</flux:button>
            </div>



            <form wire:submit="saveModel" class="flex flex-col gap-4">
                <div class="flex flex-wrap items-center gap-x-3 gap-y-1 text-sm">
                    <span class="text-zinc-500">Aktuell verwendet:</span>
                    <span class="font-mono font-medium text-zinc-900 dark:text-white">{{ $activeModel }}</span>
                    <span class="text-zinc-500">
                        ({{ ['admin' => 'im Admin-Bereich gewählt', 'env' => 'aus der .env', 'default' => 'Standard'][$modelSource] }})
                    </span>
                </div>

                @if ($modelsError)
                    <flux:callout variant="danger" icon="exclamation-triangle" heading="Die Modell-Liste konnte nicht geladen werden.">
                        <flux:callout.text>{{ $modelsError }}</flux:callout.text>
                    </flux:callout>
                @endif

                @if ($this->models !== [])
                    <flux:input wire:model.live.debounce.200ms="modelSearch" icon="magnifying-glass" placeholder="Modell suchen …" clearable />

                    {{-- Ein Modell je Karte; die gewaehlte ist markiert --}}
                    <div class="grid gap-3 sm:grid-cols-2 xl:grid-cols-3 2xl:grid-cols-4" wire:loading.class="opacity-60" wire:target="refreshModels, modelSearch">
                        @forelse ($models as $option)
                            @php $optionPrices = AiSettings::prices($option['id']); @endphp
                            <label
                                wire:key="model-{{ $option['id'] }}"
                                class="flex cursor-pointer flex-col gap-2 rounded-2xl border border-zinc-200 bg-white p-4 shadow-xs transition hover:border-zinc-300 has-[:checked]:border-[var(--color-accent)] has-[:checked]:bg-[var(--color-accent)]/5 has-[:checked]:ring-1 has-[:checked]:ring-[var(--color-accent)] dark:border-zinc-800 dark:bg-zinc-950 dark:hover:border-zinc-700"
                            >
                                <div class="flex items-start justify-between gap-3">
                                    <span class="flex min-w-0 items-center gap-2">
                                        <input type="radio" wire:model="model" value="{{ $option['id'] }}" class="size-4 shrink-0 accent-[var(--color-accent)]" />
                                        <span class="truncate font-mono text-sm font-medium text-zinc-900 dark:text-white">{{ $option['id'] }}</span>
                                    </span>
                                    @if ($option['id'] === $activeModel)
                                        <flux:badge color="green" size="sm" inset="top bottom">aktiv</flux:badge>
                                    @endif
                                </div>
                                <dl class="grid grid-cols-[auto_minmax(0,1fr)] gap-x-3 gap-y-0.5 text-xs text-zinc-600 dark:text-zinc-400">
                                    <dt>Eingabe</dt>
                                    <dd class="text-end tabular-nums text-zinc-900 dark:text-white">{{ $optionPrices ? rtrim(rtrim(number_format($optionPrices['input'], 2, ',', '.'), '0'), ',').' $' : '–' }}</dd>
                                    <dt>Ausgabe</dt>
                                    <dd class="text-end tabular-nums text-zinc-900 dark:text-white">{{ $optionPrices ? rtrim(rtrim(number_format($optionPrices['output'], 2, ',', '.'), '0'), ',').' $' : '–' }}</dd>
                                    @if ($option['created'])
                                        <dt>Verfügbar seit</dt>
                                        <dd class="text-end tabular-nums">{{ $option['created'] }}</dd>
                                    @endif
                                </dl>
                                <span class="text-[0.7rem] text-zinc-400">
                                    @if ($optionPrices)
                                        US-Dollar je 1 Mio. Token{{ AiSettings::priceSource($option['id']) === 'admin' ? ' · eigener Preis' : ' · Preisliste' }}
                                    @else
                                        kein Preis bekannt
                                    @endif
                                </span>
                            </label>
                        @empty
                            <p class="col-span-full px-3 py-6 text-center text-sm text-zinc-500">Kein Modell passt zu „{{ $modelSearch }}“.</p>
                        @endforelse
                    </div>

                    @if (! in_array($activeModel, $knownIds, true))
                        <flux:callout variant="warning" icon="exclamation-triangle">
                            <flux:callout.text>Das aktuell verwendete Modell „{{ $activeModel }}“ steht nicht in der Liste dieses Schlüssels.</flux:callout.text>
                        </flux:callout>
                    @endif
                @else
                    {{-- Ohne Liste (kein Schluessel oder Fehler) laesst sich der Name von Hand eintragen. --}}
                    <flux:input wire:model="model" label="Modellname" placeholder="z. B. gpt-4o-mini" description:trailing="Die Liste erscheint, sobald ein gültiger Schlüssel hinterlegt ist." />
                @endif

                <flux:error name="model" />

                <div class="flex flex-wrap items-center gap-3">
                    <flux:button type="submit" variant="primary">Modell speichern</flux:button>
                    @if ($model !== '' && $model !== $activeModel)
                        <span class="text-sm text-zinc-500">Ausgewählt: <span class="font-mono text-zinc-800 dark:text-zinc-200">{{ $model }}</span> – noch nicht gespeichert</span>
                    @endif
                </div>
            </form>

            <flux:separator class="my-5" />

            {{-- Preise fuer die Kostenanzeige --}}
            <form wire:submit="savePrices" class="flex flex-col gap-3">
                <div>
                    <h3 class="text-sm font-semibold text-zinc-900 dark:text-white">Preise für „{{ $activeModel }}“</h3>
                    @php
                        $listPrices = AiSettings::listPrices($activeModel);
                        $priceText = fn (float $value) => rtrim(rtrim(number_format($value, 2, ',', '.'), '0'), ',');
                    @endphp
                    <p class="mt-0.5 text-sm text-zinc-500 dark:text-zinc-400">
                        In US-Dollar je 1 Million Token. Damit rechnet die Plattform die Kosten jeder KI-Abfrage aus.
                        @if ($listPrices)
                            Laut <a href="{{ config('ai_prices.source') }}" target="_blank" rel="noopener noreferrer" class="underline decoration-zinc-300 underline-offset-2 hover:decoration-zinc-900">Preisliste von OpenAI</a>
                            (Stand {{ \Illuminate\Support\Carbon::parse(config('ai_prices.as_of'))->format('d.m.Y') }}):
                            <span class="font-medium text-zinc-900 dark:text-white">{{ $priceText($listPrices['input']) }} $ Eingabe, {{ $priceText($listPrices['output']) }} $ Ausgabe</span>.
                            Nur ausfüllen, wenn ein anderer Preis gelten soll.
                        @else
                            Für dieses Modell steht kein Preis in der hinterlegten
                            <a href="{{ config('ai_prices.source') }}" target="_blank" rel="noopener noreferrer" class="underline decoration-zinc-300 underline-offset-2 hover:decoration-zinc-900">Preisliste von OpenAI</a> – bitte hier eintragen.
                        @endif
                    </p>
                </div>

                <div class="grid items-start gap-4 sm:grid-cols-2">
                    <flux:input wire:model="priceInput" label="Eingabe ($ je 1 Mio. Token)" placeholder="{{ $listPrices ? 'Preisliste: '.$priceText($listPrices['input']) : 'z. B. 2,50' }}" inputmode="decimal" />
                    <flux:input wire:model="priceOutput" label="Ausgabe ($ je 1 Mio. Token)" placeholder="{{ $listPrices ? 'Preisliste: '.$priceText($listPrices['output']) : 'z. B. 10' }}" inputmode="decimal" />
                </div>

                <div>
                    <flux:button type="submit">Preise speichern</flux:button>
                </div>
            </form>
        </x-adminv2.card>

        {{-- Weitere Anbieter: nur fuer die KI-Suche nach Ereignissen --}}
        @foreach ([AiProviders::ANTHROPIC, AiProviders::GEMINI] as $provider)
            @php
                $providerSource = AiProviders::apiKeySource($provider);
                $definition = AiProviders::PROVIDERS[$provider];
                $providerStatus = AiProviderStatus::get($provider);
                $providerError = AiProviderStatus::currentError($provider);
                $providerRetryAt = $providerError && $providerError['retry_at'] ? \Illuminate\Support\Carbon::parse($providerError['retry_at']) : null;
                $providerConsole = $provider === AiProviders::GEMINI
                    ? ['url' => 'https://aistudio.google.com/usage', 'label' => 'Nutzung und Limits in Google AI Studio']
                    : ['url' => 'https://console.anthropic.com/settings/usage', 'label' => 'Nutzung und Limits in der Claude Console'];
            @endphp
            <x-adminv2.card :heading="$definition['label']" description="Für die KI-Suche nach Ereignissen: Die Modelle lassen sich in den KI-Vorlagen wählen (Reiter „Passolution Ereignisse“). Der Schlüssel wird verschlüsselt gespeichert und nicht wieder angezeigt." wire:key="provider-card-{{ $provider }}">
                <x-slot:actions>
                    @if ($providerSource && $providerError)
                        <flux:badge :color="$providerError['kind'] === AiProviderStatus::KIND_OVERLOADED ? 'amber' : 'red'" size="sm" icon="exclamation-triangle">{{ AiProviderStatus::KIND_LABELS[$providerError['kind']] ?? 'Fehler' }}</flux:badge>
                    @elseif ($providerSource)
                        <flux:badge color="green" size="sm">Hinterlegt</flux:badge>
                    @else
                        <flux:badge color="zinc" size="sm">Nicht hinterlegt</flux:badge>
                    @endif
                </x-slot:actions>

                <div class="flex flex-col gap-3" wire:key="provider-key-{{ $provider }}">
                                            <div class="flex flex-wrap items-center gap-3">
                                                                @if ($providerSource)
                                                    <flux:badge color="green" size="sm" inset="top bottom">Hinterlegt</flux:badge>
                                                    <span class="font-mono text-sm text-zinc-800 dark:text-zinc-200">{{ AiProviders::maskedApiKey($provider) }}</span>
                                                    <span class="text-sm text-zinc-500">{{ $providerSource === 'admin' ? 'im Admin-Bereich gespeichert' : 'aus der .env ('.$definition['env'].')' }}</span>
                                                @else
                                                    <flux:badge color="zinc" size="sm" inset="top bottom">Nicht hinterlegt</flux:badge>
                                                @endif
                                            </div>

                                            <form wire:submit="saveProviderKey('{{ $provider }}')" class="flex flex-col gap-3">
                                                <flux:input
                                                    wire:model="newProviderKeys.{{ $provider }}"
                                                    type="password"
                                                    :label="$providerSource === 'admin' ? 'Schlüssel ersetzen' : 'Schlüssel hinterlegen'"
                                                    :placeholder="$definition['placeholder']"
                                                    autocomplete="off"
                                                    viewable
                                                />
                                                <div class="flex flex-wrap items-center gap-2">
                                                    <flux:button type="submit" variant="primary" icon="key">Schlüssel speichern</flux:button>
                                                    @if ($providerSource === 'admin')
                                                        <flux:button variant="ghost" wire:click="removeProviderKey('{{ $provider }}')" wire:confirm="Den hinterlegten Schlüssel entfernen? Danach gilt wieder der Schlüssel aus der .env, falls dort einer steht.">
                                                            Hinterlegten Schlüssel entfernen
                                                        </flux:button>
                                                    @endif
                                                </div>
                                            </form>

                                            @if ($providerSource)
                                                <div class="flex flex-col gap-2" wire:key="provider-status-{{ $provider }}">
                                                    @if ($providerError)
                                                        <div @class([
                                                            'flex gap-2 rounded-lg border px-3 py-2 text-sm',
                                                            'border-amber-200 bg-amber-50 text-amber-900 dark:border-amber-400/20 dark:bg-amber-400/10 dark:text-amber-100' => $providerError['kind'] === AiProviderStatus::KIND_OVERLOADED,
                                                            'border-red-200 bg-red-50 text-red-900 dark:border-red-400/20 dark:bg-red-400/10 dark:text-red-100' => $providerError['kind'] !== AiProviderStatus::KIND_OVERLOADED,
                                                        ])>
                                                            <flux:icon.exclamation-triangle variant="mini" class="mt-0.5 shrink-0" />
                                                            <div class="flex min-w-0 flex-col gap-1">
                                                                <span class="font-medium">{{ AiProviderStatus::KIND_LABELS[$providerError['kind']] ?? 'Fehler' }} – zuletzt am {{ \Illuminate\Support\Carbon::parse($providerError['at'])->format('d.m.Y H:i') }} Uhr{{ $providerError['model'] ? ' ('.$providerError['model'].')' : '' }}</span>
                                                                <span class="break-words">{{ $providerError['message'] }}</span>
                                                                @if ($providerRetryAt)
                                                                    <span>{{ $providerRetryAt->isFuture() ? 'Wieder verfügbar ab ca. '.$providerRetryAt->format('d.m.Y H:i').' Uhr.' : 'Die Wartezeit ist vorbei – „Verbindung testen“ zeigt, ob es wieder geht.' }}</span>
                                                                @endif
                                                            </div>
                                                        </div>
                                                    @endif
                                                    <dl class="grid grid-cols-[auto_minmax(0,1fr)] gap-x-3 gap-y-1 text-sm text-zinc-600 dark:text-zinc-400">
                                                        <dt>Zuletzt erfolgreich</dt>
                                                        <dd class="text-zinc-900 dark:text-white">
                                                            @if ($success = $providerStatus['last_success'] ?? null)
                                                                {{ \Illuminate\Support\Carbon::parse($success['at'])->format('d.m.Y H:i') }} Uhr{{ $success['model'] ? ' · '.$success['model'] : '' }}
                                                            @else
                                                                –
                                                            @endif
                                                        </dd>
                                                        @if (! $providerError && ($lastError = $providerStatus['last_error'] ?? null))
                                                            <dt>Letzter Fehler</dt>
                                                            <dd class="text-zinc-900 dark:text-white">{{ \Illuminate\Support\Carbon::parse($lastError['at'])->format('d.m.Y H:i') }} Uhr · {{ AiProviderStatus::KIND_LABELS[$lastError['kind']] ?? 'Fehler' }} (inzwischen behoben)</dd>
                                                        @endif
                                                    </dl>
                                                    <p class="text-xs text-zinc-500">
                                                        Den Stand halten Suchen und der Verbindungstest fest. Das verbleibende Kontingent selbst gibt der Anbieter nicht über die Schnittstelle heraus –
                                                        <a href="{{ $providerConsole['url'] }}" target="_blank" rel="noopener" class="underline decoration-zinc-300 underline-offset-2 hover:decoration-zinc-900">{{ $providerConsole['label'] }}</a>.
                                                    </p>
                                                </div>
                                            @endif

                                            <div class="flex flex-col gap-2">
                                                <div class="flex flex-wrap items-center gap-3">
                                                    <flux:button size="sm" icon="signal" wire:click="testProvider('{{ $provider }}')" :disabled="! $providerSource">Verbindung testen</flux:button>
                                                    <span class="text-sm text-zinc-500">{{ $provider === AiProviders::ANTHROPIC ? 'Schickt eine kurze Anfrage an Claude Haiku 5.5 (Bruchteil eines Cents).' : 'Ruft die Modelle ab und schickt eine kurze Anfrage an die in den Vorlagen gewählten Gemini-Modelle – zeigt auch ein erschöpftes Kontingent.' }}</span>
                                                </div>
                                                <div wire:loading.flex wire:target="testProvider('{{ $provider }}')" class="hidden items-center gap-2 text-sm text-zinc-600 dark:text-zinc-400" role="status">
                                                    <flux:icon.arrow-path variant="micro" class="animate-spin" /> Verbindung wird geprüft …
                                                </div>
                                                @if ($result = $providerTestResults[$provider] ?? null)
                                                    <div
                                                        wire:loading.remove
                                                        wire:target="testProvider('{{ $provider }}')"
                                                        @class([
                                                            'flex gap-2 rounded-lg border px-3 py-2 text-sm',
                                                            'border-green-200 bg-green-50 text-green-900 dark:border-green-400/20 dark:bg-green-400/10 dark:text-green-100' => $result['ok'],
                                                            'border-red-200 bg-red-50 text-red-900 dark:border-red-400/20 dark:bg-red-400/10 dark:text-red-100' => ! $result['ok'],
                                                        ])
                                                    >
                                                        <flux:icon :icon="$result['ok'] ? 'check-circle' : 'x-circle'" variant="mini" class="mt-0.5 shrink-0" />
                                                        <span class="min-w-0 break-words">{{ $result['ok'] ? 'Verbindung in Ordnung. ' : 'Verbindung fehlgeschlagen: ' }}{{ $result['message'] }}</span>
                                                    </div>
                                                @endif
                                            </div>

                                            @if ($provider === AiProviders::GEMINI && $providerSource && $this->geminiModels === [] && $geminiModelsError)
                                                <flux:text class="text-sm text-red-600">Die Gemini-Modelle ließen sich nicht abrufen: {{ $geminiModelsError }}</flux:text>
                                            @endif
                                        </div>

                <flux:separator class="my-6" />

                <h3 class="mb-3 text-sm font-semibold text-zinc-900 dark:text-white">Modelle</h3>
                @php
                    $providerModels = $provider === AiProviders::ANTHROPIC
                        ? \App\Services\Ai\ClaudeService::MODELS
                        : $this->geminiModels;
                @endphp
                @if ($provider === AiProviders::GEMINI && ! $providerSource)
                    <p class="text-sm text-zinc-500">Die Gemini-Modelle erscheinen, sobald ein gültiger Schlüssel hinterlegt ist.</p>
                @elseif ($providerModels === [])
                    <p class="text-sm text-zinc-500">Keine Modelle verfügbar.</p>
                @else
                    <div class="grid gap-3 sm:grid-cols-2 xl:grid-cols-3 2xl:grid-cols-4">
                        @foreach ($providerModels as $modelId => $modelLabel)
                            @php $modelPrices = AiSettings::prices($modelId); @endphp
                            <div wire:key="provider-model-{{ $modelId }}" class="flex flex-col gap-2 rounded-2xl border border-zinc-200 bg-white p-4 shadow-xs dark:border-zinc-800 dark:bg-zinc-950">
                                <div class="min-w-0">
                                    <div class="truncate text-sm font-medium text-zinc-900 dark:text-white">{{ $modelLabel ?: $modelId }}</div>
                                    <div class="truncate font-mono text-xs text-zinc-500">{{ $modelId }}</div>
                                </div>
                                <dl class="grid grid-cols-[auto_minmax(0,1fr)] gap-x-3 gap-y-0.5 text-xs text-zinc-600 dark:text-zinc-400">
                                    <dt>Eingabe</dt>
                                    <dd class="text-end tabular-nums text-zinc-900 dark:text-white">{{ $modelPrices ? rtrim(rtrim(number_format($modelPrices['input'], 2, ',', '.'), '0'), ',').' $' : '–' }}</dd>
                                    <dt>Ausgabe</dt>
                                    <dd class="text-end tabular-nums text-zinc-900 dark:text-white">{{ $modelPrices ? rtrim(rtrim(number_format($modelPrices['output'], 2, ',', '.'), '0'), ',').' $' : '–' }}</dd>
                                </dl>
                                <span class="text-[0.7rem] text-zinc-400">{{ $modelPrices ? 'US-Dollar je 1 Mio. Token · Preisliste' : 'kein Preis bekannt' }}</span>
                            </div>
                        @endforeach
                    </div>
                    @if ($provider === AiProviders::ANTHROPIC)
                        <p class="mt-3 text-xs text-zinc-500">Die Websuche kostet bei Anthropic zusätzlich je Suchanfrage; das ist in den Kosten eines Suchlaufs nicht enthalten.</p>
                    @endif
                @endif
            </x-adminv2.card>
        @endforeach
    </div>
    @elseif ($tab === 'events')
    <div class="flex flex-col gap-6">
        <div class="flex flex-col gap-6">
            {{-- KI-Vorlagen: die Auftraege fuer die Suche nach Ereignissen --}}
            <x-adminv2.card heading="KI Vorlagen" description="Die Aufträge (Prompts) für die KI-Suche nach Ereignissen. Jede hinterlegte Suche wählt eine Vorlage; ohne Auswahl gilt die Standard-Vorlage.">
                <x-slot:actions>
                    <flux:button size="sm" variant="primary" icon="plus" wire:click="createPrompt">Neue Vorlage</flux:button>
                </x-slot:actions>

                {{-- Eine Vorlage je Karte --}}
                <div class="grid gap-4 md:grid-cols-2 xl:grid-cols-3" wire:loading.class="opacity-60" wire:target="makeDefaultPrompt, deletePrompt, savePrompt">
                    @foreach ($this->prompts as $prompt)
                        <article wire:key="prompt-{{ $prompt->id }}" @class(['flex flex-col rounded-2xl border bg-white p-4 shadow-xs dark:bg-zinc-950', 'border-green-300 dark:border-green-500/40' => $prompt->is_default, 'border-zinc-200 dark:border-zinc-800' => ! $prompt->is_default])>
                            <div class="flex items-start justify-between gap-3">
                                <div class="min-w-0">
                                    <h3 class="text-base font-semibold leading-snug text-zinc-900 dark:text-white">{{ $prompt->name }}</h3>
                                    @if ($prompt->is_default)
                                        <flux:badge size="sm" color="green" inset="top bottom" class="mt-1">Standard</flux:badge>
                                    @endif
                                    <flux:badge size="sm" inset="top bottom" class="mt-1">{{ $prompt->model ?: 'Standardmodell' }}</flux:badge>
                                </div>
                                <div class="-me-1.5 -mt-1 shrink-0">
                                    <flux:dropdown align="end">
                                        <flux:button variant="ghost" size="sm" icon="ellipsis-horizontal" aria-label="Aktionen für {{ $prompt->name }}" />
                                        <flux:menu>
                                            <flux:menu.item icon="pencil-square" wire:click="editPrompt({{ $prompt->id }})">Bearbeiten</flux:menu.item>
                                            <flux:menu.item icon="document-duplicate" wire:click="duplicatePrompt({{ $prompt->id }})">Duplizieren</flux:menu.item>
                                            @unless ($prompt->is_default)
                                                <flux:menu.item icon="star" wire:click="makeDefaultPrompt({{ $prompt->id }})">Als Standard verwenden</flux:menu.item>
                                                <flux:menu.separator />
                                                <flux:menu.item icon="trash" variant="danger" wire:click="deletePrompt({{ $prompt->id }})" wire:confirm="Die Vorlage „{{ $prompt->name }}“ löschen? Suchen, die sie gewählt haben, verwenden dann die Standard-Vorlage.">Löschen</flux:menu.item>
                                            @endunless
                                        </flux:menu>
                                    </flux:dropdown>
                                </div>
                            </div>
                            <p class="mt-1 text-xs text-zinc-500">
                                {{ $prompt->is_default ? 'gilt für alle Suchen ohne eigene Vorlage' : ($prompt->profiles_count === 0 ? 'von keiner Suche gewählt' : 'gewählt von '.$prompt->profiles_count.' '.($prompt->profiles_count === 1 ? 'Suche' : 'Suchen')) }}
                            </p>
                            <p class="mt-3 line-clamp-3 text-sm leading-relaxed text-zinc-600 dark:text-zinc-400">{{ $prompt->prompt }}</p>

                        </article>
                    @endforeach
                </div>

                <p class="mt-4 text-xs text-zinc-500">
                    Die Vorlage beschreibt, wonach gesucht wird. Datum, Kategorien, Filter der Suche, die Liste des bereits Erfassten und das Antwortformat ergänzt die Plattform selbst.
                </p>
            </x-adminv2.card>
        </div>

    @php $latestSearch = $this->latestAiSearch; @endphp

    @if ($latestSearch?->isRunning())
        <x-adminv2.ai-search-status :search="$latestSearch" />
    @endif

    {{-- Hinterlegte Suchen: KI-Vorlage, Filter und Zeitplan – jede mit eigener Seite --}}
    <x-adminv2.card heading="Hinterlegte Suchen" description="Gesucht wird ausschließlich über diese Suchen: KI-Vorlage, Filter und Zeitplan. Der Zeitplaner führt sie zu den angegebenen Zeiten aus; die Ergebnisse stehen unter „KI Suchergebnisse“.">
        <x-slot:actions>
            <flux:button size="sm" variant="primary" icon="plus" :href="route('adminv2.system.ai.searches.create')">Neue Suche</flux:button>
        </x-slot:actions>

        @if ($this->profiles->isEmpty())
            <p class="text-sm text-zinc-500">
                Noch keine Suche hinterlegt. Lege zum Beispiel „Streiks in Europa – werktags um 7 und 13 Uhr“ an; sie läuft dann von selbst.
            </p>
        @else
            <div class="grid gap-4 lg:grid-cols-2" wire:loading.class="opacity-60" wire:target="toggleProfile, deleteProfile, runAiProfile">
                @foreach ($this->profiles as $profile)
                    @php $lastSearch = $profile->searches->first(); @endphp
                    <article
                        wire:key="profile-{{ $profile->id }}"
                        @class([
                            'flex flex-col rounded-2xl border border-s-4 border-zinc-200 bg-white p-4 dark:border-zinc-800 dark:bg-zinc-950',
                            'border-s-green-500' => $profile->is_active && $profile->next_run_at,
                            'border-s-amber-500' => ! $profile->is_active,
                            'border-s-zinc-300 dark:border-s-zinc-600' => $profile->is_active && ! $profile->next_run_at,
                        ])
                    >
                        <div class="flex items-start justify-between gap-3">
                            <div class="min-w-0">
                                <h3 class="text-base font-semibold leading-snug text-zinc-900 dark:text-white">
                                    <a href="{{ route('adminv2.system.ai.searches.edit', $profile) }}" class="hover:underline">{{ $profile->name }}</a>
                                </h3>
                                <div class="mt-1.5 flex flex-wrap items-center gap-2">
                                    @if (! $profile->is_active)
                                        <flux:badge size="sm" color="amber" inset="top bottom">Pausiert</flux:badge>
                                    @elseif ($profile->next_run_at)
                                        <flux:badge size="sm" color="green" inset="top bottom">Automatisch</flux:badge>
                                    @else
                                        <flux:badge size="sm" inset="top bottom">Nur von Hand</flux:badge>
                                    @endif
                                    @php $profilePrompt = $profile->effectivePrompt(); @endphp
                                    <span class="rounded-md bg-zinc-100 px-2 py-0.5 text-xs text-zinc-700 dark:bg-zinc-800 dark:text-zinc-300">Vorlage: {{ $profile->promptTemplate?->name ?? 'Standard'.($profilePrompt ? ' („'.$profilePrompt->name.'“)' : '') }}</span>
                                    <span class="rounded-md bg-sky-50 px-2 py-0.5 text-xs text-sky-800 dark:bg-sky-400/10 dark:text-sky-200">Modell: {{ $profilePrompt?->modelLabel() ?? \App\Support\AiSettings::model() }}</span>
                                    @if ($profile->max_results)
                                        <span class="rounded-md bg-zinc-100 px-2 py-0.5 text-xs text-zinc-700 dark:bg-zinc-800 dark:text-zinc-300">höchstens {{ $profile->max_results }} {{ $profile->max_results === 1 ? 'Ergebnis' : 'Ergebnisse' }}</span>
                                    @endif
                                    @unless ($profile->exclude_existing)
                                        <span class="rounded-md bg-zinc-100 px-2 py-0.5 text-xs text-zinc-700 dark:bg-zinc-800 dark:text-zinc-300">auch bereits Erfasstes</span>
                                    @endunless
                                </div>
                            </div>

                            <flux:dropdown align="end">
                                <flux:button variant="ghost" size="sm" icon="ellipsis-horizontal" aria-label="Aktionen" />
                                <flux:menu>
                                    <flux:menu.item icon="pencil-square" :href="route('adminv2.system.ai.searches.edit', $profile)">Bearbeiten und Ergebnisse</flux:menu.item>
                                    <flux:menu.item icon="bolt" wire:click="runAiProfile({{ $profile->id }})">Jetzt ausführen</flux:menu.item>
                                    <flux:menu.item :icon="$profile->is_active ? 'pause' : 'play'" wire:click="toggleProfile({{ $profile->id }})">{{ $profile->is_active ? 'Pausieren' : 'Fortsetzen' }}</flux:menu.item>
                                    <flux:menu.separator />
                                    <flux:menu.item icon="trash" variant="danger" wire:click="deleteProfile({{ $profile->id }})" wire:confirm="Die Suche „{{ $profile->name }}“ löschen? Bereits gefundene Vorschläge bleiben erhalten.">Löschen</flux:menu.item>
                                </flux:menu>
                            </flux:dropdown>
                        </div>

                        <dl class="mt-3 flex flex-col gap-1.5 text-sm text-zinc-600 dark:text-zinc-400">
                            <div class="flex items-start gap-2">
                                <dt class="mt-0.5 shrink-0"><flux:icon.clock variant="mini" class="text-zinc-400" /><span class="sr-only">Zeitplan</span></dt>
                                <dd>
                                    {{ $profile->scheduleSummary() }}
                                    @if ($profile->next_run_at)
                                        <span class="font-medium text-zinc-900 tabular-nums dark:text-white">· nächster Lauf {{ $profile->next_run_at->format('d.m.Y H:i') }}</span>
                                    @endif
                                </dd>
                            </div>
                            <div class="flex items-start gap-2">
                                <dt class="mt-0.5 shrink-0"><flux:icon.funnel variant="mini" class="text-zinc-400" /><span class="sr-only">Filter</span></dt>
                                <dd>{{ $profile->filterSummary() ?? 'Keine Filter – sucht nach allem, was der Auftrag nennt' }}</dd>
                            </div>
                            <div class="flex items-start gap-2">
                                <dt class="mt-0.5 shrink-0"><flux:icon.envelope variant="mini" class="text-zinc-400" /><span class="sr-only">Benachrichtigung</span></dt>
                                <dd>
                                    @if ($recipients = $profile->recipientSummary())
                                        E-Mail an {{ $recipients }}{{ $profile->notify_when_empty ? ' – nach jedem Lauf' : ' – bei neuen Vorschlägen' }}
                                    @else
                                        Keine E-Mail-Benachrichtigung
                                    @endif
                                </dd>
                            </div>
                        </dl>

                        <div class="mt-auto pt-4 text-xs tabular-nums text-zinc-500">
                            @if ($lastSearch?->isRunning())
                                <span class="inline-flex items-center gap-1 font-medium text-[var(--color-accent)]"><flux:icon.arrow-path variant="micro" class="animate-spin" /> läuft gerade …</span>
                            @elseif ($lastSearch)
                                Zuletzt {{ $lastSearch->created_at?->format('d.m.Y H:i') }}:
                                @if ($lastSearch->status === \App\Models\AiEventSearch::STATUS_DONE)
                                    {{ $lastSearch->new_count }} neu von {{ $lastSearch->found_count }}{{ $lastSearch->cost !== null ? ' · '.number_format($lastSearch->cost, 4, ',', '.').' $' : '' }}
                                @else
                                    <span class="font-medium text-red-700 dark:text-red-400">{{ $lastSearch->isStale() ? 'abgebrochen' : 'fehlgeschlagen' }}</span>
                                @endif
                            @else
                                Noch nicht gelaufen
                            @endif
                        </div>
                    </article>
                @endforeach
            </div>
        @endif
    </x-adminv2.card>
    </div>
    @else
    {{-- KI-Pruefungen eines Stammdaten-Bereichs --}}
    @php
        $areaLabel = AiAreas::label($tab);
        $sections = AiAreas::sectionLabels($tab);
    @endphp
    <x-adminv2.card :heading="'KI-Prüfungen · '.$areaLabel" description="Jede Prüfung erscheint an ihrem Abschnitt im Formular hinter der Schaltfläche „KI“ – bereichsweite Prüfungen an jedem Abschnitt und im Kopf des Eintrags. Ausgeführt wird sie mit den Daten des Abschnitts.">
        <x-slot:actions>
            <flux:button size="sm" variant="primary" icon="plus" wire:click="createCheck">Neue Prüfung</flux:button>
        </x-slot:actions>

        <div class="rounded-xl bg-zinc-50 p-4 text-xs leading-relaxed text-zinc-600 dark:bg-zinc-900 dark:text-zinc-400">
            <p class="font-medium text-zinc-800 dark:text-zinc-200">So bekommt die KI die Daten</p>
            <div class="mt-1">Im Prompt stehen Platzhalter wie <x-adminv2.placeholder name="name" label="Name" class="!bg-white" /> oder <x-adminv2.placeholder name="daten" label="Alle Angaben des Abschnitts als Liste" class="!bg-white" />. Nutzt ein Prompt keinen Platzhalter, werden die Angaben des Abschnitts automatisch angehängt. Ein Klick auf einen Platzhalter kopiert ihn.</div>
            <dl class="mt-3 grid gap-x-6 gap-y-2 sm:grid-cols-2">
                @foreach ($sections as $sectionKey => $sectionLabel)
                    <div>
                        <dt class="font-medium text-zinc-800 dark:text-zinc-200">{{ $sectionLabel }}</dt>
                        <dd class="mt-0.5 flex flex-wrap gap-1">
                            @foreach (AiAreas::placeholders($tab, $sectionKey) as $key => $label)
                                <x-adminv2.placeholder :name="$key" :label="$label" class="!bg-white" />
                            @endforeach
                        </dd>
                    </div>
                @endforeach
            </dl>
        </div>
    </x-adminv2.card>

    {{-- Die Pruefungen des Bereichs als Karten --}}
    @if ($this->checks->isEmpty())
        <x-adminv2.card>
            <p class="text-sm text-zinc-500">Für {{ $areaLabel }} ist noch keine KI-Prüfung hinterlegt. Mit „Neue Prüfung“ die erste anlegen.</p>
        </x-adminv2.card>
    @else
        @php
            $batchSupported = \App\Support\AdminV2\AiRecordContexts::supports($tab);
            $batchRunning = $this->checks->contains(fn ($check) => $check->latestRun?->isRunning());
        @endphp
        {{-- Solange ein Sammellauf laeuft, fuehrt die Seite ihn weiter und zeigt den Stand. --}}
        <div class="grid gap-4 md:grid-cols-2 xl:grid-cols-3" wire:loading.class="opacity-60" wire:target="toggleCheck, deleteCheck, saveCheck" @if ($batchRunning) wire:poll.4s="advanceBatches" @endif>
            @foreach ($this->checks as $check)
                <article wire:key="check-{{ $check->id }}" @class(['flex flex-col rounded-2xl border border-zinc-200 bg-white p-4 shadow-xs dark:border-zinc-800 dark:bg-zinc-950', 'opacity-70' => ! $check->is_active])>
                    <div class="flex items-start justify-between gap-3">
                        <h3 class="min-w-0 text-base font-semibold leading-snug text-zinc-900 dark:text-white">{{ $check->name }}</h3>
                        <div class="-me-1.5 -mt-1 shrink-0">
                            <flux:dropdown align="end">
                                <flux:button variant="ghost" size="sm" icon="ellipsis-horizontal" aria-label="Aktionen für {{ $check->name }}" />
                                <flux:menu>
                                    <flux:menu.item icon="pencil-square" wire:click="editCheck({{ $check->id }})">Bearbeiten</flux:menu.item>
                                    <flux:menu.item :icon="$check->is_active ? 'pause' : 'play'" wire:click="toggleCheck({{ $check->id }})">{{ $check->is_active ? 'Ausschalten' : 'Einschalten' }}</flux:menu.item>
                                    <flux:menu.separator />
                                    <flux:menu.item icon="trash" variant="danger" wire:click="deleteCheck({{ $check->id }})" wire:confirm="Die Prüfung „{{ $check->name }}“ löschen?">Löschen</flux:menu.item>
                                </flux:menu>
                            </flux:dropdown>
                        </div>
                    </div>

                    <div class="mt-2 flex flex-wrap items-center gap-1.5">
                        <flux:badge size="sm" color="zinc" inset="top bottom">{{ $check->sectionLabel() }}</flux:badge>
                        <flux:badge size="sm" color="zinc" inset="top bottom" class="font-mono">{{ $check->model ?: AiSettings::model().' (Standard)' }}</flux:badge>
                        @unless ($check->is_active)
                            <flux:badge size="sm" color="amber" inset="top bottom">ausgeschaltet</flux:badge>
                        @endunless
                    </div>

                    @if ($check->description)
                        <p class="mt-2 text-sm text-zinc-600 dark:text-zinc-400">{{ $check->description }}</p>
                    @endif
                    <p class="mt-2 line-clamp-3 font-mono text-xs leading-relaxed text-zinc-500">{{ $check->prompt }}</p>

                    @if ($check->createsTasks())
                        @php $run = $check->latestRun; @endphp
                        {{-- Die Pruefung legt Aufgaben an: Bedingung, Sammelaufgabe, Sammellauf --}}
                        <div class="mt-3 flex flex-col gap-2 border-t border-zinc-100 pt-3 text-sm dark:border-zinc-800">
                            <p class="flex items-center gap-1.5 font-medium text-zinc-900 dark:text-white"><flux:icon.clipboard-document-check variant="mini" class="text-sky-600" /> Legt Aufgaben an</p>
                            <p class="line-clamp-3 text-xs text-zinc-600 dark:text-zinc-400"><span class="font-medium">Wenn:</span> {{ $check->hasTaskCondition() ? $check->taskCondition() : 'die Prüfung Änderungen am Eintrag vorschlägt' }}</p>
                            @if ($check->createsSingleTasks())
                                <p class="text-xs text-zinc-600 dark:text-zinc-400">Eine Einzelaufgabe je Eintrag · {{ $check->open_tasks_count }} offen</p>
                            @elseif ($check->taskParent)
                                <a href="{{ route('adminv2.tasks.show', $check->taskParent) }}" target="_blank" class="inline-flex w-fit max-w-full items-center gap-1 text-xs text-zinc-700 underline decoration-zinc-300 underline-offset-2 hover:decoration-zinc-900 dark:text-zinc-300">
                                    <flux:icon.arrow-top-right-on-square variant="micro" class="shrink-0" /> <span class="truncate">Sammelaufgabe: {{ $check->taskParent->title }}</span>
                                </a>
                                @if ($check->open_tasks_count)
                                    <p class="text-xs text-zinc-600 dark:text-zinc-400">{{ $check->open_tasks_count }} offene {{ $check->open_tasks_count === 1 ? 'Unteraufgabe' : 'Unteraufgaben' }}</p>
                                @endif
                            @endif

                            @if ($run && ($scope = \App\Support\AdminV2\AiRecordContexts::describeFilters($check->area, $run->filters ?? [])))
                                <p class="text-xs text-zinc-500">Eingrenzung: {{ implode(' · ', $scope) }}</p>
                            @endif

                            @if ($run?->isRunning())
                                <div>
                                    <p class="text-xs text-zinc-600 tabular-nums dark:text-zinc-400">Sammellauf läuft: {{ $run->processed }} von {{ $run->total }} geprüft · {{ $run->created }} {{ $run->created === 1 ? 'Unteraufgabe' : 'Unteraufgaben' }}</p>
                                    <div class="mt-1 h-1.5 w-full overflow-hidden rounded-full bg-zinc-100 dark:bg-zinc-800" role="progressbar" aria-valuemin="0" aria-valuemax="{{ $run->total }}" aria-valuenow="{{ $run->processed }}">
                                        <div class="h-full rounded-full bg-sky-500 transition-all" style="width: {{ $run->total ? round($run->processed / $run->total * 100) : 0 }}%"></div>
                                    </div>
                                </div>
                                <flux:button size="xs" variant="ghost" icon="stop" wire:click="cancelBatch({{ $check->id }})" wire:confirm="Den Sammellauf abbrechen? Bereits angelegte Unteraufgaben bleiben bestehen." class="w-fit">Abbrechen</flux:button>
                            @else
                                @if ($run)
                                    <p class="text-xs text-zinc-500 tabular-nums">
                                        Letzter Sammellauf {{ ($run->finished_at ?? $run->updated_at)->format('d.m.Y H:i') }}{{ ['cancelled' => ' (abgebrochen)', 'failed' => ' (fehlgeschlagen)'][$run->status] ?? '' }}:
                                        {{ $run->processed }} von {{ $run->total }} geprüft, {{ $run->matched }} auffällig, {{ $run->created }} neue {{ $run->created === 1 ? 'Unteraufgabe' : 'Unteraufgaben' }}@if ($run->failed), {{ $run->failed }} ohne Ergebnis @endif
                                        @if ($run->total_tokens) · {{ number_format($run->total_tokens, 0, ',', '.') }} Token @if ($run->cost !== null) (ca. {{ number_format($run->cost, 2, ',', '.') }} $) @endif @endif
                                    </p>
                                    @if ($run->error)
                                        <p class="text-xs text-red-600 dark:text-red-400">{{ $run->error }}</p>
                                    @endif
                                @endif

                                @if (! $batchSupported)
                                    <p class="text-xs text-zinc-500">Für {{ $areaLabel }} gibt es noch keinen Sammellauf – Unteraufgaben entstehen, wenn die Prüfung am einzelnen Eintrag ausgeführt wird.</p>
                                @elseif ($check->is_active)
                                    {{-- Der Dialog zeigt die Eingrenzung und wie viele KI-Anfragen der Lauf stellt. --}}
                                    <flux:button size="xs" icon="play" wire:click="openBatch({{ $check->id }})" class="w-fit">Sammellauf starten …</flux:button>
                                @endif
                            @endif
                        </div>
                    @endif
                </article>
            @endforeach
        </div>
    @endif
    @endif
    </div>

    {{-- Sammellauf starten: Eingrenzung waehlen, Umfang sehen --}}
    @if (isset(AiAreas::areas()[$tab]))
    <flux:modal name="ai-check-batch" class="md:w-[36rem]">
        @php
            $batchCheck = $this->batchCheck;
            $batchDefinitions = $batchCheck ? \App\Support\AdminV2\AiRecordContexts::filters($batchCheck->area) : [];
            $batchCount = $this->batchCount;
        @endphp
        <div class="flex flex-col gap-5">
            <div>
                <flux:heading size="lg">Sammellauf starten</flux:heading>
                @if ($batchCheck)
                    <flux:subheading>„{{ $batchCheck->name }}“ · {{ $batchCheck->areaLabel() }}</flux:subheading>
                @endif
            </div>

            @if ($batchDefinitions === [])
                <p class="text-sm text-zinc-600 dark:text-zinc-400">In diesem Bereich gibt es keine Eingrenzung – der Lauf geht über alle Einträge.</p>
            @else
                <div class="flex flex-col gap-4">
                    <p class="text-sm text-zinc-600 dark:text-zinc-400">Eingrenzung – je enger, desto weniger KI-Anfragen.</p>
                    @foreach ($batchDefinitions as $key => $definition)
                        <div wire:key="batch-filter-{{ $key }}">
                            @if ($definition['kind'] === 'switch')
                                <flux:switch wire:model.live="batchFilters.{{ $key }}" :label="$definition['label']" align="left" />
                            @elseif ($definition['kind'] === 'select')
                                <flux:select wire:model.live="batchFilters.{{ $key }}" :label="$definition['label']">
                                    <flux:select.option value="">Alle</flux:select.option>
                                    @foreach ($definition['options'] as $value => $label)
                                        <flux:select.option value="{{ $value }}">{{ $label }}</flux:select.option>
                                    @endforeach
                                </flux:select>
                            @elseif ($definition['kind'] === 'continent')
                                <flux:select wire:model.live="batchFilters.{{ $key }}" :label="$definition['label']">
                                    <flux:select.option value="">Alle Kontinente</flux:select.option>
                                    @foreach ($this->batchContinentOptions as $value => $label)
                                        <flux:select.option value="{{ $value }}">{{ $label }}</flux:select.option>
                                    @endforeach
                                </flux:select>
                            @else
                                <flux:field>
                                    <flux:label>{{ $definition['label'] }}</flux:label>
                                    <x-adminv2.search-select
                                        :options="$this->batchCountryOptions"
                                        model="batchFilters.{{ $key }}"
                                        :selected="$batchFilters[$key] ?? ''"
                                        placeholder="Alle Länder"
                                        search-placeholder="Land oder ISO-Code …"
                                        :label="$definition['label']"
                                        live
                                        clearable
                                    />
                                </flux:field>
                            @endif
                        </div>
                    @endforeach
                </div>
            @endif

            <div @class([
                'rounded-xl px-4 py-3 text-sm leading-relaxed',
                'bg-amber-50 text-amber-900 dark:bg-amber-500/10 dark:text-amber-200' => $batchCount > 1000,
                'bg-zinc-50 text-zinc-700 dark:bg-zinc-900 dark:text-zinc-300' => $batchCount <= 1000,
            ]) wire:loading.class="opacity-60" wire:target="batchFilters">
                <span class="font-semibold tabular-nums">{{ number_format($batchCount, 0, ',', '.') }} {{ $batchCount === 1 ? 'Eintrag' : 'Einträge' }}</span>
                – so viele KI-Anfragen stellt der Lauf. Je Eintrag, bei dem die Bedingung zutrifft, entsteht eine Unteraufgabe.
                @if ($batchCount > 1000)
                    Das ist ein großer Lauf: Er dauert bei etwa 40 Einträgen je Minute rund {{ number_format(ceil($batchCount / 40 / 60), 0, ',', '.') }} {{ ceil($batchCount / 40 / 60) == 1 ? 'Stunde' : 'Stunden' }}.
                @endif
            </div>

            <div class="flex justify-end gap-2">
                <flux:modal.close><flux:button variant="ghost">Abbrechen</flux:button></flux:modal.close>
                <flux:button variant="primary" icon="play" wire:click="startBatch" :disabled="$batchCount === 0">Sammellauf starten</flux:button>
            </div>
        </div>
    </flux:modal>
    @endif

    {{-- KI-Pruefung anlegen / bearbeiten – nur in den Stammdaten-Reitern --}}
    @if (isset(AiAreas::areas()[$tab]))
    <flux:modal name="ai-check-editor" class="md:w-[46rem]">
        <form wire:submit="saveCheck" class="flex flex-col gap-5">
            <flux:heading size="lg">{{ $checkId ? 'Prüfung bearbeiten' : 'Neue Prüfung' }} · {{ AiAreas::label($checkArea) }}</flux:heading>

            <div class="grid gap-4 sm:grid-cols-2">
                <flux:input wire:model="checkName" label="Name" placeholder="z. B. Währung prüfen" maxlength="100" />
                <flux:field>
                    <flux:label>Abschnitt</flux:label>
                    <flux:description>Wo im Formular die Prüfung angeboten wird: an einem Abschnitt, an allen Abschnitten oder nur über „KI-Prüfung“ im Kopf des Eintrags (mit allen Daten).</flux:description>
                    <flux:select wire:model.live="checkSection">
                        <flux:select.option value="">Alle Abschnitte</flux:select.option>
                        <flux:select.option value="general">Nur gesamter Eintrag</flux:select.option>
                        @foreach (AiAreas::sectionLabels($checkArea) as $value => $label)
                            <flux:select.option value="{{ $value }}">{{ $label }}</flux:select.option>
                        @endforeach
                    </flux:select>
                    <flux:error name="checkSection" />
                </flux:field>
            </div>

            <flux:input wire:model="checkDescription" label="Kurzbeschreibung" placeholder="Was die Prüfung liefert – erscheint in der Auswahl" maxlength="255" />

            <flux:field>
                <flux:label>Prompt</flux:label>
                <flux:description>
                    Verfügbare Platzhalter (Klick kopiert):
                    @foreach (AiAreas::placeholders($checkArea, $checkSection ?: null) as $key => $label)
                        <x-adminv2.placeholder :name="$key" :label="$label" />
                    @endforeach
                    <x-adminv2.placeholder name="daten" label="Alle Angaben des Abschnitts als Liste" />
                </flux:description>
                <flux:textarea wire:model="checkPrompt" rows="10" placeholder="z. B. Prüfe, ob die Währungsangaben zu {name} stimmen: {daten}. Nenne Abweichungen mit Quelle." />
                <flux:error name="checkPrompt" />
            </flux:field>

            <flux:field>
                <flux:label>Modell</flux:label>
                <flux:description>Nur für diese Prüfung; ohne Auswahl gilt das Standardmodell ({{ AiSettings::model() }}).</flux:description>
                <flux:select wire:model="checkModel">
                    <flux:select.option value="">Standardmodell</flux:select.option>
                    @foreach ($this->checkModelOptions as $modelId)
                        <flux:select.option value="{{ $modelId }}">{{ $modelId }}</flux:select.option>
                    @endforeach
                </flux:select>
                <flux:error name="checkModel" />
            </flux:field>

            <flux:switch wire:model="checkActive" label="Eingeschaltet" description="Ausgeschaltete Prüfungen erscheinen nicht im Formular." align="left" />

            {{-- Aufgaben: Unteraufgabe je Eintrag, bei dem die Bedingung zutrifft --}}
            <div class="rounded-xl border border-zinc-200 p-4 dark:border-zinc-800">
                <flux:switch wire:model.live="checkTaskEnabled" label="Aufgaben anlegen" description="Schlägt die Prüfung Änderungen an einem Eintrag vor, entsteht unter der Sammelaufgabe eine Unteraufgabe mit Bezug auf diesen Eintrag und den Vorschlägen – je Eintrag höchstens eine offene." align="left" />

                @if ($checkTaskEnabled)
                    <div class="mt-4 flex flex-col gap-4">
                        <flux:field>
                            <flux:label>Eigene Bedingung (optional)</flux:label>
                            <flux:description>Leer: eine Aufgabe entsteht, sobald die Prüfung Änderungen am Eintrag vorschlägt. Mit eigener Bedingung entscheidet stattdessen sie – die KI beurteilt je Eintrag, ob sie zutrifft.</flux:description>
                            <flux:textarea wire:model="checkTaskCondition" rows="3" placeholder="z. B. Es gibt Lounges am Flughafen, die nicht eingetragen sind, oder eine eingetragene Lounge existiert nicht mehr." />
                            <flux:error name="checkTaskCondition" />
                        </flux:field>

                        {{-- Wohin mit den Aufgaben: neue Sammelaufgabe, vorhandene Aufgabe oder je Eintrag eine eigene --}}
                        <x-adminv2.choice-boxes
                            label="Wohin mit den Aufgaben?"
                            model="checkTaskMode"
                            live
                            :options="[
                                ['value' => 'new', 'label' => 'Neue Sammelaufgabe'],
                                ['value' => 'existing', 'label' => 'Vorhandene Aufgabe'],
                                ['value' => 'single', 'label' => 'Einzelaufgaben je Eintrag'],
                            ]"
                        />
                        <p class="-mt-2 text-xs leading-relaxed text-zinc-500">
                            @if ($checkTaskMode === 'existing')
                                Die Unteraufgaben entstehen unter der gewählten Aufgabe und übernehmen deren Rubrik, Priorität, Fälligkeit und Verantwortung.
                            @elseif ($checkTaskMode === 'single')
                                Je Eintrag entsteht eine eigenständige Aufgabe mit den folgenden Einstellungen – ohne Sammelaufgabe.
                            @else
                                Beim Speichern entsteht eine Sammelaufgabe mit den folgenden Einstellungen. Sie bezieht sich auf alle Einträge; ihre Unteraufgaben übernehmen die Einstellungen.
                            @endif
                        </p>

                        @if ($checkTaskMode === 'existing')
                            <flux:field>
                                <flux:label>Aufgabe</flux:label>
                                <flux:select wire:model="checkTaskParentId">
                                    <flux:select.option value="">Bitte wählen …</flux:select.option>
                                    @foreach ($this->taskParentOptions as $parentOption)
                                        <flux:select.option value="{{ $parentOption->id }}">{{ $parentOption->title }}</flux:select.option>
                                    @endforeach
                                </flux:select>
                                <flux:error name="checkTaskParentId" />
                            </flux:field>
                        @else
                            @if ($checkTaskMode === 'new')
                                <flux:input wire:model="checkTaskTitle" label="Titel der Sammelaufgabe" placeholder="Leer: KI-Prüfung „Name“ – Bereich › Abschnitt" maxlength="250" />
                            @endif

                            <div class="grid items-start gap-4 sm:grid-cols-2">
                                <flux:field>
                                    <flux:label>Rubrik</flux:label>
                                    <flux:select wire:model="checkTaskCategoryId">
                                        <flux:select.option value="">Bitte wählen …</flux:select.option>
                                        @foreach ($this->taskCategories as $category)
                                            <flux:select.option value="{{ $category->id }}">{{ $category->name }}</flux:select.option>
                                        @endforeach
                                    </flux:select>
                                    <flux:error name="checkTaskCategoryId" />
                                </flux:field>
                                <flux:field>
                                    <flux:label>Priorität</flux:label>
                                    <flux:select wire:model="checkTaskPriority">
                                        @foreach (\App\Models\AdminTask::priorityOptions() as $value => $label)
                                            <flux:select.option value="{{ $value }}">{{ $label }}</flux:select.option>
                                        @endforeach
                                    </flux:select>
                                    <flux:error name="checkTaskPriority" />
                                </flux:field>
                                <div>
                                    <x-adminv2.assignee-select model="checkTaskResponsible" label="Verantwortlich" :users="$this->taskUsers" :teams="$this->taskTeams" />
                                    <flux:error name="checkTaskResponsible" />
                                </div>
                                <div>
                                    <x-adminv2.assignee-select model="checkTaskNextAssignee" label="Nächster Bearbeiter" :users="$this->taskUsers" :teams="$this->taskTeams" empty-label="Niemand – liegt beim Verantwortlichen" clearable />
                                    <flux:error name="checkTaskNextAssignee" />
                                </div>
                                <flux:field>
                                    <flux:label>Fällig nach (Tagen)</flux:label>
                                    <flux:input wire:model="checkTaskDueDays" type="number" min="0" max="3650" step="1" placeholder="ohne Fälligkeit" />
                                    <flux:description>{{ $checkTaskMode === 'single' ? 'Gerechnet ab dem Anlegen der jeweiligen Aufgabe.' : 'Gerechnet ab dem Anlegen der Sammelaufgabe.' }}</flux:description>
                                    <flux:error name="checkTaskDueDays" />
                                </flux:field>
                            </div>
                        @endif
                    </div>
                @endif
            </div>

            <div class="flex justify-end gap-2">
                <flux:modal.close><flux:button variant="ghost">Abbrechen</flux:button></flux:modal.close>
                <flux:button type="submit" variant="primary">{{ $checkId ? 'Speichern' : 'Prüfung anlegen' }}</flux:button>
            </div>
        </form>
    </flux:modal>
    @endif

    {{-- KI-Vorlage anlegen / bearbeiten --}}
    {{-- Nur im Reiter der Vorlagen: die Modellliste darin soll sonst nicht mitgerendert werden. --}}
    @if ($tab === 'events')
    <flux:modal name="ai-prompt" class="md:w-[44rem]">
        <form wire:submit="savePrompt" class="flex flex-col gap-5">
            <flux:heading size="lg">{{ $promptId ? 'Vorlage bearbeiten' : 'Neue Vorlage' }}</flux:heading>

            <flux:input wire:model="promptName" label="Name" placeholder="z. B. Streiks und Verkehr" maxlength="100" />

            <flux:field>
                <flux:label>Auftrag an die KI</flux:label>
                <flux:description>Wonach die KI im Internet suchen soll – in eigenen Worten.</flux:description>
                <flux:textarea wire:model="promptText" rows="14" />
                <div class="mt-1">
                    <flux:button size="xs" variant="ghost" wire:click="fillPromptWithBuiltIn">Mitgelieferten Auftrag als Ausgangspunkt einfügen</flux:button>
                </div>
                <flux:error name="promptText" />
            </flux:field>

            <flux:field>
                <flux:label>Modell</flux:label>
                <flux:description>Nur für Suchen mit dieser Vorlage; ohne Auswahl gilt das Standardmodell ({{ AiSettings::model() }}). Für die Websuche lohnt ein leistungsstarkes Modell – kleine Modelle suchen weniger gründlich und finden deutlich weniger. Claude und Gemini stehen zur Wahl, sobald unter „Einstellungen“ ein Schlüssel hinterlegt ist.</flux:description>
                <flux:select wire:model="promptModel">
                    <flux:select.option value="">Standardmodell</flux:select.option>
                    @foreach (collect($this->promptModelOptions)->groupBy('provider') as $providerLabel => $options)
                        <optgroup label="{{ $providerLabel }}">
                            @foreach ($options as $option)
                                <flux:select.option value="{{ $option['id'] }}">{{ $option['label'] }}</flux:select.option>
                            @endforeach
                        </optgroup>
                    @endforeach
                </flux:select>
                <flux:error name="promptModel" />
            </flux:field>

            <flux:switch wire:model="promptIsDefault" label="Als Standard verwenden" description="Die Standard-Vorlage gilt für jede hinterlegte Suche, die keine eigene Vorlage gewählt hat. Es gibt immer genau einen Standard." align="left" />

            <div class="flex justify-end gap-2">
                <flux:modal.close><flux:button variant="ghost">Abbrechen</flux:button></flux:modal.close>
                <flux:button type="submit" variant="primary">{{ $promptId ? 'Speichern' : 'Vorlage anlegen' }}</flux:button>
            </div>
        </form>
    </flux:modal>
    @endif
</div>
