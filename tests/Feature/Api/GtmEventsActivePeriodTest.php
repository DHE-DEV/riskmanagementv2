<?php

use App\Models\Customer;
use App\Models\CustomEvent;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;

/**
 * Filter active_from/active_to der GTM-API: liefert alle Ereignisse, die sich mit
 * einem Zeitraum (z.B. Reisedaten) überschneiden. Fehlendes Enddatum = andauernd.
 */
function activePeriodToken(): string
{
    return Customer::factory()->create(['gtm_api_enabled' => true])->createToken('Test', ['gtm:read'])->plainTextToken;
}

function activePeriodEvent(string $title, ?string $start, ?string $end): CustomEvent
{
    return CustomEvent::create([
        'title_translations' => ['de' => $title],
        'popup_content_translations' => ['de' => '<p>Text</p>'],
        'event_type' => 'other',
        'priority' => 'high',
        'start_date' => $start,
        'end_date' => $end,
        'is_active' => true,
        'review_status' => 'approved',
    ]);
}

beforeEach(function () {
    Cache::flush();
    Carbon::setTestNow('2026-06-01 12:00:00');
});

it('liefert nur Ereignisse, die sich mit dem Zeitraum überschneiden', function () {
    activePeriodEvent('Läuft in die Reise hinein', '2026-05-01', '2026-07-20');
    activePeriodEvent('Ohne Enddatum', '2026-05-01', null);
    activePeriodEvent('Beginnt während der Reise', '2026-07-25', '2026-08-30');
    activePeriodEvent('Endet vor der Reise', '2026-05-01', '2026-07-14');
    activePeriodEvent('Beginnt nach der Reise', '2026-07-30', null);

    $response = $this->withToken(activePeriodToken())
        ->getJson('/api/v1/events?active_from=2026-07-15&active_to=2026-07-29');

    $response->assertOk()->assertJsonPath('meta.total', 3);
    expect(collect($response->json('data'))->pluck('title')->all())
        ->toEqualCanonicalizing(['Läuft in die Reise hinein', 'Ohne Enddatum', 'Beginnt während der Reise']);
});

it('liefert für einen Stichtag die an diesem Tag aktiven Ereignisse', function () {
    activePeriodEvent('Aktiv am Stichtag', '2026-07-01', '2026-07-15');
    activePeriodEvent('Endet am Vortag', '2026-07-01', '2026-07-14');

    $response = $this->withToken(activePeriodToken())
        ->getJson('/api/v1/events?active_from=2026-07-15&active_to=2026-07-15');

    $response->assertOk()->assertJsonPath('meta.total', 1)
        ->assertJsonPath('data.0.title', 'Aktiv am Stichtag');
});

it('lehnt ein active_to vor active_from ab', function () {
    $this->withToken(activePeriodToken())
        ->getJson('/api/v1/events?active_from=2026-07-15&active_to=2026-07-01')
        ->assertUnprocessable()
        ->assertJsonValidationErrors('active_to');
});
