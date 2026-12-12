<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;

class AvailabilityExceptionsController extends Controller
{
    public function index(Request $request)
    {
        $exceptions = $request->user()
            ->availabilityExceptions()
            ->orderBy('date')
            ->get();

        return response()->json([
            'message' => 'Availability exceptions retrieved successfully.',
            'data' => $exceptions,
        ], 200);
    }

    public function store(Request $request)
    {
        $validated = $request->validate($this->validationRules($request));
        $exception = $request->user()->availabilityExceptions()->create($validated);

        return response()->json([
            'message' => 'Availability exception created successfully.',
            'data' => $exception,
        ], 201);
    }

    public function update(Request $request, int $id)
    {
        $exception = $request->user()->availabilityExceptions()->findOrFail($id);

        $validated = $request->validate($this->validationRules($request));

        $exception->update($validated);

        return response()->json([
            'message' => 'Availability exception updated successfully.',
            'data' => $exception->fresh(),
        ], 200);
    }

    /**
     * @return array<string, array<int, string>>
     */
    private function validationRules(Request $request): array
    {
        $rules = [
            'date' => ['required', 'date_format:Y-m-d'],
            'type' => ['required', 'in:unavailable,extra_available'],
            'reason' => ['nullable', 'string', 'max:255'],
        ];

        if ($request->input('type') === 'extra_available') {
            $rules['start_time'] = ['required', 'date_format:H:i'];
            $rules['end_time'] = ['required', 'date_format:H:i', 'after:start_time'];
        } else {
            $rules['start_time'] = ['nullable', 'date_format:H:i'];
            $rules['end_time'] = ['nullable', 'date_format:H:i'];
            if ($request->filled('start_time') && $request->filled('end_time')) {
                $rules['end_time'][] = 'after:start_time';
            }
        }

        return $rules;
    }

    public function destroy(Request $request, int $id)
    {
        $exception = $request->user()->availabilityExceptions()->findOrFail($id);
        $exception->delete();

        return response()->json([
            'message' => 'Availability exception deleted successfully.',
        ], 200);
    }
}
