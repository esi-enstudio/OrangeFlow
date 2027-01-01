<?php

namespace App\Http\Controllers;

use App\Exceptions\PaymentLogoProcessingException;
use App\Exceptions\PaymentLogoStorageException;
use App\Http\Controllers\Concerns\FormatsPaymentPayloads;
use App\Http\Requests\StorePaymentMethodRequest;
use App\Http\Requests\UpdatePaymentMethodLogoRequest;
use App\Http\Requests\UpdatePaymentMethodRequest;
use App\Models\PaymentMethod;
use App\Services\PaymentMethodService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

class AdminPaymentMethodController extends Controller
{
    use FormatsPaymentPayloads;

    public function index(): JsonResponse
    {
        Gate::authorize('viewAny', PaymentMethod::class);

        $methods = PaymentMethod::query()
            ->orderBy('id')
            ->get()
            ->map(fn (PaymentMethod $method): array => $this->paymentMethodPayload($method))
            ->values()
            ->all();

        return response()->json(['payment_methods' => $methods]);
    }

    public function store(
        StorePaymentMethodRequest $request,
        PaymentMethodService $service,
    ): JsonResponse {
        try {
            $method = $service->create(
                $request->validated(),
                $request->file('logo'),
                $request->user(),
            );
        } catch (PaymentLogoProcessingException) {
            throw ValidationException::withMessages([
                'logo' => ['The uploaded image could not be processed. Please try another image.'],
            ]);
        } catch (PaymentLogoStorageException) {
            return response()->json([
                'message' => 'The payment method logo could not be stored. Please try again later.',
            ], 500);
        }

        return response()->json([
            'payment_method' => $this->paymentMethodPayload($method),
        ], 201);
    }

    public function show(PaymentMethod $paymentMethod): JsonResponse
    {
        Gate::authorize('view', $paymentMethod);

        return response()->json([
            'payment_method' => $this->paymentMethodPayload($paymentMethod),
        ]);
    }

    public function update(
        UpdatePaymentMethodRequest $request,
        PaymentMethod $paymentMethod,
        PaymentMethodService $service,
    ): JsonResponse {
        $method = $service->update($paymentMethod, $request->validated(), $request->user());

        return response()->json([
            'payment_method' => $this->paymentMethodPayload($method),
        ]);
    }

    public function updateLogo(
        UpdatePaymentMethodLogoRequest $request,
        PaymentMethod $paymentMethod,
        PaymentMethodService $service,
    ): JsonResponse {
        try {
            $method = $service->updateLogo(
                $paymentMethod,
                $request->file('logo'),
                $request->user(),
            );
        } catch (PaymentLogoProcessingException) {
            throw ValidationException::withMessages([
                'logo' => ['The uploaded image could not be processed. Please try another image.'],
            ]);
        } catch (PaymentLogoStorageException) {
            return response()->json([
                'message' => 'The payment method logo could not be stored. Please try again later.',
            ], 500);
        }

        return response()->json([
            'payment_method' => $this->paymentMethodPayload($method),
        ]);
    }

    public function destroyLogo(
        Request $request,
        PaymentMethod $paymentMethod,
        PaymentMethodService $service,
    ): JsonResponse {
        Gate::authorize('update', $paymentMethod);

        $method = $service->deleteLogo($paymentMethod, $request->user());

        return response()->json([
            'payment_method' => $this->paymentMethodPayload($method),
        ]);
    }
}
