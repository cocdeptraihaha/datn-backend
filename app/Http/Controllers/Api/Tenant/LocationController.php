<?php

namespace App\Http\Controllers\Api\Tenant;

use App\Http\Controllers\Controller;
use App\Models\Location;
use Illuminate\Http\Request;

class LocationController extends Controller
{
    public function index()
    {
        return Location::all();
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'code' => 'required|string|max:255|unique:locations,code',
            'address' => 'nullable|string',
            'province_id' => 'nullable|integer',
            'district_id' => 'nullable|integer',
            'is_fulfillment' => 'boolean',
            'is_default' => 'boolean',
            'is_active' => 'boolean',
        ]);

        if (!empty($validated['is_default'])) {
            Location::query()->update(['is_default' => false]);
        }

        return Location::create($validated);
    }

    public function show(Location $location)
    {
        return $location;
    }

    public function update(Request $request, Location $location)
    {
        $validated = $request->validate([
            'name' => 'sometimes|required|string|max:255',
            'code' => 'sometimes|required|string|max:255|unique:locations,code,' . $location->id,
            'address' => 'nullable|string',
            'province_id' => 'nullable|integer',
            'district_id' => 'nullable|integer',
            'is_fulfillment' => 'boolean',
            'is_default' => 'boolean',
            'is_active' => 'boolean',
        ]);

        if (!empty($validated['is_default'])) {
            Location::where('id', '!=', $location->id)->update(['is_default' => false]);
        }

        $location->update($validated);

        return $location;
    }

    public function destroy(Location $location)
    {
        $location->delete();
        return response()->noContent();
    }
}
