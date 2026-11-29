<?php

namespace App\Http\Controllers;

use App\Models\L6Recommendation;
use App\Models\L6RecommendationEvent;
use App\Models\L6RecommendationUsage;
use Illuminate\Routing\Controller;

/** Lecture seule : etat des recommandations L6 et de leur retour. */
class L6RecommendationsController extends Controller
{
    public function index()
    {
        return view('l6.recommendations', [
            'recommendations' => L6Recommendation::orderByDesc('id')->limit(100)->get(),
            'usages' => L6RecommendationUsage::with('recommendation')->orderByDesc('id')->limit(100)->get(),
            'events' => L6RecommendationEvent::orderByDesc('id')->limit(100)->get(),
            'enabled' => (bool) config('l6_integration.enabled'),
            'injection' => (bool) config('l6_integration.editorial_injection_enabled'),
        ]);
    }
}
