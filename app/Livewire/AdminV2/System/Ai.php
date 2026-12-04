<?php

namespace App\Livewire\AdminV2\System;

use App\Livewire\AdminV2\Concerns\AuthorizesAdminV2;
use App\Livewire\AdminV2\Concerns\StartsAiEventSearch;
use App\Models\AdminTask;
use App\Models\AdminTaskCategory;
use App\Models\AiCheck;
use App\Models\AiCheckRun;
use App\Models\AiEventSearchProfile;
use App\Models\AiEventSearchPrompt;
use App\Models\AiFieldPrompt;
use App\Models\SystemSetting;
use App\Services\Ai\ClaudeService;
use App\Services\Ai\GeminiService;
use App\Services\AiCheckBatchService;
use App\Services\AiCheckTaskService;
use App\Services\OpenAiModelService;
use App\Support\AdminV2\AiAreas;
use App\Support\AdminV2\AiRecordContexts;
use App\Support\AiProviders;
use App\Support\AiProviderStatus;
use App\Support\AiSettings;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use RuntimeException;
use Throwable;

/**
 * System > KI: API-Schluessel hinterlegen und das Modell waehlen, das der
 * KI-Assistent und die Quellen-Pruefung verwenden.
 *
 * Der Schluessel wird verschluesselt gespeichert und nie wieder im Klartext
 * ausgegeben – die Seite zeigt nur seine letzten Zeichen.
 */
#[Layout('components.layouts.adminv2.app')]
#[Title('KI')]
class Ai extends Component
{
    use AuthorizesAdminV2;
    use StartsAiEventSearch;

    // KI-Vorlage (Formular im Dialog)
    /** Reiter: general, events oder ein Stammdaten-Bereich (AiAreas) */
    #[Url(except: 'events')]
    public string $tab = 'events';

    /** KI-Pruefung, die gerade bearbeitet wird; null = neue */
    #[Locked]
    public ?int $checkId = null;

    public string $checkArea = 'countries';

    public string $checkSection = '';

    public string $checkName = '';

    public string $checkDescription = '';

    public string $checkPrompt = '';

    public string $checkModel = '';

    public bool $checkActive = true;

    /** Die Pruefung legt Aufgaben an: Unteraufgabe je Eintrag, zu dem sie Aenderungen vorschlaegt (bzw. bei dem die eigene Bedingung zutrifft). */
    public bool $checkTaskEnabled = false;

    public string $checkTaskCondition = '';

    /** Vorhandene Aufgabe, unter der die Unteraufgaben entstehen (Weg "existing") */
    public string $checkTaskParentId = '';

    /**
     * Wohin mit den Aufgaben: "new" = neue Sammelaufgabe anlegen, "existing" =
     * unter einer vorhandenen Aufgabe, "single" = eine eigenstaendige Aufgabe je Eintrag.
     */
    public string $checkTaskMode = 'new';

    // Einstellungen der neuen Sammelaufgabe bzw. der Einzelaufgaben
    public string $checkTaskTitle = '';

    public string $checkTaskCategoryId = '';

    public string $checkTaskPriority = AdminTask::PRIORITY_NORMAL;

    /** Person als ID, Team als "team:ID" */
    public string $checkTaskResponsible = '';

    public string $checkTaskNextAssignee = '';

    /** Faellig so viele Tage nach dem Anlegen; leer = ohne Faelligkeit */
    public string $checkTaskDueDays = '';

    /** Pruefung, fuer die gerade ein Sammellauf gestartet wird (Dialog) */
    #[Locked]
    public ?int $batchCheckId = null;

    /** @var array<string, bool|string> Eingrenzung des Sammellaufs, siehe AiRecordContexts::filters() */
    public array $batchFilters = [];

    #[Locked]
    public ?int $promptId = null;

    public string $promptName = '';

    public string $promptText = '';

    public bool $promptIsDefault = false;

    /** Eigenes Modell der Vorlage; leer = Standardmodell. */
    public string $promptModel = '';

    /** Eingabefeld fuer einen neuen Schluessel; wird nach dem Speichern geleert. */
    public string $newApiKey = '';

    /** Neue Schluessel der weiteren Anbieter (Claude, Gemini) – je Anbieter. */
    public array $newProviderKeys = [AiProviders::ANTHROPIC => '', AiProviders::GEMINI => ''];

    /** Ergebnis des Verbindungstests je Anbieter: ['ok' => bool, 'message' => string]. */
    public array $providerTestResults = [];

    /** Fehler beim Abruf der Gemini-Modelle. */
    public ?string $geminiModelsError = null;

    public string $model = '';

    public string $modelSearch = '';

    /** Preise des aktiven Modells in US-Dollar je 1 Mio. Token (fuer die Kostenanzeige). */
    public string $priceInput = '';

    public string $priceOutput = '';

    /** Fehlermeldung beim Laden der Modell-Liste. */
    public ?string $modelsError = null;

