<?php

declare(strict_types=1);

namespace JustinHoltWeb\SpareChange\Http\Controllers;

use CraftCms\Cms\Http\RespondsWithFlash;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use JustinHoltWeb\SpareChange\Helpers\Templates;
use JustinHoltWeb\SpareChange\Plugin;
use Symfony\Component\HttpFoundation\Response;

use function CraftCms\Cms\currentUserElement;
use function CraftCms\Cms\t;

/**
 * The public form posts here (`actions/spare-change/donate/start`).
 *
 * Creates a pending donation and starts the gateway's payment; never marks anything paid. Every
 * spam refusal returns the same message, so a bot learns nothing about which check caught it.
 */
class DonateController
{
    use RespondsWithFlash;

    /** Fields put back in the form after a failed attempt. */
    private const REFILL = ['amount', 'customAmount', 'frequency', 'currency', 'gateway', 'firstName', 'lastName', 'email', 'phone', 'address', 'comment', 'fund', 'tribute', 'anonymous', 'giftAid', 'coverFees'];

    public function start(Request $request): Response
    {
        $plugin = Plugin::getInstance();
        $input = $request->all();
        $ipHash = $plugin->spam->ipHash((string) $request->ip());

        if (($reason = $plugin->spam->check($input, $ipHash)) !== null) {
            Log::info("Spare Change refused a donation start: $reason");

            return $this->fail(['form' => t('We couldn’t take your donation just now. Please wait a moment and try again.', category: 'spare-change')], $input);
        }

        $result = $plugin->donations->start(
            $input,
            currentUserElement(),
            $ipHash,
            is_string($input['cancelUrl'] ?? null) ? $input['cancelUrl'] : $request->headers->get('referer'),
        );

        if ($result['errors'] !== [] || $result['donation'] === null || $result['start'] === null) {
            return $this->fail($result['errors'], $input);
        }

        $donation = $result['donation'];
        $start = $result['start'];
        $receiptUrl = $plugin->receipts->receiptUrl($donation);
        $returnUrl = $plugin->receipts->receiptUrl($donation, ['sc' => 1]);

        if ($request->expectsJson()) {
            return response()->json([
                'success' => true,
                'reference' => $donation->reference,
                'redirect' => $start->redirectUrl,
                'clientSecret' => $start->clientSecret,
                'returnUrl' => $returnUrl,
                'receiptUrl' => $receiptUrl,
            ]);
        }

        if ($start->redirectUrl !== null) {
            return redirect()->away($start->redirectUrl);
        }

        if ($start->clientSecret !== null) {
            // The Payment Element without the inline script: a page that mounts it.
            $plugin->registerFrontendAssets();

            return response(Templates::page('pay', [
                'donation' => $donation,
                'clientSecret' => $start->clientSecret,
                'stripe' => $plugin->gateways->getGatewayByHandle('stripe')?->getClientConfig($donation->testMode) ?? [],
                'returnUrl' => $returnUrl,
                'settings' => $plugin->getSettings(),
            ]));
        }

        return redirect($receiptUrl);
    }

    /**
     * @param  array<string,string>  $errors
     * @param  array<string,mixed>  $input
     */
    private function fail(array $errors, array $input): Response
    {
        if (request()->expectsJson()) {
            return response()->json(['success' => false, 'errors' => $errors], 400);
        }

        return $this->asFailure(reset($errors) ?: t('Please check your donation and try again.', category: 'spare-change'), [
            'spareChangeErrors' => $errors,
            'spareChangeValues' => array_intersect_key($input, array_flip(self::REFILL)),
        ]);
    }
}
