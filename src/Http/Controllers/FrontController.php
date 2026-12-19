<?php

declare(strict_types=1);

namespace JustinHoltWeb\SpareChange\Http\Controllers;

use CraftCms\Cms\View\TemplateMode;
use CraftCms\Cms\View\TemplateResolver;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use JustinHoltWeb\SpareChange\Elements\Campaign;
use JustinHoltWeb\SpareChange\Elements\Donation;
use JustinHoltWeb\SpareChange\Gateways\Offline;
use JustinHoltWeb\SpareChange\Helpers\Templates;
use JustinHoltWeb\SpareChange\Plugin;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

use function CraftCms\Cms\action_url;
use function CraftCms\Cms\pageTemplate;

/**
 * Campaign pages, the thank-you / receipt page and its status poll. All public.
 */
class FrontController
{
    /** A campaign's page: its element route lands here with the campaign. */
    public function campaign(Campaign $element): Response
    {
        $plugin = Plugin::getInstance();
        $settings = $plugin->getSettings();
        $plugin->registerFrontendAssets();

        if ($settings->campaignTemplate !== '' && app(TemplateResolver::class)->exists($settings->campaignTemplate, TemplateMode::Site)) {
            return response(pageTemplate($settings->campaignTemplate, ['campaign' => $element], TemplateMode::Site));
        }

        return response(Templates::page('campaign', ['campaign' => $element, 'settings' => $settings]));
    }

    /** Thank-you page and receipt: `<donationPath>/<reference>?access=…`. */
    public function donation(Request $request, string $reference): Response
    {
        $plugin = Plugin::getInstance();
        $access = $request->query('access');

        if (! $plugin->receipts->verifyAccess($reference, $access)) {
            abort(404);
        }

        $donation = $plugin->donations->getDonationByReference($reference) ?? abort(404);

        if ($request->query('sc') === '1' && ! $donation->getIsPaid()) {
            $donation = $this->confirmWithGateway($request, $donation);
        }

        $gateway = $plugin->gateways->getGatewayByHandle($donation->gateway);

        return $this->page($request->query('print') ? 'receipt' : 'donation', [
            'donation' => $donation,
            'gateway' => $gateway,
            'instructions' => $gateway instanceof Offline ? $gateway->getInstructions() : '',
            'organization' => $plugin->notifications->organization(),
            'statusUrl' => action_url('spare-change/front/status', ['reference' => $reference, 'access' => $access]),
            'printUrl' => $plugin->receipts->printUrl($donation),
            'subscription' => $donation->subscriptionId !== null ? $plugin->subscriptions->getById($donation->subscriptionId) : null,
        ]);
    }

    /** The thank-you page polls this while a payment is confirming. */
    public function status(Request $request): JsonResponse
    {
        $plugin = Plugin::getInstance();
        $reference = (string) $request->query('reference', '');

        if (! $plugin->receipts->verifyAccess($reference, $request->query('access'))) {
            abort(404);
        }

        $donation = $plugin->donations->getDonationByReference($reference) ?? abort(404);

        return response()->json([
            'status' => $donation->paymentStatus,
            'paid' => $donation->getIsPaid(),
            'receiptNumber' => $donation->receiptNumber,
        ]);
    }

    /**
     * Asks the gateway about this donation's payment and applies its authenticated answer. The
     * return URL itself proves nothing; only the gateway's answer about the payment stored on the
     * donation does.
     */
    private function confirmWithGateway(Request $request, Donation $donation): Donation
    {
        $plugin = Plugin::getInstance();
        $gateway = $plugin->gateways->getGatewayByHandle($donation->gateway);

        if ($gateway === null) {
            return $donation;
        }

        try {
            foreach ($gateway->completeReturn($donation, $request->query()) as $event) {
                $plugin->ledger->apply($event);
            }
        } catch (Throwable $e) {
            // The webhook will still arrive; the page shows "confirming" meanwhile.
            Log::warning("Spare Change could not confirm {$donation->reference} on return: {$e->getMessage()}");
        }

        return $plugin->donations->getDonationByReference((string) $donation->reference) ?? $donation;
    }

    /**
     * A donor's own page (receipt, thank-you): carries a signed link, so never cached.
     *
     * @param  array<string, mixed>  $variables
     */
    private function page(string $template, array $variables): Response
    {
        $plugin = Plugin::getInstance();
        $plugin->registerFrontendAssets();

        return response(Templates::page($template, $variables + ['settings' => $plugin->getSettings()]))
            ->header('Cache-Control', 'private, no-store');
    }
}
