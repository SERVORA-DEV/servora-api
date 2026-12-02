<?php

namespace Tests\Feature;

use App\Models\BranchService;
use App\Models\Facility;
use App\Models\Service;
use App\Models\ServiceVariant;
use App\Models\SpaBranch;
use App\Models\SpaBusiness;
use App\Models\Staff;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\Concerns\MakesBranchesBookable;
use Tests\TestCase;

class SpaRecommendationsTest extends TestCase
{
    use MakesBranchesBookable, RefreshDatabase;

    private const DAVAO = '1130700000';

    private const PANABO = '1102315000';

    public function test_name_matches_take_priority_then_specialty_breaks_ties_without_booking_history(): void
    {
        $specialist = $this->branch();
        $regular = $this->branch();
        $descriptionOnly = $this->branch();
        $anotherCity = $this->branch(self::PANABO);
        $disabled = $this->branch();
        $named = $this->offer($specialist, 'Back and Shoulder Massage', variant: ['price' => 650]);
        $named->service->specialtyBranches()->attach($specialist->id);
        $this->offer($regular, 'Back and Neck Massage');
        $described = $this->offer($descriptionOnly, 'Body Massage', ['description' => 'Targets the back.']);
        $described->service->specialtyBranches()->attach($descriptionOnly->id);
        $this->offer($anotherCity, 'Back Massage');
        $this->offer($disabled, 'Back Massage', availability: ['is_available' => false]);
        $this->offer($disabled, 'Foot Spa');

        $this->search(['q' => 'Focus on back massage'])->assertOk()->assertJsonCount(3, 'data')
            ->assertJsonPath('data.0.branch.uuid', $specialist->uuid)
            ->assertJsonPath('data.0.service.variant_uuid', $named->uuid)
            ->assertJsonPath('data.0.service.specialty', true)
            ->assertJsonPath('data.1.branch.uuid', $regular->uuid)
            ->assertJsonPath('data.2.branch.uuid', $descriptionOnly->uuid);
    }

    public function test_home_filter_checks_the_matching_option_and_uses_its_branch_price(): void
    {
        $branch = $this->branch();
        $branch->update(['booking_overrides' => ['home_service_enabled' => true]]);
        Staff::where('spa_branch_id', $branch->id)->update(['home_service_available' => true]);
        $this->offer($branch, 'Back Massage', variant: ['price' => 300]);
        $home = $this->offer($branch, 'Back and Shoulder Massage', ['home_service_available' => true],
            ['service_location' => 'Home Service', 'price' => 900], ['custom_price' => 750]);
        $this->offer($branch, 'Foot Massage', ['home_service_available' => true], ['service_location' => 'Home Service', 'price' => 300]);

        $this->search(['q' => 'Back', 'type' => 'home', 'budget' => 'under_500'])->assertOk()->assertJsonCount(0, 'data');
        $this->search(['q' => 'Back', 'type' => 'home', 'budget' => '500_to_1000'])->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.service.variant_uuid', $home->uuid)
            ->assertJsonPath('data.0.service.home_service', true)
            ->assertJsonPath('data.0.service.price', 750);
    }

    public function test_facility_filter_requires_an_active_facility_that_offers_the_service(): void
    {
        $branch = $this->branch();
        $this->offer($branch, 'Sauna Massage');
        $sauna = $this->offer($branch, 'Sauna', ['service_type' => 'facility', 'open_stay' => true]);
        $this->search(['q' => 'Sauna', 'type' => 'facility'])->assertOk()->assertJsonCount(0, 'data');

        Facility::factory()->create(['spa_branch_id' => $branch->id])->services()->attach($sauna->service_id);
        $this->search(['q' => 'Sauna', 'type' => 'facility'])->assertOk()->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.service.variant_uuid', $sauna->uuid)
            ->assertJsonPath('data.0.service.open_stay', true);
    }

    public function test_specialty_save_is_scoped_to_the_branch_and_requires_an_offered_service(): void
    {
        $branch = $this->branch();
        $other = $this->branch();
        $option = $this->offer($branch, 'Back Massage');
        Sanctum::actingAs(User::findOrFail($branch->business->owner_id));
        $url = "/api/business/branch/{$branch->uuid}/offerings";
        $payload = ['services' => [], 'packages' => [], 'specialty' => ['service_uuid' => $option->service->uuid, 'is_specialty' => true]];

        $this->patchJson($url, $payload)->assertOk();
        $this->patchJson($url, $payload)->assertOk();
        $this->getJson('/api/business/service?per_page=100')->assertOk()
            ->assertJsonPath('data.0.specialty_branch_uuids', [$branch->uuid]);
        $this->patchJson("/api/business/branch/{$other->uuid}/offerings", $payload)->assertNotFound();

        $payload['specialty']['is_specialty'] = false;
        $this->patchJson($url, $payload)->assertOk();
        $this->assertDatabaseMissing('branch_service_specialties', ['spa_branch_id' => $branch->id, 'service_id' => $option->service_id]);

        BranchService::where('spa_branch_id', $branch->id)->where('service_variant_id', $option->id)->update(['is_available' => false]);
        $payload['specialty']['is_specialty'] = true;
        $this->patchJson($url, $payload)->assertUnprocessable()->assertJsonValidationErrors('specialty');
    }

    private function search(array $parameters)
    {
        return $this->getJson('/api/spas/recommendations?'.http_build_query(['locality' => self::DAVAO, ...$parameters]));
    }

    private function branch(string $city = self::DAVAO): SpaBranch
    {
        $branch = SpaBranch::factory()->for(SpaBusiness::factory(), 'business')->create([
            'latitude' => 7.07, 'longitude' => 125.61, 'locality_code' => $city, 'listing_visible' => true,
        ]);
        $this->makeBookable($branch);

        return $branch;
    }

    private function offer(SpaBranch $branch, string $name, array $service = [], array $variant = [], array $availability = []): ServiceVariant
    {
        $option = ServiceVariant::factory()->create([
            'service_id' => Service::factory()->create(['spa_business_id' => $branch->spa_business_id, 'name' => $name, ...$service])->id,
            'service_location' => 'In Spa', ...$variant,
        ]);
        BranchService::factory()->create(['spa_branch_id' => $branch->id, 'service_variant_id' => $option->id, ...$availability]);

        return $option;
    }
}
