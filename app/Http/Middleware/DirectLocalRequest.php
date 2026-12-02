<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\IpUtils;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * „Prišla táto požiadavka PRIAMO z tohto počítača, alebo cez proxy / tunel?"
 *
 * Prečo to treba rozlišovať v kóde: `.env` má `APP_ENV=local` a `APP_DEBUG=true`
 * (vývojový stroj), ale tá istá appka je zároveň dostupná z internetu cez
 * ngrok → Caddy (:8095) → app:8080. Debug stránka Laravelu ukazuje stack trace,
 * cesty na disku, SQL dopyty a hlavičky požiadavky — a medzi nimi aj
 * `X-Hades-Ui-Token`, ktorý Caddy na verejnej ceste vkladá sám. Jedna chyba
 * 500 cez tunel by teda vydala token UI okruhu. Vypnúť debug v `.env` by
 * to vyriešilo za cenu slepého lokálneho vývoja; toto pravidlo nechá debug len
 * tomu, kto sedí pri stroji.
 *
 * Priama požiadavka musí splniť VŠETKY tri podmienky (fail-closed — čokoľvek
 * neisté sa berie ako tunel):
 *
 *  1. Nenesie žiadnu hlavičku, ktorú pridáva proxy. Caddy `reverse_proxy` vždy
 *     nastaví `X-Forwarded-For/-Proto/-Host` a klient ich cez neho nevie
 *     odstrániť; agent ngroku ich pridáva tiež (pre prípad, že by tunel raz
 *     mieril rovno na 8080 bez Caddy).
 *  2. `Host` je lokálne meno (`localhost`, `127.0.0.1`, `::1`). Cez tunel je to
 *     doména ngroku — tú útočník nezmení, lebo podľa nej ngrok smeruje.
 *  3. `REMOTE_ADDR` je loopback alebo súkromný rozsah. Vnútri kontajnera NIE JE
 *     lokálny klient `127.0.0.1`, ale brána docker siete (zmerané 1. 12. 2026:
 *     172.19.0.1; Caddy je 172.19.0.2) — preto súkromný rozsah, nie len loopback,
 *     a preto táto podmienka sama nestačí a rozhoduje bod 1.
 *
 * Číta sa surové `REMOTE_ADDR` a surové hlavičky, nie `$request->ip()`: appka
 * nemá dôveryhodné proxy, a keby ich raz dostala, `ip()` by začalo vracať
 * adresu z `X-Forwarded-For`, teda hodnotu od klienta.
 *
 * Trieda je zároveň middleware: trasa, ktorá má existovať len pre lokálny
 * vývoj (`POST /debug/snapshot`), cez tunel odpovie 404.
 */
final class DirectLocalRequest
{
    /** Hlavičky, ktoré do požiadavky pridáva proxy alebo tunel (malými písmenami). */
    private const FORWARDING_HEADERS = [
        'x-forwarded-for',
        'x-forwarded-host',
        'x-forwarded-proto',
        'x-forwarded-port',
        'x-forwarded-prefix',
        'x-real-ip',
        'x-original-forwarded-for',
        'forwarded',
        'via',
        'true-client-ip',
        'cf-connecting-ip',
    ];

    /** Predpony hlavičiek tunelov (ngrok, Cloudflare Tunnel). */
    private const FORWARDING_PREFIXES = ['ngrok-', 'cf-', 'cdn-'];

    /** Mená, pod ktorými sa appka otvára priamo na tomto stroji. */
    private const LOCAL_HOSTS = ['localhost', '127.0.0.1', '::1', '[::1]'];

    /**
     * Adresy, z ktorých môže prísť lokálny klient: loopback a súkromné siete
     * (brána docker siete). Vlastný zoznam, nie `IpUtils::isPrivateIp()` — ten
     * ráta za „súkromné" aj dokumentačné rozsahy, 6to4, NAT64 a IPv4 zabalené
     * v IPv6 (`::ffff:a.b.c.d`), teda adresy, ktoré si vie vzdialený klient
     * pripísať sám (test `SecurityDebugExposureTest` to zachytil).
     */
    private const LOCAL_RANGES = [
        '127.0.0.0/8',
        '10.0.0.0/8',
        '172.16.0.0/12',
        '192.168.0.0/16',
        '::1/128',
        'fc00::/7',
    ];

    public static function matches(Request $request): bool
    {
        foreach (self::FORWARDING_HEADERS as $header) {
            if ($request->headers->has($header)) {
                return false;
            }
        }

        foreach ($request->headers->keys() as $name) {
            foreach (self::FORWARDING_PREFIXES as $prefix) {
                if (str_starts_with(strtolower((string) $name), $prefix)) {
                    return false;
                }
            }
        }

        try {
            $host = strtolower($request->getHost());
        } catch (Throwable) {
            // `getHost()` hádže na nezmyselný `Host` — to nie je lokálny prehliadač
            return false;
        }

        if (! in_array($host, self::LOCAL_HOSTS, true)) {
            return false;
        }

        $remote = (string) $request->server->get('REMOTE_ADDR', '');

        return $remote !== ''
            && filter_var($remote, FILTER_VALIDATE_IP) !== false
            && IpUtils::checkIp($remote, self::LOCAL_RANGES);
    }

    public function handle(Request $request, Closure $next): Response
    {
        // 404, nie 403: cez tunel sa trasa tvári, že neexistuje
        abort_unless(self::matches($request), 404);

        return $next($request);
    }
}
