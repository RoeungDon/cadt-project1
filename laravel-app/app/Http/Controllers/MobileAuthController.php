<?php

namespace App\Http\Controllers;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\PersonalAccessToken;

/**
 * Login for the RTR Room phone app.
 * Owner, staff and viewers use phone + password (+ two-step); tenants scan their QR login card.
 * The app keeps a bearer token instead of the web session cookie.
 */
class MobileAuthController extends Controller
{
    public const TOKEN_DAYS = 30;

    // A tenant card can be stopped at any time (new card, removed login, 30 days after moving out)
    public const TENANT_TOKEN_DAYS = 90;

    public const ABILITY = 'mobile';

    private const CHALLENGE_MINUTES = 5;

    private const MAX_CODE_TRIES = 5;

    // POST /api/mobile/login   { phone, password, device_name }
    public function login(Request $request)
    {
        $data = $request->validate([
            'phone'       => ['required', 'string', 'max:30'],
            'password'    => ['required', 'string', 'max:255'],
            'device_name' => ['required', 'string', 'max:60'],
        ]);

        $credentials = [
            'phone'     => User::normalizePhone($data['phone']),
            'password'  => $data['password'],
            'is_active' => true,
            fn ($query) => $query->whereIn('role', User::STAFF_ROLES),
        ];

        $guard = Auth::guard('web');

        if (! $guard->validate($credentials)) {
            // The same message whether the phone or the password is wrong
            throw ValidationException::withMessages(['phone' => 'The phone number or password is wrong.']);
        }

        $user = $guard->getLastAttempted();

        // Two-step login: the app gets a one-time challenge for 5 minutes, then sends the code
        if ($user->hasTwoFactor()) {
            $challenge = Str::random(48);
            Cache::put($this->challengeKey($challenge), [
                'id'     => $user->id,
                'device' => $data['device_name'],
                'until'  => now()->addMinutes(self::CHALLENGE_MINUTES)->timestamp,
                'tries'  => 0,
            ], now()->addMinutes(self::CHALLENGE_MINUTES));

            return response()->json(['two_factor' => true, 'challenge' => $challenge]);
        }

        return $this->issue($user, $data['device_name']);
    }

    // POST /api/mobile/tenant-login   { token, phone, device_name }   token = the code in the login card QR
    public function tenantLogin(Request $request)
    {
        $data = $request->validate([
            'token'       => ['required', 'string', 'max:100'],
            'phone'       => ['required', 'string', 'max:30'],
            'device_name' => ['required', 'string', 'max:60'],
        ]);

        $user = AuthController::qrTenant($data['token'], $data['phone']);

        return $this->issue($user, $data['device_name'], self::TENANT_TOKEN_DAYS);
    }

    // POST /api/mobile/login/two-factor   { challenge, code } or { challenge, recovery_code }
    public function loginTwoFactor(Request $request)
    {
        $data = $request->validate([
            'challenge'     => ['required', 'string', 'max:100'],
            'code'          => ['nullable', 'required_without:recovery_code', 'string', 'max:10'],
            'recovery_code' => ['nullable', 'string', 'max:20'],
        ]);

        $key = $this->challengeKey($data['challenge']);
        $pending = Cache::get($key);
        $user = $pending && $pending['until'] >= now()->timestamp
            ? User::where('id', $pending['id'])->where('is_active', true)->whereIn('role', User::STAFF_ROLES)->first()
            : null;

        if (! $user || ! $user->hasTwoFactor()) {
            Cache::forget($key);
            throw ValidationException::withMessages(['code' => 'Please log in again with your phone number and password.']);
        }

        if (! TwoFactorController::check($user, $data['code'] ?? null, $data['recovery_code'] ?? null)) {
            $pending['tries']++;
            // After 5 wrong codes the password must be typed again
            $pending['tries'] >= self::MAX_CODE_TRIES
                ? Cache::forget($key)
                : Cache::put($key, $pending, now()->setTimestamp($pending['until']));

            throw ValidationException::withMessages(['code' => $pending['tries'] >= self::MAX_CODE_TRIES
                ? 'Too many wrong codes. Please log in again.'
                : 'The code is wrong or was already used.']);
        }

        // A challenge works only once
        Cache::forget($key);

        return $this->issue($user, $pending['device']);
    }

    // POST /api/mobile/logout   ends this phone's token
    public function logout(Request $request)
    {
        $token = $request->user()->currentAccessToken();

        if ($token instanceof PersonalAccessToken) {
            $token->delete();
        }

        return response()->json(['message' => 'Logged out.']);
    }

    // GET /api/mobile-devices   owner: phones that are logged in to the app
    public function devices()
    {
        $tokens = PersonalAccessToken::query()
            ->where('tokenable_type', (new User)->getMorphClass())
            ->where(fn ($query) => $query->whereNull('expires_at')->orWhere('expires_at', '>', now()))
            ->with('tokenable')
            ->latest('id')
            ->get()
            ->filter(fn (PersonalAccessToken $token) => $token->can(self::ABILITY) && $token->tokenable);

        return response()->json(['data' => $tokens->values()->map(fn (PersonalAccessToken $token) => [
            'id'           => $token->id,
            'device_name'  => $token->name,
            'user_name'    => $token->tokenable->name,
            'role'         => $token->tokenable->role,
            'room_number'  => $token->tokenable->tenant?->room?->room_number,
            'last_used_at' => $token->last_used_at?->toIso8601String(),
            'created_at'   => $token->created_at?->toIso8601String(),
            'expires_at'   => $token->expires_at?->toIso8601String(),
        ])]);
    }

    // DELETE /api/mobile-devices/{id}   owner: log a phone out of the app
    public function revoke(int $id)
    {
        $token = PersonalAccessToken::where('tokenable_type', (new User)->getMorphClass())->findOrFail($id);
        $token->delete();

        return response()->json(['message' => 'The phone is logged out of the app.']);
    }

    private function issue(User $user, string $device, int $days = self::TOKEN_DAYS)
    {
        $expires = now()->addDays($days);
        $token = $user->createToken(Str::limit(trim($device), 60, ''), [self::ABILITY], $expires);
        $user->forceFill(['last_login_at' => now()])->save();

        return response()->json(['data' => [
            'token'      => $token->plainTextToken,
            'expires_at' => $expires->toIso8601String(),
            'user'       => AuthController::present($user),
        ]]);
    }

    private function challengeKey(string $challenge): string
    {
        return 'mobile-2fa:'.hash('sha256', $challenge);
    }
}
