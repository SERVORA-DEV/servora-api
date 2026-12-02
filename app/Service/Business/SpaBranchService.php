<?php

namespace App\Service\Business;

use App\Enums\AppointmentStatus;
use App\Enums\BillingStatus;
use App\Enums\OperatingStatus;
use App\Enums\VerificationStatus;
use App\Exceptions\NotFound;
use App\Http\Resources\BranchDetailResource;
use App\Http\Resources\Client\PublicReviewResource;
use App\Http\Resources\NearbySpaResource;
use App\Http\Resources\PublicTherapistAvailabilityResource;
use App\Http\Resources\SpaBranchResource;
use App\Models\Appointment;
use App\Models\Billing;
use App\Models\Package;
use App\Models\ServiceVariant;
use App\Models\SpaBranch;
use App\Models\SpaBranchPhoto;
use App\Models\SpaBusiness;
use App\Models\User;
use App\Repository\AuditLogRepository;
use App\Repository\Business\SpaBranchRepository;
use App\Repository\Business\StaffServiceRepository;
use App\Repository\ReviewRepository;
use App\Repository\SpaBusinessRepository;
use App\Repository\System\AdminUsersRepository;
use App\Service\Client\BookingPolicy;
use App\Service\Client\BookingSlotService;
use App\Service\Notifications\NotificationService;
use App\Service\Subscription\PlanFitService;
use App\Service\Uploads\DocumentUploadService;
use App\Service\Uploads\ImageUploadService;
use App\Support\AppCache;
use App\Support\Branches\BranchClosures;
use App\Support\Branches\BranchHoursCalculator;
use App\Support\Branches\ContactEmail;
use App\Support\Branches\PhilippineLocalities;
use App\Support\Catalog\ServiceKind;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class SpaBranchService
{
    public function __construct(
        private SpaBranchRepository $spaBranchRepository,
        private SpaBusinessRepository $spaBusinessRepository,
        private AdminUsersRepository $adminUsersRepository,
        private AuditLogRepository $auditLogRepository,
        private NotificationService $notificationService,
        private ImageUploadService $imageUploadService,
        private DocumentUploadService $documentUploadService,
        private AppointmentAvailabilityService $availabilityService,
        private ManagerChangeNotifier $managerChanges,
        private PlanFitService $planFit,
    ) {}

    // Backs GET /spas/nearby — public, no auth. The list is every bookable branch,
    // nearest first and the farthest last: radius_km is still accepted (older app
    // versions send it) but no longer cuts anything off. limit is clamped rather
    // than trusted as-is so a caller can't force an unbounded response.
    public function nearby(float $lat, float $lng, ?float $radiusKm, ?int $limit)
    {
        $limit = min(max($limit ?? 20, 1), 200);

        // Cached for 2 minutes per ~100 m of location (AppCache). Any change
        // to any listed spa bumps the marketplace version, so edits show up
        // at once. Open-now is recomputed on every request below.
        $key = sprintf('nearby:%.3f:%.3f:%d:m%d', $lat, $lng, $limit, AppCache::version('marketplace'));
        $cached = AppCache::remember($key, 120, function () use ($lat, $lng, $limit) {
            // The query already keeps only bookable branches (MarketplaceReadiness).
            $branches = $this->spaBranchRepository->nearby($lat, $lng, $limit);
            app(ReviewRepository::class)->attachRatings($branches);
            if (BranchClosures::ready() && $branches->isNotEmpty()) {
                $branches->load(['closures' => BranchClosures::upcomingScope()]);
            }

            return [
                'data' => NearbySpaResource::collection($branches)->resolve(request()),
                'schedules' => $branches->map(fn ($b) => $b->relationLoaded('schedules') ? $b->schedules : null)->all(),
                'closures' => $branches->map(fn ($b) => $b->relationLoaded('closures') ? $b->closures : null)->all(),
            ];
        });

        $now = Carbon::now();
        $data = $cached['data'];
        foreach ($data as $i => $row) {
            $schedules = $cached['schedules'][$i] ?? null;
            if ($schedules !== null) {
                $hours = BranchHoursCalculator::resolve($schedules, $now, $cached['closures'][$i] ?? null);
                $data[$i]['is_open_now'] = $hours['is_open_now'];
                $data[$i]['opens_at'] = $hours['opens_at'];
                $data[$i]['closes_at'] = $hours['closes_at'];
            }
        }

        return response()->json(['data' => $data]);
    }

    // Backs GET /spas/{uuid} — public, no auth. publicFindByUuid() 404s for
    // anything not Verified+Active before we ever look up its services/
    // packages/therapists.
    public function publicShow(string $uuid)
    {
        // The page is the same for every visitor, so it's cached (AppCache)
        // under the business's version: any change the owner makes to the
        // branch, catalog, staff, programs or settings — or a new review —
        // gives it a new key. Opening hours' "open now" is recomputed per
        // request.
        $businessId = AppCache::remember("branch:{$uuid}:biz", 86400,
            fn () => DB::table('spa_branches')->where('uuid', $uuid)->value('spa_business_id'));
        if (! $businessId) {
            $this->spaBranchRepository->publicFindByUuid($uuid); // 404s

            return null;
        }

        $cached = AppCache::remember("spa:{$uuid}:v".AppCache::businessVersion($businessId), 600, function () use ($uuid) {
            $branch = $this->spaBranchRepository->publicFindByUuid($uuid);
            app(ReviewRepository::class)->attachRatings([$branch]);

            $services = $this->spaBranchRepository->publicServicesForBranch($branch->id);
            $packages = $this->spaBranchRepository->publicPackagesForBranch($branch->id);
            // Branch Settings → Marketplace → Show therapist profiles, or the
            // booking rule Client Can Choose Staff, off: the roster stays
            // private and the app offers no picker.
            $therapists = BookingPolicy::clientMayChooseTherapist($branch)
                ? $this->spaBranchRepository->publicTherapistsForBranch($branch->id)
                : collect();

            return [
                'data' => (new BranchDetailResource($branch, $services, $packages, $therapists))->resolve(request()),
                'schedules' => $branch->schedules,
                'closures' => BranchClosures::upcoming($branch->id),
            ];
        });

        // A temporary closure: the branch reads as closed while one runs, and
        // the page carries a notice for it (or for one coming up soon).
        $now = Carbon::now();
        $closures = $cached['closures'] ?? collect();
        $data = $cached['data'];
        $data['hours'] = BranchHoursCalculator::resolve($cached['schedules'], $now, $closures);
        $data['closure'] = BranchClosures::notice($closures, $now);

        return response()->json(['data' => $data]);
    }

    // Backs GET /spas/{uuid}/therapists — public, no auth. Answers "which
    // of this branch's therapists can actually take a booking at this
    // date/time", which GET /spas/{uuid} can't: its 'therapists' key is
    // every active therapist, unconditionally, because it has no requested
    // window to judge them against.
    //
    // No new availability logic lives here — the two checks are the same
    // ones AppointmentService runs when assigning a therapist, in the same
    // order, so what the client is shown and what the booking endpoint
    // will accept can't drift apart. Schedule first: "not working then" is
    // a more useful thing to tell someone than "already booked", and a
    // therapist who isn't rostered can't be booked either way.
    public function publicTherapistAvailability(string $uuid, array $query)
    {
        $branch = $this->spaBranchRepository->publicFindByUuid($uuid, ['business', 'schedules']);

        $date = $query['date'];
        $time = $query['time'];
        $duration = (int) ($query['duration_minutes'] ?? 60);

        $therapists = $this->choosableTherapists($branch, $query);
        // A home visit keeps its staff for the trip there and back too (HomeServiceRules).
        $home = ! empty($query['home_service']);
        [$from, $span] = HomeServiceRules::widen($home, $branch->id, $date, $time, $duration);

        // On shift by the booking's own rule (BookingSlotService::onShift): a therapist
        // with no shift entered for that time isn't offered, as the booking would refuse
        // them. staffMatchesSchedule() still runs first for its clearer reasons (a day
        // off, away on leave).
        $onShift = app(BookingSlotService::class)->onShiftFor($date, $from, $span, $therapists->pluck('id')->all());

        $rows = $therapists->map(function ($staff) use ($date, $time, $duration, $from, $span, $onShift) {
            $schedule = $this->availabilityService->staffMatchesSchedule($staff->id, $date, $time, $duration);

            if (! $schedule['ok']) {
                return ['staff' => $staff, 'available' => false, 'reason' => $schedule['reason']];
            }
            if (! ($onShift[$staff->id] ?? false)) {
                return ['staff' => $staff, 'available' => false, 'reason' => 'This staff member is not scheduled to work during the requested time.'];
            }

            $booked = $this->availabilityService->isStaffAvailable($staff->id, $date, $from, $span);

            if (! $booked['ok']) {
                return ['staff' => $staff, 'available' => false, 'reason' => $booked['reason']];
            }

            return ['staff' => $staff, 'available' => true, 'reason' => null];
        })->values();

        // Who isn't free then, and when they next are that day.
        $busyIds = $rows->where('available', false)->map(fn ($row) => $row['staff']->id)->all();
        if ($busyIds) {
            $next = app(BookingSlotService::class)->nextFreeStarts($branch, $date, $time, $duration, $busyIds, $home);
            $rows = $rows->map(fn ($row) => $row['available'] ? $row : $row + ['next' => $next[$row['staff']->id] ?? null])->values();
        }

        return PublicTherapistAvailabilityResource::collection($rows);
    }

    // The therapists a client may pick here (none when the spa doesn't let
    // clients choose), narrowed to those who can perform what is being booked.
    private function choosableTherapists(SpaBranch $branch, array $query): Collection
    {
        $therapists = BookingPolicy::clientMayChooseTherapist($branch)
            ? $this->spaBranchRepository->publicTherapistsForBranch($branch->id)
            : collect();

        // A home visit goes to staff the owner marked for home service only.
        if (! empty($query['home_service'])) {
            $therapists = $therapists->filter(fn ($staff) => $staff->takesHomeService())->values();
        }

        $serviceIds = $this->therapistServiceIds($query);
        if ($serviceIds->isNotEmpty()) {
            $qualifications = app(StaffServiceRepository::class);
            $therapists = $therapists->filter(
                fn ($staff) => $serviceIds->every(fn ($id) => $qualifications->isQualified($staff->id, $id))
            )->values();
        }

        return $therapists;
    }

    // Backs GET /spas/{uuid}/therapists/free-times — public, no auth. For the
    // booking flow's staff step, which comes before the date: each therapist
    // who can do what is being booked, with the first day from `from` (within
    // `days`) they have time free for the whole visit, and that day's free
    // stretches (BookingSlotService::freeWindows). Bookable time only — the
    // same answer the slots give — never their shift itself.
    public function publicTherapistFreeTimes(string $uuid, array $query): array
    {
        $branch = $this->spaBranchRepository->publicFindByUuid($uuid, ['business', 'schedules']);
        $therapists = $this->choosableTherapists($branch, $query);
        $duration = (int) ($query['duration_minutes'] ?? 60);
        $from = Carbon::parse($query['from'] ?? now()->toDateString());
        $days = (int) ($query['days'] ?? 7);

        $found = $therapists->mapWithKeys(fn ($staff) => [$staff->id => ['date' => null, 'windows' => []]])->all();
        if ($therapists->isNotEmpty() && MarketplaceReadiness::isBookable($branch)) {
            $slots = app(BookingSlotService::class);
            $policy = BookingPolicy::for($branch);
            $left = $therapists->pluck('id')->all();
            for ($i = 0; $i < $days && $left; $i++) {
                $date = $from->copy()->addDays($i);
                // Past how far ahead the spa takes bookings: nothing later is either.
                $problem = BookingPolicy::startTimeProblem($policy, $date->copy()->endOfDay());
                if ($problem && ! str_starts_with($problem, 'Please book at least')) {
                    break;
                }
                foreach ($slots->freeWindows($branch, $date->toDateString(), $duration, $left, ! empty($query['home_service'])) as $id => $windows) {
                    if ($windows) {
                        $found[$id] = ['date' => $date->toDateString(), 'windows' => $windows];
                        $left = array_values(array_diff($left, [$id]));
                    }
                }
            }
        }

        return ['data' => $therapists->map(fn ($staff) => ['uuid' => $staff->uuid] + $found[$staff->id])->values()->all()];
    }

    // The services (ids) a therapist has to be qualified for to take a booking
    // of these variants / this package — only those someone performs; a
    // facility-based one needs no therapist.
    private function therapistServiceIds(array $query): Collection
    {
        $services = collect();

        if (! empty($query['service_variant_uuids'])) {
            ServiceVariant::with('service')->whereIn('uuid', $query['service_variant_uuids'])->get()
                ->each(fn ($variant) => $services->push($variant->service));
        }
        if (! empty($query['package_uuid'])) {
            Package::where('uuid', $query['package_uuid'])->first()
                ?->packageServiceItems()->with('service')->get()
                ->each(fn ($item) => $services->push($item->service));
        }

        return $services->filter()
            ->filter(fn ($service) => ServiceKind::needsTherapist(ServiceKind::of($service->service_type)))
            ->pluck('id')->unique()->values();
    }

    // Backs GET /spas/{uuid}/slots — public, no auth. A requested therapist
    // is looked up in this branch's public roster (unknown → 404, like
    // days-off). exclude_appointment_uuid only counts when it's the signed-
    // in client's own booking, so rescheduling doesn't collide with itself.
    public function publicSlots(string $uuid, array $query, ?User $user = null): array
    {
        $branch = $this->spaBranchRepository->publicFindByUuid($uuid, ['business', 'schedules']);

        // Not ready for bookings (no therapist, no hours…): offer no times,
        // with the same message the booking endpoint would give.
        if (! MarketplaceReadiness::isBookable($branch)) {
            return ['data' => [
                'date' => $query['date'],
                'duration_minutes' => (int) $query['duration_minutes'],
                'closed_reason' => MarketplaceReadiness::NOT_BOOKABLE,
                'slots' => [],
            ]];
        }

        $therapist = null;
        // With therapist profiles hidden a client can't have picked one, so
        // a stray therapist_uuid is ignored rather than narrowing the slots.
        if (! empty($query['therapist_uuid']) && $branch->displaySettings()['show_therapist_profiles']) {
            $therapist = $this->spaBranchRepository->publicTherapistsForBranch($branch->id)
                ->firstWhere('uuid', $query['therapist_uuid']);
            throw_if(! $therapist, NotFound::class, 'Therapist not found.');
        }

        $excludeId = null;
        // Moving a home visit stays a home visit, whatever the app sent.
        $home = ! empty($query['home_service']);
        if (! empty($query['exclude_appointment_uuid']) && $user) {
            $own = Appointment::where('uuid', $query['exclude_appointment_uuid'])
                ->where('spa_branch_id', $branch->id)
                ->whereHas('client', fn ($q) => $q->where('user_id', $user->id))
                ->first(['id', 'service_location']);
            $excludeId = $own?->id;
            $home = $home || (bool) $own?->isHomeService();
        }

        $package = ! empty($query['package_uuid'])
            ? \App\Models\Package::where('uuid', $query['package_uuid'])->where('spa_business_id', $branch->spa_business_id)->first()
            : null;
        $variants = $query['service_variant_uuids'] ?? [];
        $need = match (true) {
            // Only facility-based services (a sauna): no therapist is held for it.
            $package !== null && ! \App\Support\Catalog\ServiceParts::packageNeedsStaff($package) => 0,
            // A package for several clients holds a staff member for each of them.
            $package !== null => max(\App\Support\Catalog\ServiceParts::needOfVariants($variants), $package->clients()),
            default => \App\Support\Catalog\ServiceParts::needOfVariants($variants),
        };

        // A facility-based service (a sauna) is only offered when a facility for it is free.
        $serviceIds = \App\Models\ServiceVariant::whereIn('uuid', $variants)->pluck('service_id')
            ->merge($package ? \App\Support\Catalog\ServiceParts::packageServiceIds($package) : []);

        return ['data' => app(BookingSlotService::class)->slots(
            $branch,
            $query['date'],
            (int) $query['duration_minutes'],
            $need === 0 ? null : $therapist,
            $excludeId,
            $home,
            $need,
            \App\Support\Catalog\ServiceParts::roomServices($serviceIds),
        )];
    }

    // Backs GET /spas/{uuid}/therapists/{staffUuid}/days-off — public, no
    // auth. Only dates leave here, never shift times, the same "safe for a
    // stranger" line PublicTherapistAvailabilityResource draws. The staff
    // member is looked up within this branch's public roster, so an inactive
    // therapist or one from another branch is a 404 rather than a leak of
    // someone else's schedule.
    public function publicTherapistDaysOff(string $uuid, string $staffUuid, array $query): array
    {
        $branch = $this->spaBranchRepository->publicFindByUuid($uuid, ['business', 'schedules']);

        $staff = $this->spaBranchRepository
            ->publicTherapistsForBranch($branch->id)
            ->firstWhere('uuid', $staffUuid);

        throw_if(! $staff, NotFound::class, 'Therapist not found.');

        return [
            'data' => [
                'days_off' => $this->availabilityService->staffDaysOff(
                    $staff->id,
                    $query['from'],
                    $query['to'],
                ),
            ],
        ];
    }

    // Scoped to what this user can see — every branch for business_owner,
    // only their own assigned branch for manager (see
    // SpaBusinessRepository::branchesForUser). paginateForBusiness() would
    // leak every branch in the business to a manager, who's only supposed
    // to manage their one branch.
    public function listSpaBranch(User $user, int $perPage = 15)
    {
        $business = $this->spaBusinessRepository->findForUser($user);

        if (! $business) {
            return response()->json([
                'message' => 'No spa business found for this account.',
            ], 422);
        }

        $branchIds = $this->spaBusinessRepository->branchIdsForUser($user);
        $collection = $this->spaBranchRepository->paginateForBranches($branchIds, $perPage);

        return SpaBranchResource::collection($collection);
    }

    /**
     * spa_business_id always comes from the authenticated owner's own
     * business, never from the request body — otherwise any owner could
     * register a branch under someone else's business by editing the
     * payload. Location and the permit are separate wizard steps (see
     * saveLocation/savePermit below) — this only handles the Info step
     * (name/contact/photo).
     */
    public function createSpaBranch(User $user, array $payload)
    {
        $business = $this->spaBusinessRepository->findForUser($user);
        if (! $business) {
            return response()->json(['message' => 'No spa business found.'], 422);
        }

        return DB::transaction(function () use ($user, $payload, $business) {
            SpaBusiness::whereKey($business->id)->lockForUpdate()->first();

            return $this->createSpaBranchWithinCapacity($user, $payload);
        });
    }

    private function createSpaBranchWithinCapacity(User $user, array $payload)
    {
        $business = $this->spaBusinessRepository->findForUser($user);

        if (! $business) {
            return response()->json([
                'message' => 'No spa business found for this account.',
            ], 422);
        }

        // The plan's branch limit (branches on hold don't count). A business
        // with no live plan yet is still being set up and isn't limited here.
        $plan = $this->planFit->currentPlan($business);
        if (! $this->planFit->hasRoomForBranch($business, $plan)) {
            return response()->json([
                'message' => "Your {$plan->name} plan allows ".((int) $plan->max_branches === 1 ? '1 branch' : "{$plan->max_branches} branches").'. '.(\App\Support\Platform\PlanTerms::offers($plan, 'branch') ? 'Add a branch slot or upgrade to add another.' : 'Upgrade to add another.'),
                'code' => 'PLAN_LIMIT',
                // The plan sells extra branch slots (SubscriptionAddonService).
                'can_add_slots' => \App\Support\Platform\PlanTerms::offers($plan, 'branch'),
                'slot_kind' => 'branch',
            ], 422);
        }

        if (isset($payload['cover_photo']) && $payload['cover_photo'] instanceof UploadedFile) {
            $payload['cover_photo'] = $this->imageUploadService->store(
                $payload['cover_photo'],
                "branches/{$business->uuid}"
            );
        } else {
            unset($payload['cover_photo']);
        }

        $payload['spa_business_id'] = $business->id;

        // A newly created branch isn't registered yet — the owner still has
        // to complete Location + Permit and submit() (see below) before it
        // can go to Pending.
        $payload['verification_status'] = VerificationStatus::Unregistered->value;
        $payload['operating_status'] = OperatingStatus::Active->value;
        // Not shown to clients until the owner switches it on (Branch Settings →
        // Marketplace), once it is approved and ready: approval alone never puts a
        // branch on the client app. Branches made before this keep their own setting.
        $payload['listing_visible'] = false;

        $model = $this->spaBranchRepository->create($payload);

        // An email given with the branch is confirmed like one set later (the
        // registration itself no longer asks for it).
        if (! empty($payload['email'])) {
            ContactEmail::afterSave($model, null);
            $model->refresh();
        }

        return new SpaBranchResource($model);
    }

    // Same manager-vs-owner scoping as listSpaBranch above — a manager can
    // only look up their own branch by uuid, not any branch in the business.
    public function getSpaBranch(User $user, string $uuid)
    {
        $business = $this->spaBusinessRepository->findForUser($user);

        if (! $business) {
            return response()->json([
                'message' => 'No spa business found for this account.',
            ], 422);
        }

        $branchIds = $this->spaBusinessRepository->branchIdsForUser($user);
        $model = $this->spaBranchRepository->findByUuidForBranches($uuid, $branchIds);

        return new SpaBranchResource($model);
    }

    /**
     * Same ownership guard as create — findByUuidForBusiness() 404s before
     * update() ever runs if this uuid isn't one of this owner's branches, so
     * an owner can't edit (or reactivate/deactivate) someone else's branch
     * just by knowing its uuid.
     */
    public function updateSpaBranch(User $user, string $uuid, array $payload)
    {
        $business = $this->spaBusinessRepository->findForUser($user);

        if (! $business) {
            return response()->json([
                'message' => 'No spa business found for this account.',
            ], 422);
        }

        $branch = $this->spaBranchRepository->findByUuidForBusiness($uuid, $business->id);

        // On hold by the plan: it comes back through bringBack() (which
        // checks there is room), not by flipping the ordinary on/off switch.
        if ($branch->plan_hold_at && ($payload['operating_status'] ?? null) === OperatingStatus::Active->value) {
            return response()->json([
                'message' => "{$branch->branch_name} is on hold because your plan has no room for it. Upgrade, or bring it back once there is room.",
                'code' => 'PLAN_HOLD',
            ], 422);
        }

        if (isset($payload['cover_photo']) && $payload['cover_photo'] instanceof UploadedFile) {
            $previous = $branch->cover_photo;
            $payload['cover_photo'] = $this->imageUploadService->replace(
                $previous,
                $payload['cover_photo'],
                "branches/{$business->uuid}"
            );
            // The old image is gone from storage. If the gallery had taken it
            // in (BranchSettingsService::adoptBranchPhoto), point that photo
            // at the new image instead of leaving a broken one.
            if ($previous) {
                SpaBranchPhoto::where('spa_branch_id', $branch->id)->where('path', $previous)
                    ->update(['path' => $payload['cover_photo']]);
            }
        } else {
            unset($payload['cover_photo']);
        }

        $wasStatus = $branch->operating_status;
        $wasEmail = $branch->email;

        $model = $this->spaBranchRepository->update($uuid, $payload);

        // A new email is confirmed by the button in the email Servora sends to it
        // (unless it is the owner's own sign-up address). Whether that email went
        // out is said in the answer, so a failed send isn't passed off as sent.
        $emailConfirmation = null;
        if (array_key_exists('email', $payload)
            && ContactEmail::normalize($payload['email']) !== ContactEmail::normalize($wasEmail)) {
            $emailConfirmation = ContactEmail::afterSave($model, $wasEmail);
            $model->refresh();
        }

        // Activate / Deactivate: the branch's manager should know.
        if (isset($payload['operating_status']) && $payload['operating_status'] !== $wasStatus) {
            $this->managerChanges->tell(
                $user, $model, ManagerChangeNotifier::HOURS, 'Branch Status Changed',
                $payload['operating_status'] === OperatingStatus::Active->value
                    ? "switched {$model->branch_name} back on. Clients can find and book it again."
                    : "switched {$model->branch_name} off. Clients can't find or book it until it is switched back on.",
            );
        }

        // 'sent' | 'failed' | 'verified' | 'none'; null when the email didn't change.
        return (new SpaBranchResource($model))->additional(['email_confirmation' => $emailConfirmation]);
    }

    // POST business/branch/{uuid}/bring-back — switch a branch the plan put
    // on hold back on, when the plan has room for it again.
    /**
     * The owner's main branch: listed first, and the branch the screens open
     * on. Only the business's main_branch_id changes; no branch row is
     * touched. A branch that is not live yet can still be the main one.
     */
    public function makeMainBranch(User $user, string $uuid)
    {
        $business = $this->spaBusinessRepository->findForUser($user);
        if (! $business) {
            return response()->json(['message' => 'No spa business found for this account.'], 422);
        }

        $branch = $this->spaBranchRepository->findByUuidForBusiness($uuid, $business->id);
        $business->forceFill(['main_branch_id' => $branch->id])->save();

        return response()->json(['data' => ['main_branch_uuid' => $branch->uuid]]);
    }

    public function bringBack(User $user, string $uuid)
    {
        $business = $this->spaBusinessRepository->findForUser($user);
        if (! $business) {
            return response()->json(['message' => 'No spa business found for this account.'], 422);
        }

        $branch = $this->spaBranchRepository->findByUuidForBusiness($uuid, $business->id);
        if ($why = $this->planFit->bringBackBranch($business, $branch)) {
            return response()->json(['message' => $why, 'code' => 'PLAN_LIMIT'], 422);
        }

        return new SpaBranchResource($branch->fresh());
    }

    public function deleteSpaBranch(User $user, string $uuid)
    {
        $business = $this->spaBusinessRepository->findForUser($user);

        if (! $business) {
            return response()->json([
                'message' => 'No spa business found for this account.',
            ], 422);
        }

        $branch = $this->spaBranchRepository->findByUuidForBusiness($uuid, $business->id);

        // Deleting it takes its visits and bills out of reach: an unpaid bill could
        // never be collected. Settle those first, or switch the branch off instead.
        $open = Appointment::where('spa_branch_id', $branch->id)
            ->whereIn('status', [AppointmentStatus::Scheduled->value, AppointmentStatus::CheckedIn->value, AppointmentStatus::InService->value])
            ->count();
        $unpaid = Billing::where('spa_branch_id', $branch->id)
            ->whereNotIn('status', [BillingStatus::Paid->value, BillingStatus::Cancelled->value, BillingStatus::Refunded->value])
            ->count();
        if ($open > 0 || $unpaid > 0) {
            $parts = array_filter([
                $open > 0 ? $open.' open '.($open === 1 ? 'booking' : 'bookings') : null,
                $unpaid > 0 ? $unpaid.($unpaid === 1 ? ' unpaid bill' : ' unpaid bills') : null,
            ]);

            return response()->json([
                'message' => "{$branch->branch_name} still has ".implode(' and ', $parts).'. Finish or cancel them and collect the payments before deleting it, or switch the branch off instead.',
            ], 422);
        }

        // A branch that has ever served anyone keeps its history (visits, sales,
        // reports): it can only be deactivated. Deleting is for a registration that
        // never got that far (a try, or one sent back), which has none.
        $history = Appointment::withTrashed()->where('spa_branch_id', $branch->id)->exists()
            || Billing::withTrashed()->where('spa_branch_id', $branch->id)->exists();
        if ($history) {
            return response()->json([
                'message' => "{$branch->branch_name} has booking history, so it can't be deleted. Deactivate it instead.",
            ], 422);
        }

        $this->spaBranchRepository->delete($uuid);

        return true;
    }

    /**
     * Location step of the branch wizard — saves the confirmed map pin plus
     * whatever address components the frontend resolved for it. Never
     * changes verification_status on its own (unlike the old
     * submitRegistration, which flipped straight to Pending off the pin
     * alone) — only submit() below does that, once Permit is complete too.
     * Same Unregistered/Rejected guard as every other draft-mutating step.
     */
    /**
     * "Resubmit documents" on a verified branch: its location and permit are
     * to be changed, so it goes back to the registration steps (Servora checks it
     * again when it is submitted). Everything on file stays, the name included.
     * While it is in that state it is not Verified, so it is not listed or bookable
     * until it is approved again.
     */
    public function startReverification(User $user, string $uuid, ?Request $request = null)
    {
        $business = $this->spaBusinessRepository->findForUser($user);

        if (! $business) {
            return response()->json([
                'message' => 'No spa business found for this account.',
            ], 422);
        }

        $branch = $this->spaBranchRepository->findByUuidForBusiness($uuid, $business->id);

        if ($branch->verification_status !== VerificationStatus::Verified->value) {
            return response()->json([
                'message' => $branch->verification_status === VerificationStatus::Pending->value
                    ? 'This branch is being reviewed already. Its documents can change once that is done.'
                    : 'This branch is already open for changes.',
            ], 422);
        }

        $branch = $this->spaBranchRepository->update($uuid, [
            'verification_status' => VerificationStatus::Unregistered->value,
            'verified_by' => null,
            'verified_at' => null,
        ]);

        $this->auditLogRepository->record(
            $user->id,
            'spa_branches',
            $branch->id,
            'Update',
            ['verification_status' => VerificationStatus::Verified->value],
            ['verification_status' => VerificationStatus::Unregistered->value],
            $request
        );

        return new SpaBranchResource($branch);
    }


    public function saveLocation(User $user, string $uuid, array $payload, ?Request $request = null)
    {
        return $this->updateRegistration($user, $uuid, function (SpaBranch $branch) use ($user, $payload, $request) {
            $fields = ['latitude', 'longitude', 'formatted_address', 'locality_code'];
            $oldValues = $branch->only($fields);
            $branch->update([
                'latitude' => $payload['latitude'],
                'longitude' => $payload['longitude'],
                'formatted_address' => $payload['formatted_address'],
                'locality_code' => $payload['locality_code'] ?? app(PhilippineLocalities::class)->fromAddress($payload['formatted_address']),
            ]);

            $this->auditLogRepository->record($user->id, 'spa_branches', $branch->id, 'Update', $oldValues, $branch->only($fields), $request);

            return new SpaBranchResource($branch);
        });
    }

    public function savePermit(User $user, string $uuid, array $payload, ?UploadedFile $permitFile, ?Request $request = null)
    {
        $newPath = null;
        try {
            return $this->updateRegistration($user, $uuid, function (SpaBranch $branch) use ($user, $payload, $permitFile, $request, &$newPath) {
                $oldPath = $branch->permit_document_path;
                if (! $permitFile && ! $oldPath) {
                    return response()->json(['message' => 'Upload the permit document.'], 422);
                }

                $fields = ['permit_number', 'permit_confirmed'];
                $oldValues = $branch->only($fields);
                if ($permitFile) {
                    $newPath = $this->documentUploadService->store($permitFile, "verification/branch/{$branch->uuid}/permit");
                }

                $branch->update([
                    'permit_document_path' => $newPath ?? $oldPath,
                    'permit_number' => $payload['permit_number'],
                    'permit_business_name' => $payload['permit_business_name'],
                    'permit_branch_location' => $payload['permit_branch_location'],
                    'permit_issue_date' => $payload['permit_issue_date'],
                    'permit_confirmed' => true,
                ]);
                $this->auditLogRepository->record($user->id, 'spa_branches', $branch->id, 'Upload', $oldValues, $branch->only($fields), $request);

                if ($newPath && $oldPath) {
                    DB::afterCommit(fn () => $this->discardPermit($oldPath));
                }

                return new SpaBranchResource($branch);
            });
        } catch (\Throwable $error) {
            if ($newPath) {
                $this->discardPermit($newPath);
            }
            throw $error;
        }
    }

    private function discardPermit(string $path): void
    {
        try {
            $this->documentUploadService->delete($path);
        } catch (\Throwable $error) {
            report($error);
        }
    }

    public function submit(User $user, string $uuid, ?Request $request = null)
    {
        return $this->updateRegistration($user, $uuid, function (SpaBranch $branch) use ($user, $request) {
            if (! $branch->branch_name) {
                return response()->json(['message' => 'Please complete the branch information before submitting.'], 422);
            }

            if ($branch->latitude === null || $branch->longitude === null) {
                return response()->json(['message' => 'Please select this branch\'s location on the map before submitting.'], 422);
            }

            if (! $branch->permit_document_path || ! $branch->permit_confirmed) {
                return response()->json(['message' => 'Please upload this branch\'s business permit before submitting.'], 422);
            }

            $oldValues = $branch->only(['verification_status', 'suspension_reason']);
            $suspensionReason = $branch->suspension_reason;
            if ($branch->verification_status === VerificationStatus::Suspended->value && blank($suspensionReason)) {
                $suspensionReason = 'Suspended by Servora.';
            }

            // A suspended branch is still on hold while Pending or Rejected.
            $branch->update([
                'verification_status' => VerificationStatus::Pending->value,
                'suspension_reason' => $suspensionReason,
                'rejection_reason' => null,
                'verified_by' => null,
                'verified_at' => null,
            ]);
            $this->auditLogRepository->record($user->id, 'spa_branches', $branch->id, 'Submit', $oldValues, $branch->only(['verification_status', 'suspension_reason']), $request);
            $this->notificationService->branchRegistrationSubmitted($branch, $this->adminUsersRepository->allAdministrators());

            return new SpaBranchResource($branch);
        });
    }

    private function updateRegistration(User $user, string $uuid, \Closure $change)
    {
        $business = $this->spaBusinessRepository->findForUser($user);
        if (! $business) {
            return response()->json(['message' => 'No spa business found for this account.'], 422);
        }

        return DB::transaction(function () use ($uuid, $business, $change) {
            $branch = $this->spaBranchRepository->findByUuidForBusiness($uuid, $business->id, lock: true);
            if (! in_array($branch->verification_status, [
                VerificationStatus::Unregistered->value,
                VerificationStatus::Rejected->value,
                VerificationStatus::Suspended->value,
            ], true)) {
                return response()->json(['message' => 'This branch already has a registration request in review or has been approved.'], 422);
            }

            return $change($branch);
        });
    }

    // Backs GET /spas/{uuid}/reviews — public, same Verified+Active+listed
    // guard as the branch page it's shown on.
    public function publicReviews(string $uuid)
    {
        $branch = $this->spaBranchRepository->publicFindByUuid($uuid, []);
        $display = $branch->displaySettings();

        // Branch Settings → Marketplace → Reviews: hidden reviews come back as
        // an empty page (the app drops the section), and without the rating
        // badge the average isn't shared either.
        if (! $display['show_reviews']) {
            return response()->json(['data' => [], 'meta' => ['rating_avg' => null, 'rating_count' => 0, 'hidden' => true]]);
        }

        $reviews = app(ReviewRepository::class);
        $summary = $display['show_rating_badge']
            ? ($reviews->ratingsForBranches([$branch->id])[$branch->id] ?? ['avg' => null, 'count' => 0])
            : ['avg' => null, 'count' => 0];

        return PublicReviewResource::collection($reviews->publishedForBranch($branch->id, sort: $display['review_sort']))
            ->additional(['meta' => ['rating_avg' => $summary['avg'], 'rating_count' => $summary['count'], 'hidden' => false]]);
    }
}
