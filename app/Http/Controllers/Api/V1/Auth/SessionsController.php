<?php

namespace App\Http\Controllers\Api\V1\Auth;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use PHPOpenSourceSaver\JWTAuth\Facades\JWTAuth;
use App\Http\Controllers\Controller;
use Illuminate\Contracts\Auth\Guard;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;

class SessionsController extends Controller
{
    /**
     * Identify if the given username exists.
     *
     * @param Illuminate\Http\Request
     *
     * @return \Illuminate\Http\JsonResponse
     */
    public function identify(Request $request) : JsonResponse
    {
        $request->validate([
            'username' => "required|exists:users,{$this->identifier($request)},deleted_at,NULL",
        ]);

        return response()->json(
            User::where(
                $this->identifier($request),
                $request->input('username')
            )->first()->email
        );
    }

    /**
     * Authenticate the user and give the token data.
     *
     * @param Illuminate\Http\Request
     *
     * @return \Illuminate\Http\JsonResponse
     */
    public function signin(Request $request) : JsonResponse
    {
        $request->validate([
            'username' => "required|exists:users,{$this->identifier($request)}",
            'password' => 'required'
        ]);

        if ($token = $this->attempt($request)) {
            return $this->respondWithToken($token);
        }

        // throw ValidationException::withMessages([
        //     'password' => [trans('auth.failed')]
        // ]);
        return response()->json(['message' => 'Error al iniciar sesión, usuario o contraseña incorrectos'], 401);

        //return response()->json(['error' => 'Unauthorized'], 401);
    }

    /**
     * Try to authenticate the user.
     *
     * @param Illuminate\Http\Request
     *
     * @return string/null
     */
    protected function attempt(Request $request) : ?string
    {
        return $this->guard()->attempt([
            $this->identifier($request) => $request->input('username'),
            'password' => $request->input('password'),
        ]);
    }

    /**
     * Get the identifier for the user.
     *
     * @param Illuminate\Http\Request
     *
     * @return string
     */
    protected function identifier(Request $request) : string
    {
        return filter_var(
            $request->input('username'),
            FILTER_VALIDATE_EMAIL
        ) ? 'email' : 'username';
    }

    /**
     * Get the authenticated user's Id.
     *
     * @param  string $authToken
     *
     * @return Illuminate\Http\JsonResponse
     */
    protected function respondWithToken($authToken) : JsonResponse
    {
        $user = JWTAuth::setToken($authToken)->toUser();

        $this->saveAuthToken($authToken, $user);

        // Cargar la relación del rol
        $user->load('role');

        $payload = _token_payload($authToken);

        // Agregar información del usuario y rol (solo id, name, email y role key)
        $payload['user'] = [
            'id' => $user->id,
            'name' => $user->name,
            'email' => $user->email,
            'role' => $user->role ? $user->role->key : null,
        ];

        return response()->json($payload);
    }

    /**
     * Save Auth Token.
     *
     * @param string $token
     * @param App\Models\User $user
     *
     * @return bool
     */
    protected function saveAuthToken(string $token, User $user) : bool
    {
        $user->auth_token = $token;
        $user->last_signin = now();

        return $user->update();
    }

    /**
     * Get the authenticated user.
     *
     * @return \Illuminate\Http\JsonResponse
     */
    public function user() : JsonResponse
    {
        $user = $this->guard()->user();
        
        // Cargar la relación del rol
        if ($user) {
            $user->load('role');
        }
        
        return response()->json($user);
    }

    /**
     * Refresh the token.
     *
     * @return \Illuminate\Http\JsonResponse
     */
    public function refresh()
    {
        return $this->respondWithToken($this->guard()->refresh());
    }

    /**
     * Sign the user out (Invalidate the token).
     *
     * @return \Illuminate\Http\JsonResponse
     */
    public function signout() : JsonResponse
    {
        $user = $this->guard()->user();

        $user->auth_token = null;
        $user->update();

        $this->guard()->logout();

        return response()->json(['message' => 'Successfully signed out']);
    }

    /**
     * Get the guard to be used during authentication.
     *
     * @return \Illuminate\Contracts\Auth\Guard
     */
    protected function guard() : Guard
    {
        return Auth::guard('api');
    }
}
