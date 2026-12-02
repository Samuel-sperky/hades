<?php

namespace App\Http\Middleware\Concerns;

use Illuminate\Http\Request;

/**
 * Po overení odstráni `?token=` z požiadavky, aby ho nič ďalšie nevidelo.
 *
 * Token v adrese je cena za klientov, ktorí nevedia poslať hlavičku (connectory
 * appky Claude, jednorazové odomknutie UI). Guard ho potrebuje presne raz — na
 * porovnanie. Všetko za guardom ho už len môže niekam zapísať: `fullUrl()` v
 * debug stránke a v JSON chybe, kontext výnimky v `laravel.log`, budúci riadok
 * `Log::info($request->fullUrl())`. Zmerané 1. 12. 2026: v 46 MB logu nie je
 * hodnota tokenu ani raz a `php artisan serve` vypisuje len cestu bez query —
 * toto drží ten stav aj pre kód, ktorý ešte nie je napísaný.
 *
 * Čistí sa query bag aj `QUERY_STRING` a `REQUEST_URI` (z nich skladá Laravel
 * `fullUrl()` a Symfony `getUri()`). Čo sa NEDÁ vyčistiť odtiaľto: access log
 * čohokoľvek PRED appkou (ngrok inspector, prípadný access log Caddy) a
 * konfigurácia klienta — preto je odporúčaná cesta hlavička (docs/BEZPECNOST.md §3.1).
 */
trait ForgetsQueryToken
{
    protected function forgetQueryToken(Request $request, string $key = 'token'): void
    {
        if (! $request->query->has($key)) {
            return;
        }

        $request->query->remove($key);

        $query = http_build_query($request->query->all(), '', '&', PHP_QUERY_RFC3986);
        $path = explode('?', (string) $request->server->get('REQUEST_URI', ''), 2)[0];

        $request->server->set('QUERY_STRING', $query);
        $request->server->set('REQUEST_URI', $path.($query === '' ? '' : '?'.$query));
    }
}