    /** @var array{ok: bool, message: string}|null Ergebnis des letzten Verbindungstests */
    public ?array $testResult = null;

    public function mount(): void
    {
        $this->model = AiSettings::model();
        $this->loadPrices();

        // Frueher hiess der Reiter "Allgemein" – alte Links fuehren zu den Einstellungen.
        if ($this->tab === 'general') {
            $this->tab = 'settings';
        }

        if (! isset($this->tabs()[$this->tab])) {
            $this->tab = 'events';
        }
    }

    /**
     * @return array<string, string>
     */
    public function tabs(): array
    {
        return ['events' => 'Passolution Ereignisse']
            + array_map(fn (string $label) => 'Stammdaten – '.$label, AiAreas::labels())
            + ['settings' => 'Einstellungen'];
    }

    /**
     * Anzahl der KI-Pruefungen je Stammdaten-Reiter.
     *
     * @return array<string, int>
     */
    #[Computed]
    public function tabCounts(): array
    {
        return AiCheck::query()->selectRaw('area, count(*) as count')->groupBy('area')->pluck('count', 'area')->map(fn ($count) => (int) $count)->all();
    }

    // ------------------------------------------------------------------
    // KI-Pruefungen der Stammdaten
    // ------------------------------------------------------------------

    /**
     * Die Pruefungen des offenen Bereichs.
     */
    #[Computed]
    public function checks(): Collection
    {
        if (! isset(AiAreas::areas()[$this->tab])) {
            return collect();
        }

        return AiCheck::query()->where('area', $this->tab)
            ->with(['latestRun', 'taskParent'])
            // Offene Aufgaben, die die Pruefung an Eintraegen angelegt hat.
            ->withCount(['tasks as open_tasks_count' => fn ($query) => $query->whereNotNull('subject_id')->where('status', '!=', AdminTask::STATUS_DONE)])
            ->orderBy('sort_order')->orderBy('name')->get();
    }

    /**
     * Aufgaben, die sich als Sammelaufgabe waehlen lassen: offene Hauptaufgaben –
     * die bereits gewaehlte bleibt immer dabei.
     */
    #[Computed]
    public function taskParentOptions(): Collection
    {
        return AdminTask::query()
            ->whereNull('parent_id')
            ->where(fn ($query) => $query->where('status', '!=', AdminTask::STATUS_DONE)->orWhere('id', (int) $this->checkTaskParentId))
            ->latest('id')
            ->limit(200)
            ->get(['id', 'title']);
    }

    #[Computed]
    public function taskUsers(): Collection
    {
        return AdminTask::assignableUsers();
    }

    #[Computed]
    public function taskTeams(): Collection
    {
        return AdminTask::assignableTeams();
    }

    #[Computed]
    public function taskCategories(): Collection
    {
        return AdminTaskCategory::query()
            ->where(fn ($query) => $query->where('is_active', true)->orWhere('id', (int) $this->checkTaskCategoryId))
            ->ordered()
            ->get();
    }

    /**
     * Vorgaben fuer die Einstellungen einer neuen Sammelaufgabe bzw. der Einzelaufgaben.
     *
     * @param  array<string, mixed>  $settings
     */
    protected function fillTaskSettings(array $settings = []): void
    {
        $this->checkTaskTitle = '';
        $this->checkTaskCategoryId = (string) ($settings['category_id'] ?? AdminTaskCategory::query()->where('name', 'Stammdaten')->value('id') ?? '');
        $this->checkTaskPriority = (string) ($settings['priority'] ?? AdminTask::PRIORITY_NORMAL);
        $this->checkTaskResponsible = (string) ($settings['responsible'] ?? auth('web')->id());
        $this->checkTaskNextAssignee = (string) ($settings['next_assignee'] ?? '');
        $this->checkTaskDueDays = (string) ($settings['due_days'] ?? '');
        unset($this->taskCategories);
    }

    /**
     * Den Dialog zum Starten eines Sammellaufs oeffnen – mit der Eingrenzung des Bereichs.
     */
    public function openBatch(int $checkId): void
    {
        $check = AiCheck::findOrFail($checkId);

        $this->batchCheckId = $check->id;
        // Vorgabe: nur aktive Eintraege, sonst keine Eingrenzung.
        $this->batchFilters = collect(AiRecordContexts::filters($check->area))
            ->map(fn (array $definition, string $key) => $definition['kind'] === 'switch' ? $key === 'active' : '')
            ->all();
        unset($this->batchCheck, $this->batchCount);

        $this->modal('ai-check-batch')->show();
    }

    #[Computed]
    public function batchCheck(): ?AiCheck
    {
        return $this->batchCheckId ? AiCheck::find($this->batchCheckId) : null;
    }

    /**
     * So viele Eintraege – und KI-Anfragen – umfasst der Sammellauf mit der gewaehlten Eingrenzung.
     */
    #[Computed]
    public function batchCount(): int
    {
        return $this->batchCheck ? app(AiCheckBatchService::class)->recordCount($this->batchCheck, $this->batchFilters) : 0;
    }

