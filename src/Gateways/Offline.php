<?php

declare(strict_types=1);

namespace JustinHoltWeb\SpareChange\Gateways;

use JustinHoltWeb\SpareChange\Elements\Donation;
use JustinHoltWeb\SpareChange\Models\PaymentContext;
use JustinHoltWeb\SpareChange\Models\PaymentStart;

use function CraftCms\Cms\t;

/**
 * Checks, bank transfers, cash at the door.
 *
 * The donation is recorded as pending with the instructions on the thank-you page and in the
 * email. It becomes paid only when somebody with permission marks it received in the control
 * panel — the staff member *is* the verification, and the ledger records who it was. Manual
 * donations entered by staff use this gateway too, marked received in the same step.
 *
 * @author Justin Holt
 *
 * @since 5.0.0
 */
class Offline extends BaseGateway
{
    public function getHandle(): string
    {
        return 'offline';
    }

    public function getName(): string
    {
        return t('Offline', category: 'spare-change');
    }

    public function getDonorLabel(): string
    {
        $label = trim($this->settings()->offlineLabel);

        return $label !== '' ? $label : t('Pay by check or bank transfer', category: 'spare-change');
    }

    public function isEnabled(): bool
    {
        return $this->settings()->offlineEnabled;
    }

    public function isConfigured(bool $testMode): bool
    {
        return true;
    }

    public function isOffline(): bool
    {
        return true;
    }

    public function supportsRefunds(): bool
    {
        // Recorded by staff, like the payment itself.
        return true;
    }

    public function startPayment(Donation $donation, PaymentContext $context): PaymentStart
    {
        return new PaymentStart(redirectUrl: $context->returnUrl);
    }

    public function refund(Donation $donation, ?int $amount = null): array
    {
        // Money handed back by staff is recorded by the ledger as a staff event; there is nothing
        // to call.
        return [];
    }

    /** The instructions shown after an offline pledge. */
    public function getInstructions(): string
    {
        return trim($this->settings()->offlineInstructions);
    }
}
