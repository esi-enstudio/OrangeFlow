<?php

namespace App\Http\Controllers;

use App\Exceptions\ProjectLogoProcessingException;
use App\Exceptions\ProjectLogoStorageException;
use App\Http\Requests\UpdateProjectLogoRequest;
use App\Services\ProjectLogoService;
use Illuminate\Http\JsonResponse;
use Illuminate\Validation\ValidationException;

class ProjectLogoController extends Controller
{
    public function __construct(private readonly ProjectLogoService $logos) {}

    public function show(): JsonResponse
    {
        return response()->json(['logo_url' => $this->logos->logoUrl()]);
    }

    public function store(UpdateProjectLogoRequest $request): JsonResponse
    {
        try {
            $logoUrl = $this->logos->store($request->file('logo'));
        } catch (ProjectLogoProcessingException) {
            throw ValidationException::withMessages([
                'logo' => ['The uploaded image could not be processed. Please try another image.'],
            ]);
        } catch (ProjectLogoStorageException) {
            return response()->json([
                'message' => 'The project logo could not be stored. Please try again later.',
            ], 500);
        }

        return response()->json(['logo_url' => $logoUrl]);
    }
}
