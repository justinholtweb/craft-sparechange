<?php

declare(strict_types=1);

namespace JustinHoltWeb\SpareChange\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use JustinHoltWeb\SpareChange\Plugin;
use JustinHoltWeb\SpareChange\Services\Webhooks;

/**
 * `POST actions/spare-change/webhooks/receive?gateway=<handle>`, the same URL as in 5.x so the
 * endpoints registered with Stripe and PayPal keep working. Exempt from CSRF; the gateway's
 * signature is the authentication ({@see Webhooks}).
 */
class WebhooksController
{
    public function receive(Request $request): JsonResponse
    {
        $headers = [];

        foreach ($request->headers->all() as $name => $values) {
            $headers[strtolower((string) $name)] = (string) reset($values);
        }

        $result = Plugin::getInstance()->webhooks->receive(
            (string) $request->query('gateway', ''),
            $request->getContent(),
            $headers,
        );

        return response()->json(['message' => $result['message']], $result['status']);
    }
}