    /**
     * Laender fuer die Eingrenzung: ID => deutscher Name.
     *
     * @return array<int, array{value: int, label: string, code: string}>
     */
    #[Computed]
    public function batchCountryOptions(): array
    {
        return \App\Models\Country::all()
            ->sortBy(fn ($country) => $country->getName('de'), SORT_NATURAL | SORT_FLAG_CASE)
            ->map(fn ($country) => ['value' => $country->id, 'label' => (string) $country->getName('de'), 'code' => (string) $country->iso_code])
            ->values()
            ->all();
    }

    /**
     * @return array<int, string> ID => deutscher Name
     */
    #[Computed]
    public function batchContinentOptions(): array
    {
        return \App\Models\Continent::query()->orderBy('sort_order')->get()->mapWithKeys(fn ($continent) => [$continent->id => (string) $continent->getName('de')])->all();
    }

    /**
     * Die im Dialog gewaehlte Pruefung fuer die eingegrenzten Eintraege ihres Bereichs ausfuehren.
     */
    public function startBatch(): void
    {
        if (! $this->batchCheck) {
            return;
        }

        try {
            app(AiCheckBatchService::class)->start($this->batchCheck, auth('web')->id(), $this->batchFilters);
        } catch (Throwable $exception) {
            $this->dispatch('adminv2-toast', message: $exception->getMessage(), variant: 'danger');

            return;
        }

        $this->modal('ai-check-batch')->close();
        unset($this->checks);

        $this->dispatch('adminv2-toast', message: 'Sammellauf gestartet. Er läuft im Hintergrund weiter – und solange diese Seite geöffnet ist.');
    }

    public function cancelBatch(int $checkId): void
    {
        $run = AiCheckRun::query()->where('ai_check_id', $checkId)->where('status', AiCheckRun::STATUS_RUNNING)->first();

        if ($run) {
            app(AiCheckBatchService::class)->cancel($run);
            unset($this->checks);

            $this->dispatch('adminv2-toast', message: 'Sammellauf abgebrochen. Bereits angelegte Unteraufgaben bleiben bestehen.');
        }
    }

    /**
     * Von der Seite regelmaessig aufgerufen, solange ein Sammellauf laeuft:
     * fuehrt ihn ein Stueck weiter – so kommt er auch ohne Zeitplan voran.
     */
    public function advanceBatches(): void
    {
        $run = AiCheckRun::query()
            ->where('status', AiCheckRun::STATUS_RUNNING)
            ->whereIn('ai_check_id', $this->checks->pluck('id'))
            ->orderBy('id')
            ->first();

        if ($run) {
            set_time_limit(120);
            app(AiCheckBatchService::class)->advance($run, 12);
        }

        unset($this->checks);
    }

    /**
     * Modelle zur Auswahl fuer eine Pruefung: die verfuegbaren des Schluessels,
     * ersatzweise die mit hinterlegten Preisen – das gewaehlte bleibt immer dabei.
     *
     * @return array<int, string>
     */
    #[Computed]
    public function checkModelOptions(): array
    {
        return $this->modelOptions($this->checkModel);
    }

    /**
     * Modelle zur Auswahl fuer eine KI-Vorlage – wie bei den Pruefungen.
     *
     * @return array<int, string>
     */
    #[Computed]
    public function promptModelOptions(): array
    {
        $options = array_map(
            fn (string $id) => ['id' => $id, 'label' => $id, 'provider' => AiProviders::label(AiProviders::forModel($id))],
            $this->modelOptions(AiProviders::forModel($this->promptModel) === AiProviders::OPENAI ? $this->promptModel : ''),
        );

        // Die KI-Suche kann auch mit Claude oder Gemini suchen – sofern ein Schluessel hinterlegt ist.
        if (AiProviders::apiKey(AiProviders::ANTHROPIC)) {
            foreach (ClaudeService::MODELS as $id => $label) {
                $options[] = ['id' => $id, 'label' => $label.' ('.$id.')', 'provider' => AiProviders::label(AiProviders::ANTHROPIC)];
            }
        }

        foreach ($this->geminiModels as $id => $label) {
            $options[] = ['id' => $id, 'label' => ($label !== '' ? $label.' ('.$id.')' : $id), 'provider' => AiProviders::label(AiProviders::GEMINI)];
        }

        // Das gewaehlte Modell bleibt immer dabei.
        if ($this->promptModel !== '' && ! in_array($this->promptModel, array_column($options, 'id'), true)) {
            array_unshift($options, ['id' => $this->promptModel, 'label' => $this->promptModel, 'provider' => AiProviders::label(AiProviders::forModel($this->promptModel))]);
        }

        return $options;
    }

    /**
     * Die Gemini-Modelle, die mit dem hinterlegten Schluessel verfuegbar sind.
     *
     * @return array<string, string>
     */
    #[Computed]
    public function geminiModels(): array
    {
        $this->geminiModelsError = null;

        if (! AiProviders::apiKey(AiProviders::GEMINI)) {
            return [];
        }

        try {
            return app(GeminiService::class)->models();
        } catch (Throwable $e) {
            $this->geminiModelsError = $e->getMessage();

            return [];
        }
    }

