<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class RecentSearchController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        return response()->json([
            'recent_searches' => $request->user()
                ->recentSearches()
                ->latest()
                ->limit(10)
                ->get(['id', 'query', 'extraction', 'created_at']),
        ]);
    }
}
