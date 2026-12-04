<?php

namespace App\Support;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;

/**
 * Letzter Erfolg und letzter Fehler je KI-Anbieter (Claude, Gemini) – aus
 * echten Suchen und dem Verbindungstest. System › KI zeigt daran, ob etwa
 * das Kontingent erschoepft ist und wann es wieder gehen sollte.
 */
class AiProviderStatus
{
    public const KIND_QUOTA = 'quota';

    public const KIND_KEY = 'key';

    public const KIND_CREDIT = 'credit';

    public const KIND_PERMISSION = 'permission';

    public const KIND_OVERLOADED = 'overloaded';

    public const KIND_OTHER = 'other';

    public const KIND_LABELS = [
        self::KIND_QUOTA => 'Kontingent erschöpft',
        self::KIND_KEY => 'Schlüssel ungültig',
        self::KIND_CREDIT => 'Guthaben aufgebraucht',
        self::KIND_PERMISSION => 'Keine Berechtigung',
        self::KIND_OVERLOADED => 'Anbieter gestört',
        self::KIND_OTHER => 'Fehler',
    ];

    public static function recordSuccess(string $provider, ?string $model): void
    {
        $status = self::get($provider);
        $status['last_success'] = ['at' => now()->toIso8601String(), 'model' => $model];

        Cache::forever(self::key($provider), $status);
    }

    /**
     * @param  string|null  $retryAt  ISO-Zeitpunkt, ab dem es wieder gehen sollte
     */
    public static function recordError(string $provider, ?string $model, string $kind, string $message, ?string $retryAt = null, ?string $scope = null): void
    {
        $status = self::get($provider);
        $status['last_error'] = [
            'at' => now()->toIso8601String(),
            'model' => $model,
            'kind' => $kind,
            'message' => mb_substr($message, 0, 1000),
            'retry_at' => $retryAt,
            'scope' => $scope,
        ];

        Cache::forever(self::key($provider), $status);
    }

    /**
     * @return array{last_success?: array{at: string, model: ?string}, last_error?: array{at: string, model: ?string, kind: string, message: string, retry_at: ?string, scope: ?string}}
     */
    public static function get(string $provider): array
    {
        $status = Cache::get(self::key($provider));

        return is_array($status) ? $status : [];
    }

    /**
     * Der letzte Fehler, wenn er juenger ist als der letzte Erfolg – also
     * vermutlich noch besteht.
     *
     * @return array{at: string, model: ?string, kind: string, message: string, retry_at: ?string, scope: ?string}|null
     */
    public static function currentError(string $provider): ?array
    {
        $status = self::get($provider);
        $error = $status['last_error'] ?? null;

        if (! $error) {
            return null;
        }

        $success = $status['last_success']['at'] ?? null;

        if ($success && Carbon::parse($success)->gte(Carbon::parse($error['at']))) {
            return null;
        }

        return $error;
    }

    public static function forget(string $provider): void
    {
        Cache::forget(self::key($provider));
    }

    protected static function key(string $provider): string
    {
        return 'adminv2.ai.provider-status.'.$provider;
    }
}