    /**
     * @return array<int, string>
     */
    protected function modelOptions(string $selected): array
    {
        // KI-Pruefungen laufen nur ueber OpenAI – die Preisliste enthaelt auch Claude.
        $ids = array_column($this->models, 'id') ?: array_values(array_filter(
            array_keys(config('ai_prices.models', [])),
            fn (string $id) => AiProviders::forModel($id) === AiProviders::OPENAI,
        ));

        if ($selected !== '' && ! in_array($selected, $ids, true)) {
            array_unshift($ids, $selected);
        }

        return array_values($ids);
    }

    public function createCheck(): void
    {
        $this->reset(['checkId', 'checkSection', 'checkName', 'checkDescription', 'checkPrompt', 'checkModel', 'checkTaskEnabled', 'checkTaskCondition', 'checkTaskParentId', 'checkTaskMode']);
        $this->fillTaskSettings();
        $this->checkActive = true;
        $this->checkArea = isset(AiAreas::areas()[$this->tab]) ? $this->tab : 'countries';
        $this->resetValidation();

        $this->modal('ai-check-editor')->show();
    }

    public function editCheck(int $checkId): void
    {
        $check = AiCheck::findOrFail($checkId);

        $this->resetValidation();
        $this->checkId = $check->id;
        $this->checkArea = $check->area;
        $this->checkSection = (string) $check->section;
        $this->checkName = $check->name;
        $this->checkDescription = (string) $check->description;
        $this->checkPrompt = $check->prompt;
        $this->checkModel = (string) $check->model;
        $this->checkActive = $check->is_active;
        $this->checkTaskEnabled = (bool) $check->task_enabled;
        $this->checkTaskCondition = (string) $check->task_condition;
        $this->checkTaskParentId = (string) $check->task_parent_id;
        // Eine einmal angelegte Sammelaufgabe ist ab dann eine "vorhandene Aufgabe".
        $this->checkTaskMode = match (true) {
            $check->createsSingleTasks() => 'single',
            (bool) $check->task_parent_id => 'existing',
            default => 'new',
        };
        $this->fillTaskSettings($check->createsSingleTasks() ? ($check->task_settings ?? []) : []);
        unset($this->taskParentOptions);

        $this->modal('ai-check-editor')->show();
    }

    public function saveCheck(): void
    {
        $this->validate([
            'checkArea' => ['required', Rule::in(array_keys(AiAreas::areas()))],
            'checkSection' => ['nullable', Rule::in([AiAreas::GENERAL, ...array_keys(AiAreas::sectionLabels($this->checkArea))])],
            'checkName' => ['required', 'string', 'max:100'],
            'checkDescription' => ['nullable', 'string', 'max:255'],
            'checkPrompt' => ['required', 'string', 'min:10', 'max:6000'],
            'checkModel' => ['nullable', 'string', 'max:80'],
            // Ohne eigene Bedingung entsteht eine Aufgabe, sobald die Pruefung Aenderungen vorschlaegt.
            'checkTaskCondition' => ['nullable', 'string', 'min:10', 'max:1000'],
            ...$this->taskRules(),
        ], [
            'checkTaskParentId.required' => 'Bitte die Aufgabe wählen, unter der die Unteraufgaben entstehen sollen.',
            'checkTaskCategoryId.required' => 'Bitte eine Rubrik wählen.',
            'checkTaskResponsible.required' => 'Bitte festlegen, wer verantwortlich ist.',
            'checkTaskResponsible.in' => 'Bitte eine Person oder ein Team wählen.',
            'checkTaskDueDays.integer' => 'Bitte die Zahl der Tage als ganze Zahl angeben.',
            'checkTaskCondition.min' => 'Die Bedingung ist zu kurz.',
            'checkTaskParentId.exists' => 'Bitte eine vorhandene Hauptaufgabe wählen.',
            'checkName.required' => 'Bitte einen Namen für die Prüfung eingeben.',
            'checkPrompt.required' => 'Bitte den Prompt eingeben.',
            'checkPrompt.min' => 'Der Prompt ist zu kurz.',
            'checkSection.in' => 'Bitte einen Abschnitt dieses Bereichs wählen.',
        ]);

        $check = $this->checkId ? AiCheck::findOrFail($this->checkId) : new AiCheck(['created_by' => auth('web')->id()]);
        $check->fill([
            'area' => $this->checkArea,
            'section' => $this->checkSection ?: null,
            'name' => trim($this->checkName),
            'description' => trim($this->checkDescription) ?: null,
            'prompt' => trim($this->checkPrompt),
            'model' => trim($this->checkModel) ?: null,
            'is_active' => $this->checkActive,
            'task_enabled' => $this->checkTaskEnabled,
            'task_condition' => trim($this->checkTaskCondition) ?: null,
        ]);

        $settings = [
            'category_id' => (int) $this->checkTaskCategoryId ?: null,
            'priority' => $this->checkTaskPriority,
            'responsible' => $this->checkTaskResponsible,
            'next_assignee' => $this->checkTaskNextAssignee ?: null,
            'due_days' => $this->checkTaskDueDays === '' ? null : (int) $this->checkTaskDueDays,
        ];

        // Abgeschaltet bleibt alles, wie es war – fuers Wiedereinschalten.
        if ($this->checkTaskEnabled) {
            $check->fill(match ($this->checkTaskMode) {
                'single' => ['task_mode' => AiCheck::TASK_MODE_SINGLE, 'task_parent_id' => null, 'task_settings' => $settings],
                'existing' => ['task_mode' => AiCheck::TASK_MODE_PARENT, 'task_parent_id' => (int) $this->checkTaskParentId, 'task_settings' => null],
                default => ['task_mode' => AiCheck::TASK_MODE_PARENT, 'task_parent_id' => null, 'task_settings' => null],
            });
        }

        $check->save();

        // Die Sammelaufgabe steht ab dem Speichern – sie bezieht sich auf alle Eintraege des Bereichs.
        if ($this->checkTaskEnabled && $this->checkTaskMode === 'new') {
            app(AiCheckTaskService::class)->createParent($check, $settings + ['title' => $this->checkTaskTitle], auth('web')->id());
        } elseif ($this->checkTaskEnabled && $this->checkTaskMode === 'existing') {
            app(AiCheckTaskService::class)->parentTask($check, auth('web')->id());
        }

        unset($this->checks, $this->tabCounts);
        $this->modal('ai-check-editor')->close();

        $this->dispatch('adminv2-toast', message: $this->checkId ? 'Prüfung gespeichert.' : 'Prüfung angelegt.');
    }

