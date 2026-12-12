<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\UpdateAiUsagePricesRequest;
use App\Models\AiProvider;
use App\Services\AiUsageService;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AiUsageController extends Controller
{
    public function __construct(private AiUsageService $usage) {}

    public function index(Request $request): JsonResponse
    {
        $this->authorize('viewAny', AiProvider::class);

        return ApiResponse::success($this->usage->report($request->query()));
    }

    public function updatePrices(UpdateAiUsagePricesRequest $request): JsonResponse
    {
        $this->authorize('viewAny', AiProvider::class);

        return ApiResponse::success($this->usage->updatePrices($request->validated()));
    }
}
