<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Requests\CreateTokenRequest;
use App\Http\Requests\DestroyAccountRequest;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\View\View;

class ProfileController extends Controller
{
    public function show(Request $request): View
    {
        $user = $request->user();
        $tokens = $user->tokens()->latest()->get();

        return view('profile', [
            'tokens' => $tokens,
        ]);
    }

    public function createToken(CreateTokenRequest $request): RedirectResponse
    {
        $user = $request->user();

        if ($user->tokens()->count() >= 5) {
            return back()
                ->withInput()
                ->withErrors(['token' => 'You have reached the maximum limit of 5 API tokens. Delete an existing token before creating a new one.']);
        }

        $tokenName = $request->validated('name');

        $tokenResult = $user->createToken($tokenName, ['*']);
        $plainTextToken = $tokenResult->plainTextToken;

        $request->session()->flash('token', $plainTextToken);
        $request->session()->flash('token_name', $tokenName);

        return back()->with('status', 'Your API token is ready');
    }

    public function destroy(DestroyAccountRequest $request): RedirectResponse
    {
        $user = $request->user();

        Auth::logout();

        $user->delete();

        return redirect('/')->with('status', 'account-deleted');
    }

    public function deleteToken(Request $request, int $tokenId): RedirectResponse
    {
        $user = $request->user();

        $token = $user->tokens()->find($tokenId);

        if ($token === null) {
            abort(404, 'Token not found');
        }

        $token->delete();

        return back()->with('status', 'api-token-deleted');
    }
}
