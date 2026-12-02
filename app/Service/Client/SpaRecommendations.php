<?php

namespace App\Service\Client;

use App\Http\Resources\NearbySpaResource;
use App\Models\SpaBranch;
use App\Repository\Business\SpaBranchRepository;
use App\Repository\ReviewRepository;
use App\Service\Business\HomeServiceRules;
use App\Support\Branches\BranchClosures;
use App\Support\Branches\BranchHoursCalculator;
use App\Support\Catalog\FacilityCoverage;
use App\Support\Catalog\ServiceKind;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class SpaRecommendations
{
    private const PAGE_SIZE = 20;

    private const FILLER = ['a', 'an', 'and', 'at', 'find', 'focus', 'focusing', 'for', 'i', 'in', 'like',
        'looking', 'me', 'my', 'need', 'on', 'please', 'show', 'some', 'the', 'to', 'want', 'with'];

    public function __construct(private SpaBranchRepository $branches, private ReviewRepository $reviews) {}

    public function search(array $input, Request $request): array
    {
        $query = $input['q'] ?? '';
        $terms = array_values(array_unique(array_diff(self::words($query), self::FILLER)));
        if ($query !== '' && $terms === []) {
            return ['data' => [], 'next_page' => null];
        }

        $type = $input['type'] ?? 'all';
        $budget = $input['budget'] ?? null;
        $openOnly = (bool) ($input['open_now'] ?? false);
        $topOnly = (bool) ($input['top_rated'] ?? false);
        $now = now();
        $branches = $this->branches->publicListings()->where('locality_code', $input['locality'])
            ->with([
                'business', 'coverPhoto', 'schedules',
                'branchServices' => fn ($q) => SpaBranchRepository::publicServices($q)->with('serviceVariant.service'),
            ])->get();
        if (BranchClosures::ready()) {
            $branches->load(['closures' => BranchClosures::upcomingScope()]);
        }
        $branchIds = $branches->modelKeys();
        $coverage = $type === 'home' ? [] : FacilityCoverage::handledByBranch($branchIds);
        $specialties = DB::table('branch_service_specialties')->whereIn('spa_branch_id', $branchIds)
            ->get()->groupBy('spa_branch_id')->map(fn ($rows) => $rows->keyBy('service_id'));

        $matches = [];
        foreach ($branches as $branch) {
            $hours = BranchHoursCalculator::resolve($branch->schedules, $now, $branch->getRelations()['closures'] ?? null);
            unset($hours['weekly']);
            if ($openOnly && ! $hours['is_open_now']) {
                continue;
            }
            $match = $this->bestService($branch, $terms, $type, $budget, $coverage[$branch->id] ?? [], $specialties->get($branch->id, collect()));
            if ($match !== null) {
                $matches[] = ['branch' => $branch, 'hours' => $hours, 'match' => $match];
            }
        }

        $this->reviews->attachRatings(array_column($matches, 'branch'));
        foreach ($matches as &$entry) {
            $branch = $entry['branch'];
            $display = $branch->displaySettings();
            $entry['rating'] = $display['show_reviews'] && $display['show_rating_badge'] ? $branch->rating_avg : null;
        }
        unset($entry);
        if ($topOnly) {
            $matches = array_values(array_filter($matches, fn ($entry) => $entry['rating'] !== null && $entry['rating'] >= 4.5));
        }

        usort($matches, fn ($a, $b) => [$b['match']['relevance'], $b['match']['specialty'], $b['rating'] ?? 0,
            $b['rating'] === null ? 0 : $b['branch']->rating_count, $b['hours']['is_open_now']]
            <=> [$a['match']['relevance'], $a['match']['specialty'], $a['rating'] ?? 0,
                $a['rating'] === null ? 0 : $a['branch']->rating_count, $a['hours']['is_open_now']]
            ?: strcasecmp($a['branch']->business->business_name, $b['branch']->business->business_name)
            ?: $a['branch']->id <=> $b['branch']->id);

        $page = (int) ($input['page'] ?? 1);
        $rows = array_slice($matches, ($page - 1) * self::PAGE_SIZE, self::PAGE_SIZE);

        return [
            'data' => array_map(function ($entry) use ($request) {
                $match = $entry['match'];
                unset($match['relevance']);

                return ['branch' => array_replace((new NearbySpaResource($entry['branch']))->resolve($request), $entry['hours']), 'service' => $match];
            }, $rows),
            'next_page' => $page * self::PAGE_SIZE < count($matches) ? $page + 1 : null,
        ];
    }

    private function bestService(SpaBranch $branch, array $terms, string $type, ?string $budget, array $coverage, Collection $specialties): ?array
    {
        $best = null;
        $bestOrder = null;
        $homeEnabled = null;
        foreach ($branch->branchServices as $row) {
            $variant = $row->serviceVariant;
            $service = $variant->service;
            $kind = ServiceKind::of($service->service_type);
            $home = $variant->service_location === HomeServiceRules::HOME;
            if (($type === 'home' && ! $home) || ($type === 'facility' && ($home || $kind !== ServiceKind::FACILITY))
                || ! FacilityCoverage::offers($kind, $service->id, $coverage)) {
                continue;
            }

            $price = (float) ($row->custom_price ?? $variant->price);
            if (! self::withinBudget($price, $budget)) {
                continue;
            }

            $name = self::words($service->name);
            $remaining = array_diff($terms, $name);
            if ($remaining && array_diff($remaining, self::words($service->description ?? ''))) {
                continue;
            }
            if ($home && (! $service->home_service_available || ! ServiceKind::canGoHome($kind)
                || ! ($homeEnabled ??= HomeServiceRules::offer($branch)['enabled']))) {
                continue;
            }

            $relevance = $remaining ? 1 : 2;
            if ($terms && $terms === array_values(array_diff($name, self::FILLER))) {
                $relevance = 3;
            }
            $specialty = $specialties->has($service->id);
            $order = [$relevance, $specialty, ! $home, -$price, -$variant->duration_minutes, -$variant->id];
            if ($bestOrder !== null && $order <= $bestOrder) {
                continue;
            }
            $bestOrder = $order;
            $best = [
                'uuid' => $service->uuid,
                'variant_uuid' => $variant->uuid,
                'name' => $service->name,
                'price' => $price,
                'duration_minutes' => (int) $variant->duration_minutes,
                'open_stay' => $service->isOpenStay(),
                'type' => $kind,
                'home_service' => $home,
                'specialty' => $specialty,
                'relevance' => $relevance,
            ];
        }

        return $best;
    }

    private static function words(string $value): array
    {
        $text = Str::ascii(html_entity_decode(strip_tags($value), ENT_QUOTES | ENT_HTML5, 'UTF-8'));

        return preg_split('/[^a-z0-9]+/', strtolower($text), flags: PREG_SPLIT_NO_EMPTY);
    }

    private static function withinBudget(float $price, ?string $budget): bool
    {
        return match ($budget) {
            'under_500' => $price < 500,
            '500_to_1000' => $price >= 500 && $price <= 1000,
            'over_1000' => $price > 1000,
            default => true,
        };
    }
}