    /**
     * Pruefregeln zu "Aufgaben anlegen" – je nach gewaehltem Weg.
     *
     * @return array<string, array<int, mixed>>
     */
    protected function taskRules(): array
    {
        if (! $this->checkTaskEnabled) {
            return [];
        }

        if ($this->checkTaskMode === 'existing') {
            return [
                'checkTaskMode' => [Rule::in(['new', 'existing', 'single'])],
                'checkTaskParentId' => ['required', Rule::exists('admin_tasks', 'id')->whereNull('parent_id')->whereNull('deleted_at')],
            ];
        }

        $assignees = array_merge(
            $this->taskUsers->map(fn ($user) => (string) $user->id)->all(),
            $this->taskTeams->map(fn ($team) => 'team:'.$team->id)->all(),
        );

        return [
            'checkTaskMode' => [Rule::in(['new', 'existing', 'single'])],
            'checkTaskTitle' => ['nullable', 'string', 'max:250'],
            'checkTaskCategoryId' => ['required', Rule::exists('admin_task_categories', 'id')],
            'checkTaskPriority' => ['required', Rule::in(array_keys(AdminTask::priorityOptions()))],
            'checkTaskResponsible' => ['required', Rule::in($assignees)],
            'checkTaskNextAssignee' => ['nullable', Rule::in(['', ...$assignees])],
            'checkTaskDueDays' => ['nullable', 'integer', 'min:0', 'max:3650'],
        ];
    }

    public function toggleCheck(int $checkId): void
    {
        $check = AiCheck::findOrFail($checkId);
        $check->update(['is_active' => ! $check->is_active]);

        unset($this->checks);

        $this->dispatch('adminv2-toast', message: $check->is_active ? 'Prüfung eingeschaltet.' : 'Prüfung ausgeschaltet.');
    }

    public function deleteCheck(int $checkId): void
    {
        AiCheck::findOrFail($checkId)->delete();

        unset($this->checks, $this->tabCounts);

        $this->dispatch('adminv2-toast', message: 'Prüfung gelöscht.');
    }

    /**
     * Wird waehrend einer laufenden Suche in kurzen Abstaenden aufgerufen.
     */
    public function refreshAiSearch(): void
    {
        unset($this->latestAiSearch, $this->profiles);
    }

    // ------------------------------------------------------------------
    // KI-Vorlagen: die Auftraege fuer die Suche nach Ereignissen
    // ------------------------------------------------------------------

    #[Computed]
    public function prompts()
    {
        return AiEventSearchPrompt::query()->withCount('profiles')->orderByDesc('is_default')->orderBy('name')->get();
    }

    public function createPrompt(): void
    {
        $this->reset(['promptId', 'promptName', 'promptText', 'promptIsDefault', 'promptModel']);
        $this->resetValidation();

        $this->modal('ai-prompt')->show();
    }

    public function editPrompt(int $promptId): void
    {
        $prompt = AiEventSearchPrompt::findOrFail($promptId);

        $this->resetValidation();
        $this->promptId = $prompt->id;
        $this->promptName = $prompt->name;
        $this->promptText = $prompt->prompt;
        $this->promptIsDefault = $prompt->is_default;
        $this->promptModel = (string) $prompt->model;

        $this->modal('ai-prompt')->show();
    }

