<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\View\View;

class AuthController extends Controller
{
    public function create(): View|RedirectResponse
    {
        if (Auth::check()) {
            return redirect('/admin');
        }

        return view('admin.login');
    }

    public function store(Request $request): RedirectResponse
    {
        // A non-string e-mail would be flashed back as old input and break the login page.
        if (! is_string($request->input('email'))) {
            $request->merge(['email' => '']);
        }

        $credentials = $request->validate([
            'email' => ['bail', 'required', 'string', 'max:255', 'email'],
            'password' => ['bail', 'required', 'string', 'max:255'],
        ]);

        $limiterKeys = $this->countLoginAttempt($credentials['email'], (string) $request->ip());

        if (! Auth::attempt($credentials, $request->boolean('remember'))) {
            return back()
                ->withErrors(['email' => 'Неверный e-mail или пароль.'])
                ->onlyInput('email');
        }

        foreach ($limiterKeys as $key) {
            RateLimiter::clear($key);
        }

        $request->session()->regenerate();

        return redirect()->intended('/admin');
    }

    public function destroy(Request $request): RedirectResponse
    {
        Auth::guard('web')->logout();

        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('login');
    }

    /**
     * Counts the attempt before the password is checked, so parallel requests cannot all slip under the
     * limit. The answer is the same whether or not the account exists.
     *
     * @return list<string> counters to clear after a successful login
     */
    private function countLoginAttempt(string $email, string $ip): array
    {
        // Databases may treat case and accent variants as one address, so they share a counter.
        $account = Str::lower(Str::transliterate(trim($email)));

        // The pair goes first: an address already blocked for this account stops adding to the
        // account-wide counter, so one address alone cannot lock the account for everyone.
        $limits = [
            'login-pair:'.hash('sha256', $account.'|'.$ip) => 5,
            'login-account:'.hash('sha256', $account) => 10,
        ];

        foreach ($limits as $key => $maxAttempts) {
            if (RateLimiter::hit($key, 60) > $maxAttempts) {
                throw new ThrottleRequestsException('Too Many Attempts.', null, [
                    'Retry-After' => max(1, RateLimiter::availableIn($key)),
                ]);
            }
        }

        return array_keys($limits);
    }
}
