<?php

namespace App\Http\Api\V1\Controllers;

use App\Domain\Conversation\PhoneNormalizer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class PhoneNumberController
{
    public function normalize(Request $request, PhoneNormalizer $normalizer): JsonResponse
    {
        $data = $request->validate([
            'number' => ['required', 'string', 'max:40'],
            'region' => ['sometimes', 'string', 'regex:/^[A-Z]{2}$/'],
        ]);

        return new JsonResponse($normalizer->normalize($data['number'], $data['region'] ?? 'BR'));
    }
}
