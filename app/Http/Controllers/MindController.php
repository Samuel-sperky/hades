<?php

namespace App\Http\Controllers;

use App\Models\Activation;
use App\Models\Edge;
use App\Models\Node;
use App\Services\GraphService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

class MindController extends Controller
{
    /**
     * Graf vedomia pre plátno. ?scope určuje rozsah:
     *   - 'live' (default) — len „živé" uzly: jadro + projekty + spomienky PLUS
     *     skilly, ktoré sa reálne použili (majú aktiváciu 'activate'/'skill-used');
     *   - 'all' — všetky uzly.
     * Hrany sa vždy vracajú len medzi vrátenými uzlami. Listing NEnesie popis
     * (detail ho dotiahne cez /api/nodes/{id}).
     *
     * Výber uzlov a hrán žije v GraphService a je ten istý ako pri externom
     * /api/v1/graph. TVAR už nie (1. 12. 2026): /api/v1/graph drží plný
     * `toApi()` kontrakt, tento endpoint posiela len polia, ktoré plátno číta
     * (`GraphService::leanPayload()`):
     *   - bez parametra — pole objektov; dostane ho aj karta otvorená pred
     *     nasadením, lebo jej nechýba nič, čo číta;
     *   - `?f=2` — stĺpcový tvar, ktorý si pýta nový klient (api.js).
     *
     * ETag je odtlačok stavu grafu (počty + posledné zmeny), nie hash tela, takže
     * zhoda s If-None-Match skončí 304 skôr, než sa graf vôbec postaví.
     * Je slabý (`W/`) zámerne: hovorí „ten istý obsah", nie „tie isté bajty" —
     * a Caddy pri kompresii prepisuje len silné ETagy, slabý nechá na pokoji.
     * `no-cache` neznamená „neukladaj", ale „pred použitím sa opýtaj": prehliadač
     * si telo uloží a pri ďalšom fetchi pošle If-None-Match sám, bez zmeny klienta.
     */
    public function graph(Request $request, GraphService $graph): Response
    {
        $scope = (string) $request->query('scope', 'live');
        $packed = (string) $request->query('f') === (string) GraphService::PACKED_FORMAT;

        $etag = 'W/"'.$graph->fingerprint($scope, $packed).'"';

        $response = $this->etagMatches((string) $request->headers->get('If-None-Match'), $etag)
            ? response()->noContent(Response::HTTP_NOT_MODIFIED)
            : response()->json($graph->leanPayload($scope, $packed));

        $response->headers->set('ETag', $etag);
        $response->headers->set('Cache-Control', 'private, no-cache');

        return $response;
    }

    /**
     * Slabé porovnanie podľa RFC 9110 §8.8.3.2: `W/` sa ignoruje na oboch
     * stranách. Navyše odpúšťa príponu kódovania (`"abc-gzip"`), ktorú k ETagu
     * pripája reverzná proxy pri kompresii — bez toho by 304 po zapnutí gzipu
     * potichu prestala chodiť.
     */
    private function etagMatches(string $ifNoneMatch, string $etag): bool
    {
        if ($ifNoneMatch === '') {
            return false;
        }

        $opaque = fn (string $tag): string => (string) preg_replace('/-(gzip|br|zstd)$/', '', $tag);

        preg_match('/"([^"]*)"/', $etag, $own);
        preg_match_all('/"([^"]*)"/', $ifNoneMatch, $sent);

        return in_array($opaque($own[1] ?? ''), array_map($opaque, $sent[1]), true);
    }

    public function stats(): JsonResponse
    {
        $byType = Node::select('type', DB::raw('COUNT(*) as count'))
            ->groupBy('type')->pluck('count', 'type');

        $byArea = Node::select('area_id', DB::raw('COUNT(*) as count'))
            ->whereNotNull('area_id')
            ->groupBy('area_id')->pluck('count', 'area_id');

        $topNodes = Node::where('type', '!=', 'core')
            ->orderByDesc('strength')
            ->limit(8)
            ->get()
            ->map(fn (Node $node) => [
                'id' => $node->id,
                'label' => $node->label,
                'type' => $node->type,
                'strength' => (float) $node->strength,
            ]);

        $growth = Activation::select(
            DB::raw('DATE(created_at) as day'),
            DB::raw('COUNT(*) as count'),
        )
            ->where('created_at', '>=', now()->subDays(30))
            ->groupBy('day')
            ->orderBy('day')
            ->get();

        $weekAgo = now()->subDays(7);

        return response()->json([
            'state' => $this->state(),
            'totals' => [
                'nodes' => Node::count(),
                'edges' => Edge::count(),
                'activations' => Activation::count(),
                'skills' => Node::where('type', 'skill')->count(),
                'sessions' => Node::where('source', 'session')->count(),
            ],
            'week' => [
                'new_nodes' => Node::where('created_at', '>=', $weekAgo)->whereNull('source')->count(),
                'new_sessions' => Node::where('created_at', '>=', $weekAgo)->where('source', 'session')->count(),
                'activations' => Activation::where('created_at', '>=', $weekAgo)->count(),
            ],
            'by_type' => $byType,
            'by_area' => $byArea,
            'top_nodes' => $topNodes,
            'growth' => $growth,
            'recent_records' => Node::where('source', 'session')
                ->orderByDesc('created_at')->limit(4)
                ->get()
                ->map(fn (Node $n) => [
                    'id' => $n->id,
                    'label' => $n->label,
                    'project' => $n->meta['project'] ?? null,
                    'created_at' => $n->created_at?->toIso8601String(),
                ]),
        ]);
    }

    protected function state(): array
    {
        $lastActivation = Activation::latest('created_at')->first();
        $awake = $lastActivation
            && $lastActivation->created_at->gt(now()->subMinutes(config('hades.awake_minutes')));

        return [
            'awake' => (bool) $awake,
            'last_activity_at' => $lastActivation?->created_at->toIso8601String(),
        ];
    }
}
