<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\EsiToken;
use Illuminate\Http\Client\Events\ResponseReceived;
use Illuminate\Support\Facades\Log;

/**
 * 1 Jan 2027: the ESI package throws a pilot's login away whenever EVE doesn't renew it, also when
 * EVE's login server is only having trouble (5xx, too many requests). Then everybody who was online
 * during an outage had to log in again. Only a real refusal (400, 401: revoked, password changed)
 * may take a login; EsiToken asks here before it goes.
 */
final class EveLoginOutage
{
    private const string LOGIN_HOST = 'login.eveonline.com';

    /** EVE's own "this login is no good". */
    private const array REFUSED = [400, 401];

    /** The package deletes right after the answer: nothing later is held back. */
    private const int SECONDS = 5;

    /** @var array{token: string, at: int}|null the login that couldn't be renewed just now */
    private static ?array $notRenewed = null;

    public static function heard(ResponseReceived $event): void
    {
        if (parse_url($event->request->url(), PHP_URL_HOST) !== self::LOGIN_HOST) {
            return;
        }
        $token = $event->request->data()['refresh_token'] ?? null;
        $outage = $event->response->failed() && ! in_array($event->response->status(), self::REFUSED, true);
        self::$notRenewed = $outage && is_string($token) ? ['token' => $token, 'at' => now()->getTimestamp()] : null;
    }

    /** Whether this login is only being deleted because EVE's login server has trouble. */
    public static function keeps(EsiToken $token): bool
    {
        if (self::$notRenewed === null || self::$notRenewed['token'] !== ($token->getAttributes()['refresh_token'] ?? null) || now()->getTimestamp() - self::$notRenewed['at'] > self::SECONDS) {
            return false;
        }
        self::$notRenewed = null;
        Log::info(sprintf('EVE couldn\'t renew the login #%d just now: kept for the next try', $token->id));

        return true;
    }
}
