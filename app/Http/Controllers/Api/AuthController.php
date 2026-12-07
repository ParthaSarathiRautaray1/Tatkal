<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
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
    public function register(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name' => 'required|string|max:255',
            'email' => 'required|email|max:255|unique:users,email',
            'password' => 'required|string|min:8|confirmed',   // needs password_confirmation too
        ]);

        $user = User::create($data);                            // the "hashed" cast hashes the password

        return response()->json([
            'user' => $this->userData($user),
            'token' => $user->createToken('web')->plainTextToken,
        ], 201);
    }

    /**
     * POST /api/v1/login
     */
    public function login(Request $request): JsonResponse
    {
        $data = $request->validate([
            'email' => 'required|email',
            'password' => 'required|string',
        ]);

        $user = User::where('email', $data['email'])->first();

        if (! $user || ! Hash::check($data['password'], $user->password)) {
            throw ValidationException::withMessages([
                'email' => 'Wrong email or password.',
            ]);
        }

        return response()->json([
            'user' => $this->userData($user),
            'token' => $user->createToken('web')->plainTextToken,
        ]);
    }

    /**
     * POST /api/v1/logout  (deletes only the token used for this request)
     */
    public function logout(Request $request): JsonResponse
    {
        $request->user()->currentAccessToken()->delete();

        return response()->json(['message' => 'Logged out']);
    }

    /**
     * @return array{id: int, name: string, email: string}
     */
    private function userData(User $user): array
    {
        return [
            'id' => $user->id,
            'name' => $user->name,
            'email' => $user->email,
        ];
    }
}
