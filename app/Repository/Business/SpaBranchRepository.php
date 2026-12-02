<?php

namespace App\Repository\Business;

use App\Enums\AppointmentStatus;
use App\Enums\OperatingStatus;
use App\Enums\StaffStatus;
use App\Enums\VerificationStatus;
use App\Models\BranchPackage;
use App\Models\BranchService;
use App\Models\SpaBranch;
use App\Models\Staff;
use App\Service\Business\MarketplaceReadiness;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

class SpaBranchRepository
{
    public function publicListings(): Builder
    {
        return MarketplaceReadiness::scope(SpaBranch::query()
            ->where('verification_status', VerificationStatus::Verified->value)
            ->where('operating_status', OperatingStatus::Active->value)
            ->where('listing_visible', true)
            ->whereNotNull('latitude')
            ->whereNotNull('longitude'));
    }

    // Backs GET /spas/nearby — only branches a client should ever be able to
    // browse to (Verified + Active, with a pin actually set). Distance is
    // computed in SQL via the Haversine formula so ordering/filtering by it
    // doesn't require pulling every branch into PHP first.
    //
    // Nothing is cut off by distance: a branch far away still comes back, at the
    // bottom of the list (nearest first), so a client never misses a spa just
    // because it is outside some radius. Only $limit caps the list.
    public function nearby(float $lat, float $lng, int $limit): Collection
    {
        $withDistance = $this->publicListings()
            ->select('spa_branches.*')
            ->selectRaw(
                '(6371 * acos(least(1, greatest(-1,
                    cos(radians(?)) * cos(radians(latitude)) * cos(radians(longitude) - radians(?))
                    + sin(radians(?)) * sin(radians(latitude))
                )))) as distance_km',
                [$lat, $lng, $lat]
            );

        // The extra relations feed Explore's filters (open now, category,
        // starting price) and are constrained exactly like the branch-detail
        // lookups below, so a browse card can't advertise a service or price
        // the details screen then doesn't list. Eager-loaded, so a page of up
        // to 50 branches is still a fixed handful of queries.
        return SpaBranch::query()
            ->fromSub($withDistance, 'spa_branches')
            ->with([
                'business',
                'schedules',
                'coverPhoto',
                'branchServices' => fn ($q) => self::publicServices($q)->with('serviceVariant.service'),
                'branchPackages' => fn ($q) => self::publicPackages($q)->with('package'),
            ])
            ->orderBy('distance_km')
            ->limit($limit)
            ->get()
            ->each(fn (SpaBranch $branch) => self::hidePackagesOffPlan($branch));
    }

    // A client's saved spas (GET /client/favorites): same public guard and
    // eager loads as nearby(), so the favorites list renders with the same
    // card as Explore. A favorite whose branch has since been suspended or
    // unlisted — or stopped being bookable (MarketplaceReadiness) — simply
    // drops out rather than 404ing the whole list.
    public function publicByIds(array $ids): Collection
    {
        return MarketplaceReadiness::scope(SpaBranch::query())
            ->whereIn('id', $ids)
            ->where('verification_status', VerificationStatus::Verified->value)
            ->where('operating_status', OperatingStatus::Active->value)
            ->where('listing_visible', true)
            ->with([
                'business',
                'schedules',
                'coverPhoto',
                'branchServices' => fn ($q) => self::publicServices($q)->with('serviceVariant.service'),
                'branchPackages' => fn ($q) => self::publicPackages($q)->with('package'),
            ])
            ->get()
            ->each(fn (SpaBranch $branch) => self::hidePackagesOffPlan($branch));
    }

    // Backs GET /spas/{uuid} — same Verified+Active+listed guard as nearby(), and
    // 404s (not 403s) for anything that doesn't match, matching the
    // anti-enumeration posture of findByUuidForBranches below: a stranger
    // can't tell "wrong uuid" apart from "real branch, just not public yet".
    // $with: the spa page needs photos; slots, reviews and favorites don't,
    // and every relation is another round trip to the database.
    public function publicFindByUuid(string $uuid, array $with = ['business', 'schedules', 'coverPhoto', 'photos']): SpaBranch
    {
        return SpaBranch::where('uuid', $uuid)
            ->where('verification_status', VerificationStatus::Verified->value)
            ->where('operating_status', OperatingStatus::Active->value)
            ->where('listing_visible', true)
            ->with($with)
            ->firstOrFail();
    }

    // Only services the owner has both kept active business-wide (Service)
    // and turned on for this specific branch (BranchService.is_available) —
    // either flag off means a stranger shouldn't see it as bookable here.
    public function publicServicesForBranch(int $branchId): Collection
    {
        return self::publicServices(BranchService::where('spa_branch_id', $branchId))
            ->with(\App\Models\Service::hasParts() ? ['serviceVariant.service.parts'] : ['serviceVariant.service'])
            ->get();
    }

    // Same active-at-both-levels guard as publicServicesForBranch, for
    // packages.
    public function publicPackagesForBranch(int $branchId): Collection
    {
        // A plan without packages offers none, whatever the branch has set.
        $businessId = (int) SpaBranch::whereKey($branchId)->value('spa_business_id');
        if (! \App\Support\AppCache::planAllows($businessId, 'package_access')) {
            return new \Illuminate\Database\Eloquent\Collection;
        }

        return self::publicPackages(BranchPackage::where('spa_branch_id', $branchId))
            ->with(\App\Models\Package::contents('package.'))
            ->get();
    }

    // The "a stranger may see this" rule for branch services and packages,
    // shared by the branch-detail lookups above and nearby()'s eager loads
    // so the two can't disagree. Takes and returns a query builder (or a
    // relation's), since nearby() applies it inside a `with()` constraint.
    // MarketplaceReadiness uses them too, for "has something to book".
    public static function publicServices($query)
    {
        return $query
            ->where('is_available', true)
            ->whereHas('serviceVariant.service', fn ($q) => $q->where('is_active', true));
    }

    // A browse card never advertises a package (or a "from" price that comes
    // from one) when the business's plan doesn't include packages. The plan
    // answer is cached per business (AppCache), so this is no query once warm.
    private static function hidePackagesOffPlan(SpaBranch $branch): void
    {
        if ($branch->relationLoaded('branchPackages') && ! \App\Support\AppCache::planAllows((int) $branch->spa_business_id, 'package_access')) {
            $branch->setRelation('branchPackages', new \Illuminate\Database\Eloquent\Collection);
        }
    }

    public static function publicPackages($query)
    {
        return $query
            ->where('is_available', true)
            ->whereHas('package', fn ($q) => $q->where('is_active', true));
    }

    // Only the fields needed by the public booking roster and availability lookup.
    //
    // `id` rides along unemitted: it never reaches a response (both consuming
    // resources list their keys explicitly), but
    // SpaBranchService::publicTherapistAvailability needs it to look each
    // therapist's shifts and bookings up, and a partial select leaves it null
    // rather than erroring.
    public function publicTherapistsForBranch(int $branchId): Collection
    {
        return Staff::where('spa_branch_id', $branchId)
            ->where('role', 'therapist')
            ->where('status', StaffStatus::Active->value)
            ->get(array_merge(
                ['id', 'uuid', 'first_name', 'last_name', 'role', 'gender'],
                Staff::hasSpecialties() ? ['specialties'] : [],
                Staff::hasHomeService() ? ['home_service_available'] : [],
            ));
    }

    // Scoped to a specific set of branch ids — what listSpaBranch() actually
    // uses now (via SpaBusinessRepository::branchesForUser), since a manager
    // must only ever see their own single branch, not the whole business's
    // like paginateForBusiness() above returns.
    //
    // Each branch carries what its card shows: how many people work there
    // (anyone not terminated), how many rooms it has, and its manager's name.
    // Counted in the same query rather than loaded, so a list of branches
    // stays one round trip. The week's hours come along too (one query for
    // every branch), instead of the page asking per branch afterwards.
    //
    // And how it is doing (the "This month" strip): this month's visits,
    // finished ones, what those came to and how many clients they were, the
    // same takings last month, and today's visits. Each is a subquery of the
    // same query. Dates are the spa's (app timezone).
    public function paginateForBranches(array $spaBranchIds, int $perPage = 15)
    {
        $monthStart = now()->startOfMonth()->toDateString();
        $today = now()->toDateString();
        $lastStart = now()->startOfMonth()->subMonthNoOverflow()->toDateString();
        $lastEnd = now()->startOfMonth()->subDay()->toDateString();
        $visits = fn () => \App\Models\Appointment::query()->whereColumn('spa_branch_id', 'spa_branches.id');
        $kept = fn ($q) => $q->whereNotIn('status', [AppointmentStatus::Cancelled->value, AppointmentStatus::NoShow->value]);

        return SpaBranch::whereIn('id', $spaBranchIds)
            ->addSelect([
                'month_visits' => $kept($visits()->selectRaw('count(*)')->whereBetween('appointment_date', [$monthStart, $today])),
                'month_completed' => $visits()->selectRaw('count(*)')->where('status', AppointmentStatus::Completed->value)->whereBetween('appointment_date', [$monthStart, $today]),
                'month_revenue' => $visits()->selectRaw('coalesce(sum(total_amount), 0)')->where('status', AppointmentStatus::Completed->value)->whereBetween('appointment_date', [$monthStart, $today]),
                'month_clients' => $visits()->selectRaw('count(distinct client_id)')->where('status', AppointmentStatus::Completed->value)->whereBetween('appointment_date', [$monthStart, $today]),
                'last_month_revenue' => $visits()->selectRaw('coalesce(sum(total_amount), 0)')->where('status', AppointmentStatus::Completed->value)->whereBetween('appointment_date', [$lastStart, $lastEnd]),
                'today_visits' => $kept($visits()->selectRaw('count(*)')->where('appointment_date', $today)),
            ])
            ->with(\App\Support\Branches\BranchClosures::ready()
                ? ['schedules', 'closures' => \App\Support\Branches\BranchClosures::upcomingScope()]
                : ['schedules'])
            ->withCount([
                'staff' => fn ($query) => $query->where('status', '!=', StaffStatus::Terminated->value),
                'facilities',
            ])
            // Whether it has ever had a booking (cancelled and removed ones too): a
            // branch with a history can't be deleted, only deactivated (deleteSpaBranch).
            ->addSelect(['has_bookings' => \App\Models\Appointment::withTrashed()
                ->selectRaw('1')
                ->whereColumn('spa_branch_id', 'spa_branches.id')
                ->limit(1),
            ])
            ->addSelect(['manager_name' => \App\Models\Staff::query()
                ->selectRaw("concat(first_name, ' ', last_name)")
                ->whereColumn('spa_branch_id', 'spa_branches.id')
                ->where('role', 'manager')
                ->whereIn('status', [StaffStatus::Active->value, StaffStatus::OnLeave->value])
                ->orderBy('id')
                ->limit(1),
            ])
            ->latest()
            ->paginate($perPage);
    }

    public function create(array $payload)
    {
        return SpaBranch::create($payload);
    }

    public function findByUuid(string $uuid)
    {
        return SpaBranch::where('uuid', $uuid)->firstOrFail();
    }

    // Scoped lookup used by show/update/destroy — 404s instead of returning
    // another business's branch just because its uuid was guessed/known.
    public function findByUuidForBusiness(string $uuid, int $spaBusinessId, bool $lock = false): SpaBranch
    {
        return SpaBranch::where('uuid', $uuid)
            ->where('spa_business_id', $spaBusinessId)
            ->when($lock, fn ($query) => $query->lockForUpdate())
            ->firstOrFail();
    }

    // Same guard as findByUuidForBusiness, scoped to specific branch ids —
    // what getSpaBranch() (the only manager-reachable single-branch lookup;
    // create/update/delete stay owner-only per routes/api.php) uses now, so
    // a manager 404s outside their own branch instead of being able to view
    // any branch in the business.
    public function findByUuidForBranches(string $uuid, array $spaBranchIds)
    {
        return SpaBranch::where('uuid', $uuid)
            ->whereIn('id', $spaBranchIds)
            ->firstOrFail();
    }

    public function update(string $uuid, array $payload)
    {
        $model = $this->findByUuid($uuid);
        $model->update($payload);
        return $model;
    }

    public function delete(string $uuid)
    {
        $model = $this->findByUuid($uuid);
        return $model->delete();
    }
}
