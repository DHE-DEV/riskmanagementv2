<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Resources\Api\V1\GtmCountryResource;
use App\Http\Resources\Api\V1\GtmEventResource;
use App\Models\CustomEvent;
use App\Services\CountryLocator;
use App\Services\GtmEventService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\App;
use Illuminate\Validation\Rule;

class GtmApiController extends Controller
{
    public function __construct(
        private GtmEventService $eventService,
        private CountryLocator $countryLocator,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $request->validate([
            'risk_level' => 'nullable|string|in:high,medium,low,info',
            'country' => 'nullable|string|max:255',
            'event_category' => 'nullable|string|max:50',
            'region' => 'nullable|integer',
            'source' => 'nullable|string|max:100',
            'start_date' => 'nullable|date',
            'end_date' => 'nullable|date',
            'active_from' => 'nullable|date',
            'active_to' => 'nullable|date|after_or_equal:active_from',
            'per_page' => 'nullable|integer|min:1|max:100',
            'page' => 'nullable|integer|min:1',
            'lang' => $this->languageRule(),
        ]);

        $locale = $this->applyLanguage($request);
        $perPage = $request->integer('per_page', 25);

        $events = $this->eventService->getActiveEvents(
            priority: $request->input('risk_level'),
            countryCode: $request->input('country'),
            eventTypeCode: $request->input('event_category'),
            regionId: $request->integer('region') ?: null,
            source: $request->input('source'),
            startDate: $request->input('start_date'),
            endDate: $request->input('end_date'),
            activeFrom: $request->input('active_from'),
            activeTo: $request->input('active_to'),
        );

        // Manual pagination on collection
        $page = $request->integer('page', 1);
        $total = $events->count();
        $lastPage = (int) ceil($total / $perPage);
        $paginated = $events->slice(($page - 1) * $perPage, $perPage)->values();

        return response()->json([
            'success' => true,
            'data' => GtmEventResource::collection($paginated),
            'meta' => [
                'current_page' => $page,
                'per_page' => $perPage,
                'total' => $total,
                'last_page' => max($lastPage, 1),
            ],
        ])->header('Content-Language', $locale);
    }

    public function show(Request $request, string $id): JsonResponse
    {
        $request->validate(['lang' => $this->languageRule()]);
        $locale = $this->applyLanguage($request);

        $events = $this->eventService->getActiveEvents();
        $event = $events->firstWhere('uuid', $id);

        if (! $event) {
            return response()->json([
                'success' => false,
                'message' => 'Event not found',
            ], 404);
        }

        return response()->json([
            'success' => true,
            'data' => new GtmEventResource($event),
        ])->header('Content-Language', $locale);
    }

    public function nearby(Request $request): JsonResponse
    {
        $request->validate([
            'code' => 'nullable|required_without_all:latitude,longitude|string|size:3',
            'latitude' => 'nullable|required_without:code|numeric|between:-90,90',
            'longitude' => 'nullable|required_without:code|numeric|between:-180,180',
            'radius' => 'required|numeric|min:1|max:20000',
            'per_page' => 'nullable|integer|min:1|max:100',
            'page' => 'nullable|integer|min:1',
            'lang' => $this->languageRule(),
        ]);

        $locale = $this->applyLanguage($request);
        $location = [];
        // Land des Abfragepunkts - landesweite Ereignisse dieses Landes greifen
        // unabhaengig vom Radius (siehe GtmEventService::filterEventsByRadius).
        $queryCountryId = null;

        if ($request->filled('code')) {
            $code = strtoupper($request->input('code'));
            $airportCode = \App\Models\AirportCode::where('iata_code', $code)->first();

            if (! $airportCode) {
                return response()->json([
                    'success' => false,
                    'message' => 'Unknown 3-letter code: '.$code,
                ], 404);
            }

            $centerLat = (float) $airportCode->latitude_deg;
            $centerLng = (float) $airportCode->longitude_deg;
            // Ueber den Code ist das Land exakt bekannt - keine Geo-Naeherung noetig.
            $queryCountryId = $this->countryLocator->countryIdForAirportCode($code);
            $location = [
                'code' => $code,
                'name' => $airportCode->name,
                'latitude' => $centerLat,
                'longitude' => $centerLng,
                'radius_km' => (float) $request->input('radius'),
            ];
        } else {
            $centerLat = (float) $request->input('latitude');
            $centerLng = (float) $request->input('longitude');
            $location = [
                'latitude' => $centerLat,
                'longitude' => $centerLng,
                'radius_km' => (float) $request->input('radius'),
            ];
        }

        $events = $this->eventService->getEventsNearbyCoordinates(
            latitude: $centerLat,
            longitude: $centerLng,
            radiusKm: (float) $request->input('radius'),
            queryCountryId: $queryCountryId,
        );

        $perPage = $request->integer('per_page', 25);
        $page = $request->integer('page', 1);
        $total = $events->count();
        $lastPage = (int) ceil($total / $perPage);
        $paginated = $events->slice(($page - 1) * $perPage, $perPage)->values();

        return response()->json([
            'success' => true,
            'data' => GtmEventResource::collection($paginated),
            'location' => $location,
            'meta' => [
                'current_page' => $page,
                'per_page' => $perPage,
                'total' => $total,
                'last_page' => max($lastPage, 1),
            ],
        ])->header('Content-Language', $locale);
    }

    public function countriesWithEvents(Request $request): JsonResponse
    {
        $request->validate(['lang' => $this->languageRule()]);
        $locale = $this->applyLanguage($request);

        $countries = $this->eventService->getCountriesWithEventCounts();

        return response()->json([
            'success' => true,
            'data' => GtmCountryResource::collection($countries),
        ])->header('Content-Language', $locale);
    }

    /**
     * Erlaubte Werte für ?lang= (Ausgangssprache und konfigurierte Übersetzungen).
     *
     * @return array<int, mixed>
     */
    private function languageRule(): array
    {
        return ['nullable', 'string', Rule::in(CustomEvent::translationLocales())];
    }

    /**
     * Ausgabesprache setzen: ?lang=, sonst die Ausgangssprache (Deutsch).
     * Accept-Language und Sprach-Cookie gelten für die API bewusst nicht.
     */
    private function applyLanguage(Request $request): string
    {
        $locale = strtolower((string) $request->query('lang', CustomEvent::sourceLocale()));

        App::setLocale($locale);

        return $locale;
    }
}