    /**
     * Eine Vorlage als Ausgangspunkt fuer eine neue: das Formular oeffnet sich
     * mit Auftrag und Modell der Vorlage; gespeichert wird erst beim Speichern.
     */
    public function duplicatePrompt(int $promptId): void
    {
        $prompt = AiEventSearchPrompt::findOrFail($promptId);

        $name = mb_substr($prompt->name, 0, 90).' (Kopie)';
        for ($number = 2; AiEventSearchPrompt::query()->where('name', $name)->exists(); $number++) {
            $name = mb_substr($prompt->name, 0, 86).' (Kopie '.$number.')';
        }

        $this->resetValidation();
        $this->promptId = null;
        $this->promptName = $name;
        $this->promptText = $prompt->prompt;
        $this->promptIsDefault = false;
        $this->promptModel = (string) $prompt->model;

        $this->modal('ai-prompt')->show();
    }

    public function savePrompt(): void
    {
        $this->validate([
            'promptName' => ['required', 'string', 'max:100', Rule::unique('ai_event_search_prompts', 'name')->ignore($this->promptId)],
            'promptText' => ['required', 'string', 'min:20', 'max:6000'],
            'promptModel' => ['nullable', 'string', 'max:80'],
        ], [
            'promptName.required' => 'Bitte einen Namen für die Vorlage eingeben.',
            'promptName.unique' => 'Eine Vorlage mit diesem Namen gibt es bereits.',
            'promptText.required' => 'Bitte den Auftrag an die KI eingeben.',
            'promptText.min' => 'Der Auftrag ist zu kurz – bitte beschreiben, wonach die KI suchen soll.',
        ]);

        $prompt = $this->promptId ? AiEventSearchPrompt::findOrFail($this->promptId) : new AiEventSearchPrompt(['created_by' => auth('web')->id()]);
        $prompt->fill([
            'name' => trim($this->promptName),
            'prompt' => trim($this->promptText),
            'model' => trim($this->promptModel) ?: null,
        ])->save();

        // Es gibt immer genau einen Standard: abwaehlen laesst er sich nur, indem ein anderer gewaehlt wird.
        if ($this->promptIsDefault || AiEventSearchPrompt::query()->where('is_default', true)->doesntExist()) {
            $prompt->makeDefault();
        }

        unset($this->prompts, $this->profiles);
        $this->modal('ai-prompt')->close();

        $this->dispatch('adminv2-toast', message: $this->promptId ? 'Vorlage gespeichert.' : 'Vorlage angelegt.');
    }

    public function makeDefaultPrompt(int $promptId): void
    {
        AiEventSearchPrompt::findOrFail($promptId)->makeDefault();

        unset($this->prompts, $this->profiles);

        $this->dispatch('adminv2-toast', message: 'Standard-Vorlage geändert. Sie gilt für alle Suchen ohne eigene Vorlage.');
    }

    /**
     * Die Standard-Vorlage laesst sich nicht loeschen. Suchen, die eine
     * geloeschte Vorlage nutzten, laufen danach mit dem Standard.
     */
    public function deletePrompt(int $promptId): void
    {
        $prompt = AiEventSearchPrompt::findOrFail($promptId);

        if ($prompt->is_default) {
            $this->dispatch('adminv2-toast', message: 'Die Standard-Vorlage lässt sich nicht löschen. Bitte zuerst eine andere zum Standard machen.', variant: 'danger');

            return;
        }

        $prompt->delete();

        unset($this->prompts, $this->profiles);

        $this->dispatch('adminv2-toast', message: 'Vorlage gelöscht.');
    }

    /**
     * Der mitgelieferte Auftrag als Ausgangspunkt fuer eine neue Vorlage.
     */
    public function fillPromptWithBuiltIn(): void
    {
        $this->promptText = AiSettings::DEFAULT_EVENT_SEARCH_PROMPT;
    }

    // ------------------------------------------------------------------
    // Hinterlegte Suchen mit Zeitplan
    // ------------------------------------------------------------------

    #[Computed]
    public function profiles()
    {
        return AiEventSearchProfile::query()
            ->with(['promptTemplate', 'searches' => fn ($query) => $query->latest('id')->limit(1)])
            ->orderByDesc('is_active')
            ->orderBy('name')
            ->get();
    }

    public function toggleProfile(int $profileId): void
    {
        $profile = AiEventSearchProfile::findOrFail($profileId);

        $profile->is_active = ! $profile->is_active;
        $profile->scheduleNext()->save();

        unset($this->profiles);
    }

    public function deleteProfile(int $profileId): void
    {
        AiEventSearchProfile::findOrFail($profileId)->delete();

        unset($this->profiles);

        $this->dispatch('adminv2-toast', message: 'Suche gelöscht. Bereits gefundene Vorschläge bleiben erhalten.');
    }

