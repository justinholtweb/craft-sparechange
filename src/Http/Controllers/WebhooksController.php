<?php

declare(strict_types=1);

namespace JustinHoltWeb\SpareChange\Http\Controllers;

use craft\web\Controller;
use JustinHoltWeb\SpareChange\Plugin;
use yii\web\Response;

/**
 * `POST /actions/spare-change/webhooks/receive?gateway=stripe` (or `paypal`).
 *
 * Anonymous and without CSRF — gateways can't send a token — which is exactly why
 * {@see \JustinHoltWeb\SpareChange\Services\Webhooks::receive()} verifies the signature on the raw
 * body before anything else, and refuses outright when no secret is configured.
 *
 * @author Justin Holt
 * @since 5.0.0
 */
class WebhooksController extends Controller
{
    protected array|bool|int $allowAnonymous = ['receive'];
    public $enableCsrfValidation = false;

    public function actionReceive(string $gateway): Response
    {
        $this->requirePostRequest();

        $headers = [];

        foreach ($this->request->getHeaders()->toArray() as $name => $values) {
            $headers[strtolower((string)$name)] = is_array($values) ? (string)reset($values) : (string)$values;
        }

        $result = Plugin::getInstance()->webhooks->receive($gateway, $this->request->getRawBody(), $headers);

        $response = $this->asJson(['message' => $result['message']]);
        $response->setStatusCode($result['status']);

        return $response;
    }
}
