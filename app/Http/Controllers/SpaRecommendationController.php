<?php

namespace App\Http\Controllers;

use App\Service\Client\SpaRecommendations;
use App\Support\Branches\PhilippineLocalities;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class SpaRecommendationController extends Controller
{
    public function localities(Request $request, PhilippineLocalities $localities)
    {
        $input = $request->validate(['address' => 'sometimes|required|string|max:250']);
        if (isset($input['address'])) {
            $code = $localities->fromAddress($input['address']);

            return response()->json(['data' => $code === null ? null : $this->locality($localities->find($code))]);
        }

        return response()->json(['data' => array_values(array_map($this->locality(...), $localities->all()))])
            ->header('Cache-Control', 'public, max-age=86400');
    }

    public function index(Request $request, PhilippineLocalities $localities, SpaRecommendations $recommendations)
    {
        $input = $request->validate([
            'locality' => 'required|string|digits:10',
            'q' => 'nullable|string|max:120',
            'type' => ['sometimes', Rule::in(['all', 'home', 'facility'])],
            'budget' => ['sometimes', Rule::in(['under_500', '500_to_1000', 'over_1000'])],
            'open_now' => 'sometimes|boolean',
            'top_rated' => 'sometimes|boolean',
            'page' => 'sometimes|integer|min:1|max:10000',
        ]);
        if ($localities->find($input['locality']) === null) {
            throw ValidationException::withMessages(['locality' => 'Choose a city or municipality from the list.']);
        }

        return response()->json($recommendations->search($input, $request));
    }

    private function locality(array $place): array
    {
        return ['code' => $place['code'], 'name' => $place['name'], 'area' => $place['province'] ?? $place['region']];
    }
}
