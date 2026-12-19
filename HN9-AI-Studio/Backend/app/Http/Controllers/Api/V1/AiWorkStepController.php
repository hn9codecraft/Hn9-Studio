<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\UpdateAiWorkStepRequest;
use App\Models\AiProvider;
use App\Models\User;
use App\Services\AiWorkStepService;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AiWorkStepController extends Controller
{
    public function __construct(private AiWorkStepService $steps) {}

    public function index(): JsonResponse
    {
        $this->authorize('viewAny', AiProvider::class);

        return ApiResponse::success($this->steps->list());
    }

    public function update(UpdateAiWorkStepRequest $request, string $step): JsonResponse
    {
        $this->authorize('viewAny', AiProvider::class);
        $user = $request->user();

        return ApiResponse::success($this->steps->save(
            $step,
            $request->validated(),
            $user instanceof User ? $user : null,
        ));
    }

    public function destroy(Request $request, string $step): JsonResponse
    {
        $this->authorize('viewAny', AiProvider::class);
        $user = $request->user();

        return ApiResponse::success($this->steps->delete(
            $step,
            $request->boolean('remove_key'),
            $user instanceof User ? $user : null,
        ));
    }
}
