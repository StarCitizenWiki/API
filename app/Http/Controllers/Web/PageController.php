<?php

declare(strict_types=1);

namespace App\Http\Controllers\Web;

use App\Attributes\CacheTag;
use App\Http\Controllers\Controller;
use Illuminate\Contracts\View\View;

#[CacheTag('pages')]
class PageController extends Controller
{
    public function home(): View
    {
        return view('welcome');
    }

    public function developers(): View
    {
        return view('developers.index');
    }
}
