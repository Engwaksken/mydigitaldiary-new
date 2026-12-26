<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\UserExtraRequest;
use Illuminate\Http\Request;

class ExtraRequestController extends Controller
{
    public function index(Request $request)
    {
        $requests = $request->user()->extraRequests()->latest()->get();
        return response()->json(['success' => true, 'data' => $requests]);
    }

    public function show(Request $request, UserExtraRequest $extraRequest)
    {
        if ($extraRequest->user_id !== $request->user()->id && ! $request->user()->isAdmin()) {
            return response()->json(['success' => false, 'message' => 'Unauthorized'], 403);
        }

        return response()->json(['success' => true, 'data' => $extraRequest->load('iotecTransaction')]);
    }
}
