<?php

namespace App\Http\Controllers;

use App\Services\TherapistService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class TherapistController extends Controller
{
    public function __construct(protected TherapistService $therapists)
    {
    }

    public function index()
    {
        return response()->json(['status' => true, 'data' => $this->therapists->listed()]);
    }

    public function slots(int $id)
    {
        return response()->json(['status' => true, 'data' => [
            'minutes' => $this->therapists->slotMinutes(),
            'slots' => $this->therapists->freeSlots($id, Auth::id()),
        ]]);
    }

    public function me()
    {
        return response()->json(['status' => true, 'data' => $this->therapists->profile(Auth::id())]);
    }

    public function update(Request $request)
    {
        $data = $request->validate([
            'qualification' => 'nullable|string|max:150',
            'languages' => 'nullable|string|max:150',
            'bio' => 'nullable|string|max:600',
            'hours' => 'present|array|max:7',
            'hours.*.weekday' => 'required|integer|between:0,6|distinct',
            'hours.*.start' => 'required|date_format:H:i',
            'hours.*.end' => 'required|date_format:H:i|after:hours.*.start',
        ]);

        $this->therapists->save(Auth::id(), $data);

        return response()->json(['status' => true, 'data' => $this->therapists->profile(Auth::id())]);
    }
}