    protected function loadPrices(): void
    {
        // In den Feldern steht nur ein von Hand hinterlegter Preis; sonst gilt die Preisliste.
        $prices = AiSettings::customPrices(AiSettings::model());

        $this->priceInput = $prices ? $this->formatPrice($prices['input']) : '';
        $this->priceOutput = $prices ? $this->formatPrice($prices['output']) : '';
    }

    protected function formatPrice(float $price): string
    {
        return rtrim(rtrim(number_format($price, 4, ',', ''), '0'), ',');
    }

    /**
     * Preise des aktiven Modells speichern. Beide Felder leer = Preis entfernen.
     */
    public function savePrices(): void
    {
        $input = str_replace(',', '.', trim($this->priceInput));
        $output = str_replace(',', '.', trim($this->priceOutput));

        if ($input === '' && $output === '') {
            AiSettings::setPrices(AiSettings::model(), null, null);
            $this->dispatch('adminv2-toast', message: AiSettings::listPrices(AiSettings::model())
                ? 'Eigener Preis entfernt – es gilt wieder die Preisliste.'
                : 'Preise entfernt – Kosten werden nicht mehr angezeigt.');

            return;
        }

        if (! is_numeric($input) || ! is_numeric($output) || $input < 0 || $output < 0) {
            $this->addError('priceInput', 'Bitte beide Preise als Zahl eingeben, z. B. 2,50.');

            return;
        }

        $this->resetErrorBag('priceInput');
        AiSettings::setPrices(AiSettings::model(), (float) $input, (float) $output);
        $this->loadPrices();

        $this->dispatch('adminv2-toast', message: 'Preise für „'.AiSettings::model().'“ gespeichert.');
    }

    /**
     * Modelle, die mit dem hinterlegten Schluessel verfuegbar sind.
     *
     * @return array<int, array{id: string, created: ?string}>
     */
    #[Computed]
    public function models(): array
    {
        $this->modelsError = null;

        if (! AiSettings::apiKey()) {
            return [];
        }

        try {
            return app(OpenAiModelService::class)->chatModels();
        } catch (\Throwable $e) {
            $this->modelsError = $e->getMessage();

            return [];
        }
    }

    /**
     * @return array<int, array{id: string, created: ?string}>
     */
    #[Computed]
    public function filteredModels(): array
    {
        $search = mb_strtolower(trim($this->modelSearch));

        return $search === ''
            ? $this->models
            : array_values(array_filter($this->models, fn (array $model) => str_contains(mb_strtolower($model['id']), $search)));
    }

    public function refreshModels(): void
    {
        app(OpenAiModelService::class)->forgetCache();
        unset($this->models, $this->filteredModels);
    }

    public function saveApiKey(): void
    {
        $this->validate(
            ['newApiKey' => ['required', 'string', 'min:20', 'max:300', 'regex:/^\S+$/']],
            [
                'newApiKey.required' => 'Bitte den API-Schlüssel eingeben.',
                'newApiKey.min' => 'Das sieht nicht nach einem vollständigen Schlüssel aus.',
                'newApiKey.regex' => 'Der Schlüssel darf keine Leerzeichen enthalten.',
            ],
        );

        SystemSetting::write(AiSettings::KEY_API_KEY, trim($this->newApiKey), encrypted: true);

        $this->newApiKey = '';
        $this->testResult = null;
        $this->refreshModels();

        $this->dispatch('adminv2-toast', message: 'API-Schlüssel gespeichert.');
    }

    /**
     * Den im Admin hinterlegten Schluessel entfernen – danach gilt wieder die .env.
     */
    public function removeApiKey(): void
    {
        SystemSetting::write(AiSettings::KEY_API_KEY, null);

        $this->testResult = null;
        $this->refreshModels();

        $this->dispatch('adminv2-toast', message: 'Hinterlegter Schlüssel entfernt.');
    }

    /**
     * Schluessel fuer Claude oder Gemini speichern (verschluesselt).
     */
    public function saveProviderKey(string $provider): void
    {
        if (! in_array($provider, [AiProviders::ANTHROPIC, AiProviders::GEMINI], true)) {
            return;
        }

        $this->validate(
            ["newProviderKeys.{$provider}" => ['required', 'string', 'min:20', 'max:300', 'regex:/^\S+$/']],
            [
                "newProviderKeys.{$provider}.required" => 'Bitte den API-Schlüssel eingeben.',
                "newProviderKeys.{$provider}.min" => 'Das sieht nicht nach einem vollständigen Schlüssel aus.',
                "newProviderKeys.{$provider}.regex" => 'Der Schlüssel darf keine Leerzeichen enthalten.',
            ],
        );

        SystemSetting::write(AiProviders::PROVIDERS[$provider]['setting'], trim($this->newProviderKeys[$provider]), encrypted: true);
        $this->newProviderKeys[$provider] = '';
        unset($this->providerTestResults[$provider]);
        AiProviderStatus::forget($provider);
        $this->forgetProviderModels($provider);

        $this->dispatch('adminv2-toast', message: 'Schlüssel für '.AiProviders::label($provider).' gespeichert.');
    }

