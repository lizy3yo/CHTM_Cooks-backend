<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The screens show a refused form's `error` as it is. "Validation failed" tells
 * the person nothing, so it is replaced with the first real reason, such as
 * "The email has already been taken." The full list stays under `details`.
 */
class PlainValidationMessage
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);
        if (!$response instanceof JsonResponse || $response->getStatusCode() < 400) {
            return $response;
        }

        $data = $response->getData(true);
        if (($data['error'] ?? null) !== 'Validation failed' || empty($data['details']) || !is_array($data['details'])) {
            return $response;
        }

        $first = collect($data['details'])->flatten()->first(fn ($m) => is_string($m) && $m !== '');
        if ($first) {
            // "items.0.quantity" reads as "quantity" to a person.
            $data['error'] = preg_replace('/\b\w+\.\d+\.(\w+)/', '$1', $first);
            $response->setData($data);
        }

        return $response;
    }
}
