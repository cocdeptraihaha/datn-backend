<?php

namespace App\Exceptions;

use Exception;
use Illuminate\Contracts\Support\Responsable;
use Illuminate\Http\JsonResponse;

class AiUnavailableException extends Exception implements Responsable
{
    public function __construct()
    {
        parent::__construct('Trợ lý AI tạm thời chưa khả dụng.');
    }

    public function toResponse($request): JsonResponse
    {
        return response()->json([
            'message' => 'Trợ lý AI tạm thời chưa khả dụng. Vui lòng thử lại sau.',
        ], 503);
    }
}