    public function removeProviderKey(string $provider): void
    {
        if (! in_array($provider, [AiProviders::ANTHROPIC, AiProviders::GEMINI], true)) {
            return;
        }

        SystemSetting::write(AiProviders::PROVIDERS[$provider]['setting'], null);
        unset($this->providerTestResults[$provider]);
        AiProviderStatus::forget($provider);
        $this->forgetProviderModels($provider);

        $this->dispatch('adminv2-toast', message: 'Hinterlegter Schlüssel für '.AiProviders::label($provider).' entfernt.');
    }

    /**
     * Verbindungstest fuer Claude (kurze Anfrage an Claude Haiku) bzw.
     * Gemini (Abruf der verfuegbaren Modelle).
     */
    public function testProvider(string $provider): void
    {
        if (! in_array($provider, [AiProviders::ANTHROPIC, AiProviders::GEMINI], true)) {
            return;
        }

        set_time_limit(90);

        try {
            if ($provider === AiProviders::ANTHROPIC) {
                $answer = app(ClaudeService::class)->testConnection();
                $message = 'Claude antwortet: „'.mb_substr($answer, 0, 80).'“';
            } else {
                $gemini = app(GeminiService::class);
                $models = $gemini->models(fresh: true);
                unset($this->geminiModels, $this->promptModelOptions);
                $probed = $this->geminiProbeModels(array_keys($models));
                $failures = [];

                foreach ($probed as $model) {
                    try {
                        $gemini->probe($model);
                    } catch (Throwable $e) {
                        $failures[] = $e->getMessage();
                    }
                }

                if ($failures !== []) {
                    throw new RuntimeException(implode(' · ', $failures));
                }

                $message = count($models).' Gemini-Modelle verfügbar'.($models !== [] ? ', z. B. '.implode(', ', array_slice(array_keys($models), 0, 3)) : '').'.'
                    .($probed !== [] ? ' Testanfrage an '.implode(', ', $probed).' beantwortet – Kontingent frei.' : '');
            }

            $this->providerTestResults[$provider] = ['ok' => true, 'message' => $message];
        } catch (Throwable $e) {
            $this->providerTestResults[$provider] = ['ok' => false, 'message' => $e->getMessage()];
        }
    }

    /**
     * Die Gemini-Modelle fuer die Testanfrage: die in den KI-Vorlagen
     * gewaehlten (hoechstens drei), sonst ein guenstiges Flash-Modell.
     *
     * @param  list<string>  $available
     * @return list<string>
     */
    protected function geminiProbeModels(array $available): array
    {
        $used = collect([AiEventSearchPrompt::query()->pluck('model'), AiFieldPrompt::query()->pluck('model')])
            ->flatten()
            ->filter(fn ($model) => is_string($model) && str_starts_with($model, 'gemini-'))
            ->unique()
            ->take(3)
            ->values()
            ->all();

        if ($used !== []) {
            return $used;
        }

        $fallback = collect($available)->first(fn (string $id) => str_contains($id, 'flash-lite'))
            ?? collect($available)->first(fn (string $id) => str_contains($id, 'flash'))
            ?? ($available[0] ?? null);

        return $fallback ? [$fallback] : [];
    }

    protected function forgetProviderModels(string $provider): void
    {
        if ($provider === AiProviders::GEMINI) {
            app(GeminiService::class)->forgetModels();
        }

        unset($this->geminiModels, $this->promptModelOptions);
    }

    public function saveModel(): void
    {
        $this->model = trim($this->model);

        $this->validate(
            ['model' => ['required', 'string', 'max:100', 'regex:/^[A-Za-z0-9._:-]+$/']],
            [
                'model.required' => 'Bitte ein Modell wählen.',
                'model.regex' => 'Der Modellname enthält unzulässige Zeichen.',
            ],
        );

        SystemSetting::write(AiSettings::KEY_MODEL, $this->model);
        $this->testResult = null;
        // Preise gelten je Modell – die des neu gewaehlten Modells anzeigen.
        $this->loadPrices();

        $this->dispatch('adminv2-toast', message: "Modell „{$this->model}“ gespeichert.");
    }

    /**
     * Kurze Anfrage an das gewaehlte Modell – zeigt, ob Schluessel, Guthaben
     * und Modell zusammen funktionieren.
     */
    public function testConnection(): void
    {
        set_time_limit(90);

        try {
            $answer = app(OpenAiModelService::class)->testConnection(trim($this->model) ?: AiSettings::model());

            $this->testResult = ['ok' => true, 'message' => 'Die KI antwortet: „'.mb_substr($answer, 0, 80).'“'];
        } catch (\Throwable $e) {
            $this->testResult = ['ok' => false, 'message' => $e->getMessage()];
        }
    }

    public function render()
    {
        return view('livewire.admin-v2.system.ai');
    }
}
