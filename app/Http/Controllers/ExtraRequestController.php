<?php

namespace App\Http\Controllers;

use App\Models\UserExtraRequest;
use Illuminate\Http\Request;

class ExtraRequestController extends Controller
{
    public function index(Request $request)
    {
        $requests = $request->user()->extraRequests()->latest()->paginate(15);
        return view('extra-requests.index', compact('requests'));
    }

    public function show(UserExtraRequest $extraRequest)
    {
        if ($extraRequest->user_id !== auth()->id() && ! auth()->user()->isAdmin()) {
            abort(403);
        }
        return view('extra-requests.show', compact('extraRequest'));
    }
}
