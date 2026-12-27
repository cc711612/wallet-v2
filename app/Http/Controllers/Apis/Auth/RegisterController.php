<?php

declare(strict_types=1);

namespace App\Http\Controllers\Apis\Auth;

use App\Domain\Auth\Services\AuthService;
use App\Http\Controllers\ApiController;
use App\Http\Requests\Apis\Auth\RegisterByTokenRequest;
use App\Http\Requests\Apis\Auth\RegisterRequest;
use App\Http\Resources\Auth\AuthLoginResource;
use Dedoc\Scramble\Attributes\Response;
use Illuminate\Http\JsonResponse;
use RuntimeException;

class RegisterController extends ApiController
{
    /**
     * 註冊新使用者。
     */
    #[Response(200, '註冊成功', type: 'array{status: bool, code: int, message: string, data: array{user: array<string,mixed>, token: string}}')]
    public function register(RegisterRequest $request, AuthService $authService): JsonResponse
    {
        /** @var array<string, mixed> $validated */
        $validated = $request->validated();

        return $this->response()->success(new AuthLoginResource($authService->register($validated)));
    }

    /**
     * 透過第三方綁定 token 註冊使用者（token 來自 thirdParty/checkBind 的 not bind 回應）。
     */
    #[Response(200, 'Token 註冊成功', type: 'array{status: bool, code: int, message: string, data: array{user: array<string,mixed>, token: string}}')]
    #[Response(400, 'token 無效、過期或已使用', type: 'array{status: false, code: 400, message: string, data: array<string,mixed>|object}')]
    public function registerByToken(RegisterByTokenRequest $request, AuthService $authService): JsonResponse
    {
        try {
            $payload = array_merge($request->validated(), [
                'users' => [
                    'ip' => (string) $request->ip(),
                    'agent' => (string) ($request->userAgent() ?? ''),
                ],
            ]);

            return $this->response()->success(new AuthLoginResource($authService->registerByToken($payload)));
        } catch (RuntimeException $exception) {
            return $this->response()->errorBadRequest($this->clientMessage($exception));
        }
    }
}
