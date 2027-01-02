<?php

declare(strict_types=1);

namespace App\Http\Controllers\Web\Tools;

use App\Attributes\CacheTag;
use App\Http\Controllers\Controller;
use Illuminate\Contracts\View\View;

#[CacheTag('starmap')]
class RoutePlannerController extends Controller
{
    public function __invoke(): View
    {
        return view('tools.route-planner');
    }
}
