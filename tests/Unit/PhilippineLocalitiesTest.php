<?php

namespace Tests\Unit;

use App\Support\Branches\PhilippineLocalities;
use Tests\TestCase;

class PhilippineLocalitiesTest extends TestCase
{
    public function test_resolves_existing_addresses_and_city_level_addresses(): void
    {
        $places = new PhilippineLocalities;

        $this->assertCount(1642, $places->all());
        $this->assertSame('1130700000', $places->fromAddress('Bajada, Davao City, Davao Region, 8000, Philippines'));
        $this->assertSame('1102315000', $places->fromAddress('City of Panabo, Davao del Norte, Davao Region, Philippines'));
        $this->assertSame('0600613000', $places->fromAddress('San Jose, Antique, Philippines'));
        $this->assertSame('1705110000', $places->fromAddress('San Jose, Occidental Mindoro, Philippines'));
        $this->assertNull($places->fromAddress('San Jose, Philippines'));
        $this->assertNull($places->fromAddress('7.07, 125.61'));
    }

    public function test_locality_routes_resolve_and_validate_codes(): void
    {
        $this->getJson('/api/spas/localities?address='.urlencode('Davao City, Philippines'))->assertOk()
            ->assertJsonPath('data.code', '1130700000');
        $this->getJson('/api/spas/recommendations?locality=0000000000')->assertUnprocessable()
            ->assertJsonValidationErrors('locality');
    }
}
