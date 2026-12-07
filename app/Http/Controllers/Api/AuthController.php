<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\LoginRequest;
use App\Http\Requests\RegisterRequest;
use App\Http\Resources\UserResource;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

/**
 * Token login for the Next.js frontend (Sanctum personal access tokens).
 * The frontend stores the token and sends it as "Authorization: Bearer <token>".
 */
class AuthController extends Controller
{
    /**
     * POST /api/v1/register
     */
    public function register(RegisterRequest $request): JsonResponse
    {
        $user = User::create($request->validated());           // the "hashed" cast hashes the password

        return $this->tokenResponse($user, 201);
    }

    /**
     * POST /api/v1/login
     */
    public function login(LoginRequest $request): JsonResponse
    {
        $data = $request->validated();

        $user = User::where('email', $data['email'])->first();

        if (! $user || ! Hash::check($data['password'], $user->password)) {
            throw ValidationException::withMessages([
                'email' => 'Wrong email or password.',
            ]);
        }

        return $this->tokenResponse($user, 200);
    }

    /**
     * POST /api/v1/logout  (deletes only the token used for this request)
     */
    public function logout(Request $request): JsonResponse
    {
        $request->user()->currentAccessToken()->delete();

        return response()->json(['data' => ['message' => 'Logged out']]);
    }

    /**
     * { "data": { "user": {...}, "token": "1|abc..." } }
     */
    private function tokenResponse(User $user, int $status): JsonResponse
    {
        return response()->json([
            'data' => [
                'user' => UserResource::make($user),
                'token' => $user->createToken('web')->plainTextToken,
            ],
        ], $status);
    }
}
